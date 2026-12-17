<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Controller;

use DateTimeImmutable;
use DateTimeZone;
use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Db\AssessmentMapper;
use OCA\SchoolManager\Db\Course;
use OCA\SchoolManager\Db\CourseFinalGrade;
use OCA\SchoolManager\Db\CourseFinalGradeMapper;
use OCA\SchoolManager\Db\CourseGradeTypeMapper;
use OCA\SchoolManager\Db\CourseMapper;
use OCA\SchoolManager\Db\CourseStudentMapper;
use OCA\SchoolManager\Db\EarlyWarning;
use OCA\SchoolManager\Db\EarlyWarningMapper;
use OCA\SchoolManager\Db\GradeAuditLogMapper;
use OCA\SchoolManager\Db\GradeSnapshot;
use OCA\SchoolManager\Db\GradeSnapshotEntry;
use OCA\SchoolManager\Db\GradeSnapshotEntryMapper;
use OCA\SchoolManager\Db\GradeSnapshotMapper;
use OCA\SchoolManager\Service\CourseAccessService;
use OCA\SchoolManager\Service\GradeAuditService;
use OCA\SchoolManager\Service\GradeEvaluationService;
use OCA\SchoolManager\Service\GradingService;
use OCA\SchoolManager\Service\RoleService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Noten & Frühwarnung: gewichteter Notenvorschlag, Semester-Endnoten,
 * Frühwarnungen gem. § 19 Abs 4 SchUG und CSV-Export.
 */
class GradeController extends Controller {
	private const WEIGHT_KEYS = [
		'weightSchularbeiten',
		'weightTests',
		'weightMuendlichePruefungen',
		'weightParticipation',
		'weightObservations',
		'weightHomework',
	];

	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly RoleService $roleService,
		private readonly CourseMapper $courseMapper,
		private readonly CourseStudentMapper $courseStudentMapper,
		private readonly CourseFinalGradeMapper $courseFinalGradeMapper,
		private readonly CourseGradeTypeMapper $courseGradeTypeMapper,
		private readonly EarlyWarningMapper $earlyWarningMapper,
		private readonly GradingService $gradingService,
		private readonly GradeEvaluationService $gradeEvaluationService,
		private readonly CourseAccessService $courseAccessService,
		private readonly GradeAuditService $gradeAuditService,
		private readonly GradeAuditLogMapper $gradeAuditLogMapper,
		private readonly AssessmentMapper $assessmentMapper,
		private readonly GradeSnapshotMapper $gradeSnapshotMapper,
		private readonly GradeSnapshotEntryMapper $gradeSnapshotEntryMapper,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function evaluation(int $id): JSONResponse {
		$course = $this->requireOwnCourse($id);
		if ($course instanceof JSONResponse) {
			return $course;
		}

		$evaluation = $this->gradeEvaluationService->evaluateCourse($course);

		return new JSONResponse([
			'evaluation' => $evaluation,
			'gradeLabels' => GradingService::GRADE_LABELS,
			'gradingScaleTemplates' => $this->gradingService->getBuiltinTemplates(),
		]);
	}

	#[NoAdminRequired]
	public function updateWeights(int $id): JSONResponse {
		$course = $this->requireOwnCourse($id);
		if ($course instanceof JSONResponse) {
			return $course;
		}

		foreach (self::WEIGHT_KEYS as $key) {
			$raw = $this->request->getParam($key, null);
			if ($raw === null) {
				continue;
			}
			if (!is_numeric($raw) || (float)$raw < 0 || (float)$raw > 100) {
				return new JSONResponse([
					'error' => 'Gewichtungen müssen zwischen 0 und 100 liegen (' . $key . ').',
				], Http::STATUS_BAD_REQUEST);
			}
		}

		if (($this->request->getParam('weightSchularbeiten') ?? null) !== null) {
			$course->setWeightSchularbeiten((float)$this->request->getParam('weightSchularbeiten'));
		}
		if (($this->request->getParam('weightTests') ?? null) !== null) {
			$course->setWeightTests((float)$this->request->getParam('weightTests'));
		}
		if (($this->request->getParam('weightMuendlichePruefungen') ?? null) !== null) {
			$course->setWeightMuendlichePruefungen((float)$this->request->getParam('weightMuendlichePruefungen'));
		}
		if (($this->request->getParam('weightParticipation') ?? null) !== null) {
			$course->setWeightParticipation((float)$this->request->getParam('weightParticipation'));
		}
		if (($this->request->getParam('weightObservations') ?? null) !== null) {
			$course->setWeightObservations((float)$this->request->getParam('weightObservations'));
		}
		if (($this->request->getParam('weightHomework') ?? null) !== null) {
			$course->setWeightHomework((float)$this->request->getParam('weightHomework'));
		}

		// Berechnungsart + Kommanoten-Einstellungen (gewichteter Median, 6er-Regel).
		$gradeMethod = $this->request->getParam('gradeMethod', null);
		if ($gradeMethod !== null) {
			if ($gradeMethod !== Course::GRADE_METHOD_MEAN && $gradeMethod !== Course::GRADE_METHOD_MEDIAN) {
				return new JSONResponse(['error' => 'Unbekannte Berechnungsart.'], Http::STATUS_BAD_REQUEST);
			}
			$course->setGradeMethod($gradeMethod);
		}
		$optionRanges = [
			'fiveBest' => [4.5, 5.0, 'Die Kommanote des besten Fünfers muss zwischen 4,5 und 5,0 liegen.'],
			'fiveFloorPercent' => [0.0, 100.0, 'Die Untergrenze für Nicht genügend muss zwischen 0 und 100 % liegen.'],
			'sixBelowPercent' => [0.0, 100.0, 'Die Grenze für die 6 muss zwischen 0 und 100 % liegen (0 = aus).'],
		];
		foreach ($optionRanges as $key => [$min, $max, $message]) {
			$raw = $this->request->getParam($key, null);
			if ($raw === null) {
				continue;
			}
			if (!is_numeric($raw) || (float)$raw < $min || (float)$raw > $max) {
				return new JSONResponse(['error' => $message], Http::STATUS_BAD_REQUEST);
			}
			$setter = 'set' . ucfirst($key);
			$course->$setter((float)$raw);
		}

		$customWeightsRaw = $this->request->getParam('customWeights', null);
		if ($customWeightsRaw !== null) {
			if (!is_array($customWeightsRaw)) {
				return new JSONResponse(['error' => 'Ungültige Gewichtung für eigene Notenarten.'], Http::STATUS_BAD_REQUEST);
			}
			$knownKeys = [];
			foreach ($this->courseGradeTypeMapper->toArrayRows($course->getId()) as $customRow) {
				$knownKeys[$customRow['typeKey']] = true;
			}
			foreach ($customWeightsRaw as $typeKey => $raw) {
				if (!is_string($typeKey) || !isset($knownKeys[$typeKey])) {
					return new JSONResponse(['error' => 'Unbekannte eigene Notenart.'], Http::STATUS_BAD_REQUEST);
				}
				if (!is_numeric($raw) || (float)$raw < 0 || (float)$raw > 100) {
					return new JSONResponse([
						'error' => 'Gewichtungen müssen zwischen 0 und 100 liegen (' . $typeKey . ').',
					], Http::STATUS_BAD_REQUEST);
				}
				$this->courseGradeTypeMapper->updateWeight($course->getId(), $typeKey, (float)$raw);
			}
		}

		$updated = $this->courseMapper->update($course);

		// Enriched like CourseController::index so the frontend Course type stays intact.
		$data = $updated->toArray();
		$data['groupDisplayName'] = $updated->getGroupId();
		$data['studentCount'] = count($this->courseStudentMapper->findStudentUidsByCourseId($updated->getId()));
		$data['customGradeTypes'] = $this->courseGradeTypeMapper->toArrayRows($updated->getId());

		return new JSONResponse(['course' => $data]);
	}

	#[NoAdminRequired]
	public function saveFinalGrade(int $id): JSONResponse {
		$course = $this->requireOwnCourse($id);
		if ($course instanceof JSONResponse) {
			return $course;
		}

		$studentUid = trim((string)$this->request->getParam('studentUid', ''));
		if ($studentUid === '' || !$this->courseStudentMapper->isStudentInCourse($course->getId(), $studentUid)) {
			return new JSONResponse(['error' => 'Schüler gehört nicht zu diesem Unterricht.'], Http::STATUS_BAD_REQUEST);
		}

		$semester = (int)$this->request->getParam('semester', 1);
		if ($semester !== 1 && $semester !== 2) {
			return new JSONResponse(['error' => 'Semester muss 1 oder 2 sein.'], Http::STATUS_BAD_REQUEST);
		}

		$manualGradeRaw = $this->request->getParam('manualGrade', null);
		$manualGrade = null;
		if ($manualGradeRaw !== null && $manualGradeRaw !== '') {
			if (!is_numeric($manualGradeRaw) || (int)$manualGradeRaw < 1 || (int)$manualGradeRaw > 5) {
				return new JSONResponse(['error' => 'Endnote muss zwischen 1 und 5 liegen.'], Http::STATUS_BAD_REQUEST);
			}
			$manualGrade = (int)$manualGradeRaw;
		}

		$suggestedRaw = $this->request->getParam('suggestedGrade', null);
		$suggestedGrade = null;
		if ($suggestedRaw !== null && $suggestedRaw !== '') {
			if (!is_numeric($suggestedRaw) || (float)$suggestedRaw < 1 || (float)$suggestedRaw > 5) {
				return new JSONResponse(['error' => 'Notenvorschlag muss zwischen 1 und 5 liegen.'], Http::STATUS_BAD_REQUEST);
			}
			$suggestedGrade = round((float)$suggestedRaw, 2);
		}

		$noteRaw = $this->request->getParam('note', null);
		$note = is_string($noteRaw) ? trim($noteRaw) : '';
		$note = $note !== '' ? mb_substr($note, 0, 2000) : null;

		$existing = $this->courseFinalGradeMapper->findByCourseStudentSemester($course->getId(), $studentUid, $semester);
		$oldSnapshot = $existing !== null ? [
			'semester' => $existing->getSemester(),
			'manualGrade' => $existing->getManualGrade(),
			'suggestedGrade' => $existing->getSuggestedGrade(),
			'note' => $existing->getNote(),
		] : null;
		$isNew = $existing === null;
		if ($existing === null) {
			$existing = new CourseFinalGrade();
			$existing->setCourseId($course->getId());
			$existing->setStudentUid($studentUid);
			$existing->setSemester($semester);
		}
		$existing->setSuggestedGrade($suggestedGrade);
		$existing->setManualGrade($manualGrade);
		$existing->setNote($note);

		if ($existing->getId() > 0) {
			$this->courseFinalGradeMapper->update($existing);
		} else {
			$this->courseFinalGradeMapper->insert($existing);
		}

		$this->gradeAuditService->recordFinalGradeChange(
			$course->getId(),
			$existing->getId(),
			$studentUid,
			$this->userSession->getUser()?->getUID() ?? '',
			$isNew ? 'created' : 'updated',
			$oldSnapshot,
			[
				'semester' => $existing->getSemester(),
				'manualGrade' => $existing->getManualGrade(),
				'suggestedGrade' => $existing->getSuggestedGrade(),
				'note' => $existing->getNote(),
			],
		);

		// Fresh evaluation so the UI shows the saved state immediately.
		$evaluation = $this->gradeEvaluationService->evaluateCourse($course);

		return new JSONResponse(['ok' => true, 'evaluation' => $evaluation]);
	}

	#[NoAdminRequired]
	public function issueEarlyWarning(int $id): JSONResponse {
		$course = $this->requireOwnCourse($id);
		if ($course instanceof JSONResponse) {
			return $course;
		}

		$studentUid = trim((string)$this->request->getParam('studentUid', ''));
		if ($studentUid === '' || !$this->courseStudentMapper->isStudentInCourse($course->getId(), $studentUid)) {
			return new JSONResponse(['error' => 'Schüler gehört nicht zu diesem Unterricht.'], Http::STATUS_BAD_REQUEST);
		}

		$reasonRaw = trim((string)$this->request->getParam('reason', ''));
		if ($reasonRaw === '' || mb_strlen($reasonRaw) > 2000) {
			return new JSONResponse(['error' => 'Begründung erforderlich (max. 2000 Zeichen).'], Http::STATUS_BAD_REQUEST);
		}

		$dueDateRaw = trim((string)$this->request->getParam('dueDate', ''));
		$dueDate = $this->parseDate($dueDateRaw);
		if ($dueDate === null) {
			// Default: 14 days from today.
			$dueDate = (new DateTimeImmutable('now', new DateTimeZone('Europe/Vienna')))->modify('+14 days')->format('Y-m-d');
		}

		$semester = (int)$this->request->getParam('semester', 0);
		if ($semester !== 1 && $semester !== 2) {
			$semester = $this->gradeEvaluationService->suggestedSemesterForCourse($course);
		}

		$warning = new EarlyWarning();
		$warning->setCourseId($course->getId());
		$warning->setStudentUid($studentUid);
		$warning->setSemester($semester);
		$warning->setIssuedDate($this->todayVienna());
		$warning->setReason($reasonRaw);
		$warning->setDueDate($dueDate);
		$warning->setIsSigned(0);
		$warning->setSignedDate(null);
		$warning->setStatus(EarlyWarning::STATUS_ISSUED);
		$warning->setCreatedAt((int)(microtime(true) * 1000));
		$this->earlyWarningMapper->insert($warning);

		$evaluation = $this->gradeEvaluationService->evaluateCourse($course);

		return new JSONResponse(['ok' => true, 'evaluation' => $evaluation], Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	public function signEarlyWarning(int $id): JSONResponse {
		$warning = $this->requireOwnWarning($id);
		if ($warning instanceof JSONResponse) {
			return $warning;
		}

		$signedDateRaw = trim((string)$this->request->getParam('signedDate', ''));
		$signedDate = $this->parseDate($signedDateRaw) ?? $this->todayVienna();

		$warning->setIsSigned(1);
		$warning->setSignedDate($signedDate);
		$this->earlyWarningMapper->update($warning);

		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	public function resolveEarlyWarning(int $id): JSONResponse {
		$warning = $this->requireOwnWarning($id);
		if ($warning instanceof JSONResponse) {
			return $warning;
		}

		$warning->setStatus(EarlyWarning::STATUS_RESOLVED);
		$this->earlyWarningMapper->update($warning);

		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	public function deleteEarlyWarning(int $id): JSONResponse {
		$warning = $this->requireOwnWarning($id);
		if ($warning instanceof JSONResponse) {
			return $warning;
		}

		$this->earlyWarningMapper->delete($warning);

		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function export(int $id): DataDownloadResponse|JSONResponse {
		$course = $this->requireOwnCourse($id);
		if ($course instanceof JSONResponse) {
			return $course;
		}

		$evaluation = $this->gradeEvaluationService->evaluateCourse($course);
		$rows = $this->gradeEvaluationService->buildGradeExportRows($course, $evaluation['students']);

		$header = ['SchKz', 'Familienname', 'Vorname', 'E-Mail', 'Notenvorschlag', 'Endnote', 'Bemerkung'];
		$lines = [implode(';', $header)];
		foreach ($rows as $row) {
			$cells = [];
			foreach ($header as $col) {
				$cells[] = $this->csvEscape((string)($row[$col] ?? ''));
			}
			$lines[] = implode(';', $cells);
		}
		// UTF-8 BOM so Excel/Numbers detect the encoding correctly.
		$content = "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";

		$filename = 'noten_' . $this->slug($course->getGroupId()) . '_' . $this->slug($course->getSubject())
			. '_' . preg_replace('/[^0-9A-Za-z]+/', '', $course->getSchoolYear()) . '.csv';

		return new DataDownloadResponse($content, $filename, 'text/csv; charset=utf-8');
	}

	#[NoAdminRequired]
	public function audit(int $id): JSONResponse {
		$course = $this->requireOwnCourse($id);
		if ($course instanceof JSONResponse) {
			return $course;
		}
		$titles = [];
		foreach ($this->assessmentMapper->findByCourseId($course->getId()) as $a) {
			$titles[$a->getId()] = $a->getTitle();
		}
		$logs = $this->gradeAuditLogMapper->findByCourse($course->getId());
		return new JSONResponse(['entries' => $this->gradeAuditService->formatEntries($logs, $titles)]);
	}

	#[NoAdminRequired]
	public function snapshots(int $id): JSONResponse {
		$course = $this->requireOwnCourse($id);
		if ($course instanceof JSONResponse) {
			return $course;
		}

		$evaluation = $this->gradeEvaluationService->evaluateCourse($course);
		$roster = [];
		foreach ($evaluation['students'] as $stu) {
			$roster[] = [
				'studentUid' => (string)$stu['studentUid'],
				'displayName' => (string)($stu['displayName'] ?? $stu['studentUid']),
				'email' => $stu['email'] ?? null,
			];
		}

		$out = [];
		foreach ($this->gradeSnapshotMapper->findByCourseId($course->getId()) as $snapshot) {
			$out[] = $this->formatSnapshotWithEntries($snapshot, $roster);
		}

		return new JSONResponse(['snapshots' => $out]);
	}

	#[NoAdminRequired]
	public function createSnapshot(int $id): JSONResponse {
		$course = $this->requireOwnCourse($id);
		if ($course instanceof JSONResponse) {
			return $course;
		}

		$title = trim((string)$this->request->getParam('title', ''));
		if ($title === '') {
			$title = 'Schulnachricht';
		}
		if (mb_strlen($title) > 128) {
			$title = mb_substr($title, 0, 128);
		}

		$cutoffRaw = trim((string)$this->request->getParam('cutoffDate', ''));
		$cutoffDate = $cutoffRaw !== '' ? $this->parseDate($cutoffRaw) : $this->todayVienna();
		if ($cutoffDate === null) {
			return new JSONResponse(['error' => 'Ungültiges Stichtags-Datum (JJJJ-MM-TT).'], Http::STATUS_BAD_REQUEST);
		}

		$visible = (bool)$this->request->getParam('visibleToStudents', false);
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		$now = (int)(microtime(true) * 1000);

		$snapshot = new GradeSnapshot();
		$snapshot->setCourseId($course->getId());
		$snapshot->setTitle($title);
		$snapshot->setCutoffDate($cutoffDate);
		$snapshot->setVisibleToStudents($visible ? 1 : 0);
		$snapshot->setCreatedBy($uid);
		$snapshot->setCreatedAt($now);
		$snapshot = $this->gradeSnapshotMapper->insert($snapshot);

		$evaluation = $this->gradeEvaluationService->evaluateCourse($course, $cutoffDate);
		$roster = [];
		foreach ($evaluation['students'] as $stu) {
			$studentUid = (string)$stu['studentUid'];
			$roster[] = [
				'studentUid' => $studentUid,
				'displayName' => (string)($stu['displayName'] ?? $studentUid),
				'email' => $stu['email'] ?? null,
			];
			$rawSuggested = $stu['breakdown']['suggestedGrade'] ?? null;
			$suggestedInt = $rawSuggested !== null ? (int)round((float)$rawSuggested) : null;
			$suggestedDec = $rawSuggested !== null ? number_format((float)$rawSuggested, 2, '.', '') : null;

			$entry = new GradeSnapshotEntry();
			$entry->setSnapshotId($snapshot->getId());
			$entry->setStudentUid($studentUid);
			$entry->setSuggestedGrade($suggestedInt);
			$entry->setSuggestedDecimal($suggestedDec);
			$entry->setGrade($suggestedInt);
			$entry->setNote(null);
			$entry->setUpdatedAt($now);
			$this->gradeSnapshotEntryMapper->insert($entry);
		}

		return new JSONResponse(
			['snapshot' => $this->formatSnapshotWithEntries($snapshot, $roster)],
			Http::STATUS_CREATED,
		);
	}

	#[NoAdminRequired]
	public function updateSnapshot(int $id): JSONResponse {
		$resolved = $this->requireOwnSnapshot($id);
		if ($resolved instanceof JSONResponse) {
			return $resolved;
		}
		[$snapshot] = $resolved;

		$title = $this->request->getParam('title');
		if ($title !== null) {
			$cleanTitle = trim((string)$title);
			if ($cleanTitle === '') {
				return new JSONResponse(['error' => 'Bezeichnung darf nicht leer sein.'], Http::STATUS_BAD_REQUEST);
			}
			if (mb_strlen($cleanTitle) > 128) {
				$cleanTitle = mb_substr($cleanTitle, 0, 128);
			}
			$snapshot->setTitle($cleanTitle);
		}

		$cutoff = $this->request->getParam('cutoffDate');
		if ($cutoff !== null) {
			$parsed = $this->parseDate(trim((string)$cutoff));
			if ($parsed === null) {
				return new JSONResponse(['error' => 'Ungültiges Stichtags-Datum (JJJJ-MM-TT).'], Http::STATUS_BAD_REQUEST);
			}
			$snapshot->setCutoffDate($parsed);
		}

		$visible = $this->request->getParam('visibleToStudents');
		if ($visible !== null) {
			$snapshot->setVisibleToStudents((bool)$visible ? 1 : 0);
		}

		$snapshot = $this->gradeSnapshotMapper->update($snapshot);
		return new JSONResponse(['snapshot' => $snapshot->toArray()]);
	}

	#[NoAdminRequired]
	public function deleteSnapshot(int $id): JSONResponse {
		$resolved = $this->requireOwnSnapshot($id);
		if ($resolved instanceof JSONResponse) {
			return $resolved;
		}
		[$snapshot] = $resolved;

		$this->gradeSnapshotEntryMapper->deleteBySnapshotId($snapshot->getId());
		$this->gradeSnapshotMapper->delete($snapshot);

		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	public function saveSnapshotEntry(int $id): JSONResponse {
		$resolved = $this->requireOwnSnapshot($id);
		if ($resolved instanceof JSONResponse) {
			return $resolved;
		}
		[$snapshot, $course] = $resolved;

		$studentUid = trim((string)$this->request->getParam('studentUid', ''));
		if ($studentUid === '' || !$this->courseStudentMapper->isStudentInCourse($course->getId(), $studentUid)) {
			return new JSONResponse(['error' => 'Schüler ist nicht in diesem Unterricht eingetragen.'], Http::STATUS_BAD_REQUEST);
		}

		$rawGrade = $this->request->getParam('grade');
		$grade = null;
		if ($rawGrade !== null && $rawGrade !== '') {
			$grade = (int)$rawGrade;
			if ($grade < 1 || $grade > 5) {
				return new JSONResponse(['error' => 'Note muss zwischen 1 und 5 liegen.'], Http::STATUS_BAD_REQUEST);
			}
		}

		$rawNote = $this->request->getParam('note');
		$note = $rawNote !== null && trim((string)$rawNote) !== '' ? trim((string)$rawNote) : null;
		$now = (int)(microtime(true) * 1000);

		$entry = $this->gradeSnapshotEntryMapper->findBySnapshotAndStudent($snapshot->getId(), $studentUid);
		if ($entry === null) {
			$entry = new GradeSnapshotEntry();
			$entry->setSnapshotId($snapshot->getId());
			$entry->setStudentUid($studentUid);
			$entry->setSuggestedGrade(null);
			$entry->setSuggestedDecimal(null);
			$entry->setGrade($grade);
			$entry->setNote($note);
			$entry->setUpdatedAt($now);
			$entry = $this->gradeSnapshotEntryMapper->insert($entry);
		} else {
			$entry->setGrade($grade);
			$entry->setNote($note);
			$entry->setUpdatedAt($now);
			$entry = $this->gradeSnapshotEntryMapper->update($entry);
		}

		return new JSONResponse([
			'entry' => [
				'studentUid' => $entry->getStudentUid(),
				'suggestedGrade' => $entry->getSuggestedGrade(),
				'suggestedDecimal' => $entry->getSuggestedDecimal(),
				'grade' => $entry->getGrade(),
				'note' => $entry->getNote(),
				'updatedAt' => $entry->getUpdatedAt(),
			],
		]);
	}

	#[NoAdminRequired]
	public function recalculateSnapshot(int $id): JSONResponse {
		$resolved = $this->requireOwnSnapshot($id);
		if ($resolved instanceof JSONResponse) {
			return $resolved;
		}
		[$snapshot, $course] = $resolved;

		$evaluation = $this->gradeEvaluationService->evaluateCourse($course, $snapshot->getCutoffDate());
		$existingByStudent = [];
		foreach ($this->gradeSnapshotEntryMapper->findBySnapshotId($snapshot->getId()) as $entry) {
			$existingByStudent[$entry->getStudentUid()] = $entry;
		}

		$now = (int)(microtime(true) * 1000);
		$roster = [];
		foreach ($evaluation['students'] as $stu) {
			$studentUid = (string)$stu['studentUid'];
			$roster[] = [
				'studentUid' => $studentUid,
				'displayName' => (string)($stu['displayName'] ?? $studentUid),
				'email' => $stu['email'] ?? null,
			];
			$rawSuggested = $stu['breakdown']['suggestedGrade'] ?? null;
			$suggestedInt = $rawSuggested !== null ? (int)round((float)$rawSuggested) : null;
			$suggestedDec = $rawSuggested !== null ? number_format((float)$rawSuggested, 2, '.', '') : null;

			$entry = $existingByStudent[$studentUid] ?? null;
			if ($entry === null) {
				$entry = new GradeSnapshotEntry();
				$entry->setSnapshotId($snapshot->getId());
				$entry->setStudentUid($studentUid);
				$entry->setSuggestedGrade($suggestedInt);
				$entry->setSuggestedDecimal($suggestedDec);
				$entry->setGrade($suggestedInt);
				$entry->setNote(null);
				$entry->setUpdatedAt($now);
				$this->gradeSnapshotEntryMapper->insert($entry);
			} else {
				$entry->setSuggestedGrade($suggestedInt);
				$entry->setSuggestedDecimal($suggestedDec);
				$entry->setUpdatedAt($now);
				$this->gradeSnapshotEntryMapper->update($entry);
			}
		}

		return new JSONResponse(['snapshot' => $this->formatSnapshotWithEntries($snapshot, $roster)]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function exportSnapshot(int $id): DataDownloadResponse|JSONResponse {
		$resolved = $this->requireOwnSnapshot($id);
		if ($resolved instanceof JSONResponse) {
			return $resolved;
		}
		[$snapshot, $course] = $resolved;

		$evaluation = $this->gradeEvaluationService->evaluateCourse($course, $snapshot->getCutoffDate());
		$exportRows = $this->gradeEvaluationService->buildGradeExportRows($course, $evaluation['students']);

		$entryByStudent = [];
		foreach ($this->gradeSnapshotEntryMapper->findBySnapshotId($snapshot->getId()) as $entry) {
			$entryByStudent[$entry->getStudentUid()] = $entry;
		}

		$header = ['SchKz', 'Familienname', 'Vorname', 'E-Mail', 'Notenvorschlag', 'Zwischennote', 'Bemerkung'];
		$lines = [implode(';', $header)];
		foreach ($evaluation['students'] as $idx => $stu) {
			$base = $exportRows[$idx] ?? [];
			$entry = $entryByStudent[(string)$stu['studentUid']] ?? null;
			$row = [
				'SchKz' => (string)($base['SchKz'] ?? ''),
				'Familienname' => (string)($base['Familienname'] ?? ''),
				'Vorname' => (string)($base['Vorname'] ?? ''),
				'E-Mail' => (string)($base['E-Mail'] ?? ''),
				'Notenvorschlag' => $entry?->getSuggestedDecimal() ?? (string)($base['Notenvorschlag'] ?? ''),
				'Zwischennote' => $entry?->getGrade() !== null ? (string)$entry->getGrade() : '',
				'Bemerkung' => (string)($entry?->getNote() ?? ''),
			];
			$cells = [];
			foreach ($header as $col) {
				$cells[] = $this->csvEscape($row[$col]);
			}
			$lines[] = implode(';', $cells);
		}
		$content = "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";

		$filename = 'zwischennote_' . $this->slug($snapshot->getTitle())
			. '_' . $this->slug($course->getGroupId())
			. '_' . $this->slug($course->getSubject())
			. '_' . $snapshot->getCutoffDate() . '.csv';

		return new DataDownloadResponse($content, $filename, 'text/csv; charset=utf-8');
	}

	/**
	 * @param array<int, array{studentUid: string, displayName: string, email: string|null}> $roster
	 * @return array<string, mixed>
	 */
	private function formatSnapshotWithEntries(GradeSnapshot $snapshot, array $roster): array {
		$entryByStudent = [];
		foreach ($this->gradeSnapshotEntryMapper->findBySnapshotId($snapshot->getId()) as $entry) {
			$entryByStudent[$entry->getStudentUid()] = $entry;
		}

		$entries = [];
		foreach ($roster as $stu) {
			$uid = $stu['studentUid'];
			$entry = $entryByStudent[$uid] ?? null;
			$entries[] = [
				'studentUid' => $uid,
				'displayName' => $stu['displayName'],
				'email' => $stu['email'],
				'suggestedGrade' => $entry?->getSuggestedGrade(),
				'suggestedDecimal' => $entry?->getSuggestedDecimal(),
				'grade' => $entry?->getGrade(),
				'note' => $entry?->getNote(),
				'updatedAt' => $entry?->getUpdatedAt(),
			];
		}

		return [
			...$snapshot->toArray(),
			'entries' => $entries,
		];
	}

	/**
	 * @return array{0: GradeSnapshot, 1: Course}|JSONResponse
	 */
	private function requireOwnSnapshot(int $id): array|JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Zwischennoten verwalten.'], Http::STATUS_FORBIDDEN);
		}

		$snapshot = $this->gradeSnapshotMapper->findById($id);
		if ($snapshot === null) {
			return new JSONResponse(['error' => 'Zwischennote nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$course = $this->courseMapper->findById($snapshot->getCourseId());
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		return [$snapshot, $course];
	}

	/**
	 * @return Course|JSONResponse
	 */
	private function requireOwnCourse(int $id): Course|JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Noten und Frühwarnungen verwalten.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		return $course;
	}

	/**
	 * @return EarlyWarning|JSONResponse
	 */
	private function requireOwnWarning(int $id): EarlyWarning|JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Frühwarnungen verwalten.'], Http::STATUS_FORBIDDEN);
		}

		$warning = $this->earlyWarningMapper->findById($id);
		if ($warning === null) {
			return new JSONResponse(['error' => 'Frühwarnung nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$course = $this->courseMapper->findById($warning->getCourseId());
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		return $warning;
	}

	private function parseDate(string $raw): ?string {
		if ($raw === '') {
			return null;
		}
		$parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
		if ($parsed === false) {
			return null;
		}
		return $parsed->format('Y-m-d');
	}

	private function csvEscape(string $value): string {
		if (str_contains($value, ';') || str_contains($value, '"') || str_contains($value, "\n") || str_contains($value, "\r")) {
			return '"' . str_replace('"', '""', $value) . '"';
		}
		return $value;
	}

	private function slug(string $value): string {
		$slug = preg_replace('/[^a-zA-Z0-9äöüÄÖÜß_-]+/u', '-', trim($value)) ?? '';
		$slug = trim($slug, '-_');
		return $slug !== '' ? mb_strtolower($slug) : 'unterricht';
	}

	private function todayVienna(): string {
		return (new DateTimeImmutable('now', new DateTimeZone('Europe/Vienna')))->format('Y-m-d');
	}
}
