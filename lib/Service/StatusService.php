<?php

declare(strict_types=1);

namespace OCA\BetterComments\Service;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\File;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

/**
 * Whether a file is approved or needs changes. The latest decision counts, and
 * only for the version of the file it was made for.
 */
class StatusService {
	public const APPROVED = 'approved';
	public const CHANGES_REQUESTED = 'changes_requested';
	private const TABLE = 'better_comments_status';

	public function __construct(
		private IDBConnection $db,
		private IFileAccess $fileAccess,
		private ISecureRandom $random,
		private ITimeFactory $time,
		private IUserManager $userManager,
		private IL10N $l10n,
		private ReviewService $reviewService,
		private NotificationService $notificationService,
		private WebhookService $webhookService,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Identifies the content. Not the etag: locking a file changes it, too. Uploads
	 * choose the modification time themselves, the upload time comes from the server.
	 * The panel builds the same string from what the Viewer knows about the file.
	 *
	 * @return string empty if the file does not exist any more
	 */
	public function version(File $file): string {
		return $this->versionOf($file->getId());
	}

	/** Not from the File: if a single file is shared, it has no upload time for the recipients */
	private function versionOf(int $fileId): string {
		$file = $this->fileAccess->getByFileId($fileId);
		return $file !== null ? $file->getMTime() . ':' . $file->getUnencryptedSize() . ':' . (int)$file->getUploadTime() : '';
	}

	/**
	 * @return array{status: string, author: string, guest: bool, createdAt: string}|null null if the current version has no status
	 */
	public function get(File $file): ?array {
		$row = $this->find($file);
		return $row !== null ? $this->describe($row, $this->l10n) : null;
	}

	/**
	 * @param string $version the version the author has seen
	 * @return bool false if the file has changed since
	 * @throws \InvalidArgumentException if the status is unknown or the guest name is missing
	 */
	public function set(File $file, ?IUser $author, string $guestName, string $status, string $version): bool {
		$guest = $author === null ? $this->reviewService->cleanName($guestName) : null;
		if ($guest === '' || !in_array($status, [self::APPROVED, self::CHANGES_REQUESTED], true)) {
			throw new \InvalidArgumentException('Name must not be empty and status must be known');
		}
		if ($version === '' || $this->version($file) !== $version) {
			return false;
		}
		if (($this->find($file)['status'] ?? null) === $status) {
			return true;
		}
		$row = [
			'decision_id' => $this->random->generate(32, ISecureRandom::CHAR_ALPHANUMERIC),
			'version' => $version,
			'status' => $status,
			'user_id' => $author?->getUID(),
			'guest' => $guest,
			'created_at' => $this->time->getTime(),
		];
		$this->db->setValues(self::TABLE, ['file_id' => $file->getId()], $row);

		// The decision is already saved, so do not fail the request
		try {
			$this->notificationService->statusSet($file, $author, $row['decision_id']);
		} catch (\Throwable $e) {
			$this->logger->error('Could not notify the file owner', ['exception' => $e]);
		}
		try {
			$this->webhookService->statusSet($file, ['id' => $row['decision_id']] + $this->describe($row, $this->l10n));
		} catch (\Throwable $e) {
			$this->logger->error('Could not trigger webhooks', ['exception' => $e]);
		}
		return true;
	}

	/**
	 * @return array<string, mixed>|null the decision on the current version
	 */
	public function find(File $file): ?array {
		$row = $this->select('file_id', $file->getId(), IQueryBuilder::PARAM_INT);
		return $row !== null && $row['version'] === $this->version($file) ? $row : null;
	}

	/** For background jobs, which may not have access to the file */
	public function isCurrent(string $decisionId): bool {
		$row = $this->select('decision_id', $decisionId, IQueryBuilder::PARAM_STR);
		return $row !== null && $row['version'] === $this->versionOf((int)$row['file_id']);
	}

	/** Keeps the decision, but not who made it */
	public function forgetUser(string $userId): void {
		$query = $this->db->getQueryBuilder();
		$query->update(self::TABLE)
			->set('user_id', $query->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)))
			->executeStatement();
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array{status: string, author: string, guest: bool, createdAt: string}
	 */
	public function describe(array $row, IL10N $l): array {
		return [
			'status' => $row['status'],
			'author' => $row['guest'] ?? $this->userManager->getDisplayName($row['user_id'] ?? '') ?? $l->t('Deleted account'),
			'guest' => $row['guest'] !== null,
			'createdAt' => (new \DateTimeImmutable('@' . $row['created_at']))->format(\DateTimeInterface::ATOM),
		];
	}

	private function select(string $column, int|string $value, int $type): ?array {
		$query = $this->db->getQueryBuilder();
		$result = $query->select('*')
			->from(self::TABLE)
			->where($query->expr()->eq($column, $query->createNamedParameter($value, $type)))
			->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row ?: null;
	}
}
