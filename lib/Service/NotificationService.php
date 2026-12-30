<?php

declare(strict_types=1);

namespace OCA\BetterComments\Service;

use OCA\BetterComments\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\Comments\IComment;
use OCP\Files\File;
use OCP\IUserManager;
use OCP\Notification\IManager;
use OCP\Notification\INotification;

/**
 * Tells the owner of a file about new comments, until they open the file.
 */
class NotificationService {
	public const SUBJECT = 'new_comment';

	public function __construct(
		private IManager $notificationManager,
		private IUserManager $userManager,
		private IAppManager $appManager,
	) {
	}

	public function commentAdded(IComment $comment, File $file): void {
		// Team folders and external storages name any of their users as owner
		if (!in_array($file->getMountPoint()->getMountType(), ['', 'shared'], true)) {
			return;
		}
		$owner = $file->getOwner()?->getUID();
		if ($owner === null || !$this->userManager->userExists($owner)
			|| ($comment->getActorType() === 'users' && $comment->getActorId() === $owner)
			// The comments app notifies about mentions
			|| ($this->appManager->isEnabledForUser('comments')
				&& in_array(['type' => 'user', 'id' => $owner], $comment->getMentions(), true))) {
			return;
		}
		$this->notificationManager->notify($this->notification($file, $owner)
			->setSubject(self::SUBJECT)
			// Not a subject parameter: Nextcloud ignores those when it removes a notification
			->setMessage($comment->getId())
			->setDateTime(new \DateTime()));
	}

	public function seen(File $file, string $userId): void {
		$this->notificationManager->markProcessed($this->notification($file, $userId));
	}

	private function notification(File $file, string $userId): INotification {
		return $this->notificationManager->createNotification()
			->setApp(Application::APP_ID)
			->setUser($userId)
			->setObject('file', (string)$file->getId());
	}
}
