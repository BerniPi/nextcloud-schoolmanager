<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Controller;

use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Db\Course;
use OCA\SchoolManager\Db\CourseMapper;
use OCA\SchoolManager\Service\BgbbAdminService;
use OCA\SchoolManager\Service\CourseAccessService;
use OCA\SchoolManager\Service\RoleService;
use OCA\SchoolManager\Service\StudentService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use RuntimeException;

/**
 * Unterrichte aus WebUntis (über BGBB_Admin): Vorschläge für neue Unterrichte, Verknüpfung
 * je Unterricht und die Zuordnung Nextcloud-Konto → Lehrerkürzel (nur Admins).
 */
class UntisController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly IUserManager $userManager,
		private readonly RoleService $roleService,
		private readonly CourseMapper $courseMapper,
		private readonly CourseAccessService $courseAccessService,
		private readonly StudentService $studentService,
		private readonly BgbbAdminService $bgbbAdminService,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** WebUntis-Unterrichte der angemeldeten Lehrkraft, Schüler bereits den Schülerschlüsseln zugeordnet. */
	#[NoAdminRequired]
	public function lessons(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Unterrichte abrufen.'], Http::STATUS_FORBIDDEN);
		}

		$result = ['enabled' => $this->bgbbAdminService->isConfigured(), 'code' => '', 'schoolYear' => null, 'lessons' => [], 'loadError' => null];
		if (!$result['enabled']) {
			return new JSONResponse($result);
		}
		$result['code'] = $this->bgbbAdminService->getTeacherCode($uid);
		if ($result['code'] === '') {
			return new JSONResponse($result);
		}

		try {
			$data = $this->bgbbAdminService->fetchTeacherLessons($result['code']);
		} catch (RuntimeException $e) {
			$result['loadError'] = $e->getMessage();
			return new JSONResponse($result);
		}

		$result['schoolYear'] = $data['schoolYear'];
		foreach ($data['lessons'] as $lesson) {
			$students = $lesson['students'];
			$unmatched = $lesson['unmatchedCount'];
			unset($lesson['students'], $lesson['unmatchedCount']);
			$keys = $this->studentService->findKeysBySchkzOrEmail($students);
			$lesson['studentUids'] = $keys;
			$lesson['unknownStudentCount'] = count($students) - count($keys) + $unmatched;
			$result['lessons'][] = $lesson;
		}
		return new JSONResponse($result);
	}

	#[NoAdminRequired]
	public function updateCourseLink(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen die WebUntis-Verknüpfung ändern.'], Http::STATUS_FORBIDDEN);
		}
		$course = $this->courseMapper->findById($id);
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$error = $course->applyUntisLink(
			$this->request->getParam('untisSubject', ''),
			$this->request->getParam('untisClasses', []),
			$this->request->getParam('untisGroup', ''),
		);
		if ($error !== null) {
			return new JSONResponse(['error' => $error], Http::STATUS_BAD_REQUEST);
		}
		/** @var Course $updated */
		$updated = $this->courseMapper->update($course);
		return new JSONResponse($updated->getUntisLink());
	}

	/** Lehrkräfte mit Kürzel; Vorschläge kommen über die E-Mail-Adresse aus BGBB_Admin. */
	public function teacherCodes(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isAdmin($uid)) {
			return new JSONResponse(['error' => 'Nur Admins dürfen Lehrerkürzel zuordnen.'], Http::STATUS_FORBIDDEN);
		}

		$loadError = null;
		$byEmail = [];
		if ($this->bgbbAdminService->isConfigured()) {
			try {
				foreach ($this->bgbbAdminService->fetchTeachers() as $t) {
					if ($t['email'] !== '') {
						$byEmail[$t['email']][] = $t['code'];
					}
				}
			} catch (RuntimeException $e) {
				$loadError = $e->getMessage();
			}
		}

		$codes = $this->bgbbAdminService->getTeacherCodes();
		$rows = [];
		foreach ($this->courseAccessService->listAllTeachers() as $teacher) {
			$email = strtolower(trim((string)$this->userManager->get($teacher['uid'])?->getEMailAddress()));
			$hits = $email !== '' ? ($byEmail[$email] ?? []) : [];
			$rows[] = [
				'uid' => $teacher['uid'],
				'displayName' => $teacher['displayName'],
				'email' => $email,
				'code' => $codes[$teacher['uid']] ?? '',
				'suggestion' => count($hits) === 1 ? $hits[0] : '',
			];
		}
		return new JSONResponse(['teachers' => $rows, 'loadError' => $loadError]);
	}

	public function updateTeacherCodes(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isAdmin($uid)) {
			return new JSONResponse(['error' => 'Nur Admins dürfen Lehrerkürzel zuordnen.'], Http::STATUS_FORBIDDEN);
		}
		// Als Liste, nicht als Objekt: rein numerische Benutzer-IDs wären sonst Zahlen-Schlüssel.
		$raw = $this->request->getParam('codes');
		if (!is_array($raw)) {
			return new JSONResponse(['error' => 'Ungültige Zuordnung.'], Http::STATUS_BAD_REQUEST);
		}

		$valid = array_column($this->courseAccessService->listAllTeachers(), 'uid');
		$codes = [];
		$used = [];
		foreach ($raw as $row) {
			$teacherUid = is_array($row) ? ($row['uid'] ?? null) : null;
			$code = is_array($row) ? ($row['code'] ?? null) : null;
			if (!is_string($teacherUid) || !is_string($code) || !in_array($teacherUid, array_map('strval', $valid), true)) {
				return new JSONResponse(['error' => 'Unbekannte Lehrkraft in der Zuordnung.'], Http::STATUS_BAD_REQUEST);
			}
			$code = trim($code);
			if ($code === '') {
				continue;
			}
			if (preg_match('/^[\p{L}\p{N}._-]{1,20}$/u', $code) !== 1) {
				return new JSONResponse(['error' => "Ungültiges Kürzel: {$code}"], Http::STATUS_BAD_REQUEST);
			}
			$key = mb_strtolower($code, 'UTF-8');
			if (isset($used[$key])) {
				return new JSONResponse(['error' => "Das Kürzel {$code} ist mehrfach vergeben."], Http::STATUS_BAD_REQUEST);
			}
			$used[$key] = true;
			$codes[$teacherUid] = $code;
		}
		$this->bgbbAdminService->setTeacherCodes($codes);
		return new JSONResponse(['ok' => true, 'count' => count($codes)]);
	}
}
