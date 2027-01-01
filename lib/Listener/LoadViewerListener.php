<?php

declare(strict_types=1);

namespace OCA\BetterComments\Listener;

use OCA\BetterComments\AppInfo\Application;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Util;

/**
 * The Viewer is loaded in the Files app and on public share pages alike.
 *
 * @template-implements IEventListener<Event>
 */
class LoadViewerListener implements IEventListener {
	public function handle(Event $event): void {
		Util::addStyle(Application::APP_ID, 'review');
		Util::addScript(Application::APP_ID, 'export', 'viewer');
		Util::addScript(Application::APP_ID, 'review', 'viewer');
	}
}
