<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Controller;

use DateTimeImmutable;
use DateTimeZone;
use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Db\Assessment;
use OCA\SchoolManager\Db\AssessmentFile;
use OCA\SchoolManager\Db\AssessmentFileMapper;
use OCA\SchoolManager\Db\AssessmentMapper;
use OCA\SchoolManager\Db\AssessmentResult;
use OCA\SchoolManager\Db\AssessmentResultMapper;
use OCA\SchoolManager\Db\AssessmentReturn;
use OCA\SchoolManager\Db\AssessmentReturnMapper;
use OCA\SchoolManager\Db\Course;
use OCA\SchoolManager\Db\CourseGradeTypeMapper;
use OCA\SchoolManager\Db\CourseMapper;
use OCA\SchoolManager\Db\CourseStudentMapper;
use OCA\SchoolManager\Db\GradeAuditLogMapper;
use OCA\SchoolManager\Service\CourseAccessService;
use OCA\SchoolManager\Service\GradeAuditService;
use OCA\SchoolManager\Service\GradeEvaluationService;
use OCA\SchoolManager\Service\GradingScaleService;
use OCA\SchoolManager\Service\GradingService;
use OCA\SchoolManager\Service\HueFileService;
use OCA\SchoolManager\Service\NotificationService;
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

/**
 * Tests, Schularbeiten & Mündliche Prüfungen: anlegen, bewerten (automatische Note
 * per Notenschlüssel), Rücklauf-Verwaltung (unterschriebene Arbeiten zurückverfolgen).
 */
class AssessmentController extends Controller {
	private const TYPES = [
		Assessment::TYPE_SCHULARBEIT,
		Assessment::TYPE_TEST,
		Assessment::TYPE_WIEDERHOLUNG,
		Assessment::TYPE_MUENDLICH,
	];

	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly RoleService $roleService,
		private readonly CourseMapper $courseMapper,
		private readonly CourseStudentMapper $courseStudentMapper,
		private readonly CourseGradeTypeMapper $courseGradeTypeMapper,
		private readonly AssessmentMapper $assessmentMapper,
		private readonly AssessmentResultMapper $assessmentResultMapper,
		private readonly AssessmentReturnMapper $assessmentReturnMapper,
		private readonly StudentService $studentService,
		private readonly GradingService $gradingService,
		private readonly GradingScaleService $gradingScaleService,
		private readonly NotificationService $notificationService,
		private readonly GradeEvaluationService $gradeEvaluationService,
		private readonly AssessmentFileMapper $assessmentFileMapper,
		private readonly HueFileService $fileService,
		private readonly CourseAccessService $courseAccessService,
		private readonly GradeAuditService $gradeAuditService,
		private readonly GradeAuditLogMapper $gradeAuditLogMapper,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function index(int $id): JSONResponse {
		$course = $this->requireOwnCourse($id);
		if ($course instanceof JSONResponse) {
			return $course;
		}

		return new JSONResponse([
			'assessments' => $this->gradeEvaluationService->getAssessmentSummaries($course),
			'gradingScaleTemplates' => $this->gradingScaleService->getTemplatesForCourse($this->userSession->getUser()?->getUID() ?? '', $course->getTeacherUid()),
			'defaultScale' => GradingService::DEFAULT_AUSTRIAN_SCALE,
			'gradeLabels' => GradingService::GRADE_LABELS,
		]);
	}

	#[NoAdminRequired]
	public function create(int $id): JSONResponse {
		$course = $this->requireOwnCourse($id);
		if ($course instanceof JSONResponse) {
			return $course;
		}

		$title = trim((string)$this->request->getParam('title', ''));
		$type = (string)$this->request->getParam('type', Assessment::TYPE_SCHULARBEIT);
		$date = trim((string)$this->request->getParam('date', ''));
		$maxPoints = $this->request->getParam('maxPoints', null);
		$noteRaw = $this->request->getParam('note', null);
		$isCounted = $this->request->getParam('isCounted', true);

		if ($title === '' || mb_strlen($title) > 255) {
			return new JSONResponse(['error' => 'Titel erforderlich (max. 255 Zeichen).'], Http::STATUS_BAD_REQUEST);
		}
		if (!$this->isValidAssessmentType($course->getId(), $type)) {
			return new JSONResponse(['error' => 'Ungültiger Arbeitstyp.'], Http::STATUS_BAD_REQUEST);
		}
		$parsedDate = $this->parseDate($date);
		if ($parsedDate === null) {
			return new JSONResponse(['error' => 'Gültiges Datum (Jahr-Monat-Tag) erforderlich.'], Http::STATUS_BAD_REQUEST);
		}
		if (!is_numeric($maxPoints) || (float)$maxPoints <= 0 || (float)$maxPoints > 1000) {
			return new JSONResponse(['error' => 'Maximalpunkte müssen zwischen 0,1 und 1000 liegen.'], Http::STATUS_BAD_REQUEST);
		}

		$scaleResult = $this->resolveScale($course->getTeacherUid(), (float)$maxPoints);
		if (!$scaleResult['valid']) {
			return new JSONResponse(['error' => $scaleResult['error']], Http::STATUS_BAD_REQUEST);
		}
		$repeatResult = $this->resolveRepeatOfId($course->getId(), $this->request->getParam('repeatOfId', null));
		if (!$repeatResult['valid']) {
			return new JSONResponse(['error' => $repeatResult['error']], Http::STATUS_BAD_REQUEST);
		}

		$assessment = new Assessment();
		$assessment->setCourseId($course->getId());
		$assessment->setTitle($title);
		$assessment->setType($type);
		$assessment->setDate($parsedDate);
		$assessment->setMaxPoints((float)$maxPoints);
		$assessment->setGradingScale(json_encode($scaleResult['scale'], JSON_THROW_ON_ERROR));
		$assessment->setIsCounted($isCounted === false ? 0 : 1);
		$assessment->setNote($this->cleanNote($noteRaw));
		$assessment->setRepeatOfId($repeatResult['value']);
		$assessment->setCreatedAt((int)(microtime(true) * 1000));

		$saved = $this->assessmentMapper->insert($assessment);
		$summary = $this->findSummary($saved);

		return new JSONResponse(['assessment' => $summary], Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	public function update(int $id): JSONResponse {
		$assessment = $this->requireOwnAssessment($id);
		if ($assessment instanceof JSONResponse) {
			return $assessment;
		}

		$title = trim((string)$this->request->getParam('title', ''));
		$type = (string)$this->request->getParam('type', $assessment->getType());
		$date = trim((string)$this->request->getParam('date', $assessment->getDate()));
		$maxPoints = $this->request->getParam('maxPoints', $assessment->getMaxPoints());
		// Missing param keeps the existing note; an empty string clears it.
		$noteRaw = $this->request->getParam('note', $assessment->getNote());
		$isCounted = $this->request->getParam('isCounted', $assessment->isCounted());

		if ($title === '' || mb_strlen($title) > 255) {
			return new JSONResponse(['error' => 'Titel erforderlich (max. 255 Zeichen).'], Http::STATUS_BAD_REQUEST);
		}
		// Der bisherige Typ bleibt gültig, auch wenn die eigene Notenart dem Kurs
		// inzwischen nicht mehr zugewiesen ist (sonst wäre die Arbeit nicht mehr editierbar).
		if ($type !== $assessment->getType() && !$this->isValidAssessmentType($assessment->getCourseId(), $type)) {
			return new JSONResponse(['error' => 'Ungültiger Arbeitstyp.'], Http::STATUS_BAD_REQUEST);
		}
		$parsedDate = $this->parseDate($date);
		if ($parsedDate === null) {
			return new JSONResponse(['error' => 'Gültiges Datum (Jahr-Monat-Tag) erforderlich.'], Http::STATUS_BAD_REQUEST);
		}
		if (!is_numeric($maxPoints) || (float)$maxPoints <= 0 || (float)$maxPoints > 1000) {
			return new JSONResponse(['error' => 'Maximalpunkte müssen zwischen 0,1 und 1000 liegen.'], Http::STATUS_BAD_REQUEST);
		}

		$previousScale = $assessment->getScaleThresholds();
		$previousMaxPoints = $assessment->getMaxPoints();
		$course = $this->courseMapper->findById($assessment->getCourseId());
		$ownerUid = $course !== null ? $course->getTeacherUid() : ($this->userSession->getUser()?->getUID() ?? '');
		$scaleResult = $this->resolveScale($ownerUid, (float)$maxPoints, $previousScale);
		if (!$scaleResult['valid']) {
			return new JSONResponse(['error' => $scaleResult['error']], Http::STATUS_BAD_REQUEST);
		}

		$gradingChanged = abs((float)$maxPoints - $previousMaxPoints) > 1e-9
			|| !GradingService::scalesEqual(
				$previousScale !== [] ? $previousScale : GradingService::DEFAULT_AUSTRIAN_SCALE,
				$scaleResult['scale'],
			);
		if ($gradingChanged) {
			foreach ($this->assessmentResultMapper->findByAssessmentId($assessment->getId()) as $result) {
				if ($result->getPoints() !== null && $result->getPoints() > (float)$maxPoints) {
					return new JSONResponse([
						'error' => 'Die Maximalpunkte liegen unter bereits eingetragenen Punkten ('
							. $this->formatNumber($result->getPoints()) . ').',
					], Http::STATUS_BAD_REQUEST);
				}
			}
		}

		$repeatResult = $this->resolveRepeatOfId(
			$assessment->getCourseId(),
			$this->request->getParam('repeatOfId', $assessment->getRepeatOfId()),
			$assessment->getId(),
		);
		if (!$repeatResult['valid']) {
			return new JSONResponse(['error' => $repeatResult['error']], Http::STATUS_BAD_REQUEST);
		}

		$assessment->setTitle($title);
		$assessment->setType($type);
		$assessment->setDate($parsedDate);
		$assessment->setMaxPoints((float)$maxPoints);
		$assessment->setGradingScale(json_encode($scaleResult['scale'], JSON_THROW_ON_ERROR));
		$assessment->setIsCounted($isCounted === false ? 0 : 1);
		$assessment->setNote($this->cleanNote($noteRaw));
		$assessment->setRepeatOfId($repeatResult['value']);

		$this->assessmentMapper->update($assessment);
		if ($gradingChanged) {
			$this->recalculateGrades($assessment, $scaleResult['scale']);
		}
		$summary = $this->findSummary($assessment);

		return new JSONResponse(['assessment' => $summary]);
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		$assessment = $this->requireOwnAssessment($id);
		if ($assessment instanceof JSONResponse) {
			return $assessment;
		}

		$this->assessmentMapper->clearRepeatOfId($assessment->getId());
		$this->deleteAllFiles($assessment->getId());
		$this->assessmentResultMapper->deleteByAssessmentId($assessment->getId());
		$this->assessmentReturnMapper->deleteByAssessmentId($assessment->getId());
		$this->assessmentMapper->delete($assessment);

		return new JSONResponse(['ok' => true]);
	}

	/**
	 * System-Typen oder dem Kurs zugewiesene eigene Notenarten (Lehrkraft-Vorlagen).
	 */
	private function isValidAssessmentType(int $courseId, string $type): bool {
		if (in_array($type, self::TYPES, true)) {
			return true;
		}
		return isset($this->courseGradeTypeMapper->findKeyLabelMap($courseId)[$type]);
	}

	#[NoAdminRequired]
	public function roster(int $id): JSONResponse {
		$assessment = $this->requireOwnAssessment($id);
		if ($assessment instanceof JSONResponse) {
			return $assessment;
		}

		$scale = $assessment->getScaleThresholds();
		if ($scale === []) {
			$scale = GradingService::DEFAULT_AUSTRIAN_SCALE;
		}

		return new JSONResponse([
			'assessment' => $this->findSummary($assessment),
			'roster' => $this->gradeEvaluationService->getAssessmentRoster($assessment),
			'gradeLabels' => GradingService::GRADE_LABELS,
		]);
	}

	#[NoAdminRequired]
	public function grade(int $id): JSONResponse {
		$assessment = $this->requireOwnAssessment($id);
		if ($assessment instanceof JSONResponse) {
			return $assessment;
		}

		$studentUid = trim((string)$this->request->getParam('studentUid', ''));
		if ($studentUid === '' || !$this->courseStudentMapper->isStudentInCourse($assessment->getCourseId(), $studentUid)) {
			return new JSONResponse(['error' => 'Schüler gehört nicht zu diesem Unterricht.'], Http::STATUS_BAD_REQUEST);
		}

		$pointsRaw = $this->request->getParam('points', null);
		$gradeRaw = $this->request->getParam('grade', null);
		$isAbsent = $this->request->getParam('isAbsent', false) === true;
		$isMadeUp = $this->request->getParam('isMadeUp', false) === true;
		$noteRaw = $this->request->getParam('note', null);

		$points = null;
		if (!$isAbsent && $pointsRaw !== null && $pointsRaw !== '') {
			if (!is_numeric($pointsRaw) || (float)$pointsRaw < 0 || (float)$pointsRaw > $assessment->getMaxPoints()) {
				return new JSONResponse([
					'error' => 'Punkte müssen zwischen 0 und ' . $this->formatNumber($assessment->getMaxPoints()) . ' liegen.',
				], Http::STATUS_BAD_REQUEST);
			}
			$points = round((float)$pointsRaw, 2);
		}

		$grade = null;
		if (!$isAbsent) {
			if ($points !== null) {
				$scale = $assessment->getScaleThresholds();
				if ($scale === []) {
					$scale = GradingService::DEFAULT_AUSTRIAN_SCALE;
				}
				$grade = $this->gradingService->calculateGradeFromPoints($points, $assessment->getMaxPoints(), $scale);
			} elseif ($gradeRaw !== null && $gradeRaw !== '') {
				if (!is_numeric($gradeRaw) || (string)(int)$gradeRaw !== (string)$gradeRaw || (int)$gradeRaw < 1 || (int)$gradeRaw > 5) {
					return new JSONResponse([
						'error' => 'Note muss zwischen 1 und 5 liegen.',
					], Http::STATUS_BAD_REQUEST);
				}
				$grade = (int)$gradeRaw;
			}
		}

		$existing = $this->assessmentResultMapper->findByAssessmentStudent($assessment->getId(), $studentUid);
		$oldSnapshot = $existing !== null ? [
			'points' => $existing->getPoints(),
			'grade' => $existing->getGrade(),
			'isAbsent' => $existing->isAbsent(),
			'isMadeUp' => $existing->isMadeUp(),
			'note' => $existing->getNote(),
		] : null;
		$isNew = $existing === null;
		if ($existing === null) {
			$existing = new AssessmentResult();
			$existing->setAssessmentId($assessment->getId());
			$existing->setStudentUid($studentUid);
		}
		$previousGrade = $existing->getGrade();
		$existing->setPoints($points);
		$existing->setGrade($grade);
		$existing->setIsAbsent($isAbsent ? 1 : 0);
		$existing->setIsMadeUp($isMadeUp ? 1 : 0);
		$existing->setNote($this->cleanNote($noteRaw));

		if ($existing->getId() > 0) {
			$this->assessmentResultMapper->update($existing);
		} else {
			$this->assessmentResultMapper->insert($existing);
		}

		$newSnapshot = [
			'points' => $existing->getPoints(),
			'grade' => $existing->getGrade(),
			'isAbsent' => $existing->isAbsent(),
			'isMadeUp' => $existing->isMadeUp(),
			'note' => $existing->getNote(),
		];
		$actorUid = $this->userSession->getUser()?->getUID() ?? '';
		$this->gradeAuditService->recordAssessmentChange(
			$assessment->getCourseId(),
			$assessment->getId(),
			$studentUid,
			$actorUid,
			$isNew ? 'created' : 'updated',
			$oldSnapshot,
			$newSnapshot,
		);

		// Benachrichtigt den Schüler nur, wenn sich die Note wirklich geändert
		// hat – wiederholtes Speichern mit gleichem Wert soll nicht spammen.
		if ($grade !== null && $grade !== $previousGrade) {
			$course = $this->courseMapper->findById($assessment->getCourseId());
			if ($course !== null) {
				$this->notificationService->notifyAssessmentGraded($course, $assessment, $studentUid, $grade);
			}
		}

		return new JSONResponse([
			'ok' => true,
			'roster' => $this->gradeEvaluationService->getAssessmentRoster($assessment),
			'grade' => $grade,
		]);
	}

	#[NoAdminRequired]
	public function returnPaper(int $id): JSONResponse {
		$assessment = $this->requireOwnAssessment($id);
		if ($assessment instanceof JSONResponse) {
			return $assessment;
		}

		$studentUid = trim((string)$this->request->getParam('studentUid', ''));
		$dueDate = trim((string)$this->request->getParam('dueDate', ''));
		if ($studentUid === '' || !$this->courseStudentMapper->isStudentInCourse($assessment->getCourseId(), $studentUid)) {
			return new JSONResponse(['error' => 'Schüler gehört nicht zu diesem Unterricht.'], Http::STATUS_BAD_REQUEST);
		}
		$parsedDue = $this->parseDate($dueDate);
		if ($parsedDue === null) {
			return new JSONResponse(['error' => 'Gültiges Rücklauf-Fristdatum (Jahr-Monat-Tag) erforderlich.'], Http::STATUS_BAD_REQUEST);
		}

		$existing = $this->assessmentReturnMapper->findByAssessmentStudent($assessment->getId(), $studentUid);
		if ($existing === null) {
			$existing = new AssessmentReturn();
			$existing->setAssessmentId($assessment->getId());
			$existing->setStudentUid($studentUid);
			$existing->setReturnedDate($this->todayVienna());
		}
		$existing->setDueDate($parsedDue);
		$existing->setIsSigned(0);
		$existing->setSignedDate(null);
		// Neue Frist gesetzt ⇒ Schüler und Lehrkraft sollen erneut erinnert werden.
		$existing->setNotifiedAt(null);
		$existing->setTeacherNotifiedAt(null);

		if ($existing->getId() > 0) {
			$this->assessmentReturnMapper->update($existing);
		} else {
			$this->assessmentReturnMapper->insert($existing);
		}

		return new JSONResponse([
			'ok' => true,
			'roster' => $this->gradeEvaluationService->getAssessmentRoster($assessment),
		]);
	}

	#[NoAdminRequired]
	public function returnAll(int $id): JSONResponse {
		$assessment = $this->requireOwnAssessment($id);
		if ($assessment instanceof JSONResponse) {
			return $assessment;
		}

		$dueDateRaw = trim((string)$this->request->getParam('dueDate', ''));
		$dueDate = $this->parseDate($dueDateRaw);
		if ($dueDate === null) {
			// Default: one week after the assessment date.
			$dueDate = (new DateTimeImmutable($assessment->getDate(), new DateTimeZone('Europe/Vienna')))
				->modify('+7 days')
				->format('Y-m-d');
		}

		$existingUids = [];
		foreach ($this->assessmentReturnMapper->findByAssessmentId($assessment->getId()) as $ret) {
			$existingUids[$ret->getStudentUid()] = true;
		}

		$created = 0;
		foreach ($this->courseStudentMapper->findStudentUidsByCourseId($assessment->getCourseId()) as $studentUid) {
			if (isset($existingUids[$studentUid])) {
				continue;
			}
			$entry = new AssessmentReturn();
			$entry->setAssessmentId($assessment->getId());
			$entry->setStudentUid($studentUid);
			$entry->setDueDate($dueDate);
			$entry->setIsSigned(0);
			$entry->setSignedDate(null);
			$this->assessmentReturnMapper->insert($entry);
			$created++;
		}

		return new JSONResponse([
			'ok' => true,
			'createdCount' => $created,
			'roster' => $this->gradeEvaluationService->getAssessmentRoster($assessment),
		]);
	}

	#[NoAdminRequired]
	public function signReturn(int $id): JSONResponse {
		$assessment = $this->requireOwnAssessment($id);
		if ($assessment instanceof JSONResponse) {
			return $assessment;
		}

		$studentUid = trim((string)$this->request->getParam('studentUid', ''));
		$signedDateRaw = trim((string)$this->request->getParam('signedDate', ''));
		$signedDate = $this->parseDate($signedDateRaw) ?? $this->todayVienna();

		$existing = $this->assessmentReturnMapper->findByAssessmentStudent($assessment->getId(), $studentUid);
		if ($existing === null) {
			return new JSONResponse(['error' => 'Für diesen Schüler wurde keine Rücklauf-Frist angelegt.'], Http::STATUS_BAD_REQUEST);
		}

		$existing->setIsSigned(1);
		$existing->setSignedDate($signedDate);
		$this->assessmentReturnMapper->update($existing);

		return new JSONResponse([
			'ok' => true,
			'roster' => $this->gradeEvaluationService->getAssessmentRoster($assessment),
		]);
	}

	/**
	 * Wendet einen geänderten Notenschlüssel auf bereits eingetragene Punkte an.
	 * Schüler werden wie beim Bewerten nur bei echter Notenänderung benachrichtigt.
	 *
	 * @param array<int, array{grade: int, minPercent: float, minPoints?: float}> $scale
	 */
	private function recalculateGrades(Assessment $assessment, array $scale): void {
		$course = $this->courseMapper->findById($assessment->getCourseId());
		foreach ($this->assessmentResultMapper->findByAssessmentId($assessment->getId()) as $result) {
			if ($result->getPoints() === null || $result->isAbsent()) {
				continue;
			}
			$grade = $this->gradingService->calculateGradeFromPoints($result->getPoints(), $assessment->getMaxPoints(), $scale);
			if ($grade === null || $grade === $result->getGrade()) {
				continue;
			}
			$oldSnapshot = [
				'points' => $result->getPoints(),
				'grade' => $result->getGrade(),
				'isAbsent' => $result->isAbsent(),
				'isMadeUp' => $result->isMadeUp(),
				'note' => $result->getNote(),
			];
			$result->setGrade($grade);
			$this->assessmentResultMapper->update($result);
			$this->gradeAuditService->recordAssessmentChange(
				$assessment->getCourseId(),
				$assessment->getId(),
				$result->getStudentUid(),
				$this->userSession->getUser()?->getUID() ?? 'system',
				'recalculated',
				$oldSnapshot,
				[
					'points' => $result->getPoints(),
					'grade' => $result->getGrade(),
					'isAbsent' => $result->isAbsent(),
					'isMadeUp' => $result->isMadeUp(),
					'note' => $result->getNote(),
				],
			);
			if ($course !== null) {
				$this->notificationService->notifyAssessmentGraded($course, $assessment, $result->getStudentUid(), $grade);
			}
		}
	}

	/**
	 * Resolve grading scale from request: template id wins, then explicit scale
	 * array, then the provided fallback (existing scale or Austrian default).
	 * Point scales are validated against the (possibly changed) maximum points.
	 *
	 * @param array<int, array{grade: int, minPercent: float}>|null $fallbackScale
	 * @return array{valid: bool, error?: string, scale?: array<int, array{grade: int, minPercent: float}>}
	 */
	private function resolveScale(string $ownerUid, float $maxPoints, ?array $fallbackScale = null): array {
		$templateId = trim((string)($this->request->getParam('gradingScaleTemplate') ?? ''));
		if ($templateId !== '') {
			$template = $this->gradingScaleService->getTemplateForCourse($this->userSession->getUser()?->getUID() ?? '', $ownerUid, $templateId);
			if ($template === null) {
				return ['valid' => false, 'error' => 'Unbekannte Notenschlüssel-Vorlage.'];
			}
			$rawScale = $template['scale'];
		} else {
			$rawScale = $this->request->getParam('gradingScale', null);
			if ($rawScale === null || $rawScale === '') {
				$rawScale = $fallbackScale !== null && $fallbackScale !== [] ? $fallbackScale : GradingService::DEFAULT_AUSTRIAN_SCALE;
			}
		}

		$validation = $this->gradingService->validateScale($rawScale, $maxPoints);
		if (!$validation['valid']) {
			return ['valid' => false, 'error' => $validation['error'] ?? 'Ungültiger Notenschlüssel.'];
		}
		return ['valid' => true, 'scale' => $validation['normalizedScale']];
	}

	/**
	 * @return Course|JSONResponse
	 */
	private function requireOwnCourse(int $id): Course|JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Tests und Schularbeiten verwalten.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		return $course;
	}

	#[NoAdminRequired]
	public function audit(int $id): JSONResponse {
		$assessment = $this->requireOwnAssessment($id);
		if ($assessment instanceof JSONResponse) {
			return $assessment;
		}
		$logs = $this->gradeAuditLogMapper->findByAssessment($assessment->getId());
		return new JSONResponse([
			'entries' => $this->gradeAuditService->formatEntries($logs, [$assessment->getId() => $assessment->getTitle()]),
		]);
	}

	/**
	 * @return Assessment|JSONResponse
	 */
	// -----------------------------------------------------------------------
	// Dateien zu Arbeiten (Angabe Gruppe A/B, Lösung …) – nur für Lehrkräfte.
	// Abgelegt im Nextcloud-Ordner der Lehrkraft: SchoolManager/<Jahr>/<Klasse - Fach>/Arbeiten/…
	// -----------------------------------------------------------------------

	#[NoAdminRequired]
	public function uploadFiles(int $id): JSONResponse {
		$assessment = $this->requireOwnAssessment($id);
		if ($assessment instanceof JSONResponse) {
			return $assessment;
		}
		$course = $this->courseMapper->findById($assessment->getCourseId());
		if ($course === null) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$labelRaw = trim((string)$this->request->getParam('label', ''));
		$label = $labelRaw !== '' ? mb_substr($labelRaw, 0, 64) : null;

		$uploads = $this->collectUploadedFiles();
		if ($uploads === []) {
			return new JSONResponse(['error' => 'Bitte mindestens eine Datei auswählen.'], Http::STATUS_BAD_REQUEST);
		}

		$nowMs = (int)(microtime(true) * 1000);
		foreach ($uploads as $upload) {
			try {
				$stored = $this->fileService->storeAssessmentFile($course, $assessment, $upload);
			} catch (RuntimeException $e) {
				return new JSONResponse([
					'error' => $e->getMessage(),
					'files' => $this->serializeFiles($assessment->getId()),
				], Http::STATUS_BAD_REQUEST);
			}
			$file = new AssessmentFile();
			$file->setAssessmentId($assessment->getId());
			$file->setLabel($label);
			$file->setFilePath($stored['path']);
			$file->setFileName($stored['name']);
			$file->setFileSize($stored['size']);
			$file->setFileId($stored['fileId']);
			$file->setUploadedAt($nowMs);
			$this->assessmentFileMapper->insert($file);
		}

		return new JSONResponse(['ok' => true, 'files' => $this->serializeFiles($assessment->getId())]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function downloadFile(int $fileId): DataDownloadResponse|JSONResponse {
		$file = $this->assessmentFileMapper->findById($fileId);
		if ($file === null) {
			return new JSONResponse(['error' => 'Datei nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$assessment = $this->requireOwnAssessment($file->getAssessmentId());
		if ($assessment instanceof JSONResponse) {
			return $assessment;
		}
		try {
			$content = $this->fileService->readFile($file->getFilePath(), $file->getFileId());
		} catch (RuntimeException $e) {
			return new JSONResponse(['error' => 'Datei nicht mehr vorhanden (im Nextcloud-Ordner gelöscht oder verschoben?).'], Http::STATUS_NOT_FOUND);
		}
		return new DataDownloadResponse(
			$content,
			$file->getFileName(),
			$this->fileService->contentTypeForFileName($file->getFileName()),
		);
	}

	#[NoAdminRequired]
	public function deleteFile(int $fileId): JSONResponse {
		$file = $this->assessmentFileMapper->findById($fileId);
		if ($file === null) {
			return new JSONResponse(['error' => 'Datei nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$assessment = $this->requireOwnAssessment($file->getAssessmentId());
		if ($assessment instanceof JSONResponse) {
			return $assessment;
		}
		$this->fileService->deleteFile($file->getFilePath(), $file->getFileId());
		$this->assessmentFileMapper->delete($file);

		return new JSONResponse(['ok' => true, 'files' => $this->serializeFiles($assessment->getId())]);
	}

	/**
	 * @return array<int, array{id: int, label: ?string, fileName: string, fileSize: int, uploadedAt: int}>
	 */
	private function serializeFiles(int $assessmentId): array {
		return array_map(
			static fn (AssessmentFile $f): array => $f->toArray(),
			$this->assessmentFileMapper->findByAssessmentId($assessmentId),
		);
	}

	private function deleteAllFiles(int $assessmentId): void {
		foreach ($this->assessmentFileMapper->findByAssessmentId($assessmentId) as $file) {
			$this->fileService->deleteFile($file->getFilePath(), $file->getFileId());
		}
		$this->assessmentFileMapper->deleteByAssessmentId($assessmentId);
	}

	/**
	 * Liest `files[]` (mehrere) bzw. `file` (eine) aus dem Multipart-Upload.
	 *
	 * @return array<int, array{name: string, tmp_name: string, size: int, error: int}>
	 */
	private function collectUploadedFiles(): array {
		$list = [];
		$multi = $this->request->getUploadedFile('files');
		if (is_array($multi) && isset($multi['name'])) {
			if (is_array($multi['name'])) {
				foreach ($multi['name'] as $idx => $name) {
					$list[] = [
						'name' => (string)$name,
						'tmp_name' => (string)($multi['tmp_name'][$idx] ?? ''),
						'size' => (int)($multi['size'][$idx] ?? 0),
						'error' => (int)($multi['error'][$idx] ?? UPLOAD_ERR_NO_FILE),
					];
				}
			} else {
				$list[] = $multi;
			}
		}
		$single = $this->request->getUploadedFile('file');
		if (is_array($single) && isset($single['name']) && !is_array($single['name'])) {
			$list[] = $single;
		}
		return array_values(array_filter(
			$list,
			static fn (array $f): bool => ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE,
		));
	}

	private function requireOwnAssessment(int $id): Assessment|JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Tests und Schularbeiten verwalten.'], Http::STATUS_FORBIDDEN);
		}

		$assessment = $this->assessmentMapper->findById($id);
		if ($assessment === null) {
			return new JSONResponse(['error' => 'Arbeit nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$course = $this->courseMapper->findById($assessment->getCourseId());
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		return $assessment;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function findSummary(Assessment $assessment): array {
		$summaries = $this->gradeEvaluationService->getAssessmentSummariesByAssessmentIds([$assessment->getId()]);
		return $summaries[0] ?? [
			'id' => $assessment->getId(),
			'title' => $assessment->getTitle(),
			'type' => $assessment->getType(),
			'date' => $assessment->getDate(),
			'maxPoints' => $assessment->getMaxPoints(),
			'gradingScale' => $assessment->getScaleThresholds(),
			'gradeIntervals' => $this->gradingService->getGradeIntervals(
				$assessment->getMaxPoints(),
				$assessment->getScaleThresholds() !== [] ? $assessment->getScaleThresholds() : GradingService::DEFAULT_AUSTRIAN_SCALE,
			),
			'isCounted' => $assessment->isCounted(),
			'note' => $assessment->getNote(),
			'files' => $this->serializeFiles($assessment->getId()),
			'totalStudents' => 0,
			'gradedCount' => 0,
			'absentCount' => 0,
			'averagePoints' => null,
			'averageGrade' => null,
			'signedCount' => 0,
			'overdueCount' => 0,
		];
	}

	/**
	 * @return array{valid: bool, value: ?int, error?: string}
	 */
	private function resolveRepeatOfId(int $courseId, mixed $raw, ?int $selfId = null): array {
		if ($raw === null || $raw === '' || $raw === 0 || $raw === '0') {
			return ['valid' => true, 'value' => null];
		}
		if (!is_numeric($raw) || (int)$raw <= 0) {
			return ['valid' => false, 'value' => null, 'error' => 'Ungültige Verknüpfung zur Originalarbeit.'];
		}
		$targetId = (int)$raw;
		if ($selfId !== null && $targetId === $selfId) {
			return ['valid' => false, 'value' => null, 'error' => 'Eine Arbeit kann nicht ihre eigene Wiederholung sein.'];
		}
		$target = $this->assessmentMapper->findById($targetId);
		if ($target === null || $target->getCourseId() !== $courseId) {
			return ['valid' => false, 'value' => null, 'error' => 'Die verknüpfte Originalarbeit gehört nicht zu diesem Unterricht.'];
		}
		if (!in_array($target->getType(), [Assessment::TYPE_SCHULARBEIT, Assessment::TYPE_TEST], true)) {
			return ['valid' => false, 'value' => null, 'error' => 'Wiederholt werden können nur Schularbeiten und Tests.'];
		}
		// Eine Wiederholung wird nie noch einmal wiederholt – auch wenn wieder mehr als die Hälfte negativ ist.
		if ($target->getRepeatOfId() !== null) {
			return ['valid' => false, 'value' => null, 'error' => 'Die gewählte Arbeit ist selbst eine Wiederholung und wird nicht noch einmal wiederholt.'];
		}
		$otherRepeats = array_values(array_filter(
			$this->assessmentMapper->findRepeatIds($targetId),
			static fn (int $repeatId): bool => $repeatId !== $selfId,
		));
		if ($otherRepeats !== []) {
			return ['valid' => false, 'value' => null, 'error' => 'Zu dieser Arbeit gibt es bereits eine Wiederholung.'];
		}
		// Eine Arbeit, die schon wiederholt wurde, kann nicht selbst zur Wiederholung werden (keine Ketten).
		if ($selfId !== null && $this->assessmentMapper->findRepeatIds($selfId) !== []) {
			return ['valid' => false, 'value' => null, 'error' => 'Diese Arbeit wurde bereits wiederholt und kann nicht selbst als Wiederholung verknüpft werden.'];
		}
		return ['valid' => true, 'value' => $targetId];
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

	private function cleanNote(mixed $raw): ?string {
		$note = is_string($raw) ? trim($raw) : '';
		return $note !== '' ? mb_substr($note, 0, 2000) : null;
	}

	private function formatNumber(float $value): string {
		return rtrim(rtrim(number_format($value, 2, ',', ''), '0'), ',');
	}

	private function todayVienna(): string {
		return (new DateTimeImmutable('now', new DateTimeZone('Europe/Vienna')))->format('Y-m-d');
	}
}
