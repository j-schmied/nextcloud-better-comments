<?php

declare(strict_types=1);

namespace OCA\BetterComments\Notification;

use OCA\BetterComments\AppInfo\Application;
use OCA\BetterComments\Service\NotificationService;
use OCA\BetterComments\Service\ReviewService;
use OCA\BetterComments\Service\StatusService;
use OCP\Comments\ICommentsManager;
use OCP\Comments\NotFoundException;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

class Notifier implements INotifier {
	public function __construct(
		private ICommentsManager $commentsManager,
		private IRootFolder $rootFolder,
		private IURLGenerator $urlGenerator,
		private IFactory $l10nFactory,
		private ReviewService $reviewService,
		private StatusService $statusService,
		private IUserManager $userManager,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return 'Better Comments';
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID
			|| !in_array($notification->getSubject(), [NotificationService::COMMENT, NotificationService::STATUS], true)) {
			throw new UnknownNotificationException();
		}
		$userFolder = $this->rootFolder->getUserFolder($notification->getUser());
		$file = $userFolder->getFirstNodeById((int)$notification->getObjectId());
		if (!$file instanceof File) {
			throw new AlreadyProcessedException();
		}

		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
		[$subject, $author, $message] = $notification->getSubject() === NotificationService::COMMENT
			? $this->comment($notification->getMessage(), $file, $l)
			: $this->status($notification->getMessage(), $file, $l);
		$link = $this->urlGenerator->linkToRouteAbsolute('files.view.showFile', ['fileid' => $file->getId()]);
		$notification
			->setRichSubject($subject, [
				'author' => $author,
				'file' => [
					'type' => 'file',
					'id' => (string)$file->getId(),
					'name' => $file->getName(),
					'path' => ltrim((string)$userFolder->getRelativePath($file->getPath()), '/'),
					'link' => $link,
				],
			])
			->setLink($link)
			->setIcon($this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg')));
		// The regular sidebar's API accepts empty comments, notifications do not
		return $message !== '' ? $notification->setParsedMessage($message) : $notification;
	}

	/**
	 * @return array{string, array<string, string>, string} subject, author and message
	 */
	private function comment(string $id, File $file, IL10N $l): array {
		try {
			$comment = $this->commentsManager->get($id);
		} catch (NotFoundException) {
			throw new AlreadyProcessedException();
		}
		$review = $this->reviewService->describe($comment, $file);
		$userId = $comment->getActorType() === 'users' ? $comment->getActorId() : null;
		// describe() uses the language of the request, but mails are sent without one
		$name = $comment->getActorType() === ICommentsManager::DELETED_USER ? $l->t('Deleted account') : $review['author'];
		return [
			$review['replyTo'] !== null ? $l->t('{author} replied to a comment on {file}') : $l->t('{author} commented on {file}'),
			$this->author($id, $name, $review['guest'], $userId, $l),
			($review['timecode'] !== null ? '[' . $review['timecode'] . '] ' : '') . $review['text'],
		];
	}

	/**
	 * @return array{string, array<string, string>, string} subject, author and message
	 */
	private function status(string $id, File $file, IL10N $l): array {
		$row = $this->statusService->find($file);
		// Replaced by a newer decision or a new version of the file
		if ($row === null || $row['decision_id'] !== $id) {
			throw new AlreadyProcessedException();
		}
		$status = $this->statusService->describe($row, $l);
		$userId = $row['user_id'] !== null && $this->userManager->userExists($row['user_id']) ? $row['user_id'] : null;
		return [
			$status['status'] === StatusService::APPROVED ? $l->t('{author} approved {file}') : $l->t('{author} requested changes to {file}'),
			$this->author($id, $status['author'], $status['guest'], $userId, $l),
			'',
		];
	}

	/**
	 * @return array<string, string> rich object. Only accounts have a type of their own
	 */
	private function author(string $id, string $name, bool $guest, ?string $userId, IL10N $l): array {
		return $userId !== null
			? ['type' => 'user', 'id' => $userId, 'name' => $name]
			: ['type' => 'highlight', 'id' => $id, 'name' => $guest ? $l->t('%s (guest)', [$name]) : $name];
	}
}
