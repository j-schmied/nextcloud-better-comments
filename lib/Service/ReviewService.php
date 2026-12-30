<?php

declare(strict_types=1);

namespace OCA\BetterComments\Service;

use OCA\BetterComments\AppInfo\Application;
use OCP\Comments\IComment;
use OCP\Comments\ICommentsManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;

/**
 * Review comments are native Nextcloud comments. The app's key in their
 * metadata marks them as visible to visitors of public links.
 */
class ReviewService {
	private const MAX_POSITION = 999 * 3600;
	private const DONE_TABLE = 'better_comments_done';

	public function __construct(
		private ICommentsManager $commentsManager,
		private IUserManager $userManager,
		private IL10N $l10n,
		private IDBConnection $db,
	) {
	}

	/**
	 * @throws NotFoundException if there is no media file at that path
	 */
	public function getMedia(Node $root, string $path): File {
		$node = $root instanceof Folder ? $root->get($path) : $root;
		if (!$node instanceof File || !$this->isMedia($node)) {
			throw new NotFoundException();
		}
		return $node;
	}

	public function isMedia(File $file): bool {
		return in_array($file->getMimePart(), ['image', 'video', 'audio'], true);
	}

	public function isTimed(File $file): bool {
		return in_array($file->getMimePart(), ['video', 'audio'], true);
	}

	/**
	 * @return list<array<string, mixed>> in playback order, then oldest first
	 */
	public function list(File $file, ?IUser $viewer, bool $publicOnly): array {
		$comments = array_filter(
			$this->commentsManager->getForObject('files', (string)$file->getId()),
			fn (IComment $comment): bool => $comment->getVerb() === 'comment'
				&& (!$publicOnly || isset($comment->getMetaData()[Application::APP_ID])),
		);
		$done = $this->getDone($file);
		$result = array_map(fn (IComment $comment): array => $this->describe($comment, $file) + [
			'done' => in_array((int)$comment->getId(), $done, true),
			'canSetDone' => !$publicOnly && $viewer !== null && $this->canSetDone($comment, $file, $viewer),
			'canDelete' => !$publicOnly && $viewer !== null && $this->canDelete($comment, $file, $viewer),
		], array_values($comments));
		usort($result, static fn (array $a, array $b): int => [$a['position'] ?? -1, (int)$a['id']] <=> [$b['position'] ?? -1, (int)$b['id']]);
		return $result;
	}

	/**
	 * @throws \InvalidArgumentException if text or guest name is missing
	 * @throws \OCP\Comments\MessageTooLongException
	 */
	public function add(File $file, ?IUser $author, string $guestName, string $text, ?int $position): void {
		$text = trim($text);
		$guest = $author === null ? $this->cleanName($guestName) : null;
		if ($text === '' || $guest === '') {
			throw new \InvalidArgumentException('Name and comment must not be empty');
		}
		$position = $this->isTimed($file) ? min(max($position ?? 0, 0), self::MAX_POSITION) : null;

		$comment = $author !== null
			? $this->commentsManager->create('users', $author->getUID(), 'files', (string)$file->getId())
			// "/" is not allowed in user ids, so no account can ever own these comments
			: $this->commentsManager->create('guests', 'guest/public-link', 'files', (string)$file->getId());
		$comment->setVerb('comment');
		$comment->setMetaData([Application::APP_ID => ['guest' => $guest]]);
		$comment->setMessage(Message::build($text, $position, $guest));
		$this->commentsManager->save($comment);
		if ($author !== null) {
			// Like the native sidebar, so that authors do not see their own comment as unread
			$this->commentsManager->setReadMark('files', (string)$file->getId(), new \DateTime(), $author);
		}
	}

	/** Guest names are free text. An empty result means there is no usable name */
	public function cleanName(string $name): string {
		return mb_substr(trim((string)preg_replace('/[\s\p{C}]+/u', ' ', $name)), 0, 64);
	}

	/**
	 * Authors delete their own comments. Guests have no identity to prove, so
	 * whoever may edit the file moderates theirs.
	 */
	public function canDelete(IComment $comment, File $file, IUser $user): bool {
		if ($comment->getActorType() === 'users') {
			return $comment->getActorId() === $user->getUID();
		}
		return $this->guestName($comment) !== null && $file->isUpdateable();
	}

	/**
	 * Whoever may edit the file works through the comments. Authors can take back their own.
	 */
	public function canSetDone(IComment $comment, File $file, IUser $user): bool {
		return $file->isUpdateable() || ($comment->getActorType() === 'users' && $comment->getActorId() === $user->getUID());
	}

	/**
	 * shortcut: rows of deleted comments stay, two numbers each. Ids are never
	 * reused, so clean them up only if the table ever gets large.
	 */
	public function setDone(IComment $comment, bool $done): void {
		if ($done) {
			$this->db->insertIgnoreConflict(self::DONE_TABLE, [
				'comment_id' => (int)$comment->getId(),
				'file_id' => (int)$comment->getObjectId(),
			]);
			return;
		}
		$query = $this->db->getQueryBuilder();
		$query->delete(self::DONE_TABLE)
			->where($query->expr()->eq('comment_id', $query->createNamedParameter((int)$comment->getId(), IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/**
	 * @return list<int> ids of the comments that are done
	 */
	private function getDone(File $file): array {
		$query = $this->db->getQueryBuilder();
		$result = $query->select('comment_id')
			->from(self::DONE_TABLE)
			->where($query->expr()->eq('file_id', $query->createNamedParameter($file->getId(), IQueryBuilder::PARAM_INT)))
			->executeQuery();
		$ids = array_map('intval', $result->fetchAll(\PDO::FETCH_COLUMN));
		$result->closeCursor();
		return $ids;
	}

	/**
	 * @return array{id: string, author: string, guest: bool, text: string, position: ?int, timecode: ?string, createdAt: string}
	 */
	public function describe(IComment $comment, File $file): array {
		$guest = $this->guestName($comment);
		$parsed = Message::parse($comment->getMessage(), $guest, $this->isTimed($file));
		return [
			'id' => $comment->getId(),
			'author' => $guest ?? ($comment->getActorType() === ICommentsManager::DELETED_USER
				? $this->l10n->t('Deleted account')
				: $this->userManager->getDisplayName($comment->getActorId()) ?? $comment->getActorId()),
			'guest' => $guest !== null,
			'text' => $parsed['text'],
			'position' => $parsed['position'],
			'timecode' => $parsed['position'] !== null ? Message::timecode($parsed['position']) : null,
			'createdAt' => $comment->getCreationDateTime()->format(\DateTimeInterface::ATOM),
		];
	}

	private function guestName(IComment $comment): ?string {
		return $comment->getMetaData()[Application::APP_ID]['guest'] ?? null;
	}
}
