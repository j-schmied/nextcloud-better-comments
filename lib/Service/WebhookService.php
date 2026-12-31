<?php

declare(strict_types=1);

namespace OCA\BetterComments\Service;

use OCA\BetterComments\BackgroundJob\RetryWebhook;
use OCP\AppFramework\Services\IAppConfig;
use OCP\BackgroundJob\IJobList;
use OCP\Files\File;
use OCP\Http\Client\IClientService;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

class WebhookService {
	private const MAX_ATTEMPTS = 5;

	public function __construct(
		private IAppConfig $appConfig,
		private IClientService $clientService,
		private IJobList $jobList,
		private IURLGenerator $urlGenerator,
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
	 * @param array<string, mixed> $review the comment as described by ReviewService
	 */
	public function commentAdded(File $file, array $review): void {
		$this->trigger([
			'event' => 'comment.created',
			'id' => $review['id'],
			'author' => $review['author'],
			'guest' => $review['guest'],
			'comment' => $review['text'],
			'replyTo' => $review['replyTo'],
			...$this->describe($file),
			'position' => $review['timecode'],
			'positionSeconds' => $review['position'],
			'createdAt' => $review['createdAt'],
		]);
	}

	/**
	 * @param array<string, mixed> $review the comment as described by ReviewService
	 * @param string $author who marked it as done or reopened it
	 */
	public function doneSet(File $file, array $review, bool $done, string $author, bool $guest): void {
		$this->trigger([
			'event' => $done ? 'comment.done' : 'comment.reopened',
			// Of its own, because receivers ignore ids they already know
			'id' => bin2hex(random_bytes(16)),
			'author' => $author,
			'guest' => $guest,
			'commentId' => $review['id'],
			'comment' => $review['text'],
			...$this->describe($file),
			'position' => $review['timecode'],
			'positionSeconds' => $review['position'],
			'createdAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
		]);
	}

	/**
	 * @param array{id: string, status: string, author: string, guest: bool, createdAt: string} $status
	 */
	public function statusSet(File $file, array $status): void {
		$this->trigger([
			'event' => 'file.' . $status['status'],
			'id' => $status['id'],
			'author' => $status['author'],
			'guest' => $status['guest'],
			...$this->describe($file),
			'createdAt' => $status['createdAt'],
		]);
	}

	/**
	 * shortcut: the first attempt runs inside the request, so a dead endpoint
	 * delays it by up to 5 s per URL. Send from a background job once that hurts.
	 */
	private function trigger(array $payload): void {
		foreach ($this->getUrls() as $url) {
			$this->send($payload, $url, 1);
		}
	}

	/** Job arguments show up in debug logs, URLs must not */
	public static function hash(string $url): string {
		return hash('sha256', $url);
	}

	public function send(array $payload, string $url, int $attempt): void {
		try {
			$body = json_encode($payload, JSON_THROW_ON_ERROR);
			$headers = ['Content-Type' => 'application/json'];
			$secret = $this->appConfig->getAppValueString('webhook_secret');
			if ($secret !== '') {
				// The same header and format as GitHub, so receivers can use existing code
				$headers['X-Hub-Signature-256'] = 'sha256=' . hash_hmac('sha256', $body, $secret);
			}
			$this->clientService->newClient()->post($url, [
				'body' => $body,
				'headers' => $headers,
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

	private function describe(File $file): array {
		return [
			'fileName' => $file->getName(),
			'fileType' => $file->getMimeType(),
			'fileUrl' => $this->urlGenerator->linkToRouteAbsolute('files.view.showFile', ['fileid' => $file->getId()]),
		];
	}
}
