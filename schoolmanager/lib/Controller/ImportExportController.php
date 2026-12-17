<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Controller;

use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Db\Course;
use OCA\SchoolManager\Db\CourseMapper;
use OCA\SchoolManager\Service\CourseAccessService;
use OCA\SchoolManager\Service\CourseExcelService;
use OCA\SchoolManager\Service\RoleService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use RuntimeException;

/**
 * Excel-Arbeitsmappen-Export (.xlsx) sowie Text- und Datei-Import
 * für Hausübungen, Überprüfungen und Arbeiten.
 */
class ImportExportController extends Controller {
	private const MAX_UPLOAD_BYTES = 10 * 1024 * 1024;

	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly RoleService $roleService,
		private readonly CourseMapper $courseMapper,
		private readonly CourseAccessService $courseAccessService,
		private readonly CourseExcelService $courseExcelService,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function exportWorkbook(int $id): DataDownloadResponse|JSONResponse {
		$course = $this->requireOwnCourse($id);
		if ($course instanceof JSONResponse) {
			return $course;
		}

		try {
			$bytes = $this->courseExcelService->exportCourseWorkbook($course);
		} catch (RuntimeException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		$filename = 'unterricht_' . $this->slug($course->getGroupId())
			. '_' . $this->slug($course->getSubject())
			. '_' . preg_replace('/[^0-9A-Za-z]+/', '', $course->getSchoolYear()) . '.xlsx';

		return new DataDownloadResponse(
			$bytes,
			$filename,
			'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		);
	}

	#[NoAdminRequired]
	public function previewImport(int $id): JSONResponse {
		$course = $this->requireOwnCourse($id);
		if ($course instanceof JSONResponse) {
			return $course;
		}

		$targetType = trim((string)$this->request->getParam('targetType', CourseExcelService::TARGET_HOMEWORK));
		$sheetRaw = $this->request->getParam('sheetIndex');
		$sheetIndex = ($sheetRaw !== null && $sheetRaw !== '') ? (int)$sheetRaw : null;

		$rawText = (string)$this->request->getParam('rawText', '');
		$file = $this->request->getUploadedFile('file');

		$rawBytes = '';
		$fileName = '';

		if ($file !== null && isset($file['tmp_name']) && is_string($file['tmp_name']) && $file['tmp_name'] !== '') {
			if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
				return new JSONResponse(['error' => 'Datei-Upload fehlgeschlagen.'], Http::STATUS_BAD_REQUEST);
			}
			$size = (int)($file['size'] ?? 0);
			if ($size <= 0 || $size > self::MAX_UPLOAD_BYTES) {
				return new JSONResponse(['error' => 'Dateigröße ungültig (max. 10 MB).'], Http::STATUS_BAD_REQUEST);
			}
			$content = file_get_contents($file['tmp_name']);
			if ($content === false) {
				return new JSONResponse(['error' => 'Hochgeladene Datei konnte nicht gelesen werden.'], Http::STATUS_BAD_REQUEST);
			}
			$rawBytes = $content;
			$fileName = (string)($file['name'] ?? '');
		} elseif (trim($rawText) !== '') {
			if (strlen($rawText) > self::MAX_UPLOAD_BYTES) {
				return new JSONResponse(['error' => 'Eingabetext ist zu groß (max. 10 MB).'], Http::STATUS_BAD_REQUEST);
			}
			$rawBytes = $rawText;
		} else {
			return new JSONResponse(['error' => 'Bitte Text einfügen oder eine .xlsx/.csv-Datei auswählen.'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$preview = $this->courseExcelService->previewImport($course, $targetType, $rawBytes, $fileName, $sheetIndex);
			return new JSONResponse($preview);
		} catch (RuntimeException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	#[NoAdminRequired]
	public function executeImport(int $id): JSONResponse {
		$course = $this->requireOwnCourse($id);
		if ($course instanceof JSONResponse) {
			return $course;
		}

		$uid = $this->userSession->getUser()?->getUID() ?? '';
		$targetType = trim((string)$this->request->getParam('targetType', ''));
		$columns = $this->request->getParam('columns');
		$rows = $this->request->getParam('rows');
		$returnImmediately = (bool)$this->request->getParam('returnImmediately', false);

		if (!is_array($columns) || !is_array($rows)) {
			return new JSONResponse(['error' => 'Ungültige Import-Daten (Spalten/Zeilen fehlen).'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$result = $this->courseExcelService->executeImport(
				$course,
				$uid,
				$targetType,
				$columns,
				$rows,
				$returnImmediately,
			);
			return new JSONResponse($result);
		} catch (RuntimeException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	private function requireOwnCourse(int $id): Course|JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Daten importieren oder exportieren.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		return $course;
	}

	private function slug(string $value): string {
		$slug = preg_replace('/[^a-zA-Z0-9äöüÄÖÜß_-]+/u', '-', trim($value)) ?? '';
		$slug = trim($slug, '-_');
		return $slug !== '' ? mb_strtolower($slug) : 'unterricht';
	}
}
