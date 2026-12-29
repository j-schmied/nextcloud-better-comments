<?php

declare(strict_types=1);

namespace OCA\BetterComments\Activity;

use OCA\BetterComments\AppInfo\Application;
use OCA\Comments\Activity\Provider;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\Activity\IProvider;
use OCP\Comments\ICommentsManager;
use OCP\Comments\NotFoundException;
use OCP\L10N\IFactory;
use OCP\Server;

/**
 * The comments app takes the author of an activity from the session, which is
 * empty for guests. Fill in their name and let its own provider do the rest.
 */
class GuestProvider implements IProvider {
	public function __construct(
		private ICommentsManager $commentsManager,
		private IFactory $l10nFactory,
	) {
	}

	public function parse($language, IEvent $event, ?IEvent $previousEvent = null): IEvent {
		$parameters = $event->getSubjectParameters();
		if ($event->getApp() !== 'comments' || ($parameters['actor'] ?? null) !== '') {
			throw new UnknownActivityException();
		}

		// Mails do not say which comment it was. The parentheses keep both names from matching an account
		$actor = $this->l10nFactory->get(Application::APP_ID, $language)->t('Guest (public link)');
		$commentId = $event->getMessageParameters()['commentId'] ?? null;
		if ($commentId !== null) {
			try {
				$comment = $this->commentsManager->get((string)$commentId);
				$guest = $comment->getMetaData()[Application::APP_ID]['guest'] ?? throw new UnknownActivityException();
				$actor = $guest . ' (guest)';
			} catch (NotFoundException) {
				// Deleted, so the name is gone
			}
		}

		$event->setSubject($event->getSubject(), ['actor' => $actor] + $parameters);
		return Server::get(Provider::class)->parse($language, $event, $previousEvent);
	}
}
