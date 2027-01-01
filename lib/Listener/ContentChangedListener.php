<?php

declare(strict_types=1);

namespace OCA\BetterComments\Listener;

use OCA\Files_Versions\Events\VersionRestoredEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\File;
use Psr\Log\LoggerInterface;

/**
 * StatusService tells versions apart by the upload time. Nextcloud sets it for
 * normal uploads, but not for bulk uploads and restored versions. Not only for
 * media files, because a file can have another name while it is replaced.
 *
 * @template-implements IEventListener<NodeWrittenEvent|VersionRestoredEvent>
 */
class ContentChangedListener implements IEventListener {
	public function __construct(
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		// The content is already saved, so do not fail the upload
		try {
			$file = match (true) {
				$event instanceof NodeWrittenEvent => $event->getNode(),
				$event instanceof VersionRestoredEvent => $event->getVersion()->getSourceFile(),
				default => null,
			};
			if ($file instanceof File) {
				$file->getStorage()->getCache()->update($file->getId(), ['upload_time' => time()]);
			}
		} catch (\Throwable $e) {
			$this->logger->error('Could not save when a file has changed', ['exception' => $e]);
		}
	}
}
