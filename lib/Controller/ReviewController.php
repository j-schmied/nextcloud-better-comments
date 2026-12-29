<?php

declare(strict_types=1);

namespace OCA\BetterComments\Controller;

use OCA\BetterComments\AppInfo\Application;
use OCA\BetterComments\Service\ReviewService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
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
		return new JSONResponse([
			'me' => $this->user->getDisplayName(),
			'timed' => $this->reviewService->isTimed($file),
			'comments' => $this->reviewService->list($file, $this->user, false),
		]);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[FrontpageRoute(verb: 'POST', url: '/comments')]
	public function create(string $path, string $text, ?int $position = null): JSONResponse {
		try {
			$file = $this->reviewService->getMedia($this->rootFolder->getUserFolder($this->user->getUID()), $path);
			$this->reviewService->add($file, $this->user, '', $text, $position);
		} catch (NotFoundException|NotPermittedException) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		} catch (\InvalidArgumentException|MessageTooLongException) {
			return new JSONResponse([], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse([], Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/comments/{id}', requirements: ['id' => '\d+'])]
	public function destroy(string $id): JSONResponse {
		try {
			$comment = $this->commentsManager->get($id);
		} catch (CommentNotFoundException|\InvalidArgumentException) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		}
		$file = $comment->getObjectType() === 'files' && $comment->getVerb() === 'comment'
			? $this->rootFolder->getUserFolder($this->user->getUID())->getFirstNodeById((int)$comment->getObjectId())
			: null;
		if (!$file instanceof File) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		}
		if (!$this->reviewService->canDelete($comment, $file, $this->user)) {
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		}
		$this->commentsManager->delete($id);
		return new JSONResponse([]);
	}
}
