<?php

declare(strict_types=1);

namespace OCA\BetterComments\Controller;

use OCA\BetterComments\AppInfo\Application;
use OCA\BetterComments\Service\ReviewService;
use OCA\BetterComments\Service\StatusService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\PublicShareController;
use OCP\Comments\MessageTooLongException;
use OCP\Constants;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUserSession;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager;
use OCP\Share\IShare;

/**
 * Comments for visitors of a public link. PublicShareController makes sure the
 * token is valid and the visitor has entered the share password, if there is one.
 */
class PublicReviewController extends PublicShareController {
	private ?IShare $share = null;
	private ?Node $node = null;

	public function __construct(
		IRequest $request,
		ISession $session,
		private IManager $shareManager,
		private IUserSession $userSession,
		private IRootFolder $rootFolder,
		private ReviewService $reviewService,
		private StatusService $statusService,
	) {
		parent::__construct(Application::APP_ID, $request, $session);
	}

	public function isValidToken(): bool {
		try {
			$this->share = $this->shareManager->getShareByToken($this->getToken());
			// File drops have no read permission and must not reveal anything
			if (!in_array($this->share->getShareType(), [IShare::TYPE_LINK, IShare::TYPE_EMAIL], true)
				|| ($this->share->getPermissions() & Constants::PERMISSION_READ) === 0) {
				return false;
			}
			// Like public.php/dav: whoever created the link must still be allowed to share the file.
			// Not IShare::getNode(): in the folder of the owner it finds files that are not shared
			foreach ($this->rootFolder->getUserFolder($this->share->getSharedBy())->getById($this->share->getNodeId()) as $node) {
				if ($node->isReadable() && $node->isShareable()) {
					$this->node = $node;
					return true;
				}
			}
		} catch (ShareNotFound|NotFoundException) {
		}
		return false;
	}

	protected function getPasswordHash(): ?string {
		return $this->share?->getPassword();
	}

	protected function isPasswordProtected(): bool {
		// IShare::isPasswordProtected() does not exist in Nextcloud 33
		return $this->share?->getPassword() !== null;
	}

	#[PublicPage]
	#[FrontpageRoute(verb: 'GET', url: '/s/{token}/comments')]
	public function index(string $path): JSONResponse {
		try {
			$file = $this->reviewService->getMedia($this->node, $path);
		} catch (NotFoundException|NotPermittedException) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		}
		return new JSONResponse([
			'me' => $this->userSession->getUser()?->getDisplayName(),
			'timed' => $this->reviewService->isTimed($file),
			'version' => $this->statusService->version($file),
			'status' => $this->statusService->get($file),
			'comments' => $this->reviewService->list($file, null, true),
		]);
	}

	#[PublicPage]
	#[AnonRateLimit(limit: 10, period: 60)]
	#[FrontpageRoute(verb: 'POST', url: '/s/{token}/comments')]
	public function create(string $path, string $text, string $name = '', ?int $position = null, ?string $replyTo = null): JSONResponse {
		try {
			$file = $this->reviewService->getMedia($this->node, $path);
			$parent = $replyTo !== null ? $this->reviewService->getParent($file, $replyTo, true) : null;
			$this->reviewService->add($file, $this->userSession->getUser(), $name, $text, $position, $parent);
		} catch (NotFoundException|NotPermittedException) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		} catch (\InvalidArgumentException|MessageTooLongException) {
			return new JSONResponse([], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse([], Http::STATUS_CREATED);
	}

	#[PublicPage]
	#[AnonRateLimit(limit: 30, period: 60)]
	#[FrontpageRoute(verb: 'PUT', url: '/s/{token}/status')]
	public function setStatus(string $path, string $status, string $version, string $name = ''): JSONResponse {
		try {
			$file = $this->reviewService->getMedia($this->node, $path);
			$saved = $this->statusService->set($file, $this->userSession->getUser(), $name, $status, $version);
		} catch (NotFoundException|NotPermittedException) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		} catch (\InvalidArgumentException) {
			return new JSONResponse([], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse([], $saved ? Http::STATUS_OK : Http::STATUS_CONFLICT);
	}
}
