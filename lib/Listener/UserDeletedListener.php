<?php

declare(strict_types=1);

namespace OCA\BetterComments\Listener;

use OCA\BetterComments\Service\StatusService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/**
 * Like Nextcloud does for comments, so that a new account with the same id does not inherit decisions.
 *
 * @template-implements IEventListener<UserDeletedEvent>
 */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private StatusService $statusService,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof UserDeletedEvent) {
			$this->statusService->forgetUser($event->getUser()->getUID());
		}
	}
}
