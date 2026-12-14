<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Controller;

use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Db\Assessment;
use OCA\SchoolManager\Db\AssessmentMapper;
use OCA\SchoolManager\Db\AssessmentResultMapper;
use OCA\SchoolManager\Db\AssessmentReturnMapper;
use OCA\SchoolManager\Db\Course;
use OCA\SchoolManager\Db\CourseFinalGradeMapper;
use OCA\SchoolManager\Db\CourseMapper;
use OCA\SchoolManager\Db\CourseStudentMapper;
use OCA\SchoolManager\Db\EarlyWarningMapper;
use OCA\SchoolManager\Db\HueEventMapper;
use OCA\SchoolManager\Db\HueRoundMapper;
use OCA\SchoolManager\Db\HueSubmissionFileMapper;
use OCA\SchoolManager\Db\HueSubmissionMapper;
use OCA\SchoolManager\Db\Observation;
use OCA\SchoolManager\Db\ObservationMapper;
use OCA\SchoolManager\Db\ObservationScoreMapper;
use OCA\SchoolManager\Db\ParticipationEntryMapper;
use OCA\SchoolManager\Service\HueFileService;
use OCA\SchoolManager\Service\RoleService;
use OCA\SchoolManager\Service\StudentService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use RuntimeException;

class CourseController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly RoleService $roleService,
		private readonly CourseMapper $courseMapper,
		private readonly CourseStudentMapper $courseStudentMapper,
		private readonly HueRoundMapper $roundMapper,
		private readonly HueSubmissionMapper $submissionMapper,
		private readonly HueSubmissionFileMapper $submissionFileMapper,
		private readonly HueEventMapper $eventMapper,
		private readonly ParticipationEntryMapper $participationEntryMapper,
		private readonly AssessmentMapper $assessmentMapper,
		private readonly AssessmentResultMapper $assessmentResultMapper,
		private readonly AssessmentReturnMapper $assessmentReturnMapper,
		private readonly ObservationMapper $observationMapper,
		private readonly ObservationScoreMapper $observationScoreMapper,
		private readonly EarlyWarningMapper $earlyWarningMapper,
		private readonly CourseFinalGradeMapper $courseFinalGradeMapper,
		private readonly HueFileService $fileService,
		private readonly StudentService $studentService,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function index(): JSONResponse {
		$user = $this->userSession->getUser();
		$uid = $user?->getUID() ?? '';
		if ($uid === '' || $user === null) {
			return new JSONResponse(['error' => 'Nicht angemeldet.'], Http::STATUS_UNAUTHORIZED);
		}

		$isTeacher = $this->roleService->isTeacher($uid);
		if ($isTeacher) {
			$courses = $this->courseMapper->findByTeacher($uid);
		} else {
			$studentKey = $this->studentService->resolveStudentKeyForUser($user);
			$courseIds = $this->courseStudentMapper->findCourseIdsByStudentUid($studentKey);
			$courses = $this->courseMapper->findByIds($courseIds);
		}

		$result = array_map(function (Course $course) use ($isTeacher): array {
			$data = $course->toArray();
			$studentUids = $this->courseStudentMapper->findStudentUidsByCourseId($course->getId());
			$data['groupDisplayName'] = $course->getGroupId();
			$data['studentCount'] = count($studentUids);
			if ($isTeacher) {
				$data['studentUids'] = $studentUids;
			} else {
				unset($data['aiPrompt']);
			}
			return $data;
		}, $courses);

		return new JSONResponse(['courses' => $result]);
	}

	#[NoAdminRequired]
	public function create(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Kurse anlegen.'], Http::STATUS_FORBIDDEN);
		}

		$className = trim((string)($this->request->getParam('className') ?? $this->request->getParam('groupId', '')));
		$subject = trim((string)$this->request->getParam('subject', ''));
		$schoolYear = trim((string)$this->request->getParam('schoolYear', date('Y') . '/' . substr((string)((int)date('y') + 1), -2)));
		$rawStudentUids = $this->request->getParam('studentUids', []);

		if ($className === '' || mb_strlen($className) > 64) {
			return new JSONResponse(['error' => 'Klassen-/Gruppenbezeichnung erforderlich (max. 64 Zeichen).'], Http::STATUS_BAD_REQUEST);
		}
		if ($subject === '' || mb_strlen($subject) > 128) {
			return new JSONResponse(['error' => 'Fachname erforderlich (max. 128 Zeichen).'], Http::STATUS_BAD_REQUEST);
		}
		if ($schoolYear === '' || mb_strlen($schoolYear) > 32) {
			return new JSONResponse(['error' => 'Schuljahr erforderlich (max. 32 Zeichen).'], Http::STATUS_BAD_REQUEST);
		}
		if (!is_array($rawStudentUids)) {
			return new JSONResponse(['error' => 'Ungültige Schülerauswahl.'], Http::STATUS_BAD_REQUEST);
		}

		$validUids = $this->studentService->filterValidStudentKeys($rawStudentUids);
		if ($validUids === []) {
			return new JSONResponse(['error' => 'Bitte mindestens einen Schüler auswählen.'], Http::STATUS_BAD_REQUEST);
		}

		// Ohne Angabe (ältere Clients) gelten alle Notenarten.
		$rawGradeTypes = $this->request->getParam('gradeTypes', null);
		$gradeTypes = Course::normalizeGradeTypes($rawGradeTypes);
		if ($rawGradeTypes !== null && $gradeTypes === null) {
			return new JSONResponse(['error' => 'Bitte mindestens eine Notenart auswählen.'], Http::STATUS_BAD_REQUEST);
		}

		$course = new Course();
		$course->setTeacherUid($uid);
		$course->setGroupId($className);
		$course->setSubject($subject);
		$course->setSchoolYear($schoolYear);
		if ($gradeTypes !== null) {
			$course->setGradeTypes($gradeTypes);
		}
		$course->setCreatedAt((int)(microtime(true) * 1000));

		/** @var Course $saved */
		$saved = $this->courseMapper->insert($course);
		$this->courseStudentMapper->replaceStudents($saved->getId(), $validUids);

		$data = $saved->toArray();
		$data['groupDisplayName'] = $saved->getGroupId();
		$data['studentCount'] = count($validUids);
		$data['studentUids'] = $validUids;

		return new JSONResponse(['course' => $data], Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	public function updateStudents(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Schülerlisten bearbeiten.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || $course->getTeacherUid() !== $uid) {
			return new JSONResponse(['error' => 'Kurs nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$rawStudentUids = $this->request->getParam('studentUids', []);
		if (!is_array($rawStudentUids)) {
			return new JSONResponse(['error' => 'Ungültige Schülerauswahl.'], Http::STATUS_BAD_REQUEST);
		}

		$validUids = $this->studentService->filterValidStudentKeys($rawStudentUids);
		if ($validUids === []) {
			return new JSONResponse(['error' => 'Bitte mindestens einen Schüler auswählen.'], Http::STATUS_BAD_REQUEST);
		}

		$this->courseStudentMapper->replaceStudents($course->getId(), $validUids);

		$data = $course->toArray();
		$data['groupDisplayName'] = $course->getGroupId();
		$data['studentCount'] = count($validUids);
		$data['studentUids'] = $validUids;

		return new JSONResponse(['course' => $data]);
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Kurse löschen.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || $course->getTeacherUid() !== $uid) {
			return new JSONResponse(['error' => 'Kurs nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$rounds = $this->roundMapper->findByCourseIds([$course->getId()]);
		foreach ($rounds as $round) {
			foreach ($this->submissionMapper->findByRoundId($round->getId()) as $sub) {
				foreach ($this->submissionFileMapper->findBySubmissionId($sub->getId()) as $f) {
					$this->fileService->deleteFile($f->getFilePath());
				}
				$this->fileService->deleteFile($sub->getFilePath());
				$this->submissionFileMapper->deleteBySubmissionId($sub->getId());
			}
			$this->fileService->deleteFile($round->getAngabeFilePath());
			$this->fileService->deleteFile($round->getSolutionFilePath());
			$this->fileService->deleteRoundFiles($round->getId());
			$this->eventMapper->deleteByRoundId($round->getId());
			$this->submissionMapper->deleteByRoundId($round->getId());
		}
		$this->roundMapper->deleteByCourseId($course->getId());

		// Milestone 2 data: clean up all related rows so deleting a course
		// does not leave orphaned entries behind.
		$assessmentIds = array_map(
			static fn (Assessment $assessment): int => $assessment->getId(),
			$this->assessmentMapper->findByCourseId($course->getId())
		);
		foreach ($assessmentIds as $assessmentId) {
			$this->assessmentResultMapper->deleteByAssessmentId($assessmentId);
			$this->assessmentReturnMapper->deleteByAssessmentId($assessmentId);
		}
		$this->assessmentMapper->deleteByCourseId($course->getId());

		$observationIds = array_map(
			static fn (Observation $observation): int => $observation->getId(),
			$this->observationMapper->findByCourseId($course->getId())
		);
		foreach ($observationIds as $observationId) {
			$this->observationScoreMapper->deleteByObservationId($observationId);
		}
		$this->observationMapper->deleteByCourseId($course->getId());

		$this->participationEntryMapper->deleteByCourseId($course->getId());
		$this->earlyWarningMapper->deleteByCourseId($course->getId());
		$this->courseFinalGradeMapper->deleteByCourseId($course->getId());

		$this->courseStudentMapper->deleteByCourseId($course->getId());
		$this->courseMapper->delete($course);

		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	public function groups(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Gruppen abrufen.'], Http::STATUS_FORBIDDEN);
		}

		return new JSONResponse(['groups' => $this->studentService->getClassGroupsWithStudents()]);
	}

	#[NoAdminRequired]
	public function materials(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Kursmaterialien abrufen.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || $course->getTeacherUid() !== $uid) {
			return new JSONResponse(['error' => 'Kurs nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		try {
			return new JSONResponse([
				'folderPath' => $this->fileService->getCourseMaterialFolderPath($course),
				'files' => $this->fileService->listCourseMaterials($course),
			]);
		} catch (RuntimeException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function downloadMaterial(int $id): DataDownloadResponse|JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Kursmaterialien laden.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || $course->getTeacherUid() !== $uid) {
			return new JSONResponse(['error' => 'Kurs nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$name = trim((string)$this->request->getParam('name', ''));
		try {
			$content = $this->fileService->readCourseMaterial($course, $name);
			$downloadName = basename(str_replace('\\', '/', $name)) ?: 'material';
			return new DataDownloadResponse($content, $downloadName, $this->fileService->contentTypeForFileName($downloadName));
		} catch (RuntimeException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		}
	}

	#[NoAdminRequired]
	public function updateGradeTypes(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Notenarten ändern.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || $course->getTeacherUid() !== $uid) {
			return new JSONResponse(['error' => 'Kurs nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$gradeTypes = Course::normalizeGradeTypes($this->request->getParam('gradeTypes', null));
		if ($gradeTypes === null) {
			return new JSONResponse(['error' => 'Bitte mindestens eine Notenart auswählen.'], Http::STATUS_BAD_REQUEST);
		}
		$course->setGradeTypes($gradeTypes);
		/** @var Course $updated */
		$updated = $this->courseMapper->update($course);

		$studentUids = $this->courseStudentMapper->findStudentUidsByCourseId($updated->getId());
		$data = $updated->toArray();
		$data['groupDisplayName'] = $updated->getGroupId();
		$data['studentCount'] = count($studentUids);
		$data['studentUids'] = $studentUids;

		return new JSONResponse(['course' => $data]);
	}

	#[NoAdminRequired]
	public function updateAiPrompt(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Kurs-Regeln ändern.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || $course->getTeacherUid() !== $uid) {
			return new JSONResponse(['error' => 'Kurs nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$raw = trim((string)$this->request->getParam('aiPrompt', ''));
		$course->setAiPrompt($raw !== '' ? mb_substr($raw, 0, 8000) : null);
		/** @var Course $updated */
		$updated = $this->courseMapper->update($course);

		$studentUids = $this->courseStudentMapper->findStudentUidsByCourseId($updated->getId());
		$data = $updated->toArray();
		$data['groupDisplayName'] = $updated->getGroupId();
		$data['studentCount'] = count($studentUids);
		$data['studentUids'] = $studentUids;

		return new JSONResponse(['course' => $data]);
	}
}
