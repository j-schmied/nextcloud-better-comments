<?php

declare(strict_types=1);

namespace OCA\BetterComments\Notification;

use OCA\BetterComments\AppInfo\Application;
use OCA\BetterComments\Service\NotificationService;
use OCA\BetterComments\Service\ReviewService;
use OCP\Comments\ICommentsManager;
use OCP\Comments\NotFoundException;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IURLGenerator;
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
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return 'Better Comments';
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID || $notification->getSubject() !== NotificationService::SUBJECT) {
			throw new UnknownNotificationException();
		}
		try {
			$comment = $this->commentsManager->get($notification->getMessage());
		} catch (NotFoundException) {
			throw new AlreadyProcessedException();
		}
		$userFolder = $this->rootFolder->getUserFolder($notification->getUser());
		$file = $userFolder->getFirstNodeById((int)$notification->getObjectId());
		if (!$file instanceof File) {
			throw new AlreadyProcessedException();
		}

		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
		$review = $this->reviewService->describe($comment, $file);
		$author = match (true) {
			$review['guest'] => $l->t('%s (guest)', [$review['author']]),
			// describe() uses the language of the request, but mails are sent without one
			$comment->getActorType() === ICommentsManager::DELETED_USER => $l->t('Deleted account'),
			default => $review['author'],
		};
		$message = ($review['timecode'] !== null ? '[' . $review['timecode'] . '] ' : '') . $review['text'];
		$link = $this->urlGenerator->linkToRouteAbsolute('files.view.showFile', ['fileid' => $file->getId()]);
		$notification
			->setRichSubject($l->t('{author} commented on {file}'), [
				'author' => $comment->getActorType() === 'users'
					? ['type' => 'user', 'id' => $comment->getActorId(), 'name' => $author]
					: ['type' => 'highlight', 'id' => $comment->getId(), 'name' => $author],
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
}
