<?php

declare(strict_types=1);

namespace OCA\BetterComments\BackgroundJob;

use OCA\BetterComments\Service\StatusService;
use OCA\BetterComments\Service\WebhookService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use OCP\Comments\ICommentsManager;
use OCP\Comments\NotFoundException;

class RetryWebhook extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private ICommentsManager $commentsManager,
		private StatusService $statusService,
		private WebhookService $webhookService,
	) {
		parent::__construct($time);
	}

	protected function run($argument): void {
		$id = $argument['payload']['id'];
		if ($argument['payload']['event'] === 'comment.created') {
			try {
				$this->commentsManager->get($id);
			} catch (NotFoundException) {
				return;
			}
		} elseif (!$this->statusService->isCurrent($id)) {
			// A late approval must not reach automations after somebody asked for changes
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
