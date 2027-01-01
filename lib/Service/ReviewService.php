<?php

declare(strict_types=1);

namespace OCA\BetterComments\Service;

use OCA\BetterComments\AppInfo\Application;
use OCP\Comments\IComment;
use OCP\Comments\ICommentsManager;
use OCP\Comments\NotFoundException as CommentNotFoundException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Review comments are native Nextcloud comments. The app's key in their
 * metadata marks them as visible to visitors of public links.
 *
 * Replies name their comment in the metadata, too. Not as Nextcloud's parent id:
 * that saves the parent again, which notifies everyone mentioned there once more.
 */
class ReviewService {
	private const MAX_POSITION = 999 * 3600;
	/** Per file, so that strangers cannot make a file's comments too large to load */
	private const MAX_FOR_GUESTS = 1000;
	private const DONE_TABLE = 'better_comments_done';
	private const REPLY_KEY = 'better_comments_reply_to';

	public function __construct(
		private ICommentsManager $commentsManager,
		private IUserManager $userManager,
		private IL10N $l10n,
		private IDBConnection $db,
		private WebhookService $webhookService,
		private LoggerInterface $logger,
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
	 * @return list<array<string, mixed>> in playback order, then oldest first. Replies count at the position of their comment
	 */
	public function list(File $file, ?IUser $viewer, bool $publicOnly): array {
		$comments = array_filter(
			$this->commentsManager->getForObject('files', (string)$file->getId()),
			fn (IComment $comment): bool => $comment->getVerb() === 'comment'
				&& (!$publicOnly || $this->isPublic($comment)),
		);
		$ids = array_map(static fn (IComment $comment): string => $comment->getId(), $comments);
		$done = $this->getDone($file->getId());
		$result = array_map(function (IComment $comment) use ($file, $viewer, $publicOnly, $ids, $done): array {
			// Replies to a deleted comment stand on their own
			$replyTo = in_array($this->replyTo($comment), $ids, true) ? $this->replyTo($comment) : null;
			return [
				...$this->describe($comment, $file),
				'replyTo' => $replyTo,
				'internal' => !$this->isPublic($comment),
				// A comment is done together with its replies
				'done' => $replyTo === null && in_array((int)$comment->getId(), $done, true),
				'canSetDone' => $replyTo === null && !$publicOnly && $viewer !== null && $this->canSetDone($comment, $file, $viewer),
				'canDelete' => !$publicOnly && $viewer !== null && $this->canDelete($comment, $file, $viewer),
			];
		}, array_values($comments));
		// A reply to a sidebar comment can start with a time of its own
		$positions = array_column($result, 'position', 'id');
		$order = static fn (array $comment): array => [$positions[$comment['replyTo'] ?? $comment['id']] ?? -1, (int)$comment['id']];
		usort($result, static fn (array $a, array $b): int => $order($a) <=> $order($b));
		return $result;
	}

	/**
	 * @throws NotFoundException if there is no such comment on the file, or it is a reply itself
	 */
	public function getParent(File $file, string $id, bool $publicOnly): IComment {
		$comment = $this->find($id);
		if ($comment === null || $comment->getObjectType() !== 'files' || $comment->getObjectId() !== (string)$file->getId()
			|| $comment->getVerb() !== 'comment' || ($publicOnly && !$this->isPublic($comment))
			|| ($this->replyTo($comment) !== null && $this->find($this->replyTo($comment)) !== null)) {
			throw new NotFoundException();
		}
		return $comment;
	}

	/**
	 * @throws \InvalidArgumentException if text or guest name is missing, or the file has too many comments for guests
	 * @throws \OCP\Comments\MessageTooLongException
	 */
	public function add(File $file, ?IUser $author, string $guestName, string $text, ?int $position, ?IComment $parent = null): void {
		// Without control characters, which would make the response of Nextcloud's comments API invalid. Empty if it is no valid UTF-8
		$text = trim((string)preg_replace('/[^\P{Cc}\t\n\r]|[\x{FFFE}\x{FFFF}]/u', '', $text));
		$guest = $author === null ? $this->cleanName($guestName) : null;
		if ($text === '' || $guest === '') {
			throw new \InvalidArgumentException('Name and comment must not be empty');
		}
		if ($guest !== null && $this->commentsManager->getNumberOfCommentsForObject('files', (string)$file->getId()) >= self::MAX_FOR_GUESTS) {
			throw new \InvalidArgumentException('Too many comments');
		}
		$position = match (true) {
			$parent !== null => $this->describe($parent, $file)['position'],
			$this->isTimed($file) => min(max($position ?? 0, 0), self::MAX_POSITION),
			default => null,
		};

		$comment = $author !== null
			? $this->commentsManager->create('users', $author->getUID(), 'files', (string)$file->getId())
			// "/" is not allowed in user ids, so no account can ever own these comments
			: $this->commentsManager->create('guests', 'guest/public-link', 'files', (string)$file->getId());
		$comment->setVerb('comment');
		$metaData = $parent !== null ? [self::REPLY_KEY => $parent->getId()] : [];
		if ($parent === null || $this->isPublic($parent)) {
			// Replies to internal comments stay internal
			$metaData[Application::APP_ID] = ['guest' => $guest];
		}
		$comment->setMetaData($metaData);
		$comment->setMessage(Message::build($text, $position, $guest));
		$this->commentsManager->save($comment);
		if ($parent !== null) {
			// Otherwise nobody would see the reply to a comment that was done in the meantime
			$this->setDone($parent, $file, false, $author, $guest);
		}
		if ($author !== null) {
			// Like the native sidebar, so that authors do not see their own comment as unread
			$this->commentsManager->setReadMark('files', (string)$file->getId(), new \DateTime(), $author);
		}
	}

	/**
	 * @return list<string> accounts that wrote the comment this one replies to, or replied to it
	 */
	public function getParticipants(IComment $reply): array {
		$parentId = $this->replyTo($reply);
		if ($parentId === null) {
			return [];
		}
		$accounts = array_filter($this->getThread($reply->getObjectId(), $parentId), static fn (IComment $comment): bool => $comment->getActorType() === 'users');
		return array_values(array_unique(array_map(static fn (IComment $comment): string => $comment->getActorId(), $accounts)));
	}

	/**
	 * @return array<IComment> the comment and its replies
	 */
	private function getThread(string $fileId, string $id): array {
		return array_filter(
			$this->commentsManager->getForObject('files', $fileId),
			fn (IComment $comment): bool => in_array($id, [$comment->getId(), $this->replyTo($comment)], true),
		);
	}

	/**
	 * Guest names are free text. An empty result means there is no usable name.
	 * Invisible characters could push the word "guest" out of sight, and the native
	 * sidebar renders Markdown, where links, HTML and code could hide it.
	 */
	public function cleanName(string $name): string {
		$invisible = '\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{2800}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{1D159}\x{E0100}-\x{E01EF}';
		return mb_substr(trim((string)preg_replace('/[\s\p{C}\[\]<`~' . $invisible . ']+/u', ' ', $name)), 0, 64);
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
	 * Replies are done with their comment, and stay so if it is deleted.
	 *
	 * shortcut: rows of deleted comments stay as long as the file, two numbers each.
	 * Ids are never reused, so clean them up only if the table ever gets large.
	 *
	 * @param ?string $guest name of the guest if there is no account
	 */
	public function setDone(IComment $comment, File $file, bool $done, ?IUser $author, ?string $guest = null): void {
		if (!$this->saveDone($comment, $done)) {
			return;
		}
		// Already saved, so do not fail the request
		try {
			$this->webhookService->doneSet($file, $this->describe($comment, $file), $done, $guest ?? $author->getDisplayName(), $guest !== null);
		} catch (\Throwable $e) {
			$this->logger->error('Could not trigger webhooks', ['exception' => $e]);
		}
	}

	/**
	 * @return bool whether that changed anything
	 */
	private function saveDone(IComment $comment, bool $done): bool {
		$ids = array_map(static fn (IComment $comment): int => (int)$comment->getId(), $this->getThread($comment->getObjectId(), $comment->getId()));
		if ($done) {
			$added = 0;
			foreach ($ids as $id) {
				$added += $this->db->insertIgnoreConflict(self::DONE_TABLE, [
					'comment_id' => $id,
					'file_id' => (int)$comment->getObjectId(),
				]);
			}
			return $added > 0;
		}
		$query = $this->db->getQueryBuilder();
		return $query->delete(self::DONE_TABLE)
			->where($query->expr()->in('comment_id', $query->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeStatement() > 0;
	}

	public function isDone(IComment $comment): bool {
		return in_array((int)$comment->getId(), $this->getDone((int)$comment->getObjectId()), true);
	}

	/**
	 * @return list<int> ids of the comments that are done
	 */
	private function getDone(int $fileId): array {
		$query = $this->db->getQueryBuilder();
		$result = $query->select('comment_id')
			->from(self::DONE_TABLE)
			->where($query->expr()->eq('file_id', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->executeQuery();
		$ids = array_map('intval', $result->fetchAll(\PDO::FETCH_COLUMN));
		$result->closeCursor();
		return $ids;
	}

	/**
	 * @return array{id: string, author: string, guest: bool, text: string, position: ?int, timecode: ?string, createdAt: string, replyTo: ?string}
	 */
	public function describe(IComment $comment, File $file): array {
		$guest = $this->guestName($comment);
		$parsed = $this->parse($comment, $this->isTimed($file));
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
			'replyTo' => $this->replyTo($comment),
		];
	}

	/**
	 * @return array{text: string, position: ?int}
	 */
	public function parse(IComment $comment, bool $timed): array {
		return Message::parse($comment->getMessage(), $this->guestName($comment), $timed);
	}

	private function find(string $id): ?IComment {
		try {
			return $this->commentsManager->get($id);
		} catch (CommentNotFoundException|\InvalidArgumentException) {
			return null;
		}
	}

	private function isPublic(IComment $comment): bool {
		return isset($comment->getMetaData()[Application::APP_ID]);
	}

	private function replyTo(IComment $comment): ?string {
		return $comment->getMetaData()[self::REPLY_KEY] ?? null;
	}

	private function guestName(IComment $comment): ?string {
		return $comment->getMetaData()[Application::APP_ID]['guest'] ?? null;
	}
}
