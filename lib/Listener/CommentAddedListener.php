<?php

declare(strict_types=1);

namespace OCA\BetterComments\Listener;

use OCA\BetterComments\Service\NotificationService;
use OCA\BetterComments\Service\ReviewService;
use OCA\BetterComments\Service\WebhookService;
use OCP\Comments\Events\CommentAddedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use Psr\Log\LoggerInterface;

/**
 * Also covers comments written in the native sidebar.
 *
 * @template-implements IEventListener<CommentAddedEvent>
 */
class CommentAddedListener implements IEventListener {
	public function __construct(
		private IRootFolder $rootFolder,
		private IUserMountCache $mountCache,
		private ReviewService $reviewService,
		private NotificationService $notificationService,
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
		// The comment is already saved, so do not fail the request
		try {
			$file = $this->findFile((int)$comment->getObjectId());
			if ($file === null || !$this->reviewService->isMedia($file)) {
				return;
			}
			$this->notificationService->commentAdded($comment, $file);
		} catch (\Throwable $e) {
			$this->logger->error('Could not notify the file owner', ['exception' => $e]);
		}
		try {
			if (isset($file)) {
				$this->webhookService->commentAdded($file, $this->reviewService->describe($comment, $file));
			}
		} catch (\Throwable $e) {
			$this->logger->error('Could not trigger webhooks', ['exception' => $e]);
		}
	}

	/**
	 * Guests have no user folder, so look through one that has the file.
	 */
	private function findFile(int $fileId): ?File {
		foreach ($this->mountCache->getMountsForFileId($fileId) as $mount) {
			$node = $this->rootFolder->getUserFolder($mount->getUser()->getUID())->getFirstNodeById($fileId);
			if ($node instanceof File) {
				return $node;
			}
		}
		return null;
	}
}
