<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Controller;

use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Db\Assessment;
use OCA\SchoolManager\Db\AssessmentFileMapper;
use OCA\SchoolManager\Db\AssessmentMapper;
use OCA\SchoolManager\Db\AssessmentResultMapper;
use OCA\SchoolManager\Db\AssessmentReturnMapper;
use OCA\SchoolManager\Db\Course;
use OCA\SchoolManager\Db\CourseFinalGradeMapper;
use OCA\SchoolManager\Db\CourseGradeTypeMapper;
use OCA\SchoolManager\Db\CourseMapper;
use OCA\SchoolManager\Db\CourseStudentMapper;
use OCA\SchoolManager\Db\CourseTeacherMapper;
use OCA\SchoolManager\Db\EarlyWarningMapper;
use OCA\SchoolManager\Db\GradeAuditLogMapper;
use OCA\SchoolManager\Db\HueEventMapper;
use OCA\SchoolManager\Db\HueRoundMapper;
use OCA\SchoolManager\Db\HueSubmissionFileMapper;
use OCA\SchoolManager\Db\HueSubmissionMapper;
use OCA\SchoolManager\Db\Observation;
use OCA\SchoolManager\Db\ObservationMapper;
use OCA\SchoolManager\Db\ObservationScoreMapper;
use OCA\SchoolManager\Db\ParticipationEntryMapper;
use OCA\SchoolManager\Db\StudentMapper;
use OCA\SchoolManager\Service\BgbbAdminService;
use OCA\SchoolManager\Service\CourseAccessService;
use OCA\SchoolManager\Service\CustomGradeTypeService;
use OCA\SchoolManager\Service\GradeEvaluationService;
use OCA\SchoolManager\Service\HueFileService;
use OCA\SchoolManager\Service\HueGradingService;
use OCA\SchoolManager\Service\RoleService;
use OCA\SchoolManager\Service\StudentPrivacyService;
use OCA\SchoolManager\Service\StudentService;
use OCA\SchoolManager\Service\WebUntisIcsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Log\Audit\CriticalActionPerformedEvent;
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
		private readonly CourseGradeTypeMapper $courseGradeTypeMapper,
		private readonly HueFileService $fileService,
		private readonly AssessmentFileMapper $assessmentFileMapper,
		private readonly StudentService $studentService,
		private readonly CustomGradeTypeService $customGradeTypeService,
		private readonly CourseTeacherMapper $courseTeacherMapper,
		private readonly GradeAuditLogMapper $gradeAuditLogMapper,
		private readonly CourseAccessService $courseAccessService,
		private readonly StudentPrivacyService $studentPrivacyService,
		private readonly GradeEvaluationService $gradeEvaluationService,
		private readonly HueGradingService $hueGradingService,
		private readonly StudentMapper $studentMapper,
		private readonly BgbbAdminService $bgbbAdminService,
		private readonly WebUntisIcsService $webUntisIcsService,
		private readonly IEventDispatcher $eventDispatcher,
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
			$courses = $this->courseAccessService->findCoursesForTeacher($uid);
		} else {
			$studentKey = $this->studentService->resolveStudentKeyForUser($user);
			$courseIds = $this->courseStudentMapper->findCourseIdsByStudentUid($studentKey);
			$courses = $this->courseMapper->findByIds($courseIds);
		}

		$result = array_map(function (Course $course) use ($isTeacher): array {
			$studentUids = $this->courseStudentMapper->findStudentUidsByCourseId($course->getId());
			$data = $this->coursePayload($course, $studentUids);
			if ($isTeacher) {
				$data['studentUids'] = $studentUids;
			} else {
				unset($data['aiPrompt'], $data['talkRoomToken'], $data['untisSubject'], $data['untisClasses'], $data['untisGroup']);
			}
			return $data;
		}, $courses);

		return new JSONResponse(['courses' => $result]);
	}

	#[NoAdminRequired]
	public function create(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Unterricht anlegen.'], Http::STATUS_FORBIDDEN);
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
		$customRows = $this->customGradeTypeRowsFromRequest($uid, $this->request->getParam('customGradeTypes', null));
		if ($customRows instanceof JSONResponse) {
			return $customRows;
		}

		$course = new Course();
		$course->setTeacherUid($uid);
		$course->setGroupId($className);
		$course->setSubject($subject);
		$course->setSchoolYear($schoolYear);
		if ($gradeTypes !== null) {
			$course->setGradeTypes($gradeTypes);
		}
		$untisError = $course->applyUntisLink(
			$this->request->getParam('untisSubject', ''),
			$this->request->getParam('untisClasses', []),
			$this->request->getParam('untisGroup', ''),
		);
		if ($untisError !== null) {
			return new JSONResponse(['error' => $untisError], Http::STATUS_BAD_REQUEST);
		}
		$course->setCreatedAt((int)(microtime(true) * 1000));

		/** @var Course $saved */
		$saved = $this->courseMapper->insert($course);
		$this->courseStudentMapper->replaceStudents($saved->getId(), $validUids);
		$this->courseGradeTypeMapper->replaceForCourse($saved->getId(), $customRows);

		$data = $this->coursePayload($saved, $validUids);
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
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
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

		$data = $this->coursePayload($course, $validUids);
		$data['studentUids'] = $validUids;

		return new JSONResponse(['course' => $data]);
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Unterricht löschen.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		if (!$this->courseAccessService->isOwner($course, $uid) && !$this->roleService->isAdmin($uid)) {
			return new JSONResponse(['error' => 'Nur die leitende Lehrkraft oder ein Admin darf diesen Unterricht löschen.'], Http::STATUS_FORBIDDEN);
		}

		$this->studentPrivacyService->purgeCourse($course);

		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	public function teachers(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen die Lehrkräfteliste abrufen.'], Http::STATUS_FORBIDDEN);
		}

		return new JSONResponse(['teachers' => $this->courseAccessService->listAllTeachers()]);
	}

	#[NoAdminRequired]
	public function updateTeachers(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Zugriffsrechte ändern.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		if (!$this->courseAccessService->isOwner($course, $uid) && !$this->roleService->isAdmin($uid)) {
			return new JSONResponse(['error' => 'Nur die leitende Lehrkraft oder ein Admin darf Lehrkräfte zuweisen oder übergeben.'], Http::STATUS_FORBIDDEN);
		}

		$allTeachers = $this->courseAccessService->listAllTeachers();
		$validTeachers = [];
		foreach ($allTeachers as $t) {
			$validTeachers[$t['uid']] = true;
		}

		$ownerRaw = $this->request->getParam('ownerUid', null);
		if (is_string($ownerRaw) && trim($ownerRaw) !== '' && trim($ownerRaw) !== $course->getTeacherUid()) {
			$newOwner = trim($ownerRaw);
			if (!isset($validTeachers[$newOwner])) {
				return new JSONResponse(['error' => 'Die gewählte Lehrkraft existiert nicht oder hat keine Lehrerrolle.'], Http::STATUS_BAD_REQUEST);
			}
			$course->setTeacherUid($newOwner);
			$this->courseMapper->update($course);
		}

		$coRaw = $this->request->getParam('coTeacherUids', []);
		if (!is_array($coRaw)) {
			return new JSONResponse(['error' => 'Ungültige Auswahl von Co-Lehrkräften.'], Http::STATUS_BAD_REQUEST);
		}
		$coUids = [];
		foreach ($coRaw as $rawUid) {
			if (!is_string($rawUid)) {
				continue;
			}
			$clean = trim($rawUid);
			if ($clean !== '' && $clean !== $course->getTeacherUid() && isset($validTeachers[$clean])) {
				$coUids[] = $clean;
			}
		}
		$this->courseTeacherMapper->replaceCoTeachers($course->getId(), $coUids);

		$studentUids = $this->courseStudentMapper->findStudentUidsByCourseId($course->getId());
		$data = $this->coursePayload($course, $studentUids);
		$data['studentUids'] = $studentUids;

		return new JSONResponse(['course' => $data]);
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
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Unterrichtsmaterialien abrufen.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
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
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Unterrichtsmaterialien laden.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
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
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$gradeTypes = Course::normalizeGradeTypes($this->request->getParam('gradeTypes', null));
		if ($gradeTypes === null) {
			return new JSONResponse(['error' => 'Bitte mindestens eine Notenart auswählen.'], Http::STATUS_BAD_REQUEST);
		}
		$course->setGradeTypes($gradeTypes);
		// Eigene Notenarten: ohne Param bleiben die bestehenden Zuweisungen erhalten.
		$rawCustom = $this->request->getParam('customGradeTypes', null);
		if ($rawCustom !== null) {
			$customRows = $this->customGradeTypeRowsFromRequest($uid, $rawCustom);
			if ($customRows instanceof JSONResponse) {
				return $customRows;
			}
			// Bereits zugewiesene Arten bleiben unverändert (Snapshot: Label und je Kurs
			// angepasste Gewichtung), auch wenn ihre Vorlage inzwischen gelöscht wurde.
			// Neu angehakte Arten werden aus der Vorlage kopiert, abgewählte entfernt.
			$assigned = $this->courseGradeTypeMapper->findKeyLabelMap($course->getId());
			$keepKeys = array_values(array_filter(
				$rawCustom,
				static fn (mixed $key): bool => is_string($key) && isset($assigned[$key]),
			));
			$newRows = array_values(array_filter(
				$customRows,
				static fn (array $row): bool => !isset($assigned[$row['typeKey']]),
			));
			$this->courseGradeTypeMapper->syncForCourse($course->getId(), $keepKeys, $newRows);
		}
		/** @var Course $updated */
		$updated = $this->courseMapper->update($course);

		$studentUids = $this->courseStudentMapper->findStudentUidsByCourseId($updated->getId());
		$data = $this->coursePayload($updated, $studentUids);
		$data['studentUids'] = $studentUids;

		return new JSONResponse(['course' => $data]);
	}

	#[NoAdminRequired]
	public function updateStudentVisibility(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen die Schüler-Sichtbarkeit ändern.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$normalized = Course::normalizeStudentVisibleParts($this->request->getParam('studentVisibleParts', null));
		if ($normalized === null) {
			return new JSONResponse(['error' => 'Ungültige Auswahl für die Schüler-Sichtbarkeit.'], Http::STATUS_BAD_REQUEST);
		}

		$course->setStudentVisibleParts($normalized);
		/** @var Course $updated */
		$updated = $this->courseMapper->update($course);

		$studentUids = $this->courseStudentMapper->findStudentUidsByCourseId($updated->getId());
		$data = $this->coursePayload($updated, $studentUids);
		$data['studentUids'] = $studentUids;

		return new JSONResponse(['course' => $data]);
	}

	#[NoAdminRequired]
	public function updateAiPrompt(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Unterrichts-Regeln ändern.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$raw = trim((string)$this->request->getParam('aiPrompt', ''));
		$course->setAiPrompt($raw !== '' ? mb_substr($raw, 0, 8000) : null);
		/** @var Course $updated */
		$updated = $this->courseMapper->update($course);

		$studentUids = $this->courseStudentMapper->findStudentUidsByCourseId($updated->getId());
		$data = $this->coursePayload($updated, $studentUids);
		$data['studentUids'] = $studentUids;

		return new JSONResponse(['course' => $data]);
	}

	#[NoAdminRequired]
	public function talkParticipants(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Talk-Teilnehmer abrufen.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$studentUids = $this->courseStudentMapper->findStudentUidsByCourseId($course->getId());
		$seen = [$uid => true];
		$participants = [];
		$unlinkedStudentCount = 0;

		foreach ($studentUids as $studentKey) {
			$ncUid = $this->studentService->resolveNotificationUid($studentKey);
			if ($ncUid === null || $ncUid === '') {
				$unlinkedStudentCount++;
				continue;
			}
			if (isset($seen[$ncUid])) {
				continue;
			}
			$seen[$ncUid] = true;
			$participants[] = ['ncUid' => $ncUid, 'role' => 'student'];
		}

		$teacherCandidates = array_merge(
			[$course->getTeacherUid()],
			$this->courseAccessService->getCoTeacherUids($course->getId()),
		);
		foreach ($teacherCandidates as $teacherUid) {
			if ($teacherUid === '' || isset($seen[$teacherUid])) {
				continue;
			}
			$seen[$teacherUid] = true;
			$participants[] = ['ncUid' => $teacherUid, 'role' => 'teacher'];
		}

		return new JSONResponse([
			'talkRoomToken' => $course->getTalkRoomToken(),
			'roomName' => sprintf('%s · %s (%s)', $course->getGroupId(), $course->getSubject(), $course->getSchoolYear()),
			'participants' => $participants,
			'unlinkedStudentCount' => $unlinkedStudentCount,
			'totalStudentCount' => count($studentUids),
		]);
	}

	#[NoAdminRequired]
	public function updateTalkRoom(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen den Talk-Raum speichern.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$raw = $this->request->getParam('talkRoomToken', null);
		if ($raw === null || $raw === '') {
			$token = null;
		} elseif (is_string($raw) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $raw) === 1) {
			$token = $raw;
		} else {
			return new JSONResponse(['error' => 'Ungültiges Talk-Raum-Token.'], Http::STATUS_BAD_REQUEST);
		}

		$course->setTalkRoomToken($token);
		/** @var Course $updated */
		$updated = $this->courseMapper->update($course);

		$studentUids = $this->courseStudentMapper->findStudentUidsByCourseId($updated->getId());
		$data = $this->coursePayload($updated, $studentUids);
		$data['studentUids'] = $studentUids;

		return new JSONResponse(['course' => $data]);
	}

	#[NoAdminRequired]
	public function studentInfo(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Schülerinfos abrufen.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$studentUid = trim((string)$this->request->getParam('studentUid', ''));
		$courseStudentUids = $this->courseStudentMapper->findStudentUidsByCourseId($course->getId());
		if ($studentUid === '' || !in_array($studentUid, $courseStudentUids, true)) {
			return new JSONResponse(['error' => 'Schüler ist in diesem Unterricht nicht eingeschrieben.'], Http::STATUS_NOT_FOUND);
		}

		$roster = $this->studentService->resolveRosterByKeys([$studentUid]);
		$rosterRow = $roster[0] ?? [
			'uid' => $studentUid,
			'displayName' => $studentUid,
			'email' => null,
			'className' => null,
			'linked' => false,
		];
		$ncUid = $this->studentService->resolveNotificationUid($studentUid);

		$eval = $this->gradeEvaluationService->evaluateCourse($course);
		$evalStudent = null;
		foreach ($eval['students'] as $row) {
			if (($row['studentUid'] ?? '') === $studentUid) {
				$evalStudent = $row;
				break;
			}
		}

		$rounds = $this->roundMapper->findByCourseIds([$course->getId()]);
		$roundIds = array_map(static fn ($r): int => (int)$r->getId(), $rounds);
		$submissionsByRoundId = [];
		foreach ($this->submissionMapper->findByRoundIds($roundIds) as $sub) {
			if ($sub->getStudentUid() === $studentUid) {
				$submissionsByRoundId[$sub->getRoundId()] = $sub;
			}
		}

		$nowMs = (int)(microtime(true) * 1000);
		$doneCount = 0;
		$openCount = 0;
		$missingCount = 0;
		foreach ($rounds as $round) {
			$sub = $submissionsByRoundId[(int)$round->getId()] ?? null;
			if ($sub !== null && $sub->getNotDone() === 1) {
				$missingCount++;
				continue;
			}
			$hasDone = $sub !== null && (
				$sub->getUploadedAt() !== null
				|| $sub->getGradedAt() !== null
				|| $sub->getGrade() !== null
			);
			if ($hasDone) {
				$doneCount++;
				continue;
			}
			$deadline = $this->hueGradingService->deadlineMs($round->getDueDate(), $round->getDueTime());
			if ($deadline > 0 && $nowMs > $deadline) {
				$openCount++;
			}
		}

		$breakdown = $evalStudent['breakdown'] ?? [];
		$finalGrade = $evalStudent['finalGrade'] ?? null;
		$earlySuggestion = $evalStudent['earlyWarningSuggestion'] ?? [];

		return new JSONResponse([
			'student' => [
				'studentUid' => $studentUid,
				'ncUid' => $ncUid,
				'displayName' => (string)$rosterRow['displayName'],
				'email' => $rosterRow['email'],
				'className' => $rosterRow['className'],
				'linked' => (bool)$rosterRow['linked'],
				'suggestedGrade' => $breakdown['suggestedGrade'] ?? null,
				'weightedAverage' => $breakdown['calculatedAverage'] ?? null,
				'finalGrade' => is_array($finalGrade) ? ($finalGrade['manualGrade'] ?? null) : null,
				'finalGradeSemester' => is_array($finalGrade) ? ($finalGrade['semester'] ?? null) : null,
				'hasActiveEarlyWarning' => (bool)($evalStudent['hasActiveEarlyWarning'] ?? false),
				'earlyWarningSuggested' => (bool)($earlySuggestion['shouldWarn'] ?? false),
				'parentNotice' => (bool)($earlySuggestion['parentNotice'] ?? false),
				'homework' => [
					'totalRounds' => count($rounds),
					'doneCount' => $doneCount,
					'openCount' => $openCount,
					'missingCount' => $missingCount,
				],
			],
		]);
	}

	/**
	 * Kontaktdaten eines Schülers aus BGBB_Admin. Eigene Abfrage, damit die Schülerinfo auch dann sofort
	 * erscheint, wenn BGBB_Admin langsam oder nicht erreichbar ist.
	 */
	#[NoAdminRequired]
	public function studentContacts(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Kontaktdaten abrufen.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$studentUid = trim((string)$this->request->getParam('studentUid', ''));
		if ($studentUid === '' || !in_array($studentUid, $this->courseStudentMapper->findStudentUidsByCourseId($course->getId()), true)) {
			return new JSONResponse(['error' => 'Schüler ist in diesem Unterricht nicht eingeschrieben.'], Http::STATUS_NOT_FOUND);
		}

		$result = ['enabled' => $this->bgbbAdminService->isConfigured(), 'imported' => false, 'contacts' => [], 'error' => null];
		// Nur importierte Schüler: Die Adresse eines Nextcloud-Kontos kann der Benutzer selbst ändern
		// und bekäme damit die Kontakte eines anderen Schülers zugeordnet.
		$parsedId = StudentMapper::parseStudentId($studentUid);
		$student = $parsedId !== null ? $this->studentMapper->findById($parsedId) : null;
		$result['imported'] = $student !== null;
		if (!$result['enabled'] || $student === null) {
			return new JSONResponse($result);
		}

		try {
			$details = $this->bgbbAdminService->lookupStudentDetails($student->getSchkz(), $student->getEmail(), $this->bgbbActor());
			$result['contacts'] = $details['contacts'] ?? [];
			$this->logContactAccess('Kontaktdaten', $course, [$studentUid]);
		} catch (RuntimeException $e) {
			$result['error'] = $e->getMessage();
		}
		return new JSONResponse($result);
	}

	#[NoAdminRequired]
	public function emails(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen E-Mail-Adressen abrufen.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$studentUids = $this->courseStudentMapper->findStudentUidsByCourseId($course->getId());
		$roster = $this->studentService->resolveRosterByKeys($studentUids);

		$studentEmails = [];
		$missingStudentEmails = [];
		foreach ($roster as $row) {
			$email = trim((string)($row['email'] ?? ''));
			if ($email !== '') {
				$studentEmails[] = [
					'studentUid' => $row['uid'],
					'displayName' => $row['displayName'],
					'email' => $email,
				];
			} else {
				$missingStudentEmails[] = [
					'studentUid' => $row['uid'],
					'displayName' => $row['displayName'],
				];
			}
		}

		$bgbbConfigured = $this->bgbbAdminService->isConfigured();
		$includeParents = $this->request->getParam('includeParents', '0') === '1';

		$parentEmails = [];
		$missingParentEmails = [];
		$bgbbError = null;

		if ($bgbbConfigured && $includeParents) {
			$identityByKey = [];
			$studentIds = [];
			foreach ($studentUids as $key) {
				$parsedId = StudentMapper::parseStudentId($key);
				if ($parsedId !== null) {
					$studentIds[] = $parsedId;
				}
			}
			if ($studentIds !== []) {
				foreach ($this->studentMapper->findByIds($studentIds) as $st) {
					$identityByKey[$st->getStudentKey()] = ['schkz' => (string)$st->getSchkz(), 'email' => $st->getEmail()];
				}
			}

			// Nur importierte Schüler (siehe studentContacts). Alle anderen und Schüler ohne SchKz und
			// E-Mail kann BGBB_Admin nicht sicher finden → gelten als fehlend.
			$requests = [];
			foreach ($roster as $i => $row) {
				$request = $identityByKey[$row['uid']] ?? null;
				if ($request !== null && ($request['schkz'] !== '' || $request['email'] !== '')) {
					$requests[$i] = $request;
				}
			}
			try {
				$results = $requests !== []
					? array_combine(array_keys($requests), $this->bgbbAdminService->fetchParentEmails(array_values($requests), $this->bgbbActor()))
					: [];
				if ($requests !== []) {
					$this->logContactAccess('Eltern-E-Mails', $course, array_map(static fn (int $i): string => $roster[$i]['uid'], array_keys($requests)));
				}
				foreach ($roster as $i => $row) {
					$entry = ['studentUid' => $row['uid'], 'displayName' => $row['displayName']];
					$result = $results[$i] ?? null;
					if ($result === null || $result['emails'] === []) {
						$missingParentEmails[] = $entry;
						continue;
					}
					foreach ($result['emails'] as $email) {
						$parentEmails[] = $entry + ['email' => $email, 'eigenberechtigt' => $result['eigenberechtigt']];
					}
				}
			} catch (RuntimeException $e) {
				$bgbbError = $e->getMessage();
			}
		}

		return new JSONResponse([
			'studentEmails' => $studentEmails,
			'missingStudentEmails' => $missingStudentEmails,
			'bgbbAdminEnabled' => $bgbbConfigured,
			'parentEmails' => $parentEmails,
			'missingParentEmails' => $missingParentEmails,
			'bgbbAdminError' => $bgbbError,
		]);
	}

	#[NoAdminRequired]
	public function timetable(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen den Stundenplan abrufen.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		return new JSONResponse($this->webUntisIcsService->getCourseTimetable($uid, $course));
	}

	/**
	 * Vermerkt im Audit-Protokoll der Nextcloud (App „admin_audit“), wer Kontakte abgerufen hat.
	 * BGBB_Admin protokolliert bisher nur den API-Schlüssel, nicht die Lehrkraft.
	 *
	 * @param list<string> $studentKeys
	 */
	private function logContactAccess(string $what, Course $course, array $studentKeys): void {
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'SchoolManager: %s aus BGBB_Admin abgerufen von "%s" (Unterricht %s, Schüler: %s)',
			[
				'what' => $what,
				'uid' => $this->userSession->getUser()?->getUID() ?? '',
				'course' => (string)$course->getId(),
				'students' => implode(', ', $studentKeys),
			],
		));
	}

	/** Angemeldete Lehrkraft, wird BGBB_Admin im Header x-bot-user mitgeteilt: „Name (uid)“. */
	private function bgbbActor(): string {
		$user = $this->userSession->getUser();
		return $user === null ? '' : sprintf('%s (%s)', $user->getDisplayName(), $user->getUID());
	}

	/**
	 * Kurs-Payload wie der Frontend-Course-Typ ihn erwartet, inkl. der zugewiesenen
	 * eigenen Notenarten (Snapshot der Lehrkraft-Vorlagen).
	 *
	 * @param string[] $studentUids
	 * @return array<string, mixed>
	 */
	private function coursePayload(Course $course, array $studentUids): array {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		$data = $course->toArray();
		$data['groupDisplayName'] = $course->getGroupId();
		$data['studentCount'] = count($studentUids);
		$data['customGradeTypes'] = $this->courseGradeTypeMapper->toArrayRows($course->getId());
		$data['teacherUid'] = $course->getTeacherUid();
		$data['coTeacherUids'] = $this->courseAccessService->getCoTeacherUids($course->getId());
		$data['isOwner'] = $uid !== '' && ($this->courseAccessService->isOwner($course, $uid) || $this->roleService->isAdmin($uid));
		return $data;
	}

	/**
	 * Prüft die Auswahl eigener Notenarten gegen die Vorlagen der Lehrkraft und
	 * kopiert sie als Snapshot (Label + Default-Gewichtung) in den Kurs. Unbekannte
	 * Keys werden ignoriert, wie Course::normalizeGradeTypes() für System-Typen.
	 *
	 * @return array<int, array{typeKey: string, label: string, weight: float}>|JSONResponse
	 */
	private function customGradeTypeRowsFromRequest(string $uid, mixed $raw): array|JSONResponse {
		if ($raw === null) {
			return [];
		}
		if (!is_array($raw)) {
			return new JSONResponse(['error' => 'Ungültige Auswahl eigener Notenarten.'], Http::STATUS_BAD_REQUEST);
		}

		$templatesById = [];
		foreach ($this->customGradeTypeService->getTemplates($uid) as $template) {
			$templatesById[(string)$template['id']] = $template;
		}

		$rows = [];
		$seen = [];
		foreach ($raw as $key) {
			if (!is_string($key) || !isset($templatesById[$key]) || isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$rows[] = [
				'typeKey' => $key,
				'label' => (string)$templatesById[$key]['label'],
				'weight' => (float)$templatesById[$key]['weight'],
			];
		}
		return $rows;
	}
}
