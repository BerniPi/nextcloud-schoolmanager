<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Controller;

use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Service\GradingScaleService;
use OCA\SchoolManager\Service\RoleService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use RuntimeException;

/**
 * Eigene Notenschlüssel-Vorlagen der angemeldeten Lehrkraft.
 */
class GradingScaleController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly RoleService $roleService,
		private readonly GradingScaleService $gradingScaleService,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function save(): JSONResponse {
		$uid = $this->teacherUid();
		if ($uid === null) {
			return $this->forbidden();
		}

		$maxPoints = $this->request->getParam('maxPoints', null);
		try {
			$template = $this->gradingScaleService->save(
				$uid,
				(string)$this->request->getParam('name', ''),
				$this->request->getParam('gradingScale', null),
				is_numeric($maxPoints) ? (float)$maxPoints : null,
			);
		} catch (RuntimeException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}

		return new JSONResponse([
			'template' => $template,
			'gradingScaleTemplates' => $this->gradingScaleService->getTemplates($uid),
		]);
	}

	#[NoAdminRequired]
	public function destroy(string $id): JSONResponse {
		$uid = $this->teacherUid();
		if ($uid === null) {
			return $this->forbidden();
		}
		if (!$this->gradingScaleService->delete($uid, $id)) {
			return new JSONResponse(['error' => 'Vorlage nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		return new JSONResponse([
			'ok' => true,
			'gradingScaleTemplates' => $this->gradingScaleService->getTemplates($uid),
		]);
	}

	private function teacherUid(): ?string {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		return $uid !== '' && $this->roleService->isTeacher($uid) ? $uid : null;
	}

	private function forbidden(): JSONResponse {
		return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Notenschlüssel verwalten.'], Http::STATUS_FORBIDDEN);
	}
}
