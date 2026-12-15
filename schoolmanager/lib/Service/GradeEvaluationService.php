<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\SchoolManager\Db\Assessment;
use OCA\SchoolManager\Db\AssessmentMapper;
use OCA\SchoolManager\Db\AssessmentResultMapper;
use OCA\SchoolManager\Db\AssessmentReturnMapper;
use OCA\SchoolManager\Db\Course;
use OCA\SchoolManager\Db\CourseFinalGradeMapper;
use OCA\SchoolManager\Db\CourseGradeTypeMapper;
use OCA\SchoolManager\Db\CourseMapper;
use OCA\SchoolManager\Db\CourseStudentMapper;
use OCA\SchoolManager\Db\EarlyWarning;
use OCA\SchoolManager\Db\EarlyWarningMapper;
use OCA\SchoolManager\Db\HueSubmissionMapper;
use OCA\SchoolManager\Db\ObservationMapper;
use OCA\SchoolManager\Db\ObservationScoreMapper;
use OCA\SchoolManager\Db\ParticipationEntryMapper;
use OCA\SchoolManager\Db\StudentMapper;

/**
 * Assembles per-course grade evaluations (Notenvorschlag, Frühwarnungen) and the
 * student-facing grade overview. Mirrors Notenmanager's student-evaluator.ts with
 * SchoolManager data (student_uid keys, HÜ grade ratios instead of done/partial/forgotten).
 */
class GradeEvaluationService {
	public function __construct(
		private readonly CourseMapper $courseMapper,
		private readonly CourseGradeTypeMapper $courseGradeTypeMapper,
		private readonly CourseStudentMapper $courseStudentMapper,
		private readonly AssessmentMapper $assessmentMapper,
		private readonly AssessmentResultMapper $assessmentResultMapper,
		private readonly AssessmentReturnMapper $assessmentReturnMapper,
		private readonly ObservationMapper $observationMapper,
		private readonly ObservationScoreMapper $observationScoreMapper,
		private readonly HueSubmissionMapper $hueSubmissionMapper,
		private readonly ParticipationEntryMapper $participationEntryMapper,
		private readonly EarlyWarningMapper $earlyWarningMapper,
		private readonly CourseFinalGradeMapper $courseFinalGradeMapper,
		private readonly StudentMapper $studentMapper,
		private readonly StudentService $studentService,
		private readonly GradingService $gradingService,
	) {
	}

	/**
	 * Full evaluation of a course: per-student grade suggestion + early warning
	 * suggestion + issued Frühwarnungen + course weights.
	 *
	 * @return array{weights: array{weightSchularbeiten: float, weightTests: float, weightMuendlichePruefungen: float, weightParticipation: float, weightObservations: float, weightHomework: float, customWeights: array<string, float>}, firstSemesterEnd: string, suggestedSemester: int, students: array<int, array<string, mixed>>, earlyWarnings: array<int, array<string, mixed>>}
	 */
	public function evaluateCourse(Course $course): array {
		$courseId = $course->getId();
		$studentUids = $this->courseStudentMapper->findStudentUidsByCourseId($courseId);
		$displayNameByUid = [];
		$emailByUid = [];
		foreach ($this->studentService->resolveRosterByKeys($studentUids) as $row) {
			$displayNameByUid[$row['uid']] = $row['displayName'];
			$emailByUid[$row['uid']] = $row['email'];
		}

		$assessments = $this->assessmentMapper->findByCourseId($courseId);
		$countedAssessmentIds = [];
		$assessmentById = [];
		foreach ($assessments as $assessment) {
			if ($assessment->isCounted()) {
				$countedAssessmentIds[] = $assessment->getId();
				$assessmentById[$assessment->getId()] = $assessment;
			}
		}
		$gradeOptions = $course->getGradeOptions();
		$observationIds = array_map(
			static fn(object $o): int => (int)$o->getId(),
			$this->observationMapper->findByCourseId($courseId)
		);

		$hueGradesByStudent = [];
		$homeworkByStudent = [];
		foreach ($this->hueSubmissionMapper->findGradedByCourseId($courseId) as $row) {
			$hueGradesByStudent[$row['studentUid']][] = $row['grade'] / $row['maxPoints'];
			$homeworkByStudent[$row['studentUid']][] = [
				'roundId' => $row['roundId'],
				'title' => $row['title'],
				'dueDate' => $row['dueDate'],
				'points' => $row['grade'],
				'maxPoints' => $row['maxPoints'],
				'isReturned' => $row['isReturned'],
			];
		}

		$finalGrades = $this->courseFinalGradeMapper->findLatestByCourse($courseId);

		$weights = [
			'weightSchularbeiten' => $course->getWeightSchularbeiten(),
			'weightTests' => $course->getWeightTests(),
			'weightMuendlichePruefungen' => $course->getWeightMuendlichePruefungen(),
			'weightParticipation' => $course->getWeightParticipation(),
			'weightObservations' => $course->getWeightObservations(),
			'weightHomework' => $course->getWeightHomework(),
		];

		// Eigene Notenarten des Kurses (Snapshot der Lehrkraft-Vorlagen).
		$customWeightByType = [];
		foreach ($this->courseGradeTypeMapper->findByCourseId($courseId) as $customRow) {
			$customWeightByType[$customRow->getTypeKey()] = (float)$customRow->getWeight();
		}
		$weights['customWeights'] = $customWeightByType;

		$firstSemesterEnd = $this->gradingService->firstSemesterEndForSchoolYear($course->getSchoolYear());
		$today = $this->todayVienna();
		$suggestedSemester = $this->suggestedSemesterForDate($today, $firstSemesterEnd);

		$students = [];
		foreach ($studentUids as $studentUid) {
			$performance = $this->buildPerformance($courseId, $studentUid, $countedAssessmentIds, $observationIds, $hueGradesByStudent, $customWeightByType, $assessmentById, $gradeOptions);
			$performance = $this->onlyGradeTypes($performance, $course->getGradeTypeList(), array_keys($customWeightByType));
			$breakdown = $this->gradingService->calculateGradeSuggestion($performance, $weights, $gradeOptions);
			$earlyWarning = $this->gradingService->checkEarlyWarningSuggestion($breakdown, $performance, [
				'currentDate' => $today,
				'firstSemesterEnd' => $firstSemesterEnd,
			]);

			// Only show the final grade of the currently relevant semester.
			$finalGradeRow = $finalGrades[$studentUid] ?? null;
			if ($finalGradeRow !== null && $finalGradeRow->getSemester() !== $suggestedSemester) {
				$finalGradeRow = null;
			}

			$students[] = [
				'studentUid' => $studentUid,
				'displayName' => $displayNameByUid[$studentUid] ?? $studentUid,
				'email' => $emailByUid[$studentUid] ?? null,
				'performance' => $performance,
				'homework' => $homeworkByStudent[$studentUid] ?? [],
				'breakdown' => $breakdown,
				'earlyWarningSuggestion' => $earlyWarning,
				'hasActiveEarlyWarning' => $this->earlyWarningMapper->countActiveByCourseStudent($courseId, $studentUid) > 0,
				'finalGrade' => $finalGradeRow !== null ? $finalGradeRow->toArray() : null,
			];
		}

		return [
			'weights' => $weights,
			'gradeOptions' => $gradeOptions,
			'firstSemesterEnd' => $firstSemesterEnd,
			'suggestedSemester' => $suggestedSemester,
			'students' => $students,
			'earlyWarnings' => $this->buildEarlyWarningRows($this->earlyWarningMapper->findByCourseId($courseId), $displayNameByUid, $today),
		];
	}

	/**
	 * Assessment list with class statistics for the Tests tab.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function getAssessmentSummaries(Course $course): array {
		$today = $this->todayVienna();
		$studentCount = count($this->courseStudentMapper->findStudentUidsByCourseId($course->getId()));

		$customLabels = $this->courseGradeTypeMapper->findKeyLabelMap($course->getId());
		$summaries = [];
		foreach ($this->assessmentMapper->findByCourseId($course->getId()) as $assessment) {
			$summaries[] = $this->summarizeAssessment($assessment, $studentCount, $today, $customLabels[$assessment->getType()] ?? null);
		}

		return $summaries;
	}

	/**
	 * Summaries for specific assessments (e.g. after create/update).
	 *
	 * @param int[] $assessmentIds
	 * @return array<int, array<string, mixed>>
	 */
	public function getAssessmentSummariesByAssessmentIds(array $assessmentIds): array {
		if ($assessmentIds === []) {
			return [];
		}

		$today = $this->todayVienna();
		$labelMaps = [];
		$summaries = [];
		foreach ($this->assessmentMapper->findByIds($assessmentIds) as $assessment) {
			$courseId = $assessment->getCourseId();
			if (!isset($labelMaps[$courseId])) {
				$labelMaps[$courseId] = $this->courseGradeTypeMapper->findKeyLabelMap($courseId);
			}
			$studentCount = count($this->courseStudentMapper->findStudentUidsByCourseId($courseId));
			$summaries[] = $this->summarizeAssessment(
				$assessment,
				$studentCount,
				$today,
				$labelMaps[$courseId][$assessment->getType()] ?? null,
			);
		}
		return $summaries;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function summarizeAssessment(Assessment $assessment, int $studentCount, string $today, ?string $customLabel = null): array {
		$results = $this->assessmentResultMapper->findByAssessmentId($assessment->getId());
		$returns = $this->assessmentReturnMapper->findByAssessmentId($assessment->getId());

		$gradedPoints = [];
		$gradedGrades = [];
		foreach ($results as $result) {
			if ($result->getPoints() !== null) {
				$gradedPoints[] = $result->getPoints();
			}
			if ($result->getGrade() !== null) {
				$gradedGrades[] = $result->getGrade();
			}
		}

		$signedCount = 0;
		$overdueCount = 0;
		foreach ($returns as $ret) {
			if ($ret->isSigned()) {
				$signedCount++;
			} elseif ($ret->getDueDate() !== '' && $ret->getDueDate() < $today) {
				$overdueCount++;
			}
		}

		$scale = $assessment->getScaleThresholds();
		$effectiveScale = $scale !== [] ? $scale : GradingService::DEFAULT_AUSTRIAN_SCALE;

		return [
			'id' => $assessment->getId(),
			'title' => $assessment->getTitle(),
			'type' => $assessment->getType(),
			// Label der eigenen Notenarten aus dem Kurs-Snapshot; null = System-Typ.
			'typeLabel' => $customLabel,
			'date' => $assessment->getDate(),
			'maxPoints' => $assessment->getMaxPoints(),
			'gradingScale' => $effectiveScale,
			'gradeIntervals' => $this->gradingService->getGradeIntervals($assessment->getMaxPoints(), $effectiveScale),
			'isCounted' => $assessment->isCounted(),
			'note' => $assessment->getNote(),
			'totalStudents' => $studentCount,
			'gradedCount' => count($gradedPoints),
			'averagePoints' => $gradedPoints !== [] ? round(array_sum($gradedPoints) / count($gradedPoints), 1) : null,
			'averageGrade' => $gradedGrades !== [] ? round(array_sum($gradedGrades) / count($gradedGrades), 2) : null,
			'signedCount' => $signedCount,
			'overdueCount' => $overdueCount,
		];
	}

	/**
	 * Roster for one assessment: results + Rücklauf status per course student.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function getAssessmentRoster(Assessment $assessment): array {
		$studentUids = $this->courseStudentMapper->findStudentUidsByCourseId($assessment->getCourseId());
		$infoByUid = [];
		foreach ($this->studentService->resolveRosterByKeys($studentUids) as $row) {
			$infoByUid[$row['uid']] = $row;
		}

		$resultsByUid = [];
		foreach ($this->assessmentResultMapper->findByAssessmentId($assessment->getId()) as $result) {
			$resultsByUid[$result->getStudentUid()] = $result;
		}
		$returnsByUid = [];
		foreach ($this->assessmentReturnMapper->findByAssessmentId($assessment->getId()) as $ret) {
			$returnsByUid[$ret->getStudentUid()] = $ret;
		}

		$today = $this->todayVienna();
		$rows = [];
		foreach ($studentUids as $studentUid) {
			$result = $resultsByUid[$studentUid] ?? null;
			$ret = $returnsByUid[$studentUid] ?? null;
			$dueDate = $ret?->getDueDate() ?? '';
			$info = $infoByUid[$studentUid] ?? null;

			$rows[] = [
				'studentUid' => $studentUid,
				'displayName' => $info['displayName'] ?? $studentUid,
				'email' => $info['email'] ?? null,
				'points' => $result?->getPoints(),
				'grade' => $result?->getGrade(),
				'isAbsent' => $result?->isAbsent() ?? false,
				'isMadeUp' => $result?->isMadeUp() ?? false,
				'note' => $result?->getNote(),
				'returnId' => $ret?->getId(),
				'returnedDate' => $ret?->getReturnedDate(),
				'dueDate' => $dueDate !== '' ? $dueDate : null,
				'isSigned' => $ret?->isSigned() ?? false,
				'signedDate' => $ret?->getSignedDate(),
				'isOverdue' => ($ret !== null && !$ret->isSigned() && $dueDate !== '' && $dueDate < $today),
			];
		}

		return $rows;
	}

	/**
	 * Student view: per-course graded assessments, returned homework + final grade (no internal notes,
	 * observations or Frühwarnungen – mirroring Notenmanager's /meine-noten privacy).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function getStudentGrades(string $studentKey): array {
		$courseIds = $this->courseStudentMapper->findCourseIdsByStudentUid($studentKey);
		if ($courseIds === []) {
			return [];
		}
		$courses = $this->courseMapper->findByIds($courseIds);

		$finalGradeRows = $this->courseFinalGradeMapper->findByStudentAndCourses($studentKey, $courseIds);
		$finalByCourse = [];
		foreach ($finalGradeRows as $row) {
			if (!isset($finalByCourse[$row->getCourseId()])) {
				$finalByCourse[$row->getCourseId()] = $row;
			}
		}

		$result = [];
		foreach ($courses as $course) {
			$customLabels = $this->courseGradeTypeMapper->findKeyLabelMap($course->getId());
			$graded = [];
			foreach ($this->assessmentMapper->findByCourseId($course->getId()) as $assessment) {
				foreach ($this->assessmentResultMapper->findByAssessmentId($assessment->getId()) as $res) {
					if ($res->getStudentUid() !== $studentKey) {
						continue;
					}
					if ($res->getPoints() === null && $res->getGrade() === null) {
						continue;
					}
					$graded[] = [
						'assessmentId' => $assessment->getId(),
						'title' => $assessment->getTitle(),
						'type' => $assessment->getType(),
						'typeLabel' => $customLabels[$assessment->getType()] ?? null,
						'date' => $assessment->getDate(),
						'maxPoints' => $assessment->getMaxPoints(),
						'points' => $res->getPoints(),
						'grade' => $res->getGrade(),
						'isAbsent' => $res->isAbsent(),
					];
				}
			}

			$finalRow = $finalByCourse[$course->getId()] ?? null;

			$result[] = [
				'courseId' => $course->getId(),
				'className' => $course->getGroupId(),
				'subject' => $course->getSubject(),
				'schoolYear' => $course->getSchoolYear(),
				'assessments' => $graded,
				'homework' => $this->hueSubmissionMapper->findReturnedByCourseAndStudent($course->getId(), $studentKey),
				'finalGrade' => $finalRow !== null && $finalRow->getManualGrade() !== null ? [
					'semester' => $finalRow->getSemester(),
					'grade' => $finalRow->getManualGrade(),
				] : null,
			];
		}

		return $result;
	}

	/**
	 * CSV export rows (WebUntis-style like Notenmanager, adapted to SchoolManager
	 * student data: SchKz/E-Mail statt WebUntis-ID und Katalognummer).
	 *
	 * @param array<int, array<string, mixed>> $students rows from evaluateCourse()
	 * @return array<int, array<string, string|int|float>>
	 */
	public function buildGradeExportRows(Course $course, array $students): array {
		$schkzByUid = $this->schkzMap($students);

		$rows = [];
		foreach ($students as $student) {
			$uid = (string)$student['studentUid'];
			$breakdown = $student['breakdown'];
			$final = $student['finalGrade'];
			$manualGrade = $final !== null ? $final['manualGrade'] : null;
			$suggested = $breakdown['suggestedGrade'];

			$nameParts = preg_split('/\s+/', trim((string)($student['displayName'] ?? $uid)), 2) ?: [];
			$rows[] = [
				'SchKz' => $schkzByUid[$uid] ?? '',
				'Familienname' => $nameParts[0] ?? '',
				'Vorname' => $nameParts[1] ?? '',
				'E-Mail' => (string)($student['email'] ?? ''),
				'Notenvorschlag' => $suggested !== null ? round((float)$suggested, 2) : '',
				'Endnote' => $manualGrade ?? ($suggested !== null ? (int)round((float)$suggested) : ''),
				'Bemerkung' => (string)($final['note'] ?? ''),
			];
		}

		return $rows;
	}

	/**
	 * @param int[] $countedAssessmentIds
	 * @param int[] $observationIds
	 * @param array<string, float[]> $hueGradesByStudent
	 * @param array<int, Assessment> $assessmentById zählende Arbeiten des Kurses
	 * @param array{gradeMethod: string, fiveBest: float, fiveFloorPercent: float, sixBelowPercent: float} $gradeOptions
	 * @return array{schularbeitGrades: int[], testGrades: int[], oralGrades: int[], customGrades: array<string, int[]>, participation: array{plus: int, tilde: int, minus: int}, observations: array<int, array{points: float, maxPoints: float}>, homeworkRatios: float[], assessmentItems: array<int, array{area: string, grade: int, decimal: float, percent: float|null}>}
	 */
	private function buildPerformance(int $courseId, string $studentUid, array $countedAssessmentIds, array $observationIds, array $hueGradesByStudent, array $customWeightByType, array $assessmentById, array $gradeOptions): array {
		$schularbeitGrades = [];
		$testGrades = [];
		$oralGrades = [];
		$customGrades = [];
		// Einzelwerte je Arbeit: Kommanote (gewichteter Median) + Prozent (6er-Regel im Mittel).
		$assessmentItems = [];
		foreach ($this->assessmentResultMapper->findGradedByCourseStudent($studentUid, $countedAssessmentIds) as $row) {
			if ($row['grade'] === null || $row['isAbsent'] === 1) {
				continue;
			}
			if ($row['type'] === Assessment::TYPE_SCHULARBEIT) {
				$schularbeitGrades[] = $row['grade'];
				$area = 'schularbeiten';
			} elseif ($row['type'] === Assessment::TYPE_MUENDLICH) {
				$oralGrades[] = $row['grade'];
				$area = 'muendlichePruefungen';
			} elseif (isset($customWeightByType[$row['type']])) {
				// Eigene Notenart des Kurses (Lehrkraft-Vorlage), eigene Gewichtung.
				$customGrades[$row['type']][] = $row['grade'];
				$area = 'custom:' . $row['type'];
			} elseif ($row['type'] === Assessment::TYPE_TEST || $row['type'] === Assessment::TYPE_WIEDERHOLUNG) {
				// Tests und Wiederholungen zählen wie Tests (Notenmanager-Regel).
				$testGrades[] = $row['grade'];
				$area = 'tests';
			} else {
				// Eigene Notenart, die dem Kurs nicht (mehr) zugewiesen ist → zählt nicht.
				continue;
			}

			$assessment = $assessmentById[$row['assessmentId']] ?? null;
			$maxPoints = $assessment !== null ? (float)$assessment->getMaxPoints() : 0.0;
			$scale = $assessment !== null ? $assessment->getScaleThresholds() : [];
			if ($scale === []) {
				$scale = GradingService::DEFAULT_AUSTRIAN_SCALE;
			}
			$hasPoints = $row['points'] !== null && $maxPoints > 0;
			$assessmentItems[] = [
				'area' => $area,
				'grade' => $row['grade'],
				'decimal' => $this->gradingService->decimalGrade(
					$row['grade'],
					$hasPoints ? $row['points'] : null,
					$maxPoints,
					$scale,
					$gradeOptions['fiveBest'],
					$gradeOptions['fiveFloorPercent'],
				),
				'percent' => $hasPoints ? $row['points'] / $maxPoints * 100 : null,
			];
		}

		return [
			'assessmentItems' => $assessmentItems,
			'schularbeitGrades' => $schularbeitGrades,
			'testGrades' => $testGrades,
			'oralGrades' => $oralGrades,
			'customGrades' => $customGrades,
			'participation' => $this->participationEntryMapper->countByCourseStudent($courseId, $studentUid),
			'observations' => $this->observationScoreMapper->findScoresByCourseStudent($studentUid, $observationIds),
			'homeworkRatios' => $hueGradesByStudent[$studentUid] ?? [],
		];
	}

	/**
	 * Nicht angehakte Notenarten zählen weder für den Vorschlag noch für Frühwarnungen.
	 *
	 * @param array{schularbeitGrades: int[], testGrades: int[], oralGrades: int[], customGrades: array<string, int[]>, participation: array{plus: int, tilde: int, minus: int}, observations: array<int, array{points: float, maxPoints: float}>, homeworkRatios: float[]} $performance
	 * @param list<string> $gradeTypes
	 * @param list<string> $customKeys zugewiesene eigene Notenarten (typeKey)
	 * @return array{schularbeitGrades: int[], testGrades: int[], oralGrades: int[], customGrades: array<string, int[]>, participation: array{plus: int, tilde: int, minus: int}, observations: array<int, array{points: float, maxPoints: float}>, homeworkRatios: float[]}
	 */
	private function onlyGradeTypes(array $performance, array $gradeTypes, array $customKeys): array {
		$has = static fn (string $type): bool => in_array($type, $gradeTypes, true);
		$areaActive = [
			'schularbeiten' => $has('schularbeiten'),
			'tests' => $has('tests'),
			'muendlichePruefungen' => $has('muendliche_pruefungen'),
		];
		foreach ($customKeys as $customKey) {
			$areaActive['custom:' . $customKey] = true;
		}
		return [
			'assessmentItems' => array_values(array_filter(
				$performance['assessmentItems'] ?? [],
				static fn (array $item): bool => $areaActive[$item['area']] ?? false,
			)),
			'schularbeitGrades' => $has('schularbeiten') ? $performance['schularbeitGrades'] : [],
			'testGrades' => $has('tests') ? $performance['testGrades'] : [],
			'oralGrades' => $has('muendliche_pruefungen') ? $performance['oralGrades'] : [],
			'customGrades' => array_intersect_key($performance['customGrades'], array_flip($customKeys)),
			'participation' => $has('mitarbeit') ? $performance['participation'] : ['plus' => 0, 'tilde' => 0, 'minus' => 0],
			'observations' => $has('ueberpruefungen') ? $performance['observations'] : [],
			'homeworkRatios' => $has('hausuebungen') ? $performance['homeworkRatios'] : [],
		];
	}

	/**
	 * @param array<int, array<string, mixed>> $students
	 * @return array<string, string>
	 */
	private function schkzMap(array $students): array {
		$ids = [];
		$map = [];
		foreach ($students as $student) {
			$uid = (string)$student['studentUid'];
			$parsedId = StudentMapper::parseStudentId($uid);
			if ($parsedId !== null) {
				$ids[] = $parsedId;
			}
		}
		if ($ids !== []) {
			foreach ($this->studentMapper->findByIds(array_values(array_unique($ids))) as $student) {
				$map[$student->getStudentKey()] = $student->getSchkz() ?? '';
			}
		}
		return $map;
	}

	/**
	 * @param array<int, EarlyWarning> $warnings
	 * @param array<string, string> $displayNameByUid
	 * @return array<int, array<string, mixed>>
	 */
	private function buildEarlyWarningRows(array $warnings, array $displayNameByUid, string $today): array {
		$rows = [];
		foreach ($warnings as $warning) {
			$dueDate = $warning->getDueDate();
			$isOverdue = !$warning->isSigned() && $dueDate !== '' && $dueDate < $today;
			$daysOverdue = 0;
			if ($isOverdue) {
				$due = new DateTimeImmutable($dueDate . ' 12:00:00', new DateTimeZone('Europe/Vienna'));
				$now = new DateTimeImmutable($today . ' 12:00:00', new DateTimeZone('Europe/Vienna'));
				$daysOverdue = max(0, $now->diff($due)->days);
			}

			$rows[] = [
				'id' => $warning->getId(),
				'studentUid' => $warning->getStudentUid(),
				'studentName' => $displayNameByUid[$warning->getStudentUid()] ?? $warning->getStudentUid(),
				'semester' => $warning->getSemester(),
				'issuedDate' => $warning->getIssuedDate(),
				'reason' => $warning->getReason(),
				'dueDate' => $dueDate,
				'isSigned' => $warning->isSigned(),
				'signedDate' => $warning->getSignedDate(),
				'status' => $warning->getStatus(),
				'daysOverdue' => $daysOverdue,
				'isOverdue' => $isOverdue,
			];
		}
		return $rows;
	}

	/**
	 * Semester (1 or 2) suggested for a course based on today's date and the
	 * school year's first-semester end.
	 */
	public function suggestedSemesterForCourse(Course $course): int {
		$today = $this->todayVienna();
		$firstSemesterEnd = $this->gradingService->firstSemesterEndForSchoolYear($course->getSchoolYear());
		return $this->suggestedSemesterForDate($today, $firstSemesterEnd);
	}

	private function suggestedSemesterForDate(string $today, string $firstSemesterEnd): int {
		return $today <= $firstSemesterEnd ? 1 : 2;
	}

	private function todayVienna(): string {
		return (new DateTimeImmutable('now', new DateTimeZone('Europe/Vienna')))->format('Y-m-d');
	}
}
