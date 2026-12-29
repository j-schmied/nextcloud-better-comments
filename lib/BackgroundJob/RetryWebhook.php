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
		try {
			$this->commentsManager->get($argument['payload']['id']);
		} catch (NotFoundException) {
			return;
		}
		// No match if the URL was removed from the settings in the meantime
		foreach ($this->webhookService->getUrls() as $url) {
			if (WebhookService::hash($url) === $argument['url']) {
				$this->webhookService->send($argument['payload'], $url, $argument['attempt']);
			}
		}
	}
}
