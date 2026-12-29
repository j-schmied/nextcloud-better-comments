<?php

declare(strict_types=1);

namespace OCA\BetterComments\BackgroundJob;

use OCA\BetterComments\Service\WebhookService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use OCP\Comments\ICommentsManager;
use OCP\Comments\NotFoundException;

class RetryWebhook extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private ICommentsManager $commentsManager,
		private WebhookService $webhookService,
	) {
		parent::__construct($time);
	}

	protected function run($argument): void {
		// Removed from the settings in the meantime
		if (!in_array($argument['url'], $this->webhookService->getUrls(), true)) {
			return;
		}
		try {
			$comment = $this->commentsManager->get($argument['comment']);
		} catch (NotFoundException) {
			return;
		}
		$this->webhookService->deliver($comment, $argument['url'], $argument['attempt']);
	}
}
