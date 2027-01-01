<?php

declare(strict_types=1);

namespace OCA\BetterComments\BackgroundJob;

use OCA\BetterComments\Service\Message;
use OCA\BetterComments\Service\ReviewService;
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
		private ReviewService $reviewService,
		private StatusService $statusService,
		private WebhookService $webhookService,
	) {
		parent::__construct($time);
	}

	protected function run($argument): void {
		$payload = $this->refresh($argument['payload']);
		if ($payload === null) {
			return;
		}
		// No match if the URL was removed from the settings in the meantime
		foreach ($this->webhookService->getUrls() as $url) {
			if (WebhookService::hash($url) === $argument['url']) {
				$this->webhookService->send($payload, $url, $argument['attempt']);
			}
		}
	}

	/**
	 * @return ?array null if it no longer applies: a late approval must not reach
	 *                automations after somebody asked for changes
	 */
	private function refresh(array $payload): ?array {
		if (str_starts_with($payload['event'], 'file.')) {
			return $this->statusService->isCurrent($payload['id']) ? $payload : null;
		}
		try {
			$comment = $this->commentsManager->get($payload['commentId'] ?? $payload['id']);
		} catch (NotFoundException) {
			return null;
		}
		if ($payload['event'] !== 'comment.created'
			&& $this->reviewService->isDone($comment) !== ($payload['event'] === 'comment.done')) {
			return null;
		}
		// The author may have taken something back since
		$parsed = $this->reviewService->parse($comment, !str_starts_with($payload['fileType'], 'image/'));
		return [
			...$payload,
			'comment' => $parsed['text'],
			'position' => $parsed['position'] !== null ? Message::timecode($parsed['position']) : null,
			'positionSeconds' => $parsed['position'],
		];
	}
}
