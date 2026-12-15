<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Controller;

use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Service\CustomGradeTypeService;
use OCA\SchoolManager\Service\RoleService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use RuntimeException;

/**
 * Eigene Notenarten-Vorlagen einer Lehrkraft (freies Label + Default-Gewichtung
 * in Prozent), gespeichert in den Benutzereinstellungen. Die Zuweisung zu einem
 * Kurs erfolgt über den Kurs-Dialog bzw. das Notenarten-Modal.
 */
class CustomGradeTypeController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly RoleService $roleService,
		private readonly CustomGradeTypeService $customGradeTypeService,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function index(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen eigene Notenarten verwalten.'], Http::STATUS_FORBIDDEN);
		}

		return new JSONResponse(['templates' => $this->customGradeTypeService->getTemplates($uid)]);
	}

	#[NoAdminRequired]
	public function save(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen eigene Notenarten verwalten.'], Http::STATUS_FORBIDDEN);
		}

		$label = (string)$this->request->getParam('label', '');
		$weight = $this->request->getParam('weight', null);
		$typeKeyRaw = $this->request->getParam('typeKey', null);
		$typeKey = $typeKeyRaw !== null && $typeKeyRaw !== '' ? (string)$typeKeyRaw : null;

		try {
			$template = $this->customGradeTypeService->save($uid, $label, $weight, $typeKey);
		} catch (RuntimeException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}

		return new JSONResponse([
			'template' => $template,
			'templates' => $this->customGradeTypeService->getTemplates($uid),
		]);
	}

	#[NoAdminRequired]
	public function destroy(string $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen eigene Notenarten verwalten.'], Http::STATUS_FORBIDDEN);
		}

		$deleted = $this->customGradeTypeService->delete($uid, $id);
		if (!$deleted) {
			return new JSONResponse(['error' => 'Notenart-Vorlage nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		return new JSONResponse([
			'ok' => true,
			'templates' => $this->customGradeTypeService->getTemplates($uid),
		]);
	}
}