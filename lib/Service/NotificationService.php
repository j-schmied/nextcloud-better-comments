<?php

declare(strict_types=1);

namespace OCA\BetterComments\Service;

use OCA\BetterComments\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\Comments\IComment;
use OCP\Files\File;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager;
use OCP\Notification\INotification;

/**
 * Tells the owner of a file about new comments and decisions, and everybody in
 * a thread about replies, until they open the file.
 */
class NotificationService {
	public const COMMENT = 'new_comment';
	public const STATUS = 'status';

	public function __construct(
		private IManager $notificationManager,
		private IUserManager $userManager,
		private IAppManager $appManager,
		private ReviewService $reviewService,
	) {
	}

	public function commentAdded(IComment $comment, File $file): void {
		$author = $comment->getActorType() === 'users' ? $comment->getActorId() : null;
		// The comments app notifies about mentions
		$mentions = $this->appManager->isEnabledForUser('comments') ? $comment->getMentions() : [];
		foreach (array_unique([$this->owner($file), ...$this->reviewService->getParticipants($comment)]) as $userId) {
			if ($userId !== null && $userId !== $author && !in_array(['type' => 'user', 'id' => $userId], $mentions, true)) {
				$this->notify($file, $userId, self::COMMENT, $comment->getId());
			}
		}
	}

	public function statusSet(File $file, ?IUser $author, string $decisionId): void {
		$owner = $this->owner($file);
		if ($owner !== null && $owner !== $author?->getUID()) {
			$this->notify($file, $owner, self::STATUS, $decisionId);
		}
	}

	public function seen(File $file, string $userId): void {
		$this->notificationManager->markProcessed($this->notification($file, $userId));
	}

	private function owner(File $file): ?string {
		// Team folders and external storages name any of their users as owner
		if (!in_array($file->getMountPoint()->getMountType(), ['', 'shared'], true)) {
			return null;
		}
		$owner = $file->getOwner()?->getUID();
		return $owner !== null && $this->userManager->userExists($owner) ? $owner : null;
	}

	private function notify(File $file, string $userId, string $subject, string $id): void {
		$this->notificationManager->notify($this->notification($file, $userId)
			->setSubject($subject)
			// Not a subject parameter: Nextcloud ignores those when it removes a notification
			->setMessage($id)
			->setDateTime(new \DateTime()));
	}

	private function notification(File $file, string $userId): INotification {
		return $this->notificationManager->createNotification()
			->setApp(Application::APP_ID)
			->setUser($userId)
			->setObject('file', (string)$file->getId());
	}
}
