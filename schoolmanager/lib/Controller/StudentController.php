<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Controller;

use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Db\StudentMapper;
use OCA\SchoolManager\Service\RoleService;
use OCA\SchoolManager\Service\StudentService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

class StudentController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly RoleService $roleService,
		private readonly StudentMapper $studentMapper,
		private readonly StudentService $studentService,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function index(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen die Schülerliste abrufen.'], Http::STATUS_FORBIDDEN);
		}

		$students = $this->studentMapper->findAllActive();
		$classesMap = [];
		$linkedCount = 0;
		$rows = [];

		foreach ($students as $st) {
			$arr = $st->toArray();
			$rows[] = $arr;
			$classesMap[$st->getClassName()] = true;
			if ($arr['linked']) {
				$linkedCount++;
			}
		}

		$classes = array_keys($classesMap);
		usort($classes, 'strnatcasecmp');

		return new JSONResponse([
			'students' => $rows,
			'classes' => $classes,
			'totalActive' => count($rows),
			'linkedCount' => $linkedCount,
		]);
	}

	#[NoAdminRequired]
	public function import(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Schülerlisten importieren.'], Http::STATUS_FORBIDDEN);
		}

		$csvContent = '';
		$uploadedFile = $this->request->getUploadedFile('file');
		if (is_array($uploadedFile) && ($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
			$tmp = (string)($uploadedFile['tmp_name'] ?? '');
			if ($tmp !== '' && is_file($tmp)) {
				$raw = file_get_contents($tmp);
				if ($raw !== false) {
					$csvContent = $raw;
				}
			}
		} else {
			$csvContent = (string)$this->request->getParam('csv', '');
		}

		if (trim($csvContent) === '') {
			return new JSONResponse(['error' => 'Bitte eine CSV-Datei hochladen.'], Http::STATUS_BAD_REQUEST);
		}

		$result = $this->studentService->parseAndImportCsv($csvContent);
		return new JSONResponse($result);
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isAdmin($uid)) {
			return new JSONResponse(['error' => 'Nur Admins dürfen Schüler deaktivieren.'], Http::STATUS_FORBIDDEN);
		}

		$student = $this->studentMapper->findById($id);
		if ($student === null) {
			return new JSONResponse(['error' => 'Schüler nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$student->setIsActive(0);
		// Verknüpfung lösen: einziger Weg, einen Schüler nach erneutem CSV-Import
		// mit einem neuen Nextcloud-Konto zu verbinden (Daten hängen an der Schüler-ID).
		$student->setNcUid(null);
		$this->studentMapper->update($student);

		return new JSONResponse(['ok' => true]);
	}
}
