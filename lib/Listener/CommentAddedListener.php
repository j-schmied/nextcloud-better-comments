<?php

declare(strict_types=1);

namespace OCA\BetterComments\Listener;

use OCA\BetterComments\Service\WebhookService;
use OCP\Comments\Events\CommentAddedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * Also covers comments written in the native sidebar.
 *
 * @template-implements IEventListener<CommentAddedEvent>
 */
class CommentAddedListener implements IEventListener {
	public function __construct(
		private WebhookService $webhookService,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof CommentAddedEvent) {
			return;
		}
		$comment = $event->getComment();
		if ($comment->getObjectType() !== 'files' || $comment->getVerb() !== 'comment') {
			return;
		}
		try {
			foreach ($this->webhookService->getUrls() as $url) {
				$this->webhookService->deliver($comment, $url);
			}
		} catch (\Throwable $e) {
			// The comment is already saved, so do not fail the request
			$this->logger->error('Could not trigger webhooks', ['exception' => $e]);
		}
	}
}
