<?php

declare(strict_types=1);

namespace OCA\BetterComments\Service;

use OCA\BetterComments\BackgroundJob\RetryWebhook;
use OCP\AppFramework\Services\IAppConfig;
use OCP\BackgroundJob\IJobList;
use OCP\Comments\IComment;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Http\Client\IClientService;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

class WebhookService {
	private const MAX_ATTEMPTS = 5;

	public function __construct(
		private IAppConfig $appConfig,
		private IClientService $clientService,
		private IJobList $jobList,
		private IRootFolder $rootFolder,
		private IUserMountCache $mountCache,
		private IURLGenerator $urlGenerator,
		private ReviewService $reviewService,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return list<string>
	 */
	public function getUrls(): array {
		return preg_split('/\s+/', $this->appConfig->getAppValueString('webhook_urls'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
	}

	/**
	 * shortcut: the first attempt runs inside the comment request, so a dead endpoint
	 * delays it by up to 5 s per URL. Send from a background job once that hurts.
	 */
	public function commentAdded(IComment $comment): void {
		$urls = $this->getUrls();
		$file = $urls !== [] ? $this->findFile((int)$comment->getObjectId()) : null;
		if ($file === null || !$this->reviewService->isMedia($file)) {
			return;
		}
		$payload = $this->payload($comment, $file);
		foreach ($urls as $url) {
			$this->send($payload, $url, 1);
		}
	}

	/** Job arguments show up in debug logs, URLs must not */
	public static function hash(string $url): string {
		return hash('sha256', $url);
	}

	public function send(array $payload, string $url, int $attempt): void {
		try {
			$this->clientService->newClient()->post($url, [
				'json' => $payload,
				// Otherwise a redirect turns the POST into a GET without content
				'allow_redirects' => ['strict' => true],
				'connect_timeout' => 2,
				'timeout' => 5,
			]);
		} catch (\Exception $e) {
			// Only the host: webhook URLs often contain a secret
			$this->logger->warning('Webhook to {host} failed (attempt {attempt} of {max})', [
				'host' => parse_url($url, PHP_URL_HOST),
				'attempt' => $attempt,
				'max' => self::MAX_ATTEMPTS,
				'reason' => $e::class . ' ' . $e->getCode(),
			]);
			if ($attempt < self::MAX_ATTEMPTS) {
				// After 1, 5, 25 and 125 minutes
				$this->jobList->scheduleAfter(RetryWebhook::class, time() + 60 * 5 ** ($attempt - 1), [
					// Complete, because background jobs may know neither the public address nor the storage
					'payload' => $payload,
					'url' => self::hash($url),
					'attempt' => $attempt + 1,
				]);
			}
		}
	}

	private function payload(IComment $comment, File $file): array {
		$review = $this->reviewService->describe($comment, $file);
		return [
			'event' => 'comment.created',
			'id' => $review['id'],
			'author' => $review['author'],
			'guest' => $review['guest'],
			'comment' => $review['text'],
			'fileName' => $file->getName(),
			'fileType' => $file->getMimeType(),
			'fileUrl' => $this->urlGenerator->linkToRouteAbsolute('files.view.showFile', ['fileid' => $file->getId()]),
			'position' => $review['timecode'],
			'positionSeconds' => $review['position'],
			'createdAt' => $review['createdAt'],
		];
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
