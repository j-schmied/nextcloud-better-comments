<?php

declare(strict_types=1);

namespace OCA\BetterComments\Controller;

use OCA\BetterComments\AppInfo\Application;
use OCA\BetterComments\Service\NotificationService;
use OCA\BetterComments\Service\ReviewService;
use OCA\BetterComments\Service\StatusService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Comments\IComment;
use OCP\Comments\ICommentsManager;
use OCP\Comments\MessageTooLongException;
use OCP\Comments\NotFoundException as CommentNotFoundException;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;

class ReviewController extends Controller {
	private IUser $user;

	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		private IRootFolder $rootFolder,
		private ICommentsManager $commentsManager,
		private ReviewService $reviewService,
		private StatusService $statusService,
		private NotificationService $notificationService,
	) {
		parent::__construct(Application::APP_ID, $request);
		$user = $userSession->getUser();
		if ($user !== null) {
			$this->user = $user;
		}
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/comments')]
	public function index(string $path): JSONResponse {
		try {
			$file = $this->reviewService->getMedia($this->rootFolder->getUserFolder($this->user->getUID()), $path);
		} catch (NotFoundException|NotPermittedException) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		}
		$this->notificationService->seen($file, $this->user->getUID());
		return new JSONResponse([
			'me' => $this->user->getDisplayName(),
			'timed' => $this->reviewService->isTimed($file),
			'version' => $this->statusService->version($file),
			'status' => $this->statusService->get($file),
			'comments' => $this->reviewService->list($file, $this->user, false),
		]);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[FrontpageRoute(verb: 'POST', url: '/comments')]
	public function create(string $path, string $text, ?int $position = null, ?string $replyTo = null): JSONResponse {
		try {
			$file = $this->reviewService->getMedia($this->rootFolder->getUserFolder($this->user->getUID()), $path);
			$parent = $replyTo !== null ? $this->reviewService->getParent($file, $replyTo, false) : null;
			$this->reviewService->add($file, $this->user, '', $text, $position, $parent);
		} catch (NotFoundException|NotPermittedException) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		} catch (\InvalidArgumentException|MessageTooLongException) {
			return new JSONResponse([], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse([], Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[FrontpageRoute(verb: 'PUT', url: '/status')]
	public function setStatus(string $path, string $status, string $version): JSONResponse {
		try {
			$file = $this->reviewService->getMedia($this->rootFolder->getUserFolder($this->user->getUID()), $path);
			$saved = $this->statusService->set($file, $this->user, '', $status, $version);
		} catch (NotFoundException|NotPermittedException) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		} catch (\InvalidArgumentException) {
			return new JSONResponse([], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse([], $saved ? Http::STATUS_OK : Http::STATUS_CONFLICT);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[FrontpageRoute(verb: 'PUT', url: '/comments/{id}', requirements: ['id' => '\d+'])]
	public function update(string $id, bool $done): JSONResponse {
		[$comment, $file] = $this->find($id);
		if ($comment === null) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		}
		if (!$this->reviewService->canSetDone($comment, $file, $this->user)) {
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		}
		try {
			// Replies are done with their comment
			$this->reviewService->getParent($file, $id, false);
		} catch (NotFoundException) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		}
		$this->reviewService->setDone($comment, $file, $done, $this->user);
		return new JSONResponse([]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/comments/{id}', requirements: ['id' => '\d+'])]
	public function destroy(string $id): JSONResponse {
		[$comment, $file] = $this->find($id);
		if ($comment === null) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		}
		if (!$this->reviewService->canDelete($comment, $file, $this->user)) {
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		}
		$this->commentsManager->delete($id);
		return new JSONResponse([]);
	}

	/**
	 * @return array{IComment, File}|array{null, null} null if the user has no access to the comment
	 */
	private function find(string $id): array {
		try {
			$comment = $this->commentsManager->get($id);
		} catch (CommentNotFoundException|\InvalidArgumentException) {
			return [null, null];
		}
		$found = [null, null];
		if ($comment->getObjectType() === 'files' && $comment->getVerb() === 'comment') {
			// Several shares can lead to the same file. The one with the most permissions counts
			foreach ($this->rootFolder->getUserFolder($this->user->getUID())->getById((int)$comment->getObjectId()) as $file) {
				if ($file instanceof File && $this->reviewService->isMedia($file) && ($found[1] === null || $file->isUpdateable())) {
					$found = [$comment, $file];
				}
			}
		}
		return $found;
	}
}
