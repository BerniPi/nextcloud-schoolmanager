<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Controller;

use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Service\AiReviewService;
use OCA\SchoolManager\Service\HueFileService;
use OCA\SchoolManager\Service\RoleService;
use OCA\SchoolManager\Service\StudentService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IRequest;
use OCP\IUserSession;

class PageController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IInitialState $initialState,
		private readonly IUserSession $userSession,
		private readonly RoleService $roleService,
		private readonly HueFileService $fileService,
		private readonly StudentService $studentService,
		private readonly AiReviewService $aiReviewService,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): TemplateResponse {
		$user = $this->userSession->getUser();
		$uid = $user?->getUID() ?? '';
		$displayName = $user?->getDisplayName() ?? $uid;

		$role = $uid !== '' ? $this->roleService->getRole($uid) : 'student';
		if ($user !== null && $role === 'student') {
			$this->studentService->resolveStudentKeyForUser($user);
		}

		$this->initialState->provideInitialState('config', [
			'userId' => $uid,
			'displayName' => $displayName !== '' ? $displayName : $uid,
			'role' => $role,
			'isAdmin' => $uid !== '' ? $this->roleService->isAdmin($uid) : false,
			'teacherGroup' => $this->roleService->getTeacherGroup(),
			'maxUploadMb' => $this->fileService->getMaxUploadMb(),
			'aiEnabled' => $this->aiReviewService->isReady(),
		]);

		return new TemplateResponse(Application::APP_ID, 'main', [
			// Das Lehrkräfte-PDF-Bundle (js/schoolmanager-pdf.js, pdfjs-dist) wird
			// nur für Lehrkräfte eingebunden; Schüler sollen es nicht laden.
			// Der Frontend-Fallback (src/utils/pdf-loader.ts) greift, falls die
			// Rolle im Template nicht wie erwartet durchgereicht wird.
			'role' => $role,
		]);
	}
}
