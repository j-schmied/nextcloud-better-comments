<?php

declare(strict_types=1);

namespace OCA\BetterComments\AppInfo;

use OCA\BetterComments\Listener\CommentAddedListener;
use OCA\BetterComments\Listener\ContentChangedListener;
use OCA\BetterComments\Listener\LoadViewerListener;
use OCA\BetterComments\Listener\UserDeletedListener;
use OCA\BetterComments\Notification\Notifier;
use OCA\BetterComments\Settings\WebhookSettings;
use OCA\Files_Versions\Events\VersionRestoredEvent;
use OCA\Viewer\Event\LoadViewer;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Comments\Events\CommentAddedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\User\Events\UserDeletedEvent;

class Application extends App implements IBootstrap {
	public const APP_ID = 'better_comments';

	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(LoadViewer::class, LoadViewerListener::class);
		$context->registerEventListener(CommentAddedEvent::class, CommentAddedListener::class);
		$context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);
		$context->registerEventListener(NodeWrittenEvent::class, ContentChangedListener::class);
		$context->registerEventListener(VersionRestoredEvent::class, ContentChangedListener::class);
		$context->registerNotifierService(Notifier::class);
		$context->registerDeclarativeSettings(WebhookSettings::class);
	}

	public function boot(IBootContext $context): void {
	}
}
