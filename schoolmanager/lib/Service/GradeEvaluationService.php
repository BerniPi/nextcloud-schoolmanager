<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\SchoolManager\Db\Assessment;
use OCA\SchoolManager\Db\AssessmentFile;
use OCA\SchoolManager\Db\AssessmentFileMapper;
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
use OCA\SchoolManager\Db\GradeSnapshotEntryMapper;
use OCA\SchoolManager\Db\GradeSnapshotMapper;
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
		private readonly GradeSnapshotMapper $gradeSnapshotMapper,
		private readonly GradeSnapshotEntryMapper $gradeSnapshotEntryMapper,
		private readonly StudentMapper $studentMapper,
		private readonly StudentService $studentService,
		private readonly GradingService $gradingService,
		private readonly AssessmentFileMapper $assessmentFileMapper,
	) {
	}

	/**
	 * Full evaluation of a course: per-student grade suggestion + early warning
	 * suggestion + issued Frühwarnungen + course weights.
	 *
	 * @return array{weights: array{weightSchularbeiten: float, weightTests: float, weightMuendlichePruefungen: float, weightParticipation: float, weightObservations: float, weightHomework: float, customWeights: array<string, float>}, firstSemesterEnd: string, suggestedSemester: int, students: array<int, array<string, mixed>>, earlyWarnings: array<int, array<string, mixed>>}
	 */
	public function evaluateCourse(Course $course, ?string $cutoffDate = null): array {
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
		$allAssessmentsById = [];
		foreach ($assessments as $assessment) {
			if ($cutoffDate !== null && $assessment->getDate() > $cutoffDate) {
				continue;
			}
			$allAssessmentsById[$assessment->getId()] = $assessment;
			if ($assessment->isCounted()) {
				$countedAssessmentIds[] = $assessment->getId();
				$assessmentById[$assessment->getId()] = $assessment;
			}
		}
		$gradeOptions = $course->getGradeOptions();
		$observationIds = [];
		foreach ($this->observationMapper->findByCourseId($courseId) as $o) {
			if ($cutoffDate !== null && $o->getDate() > $cutoffDate) {
				continue;
			}
			$observationIds[] = (int)$o->getId();
		}

		$hueGradesByStudent = [];
		$homeworkByStudent = [];
		foreach ($this->hueSubmissionMapper->findGradedByCourseId($courseId) as $row) {
			if ($cutoffDate !== null && $row['dueDate'] > $cutoffDate) {
				continue;
			}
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
			$performance = $this->buildPerformance($courseId, $studentUid, $countedAssessmentIds, $observationIds, $hueGradesByStudent, $customWeightByType, $assessmentById, $allAssessmentsById, $gradeOptions, $cutoffDate);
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
		$allAssessments = $this->assessmentMapper->findByCourseId($course->getId());
		$titleById = [];
		$repeatByOriginalId = [];
		foreach ($allAssessments as $a) {
			$titleById[$a->getId()] = $a->getTitle();
			if ($a->getRepeatOfId() !== null && !isset($repeatByOriginalId[$a->getRepeatOfId()])) {
				$repeatByOriginalId[$a->getRepeatOfId()] = $a;
			}
		}
		$summaries = [];
		foreach ($allAssessments as $assessment) {
			$summaries[] = $this->summarizeAssessment(
				$assessment,
				$studentCount,
				$today,
				$customLabels[$assessment->getType()] ?? null,
				$titleById,
				$repeatByOriginalId[$assessment->getId()] ?? null,
			);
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
		$titleMaps = [];
		$repeatMaps = [];
		$summaries = [];
		foreach ($this->assessmentMapper->findByIds($assessmentIds) as $assessment) {
			$courseId = $assessment->getCourseId();
			if (!isset($labelMaps[$courseId])) {
				$labelMaps[$courseId] = $this->courseGradeTypeMapper->findKeyLabelMap($courseId);
				$courseAssessments = $this->assessmentMapper->findByCourseId($courseId);
				$titleMaps[$courseId] = [];
				$repeatMaps[$courseId] = [];
				foreach ($courseAssessments as $a) {
					$titleMaps[$courseId][$a->getId()] = $a->getTitle();
					if ($a->getRepeatOfId() !== null && !isset($repeatMaps[$courseId][$a->getRepeatOfId()])) {
						$repeatMaps[$courseId][$a->getRepeatOfId()] = $a;
					}
				}
			}
			$studentCount = count($this->courseStudentMapper->findStudentUidsByCourseId($courseId));
			$summaries[] = $this->summarizeAssessment(
				$assessment,
				$studentCount,
				$today,
				$labelMaps[$courseId][$assessment->getType()] ?? null,
				$titleMaps[$courseId],
				$repeatMaps[$courseId][$assessment->getId()] ?? null,
			);
		}
		return $summaries;
	}

	/**
	 * @param array<int, string> $titleById
	 * @return array<string, mixed>
	 */
	private function summarizeAssessment(
		Assessment $assessment,
		int $studentCount,
		string $today,
		?string $customLabel = null,
		array $titleById = [],
		?Assessment $repeatChild = null,
	): array {
		$results = $this->assessmentResultMapper->findByAssessmentId($assessment->getId());
		$returns = $this->assessmentReturnMapper->findByAssessmentId($assessment->getId());

		$gradedPoints = [];
		$gradedGrades = [];
		$gradedCount = 0;
		$absentCount = 0;
		$gradedGradeCount = 0;
		$negativeCount = 0;
		foreach ($results as $result) {
			if ($result->isAbsent()) {
				// Abwesend + „Nacharbeit / Ersatz“ = erledigt (z. B. eigene Kompensationsprüfung oder
				// bewusst entfallen) – zählt nicht mehr als offener Fall.
				if (!$result->isMadeUp()) {
					$absentCount++;
				}
			} elseif ($result->getPoints() !== null || $result->getGrade() !== null) {
				$gradedCount++;
			}
			if ($result->getPoints() !== null) {
				$gradedPoints[] = $result->getPoints();
			}
			if ($result->getGrade() !== null) {
				$gradedGrades[] = $result->getGrade();
				if (!$result->isAbsent()) {
					$gradedGradeCount++;
					if ($result->getGrade() === 5) {
						$negativeCount++;
					}
				}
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
		$repeatOfId = $assessment->getRepeatOfId();
		// Wiederholungen (verknüpft oder Typ „wiederholung") werden nie erneut wiederholt;
		// ein Original mit bereits angelegter Wiederholung braucht keine weitere.
		$needsRepeat = $repeatOfId === null
			&& $repeatChild === null
			&& in_array($assessment->getType(), [Assessment::TYPE_SCHULARBEIT, Assessment::TYPE_TEST], true)
			&& $gradedGradeCount > 0
			&& ($negativeCount * 2) > $gradedGradeCount;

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
			'files' => array_map(
				static fn (AssessmentFile $f): array => $f->toArray(),
				$this->assessmentFileMapper->findByAssessmentId($assessment->getId()),
			),
			'repeatOfId' => $repeatOfId,
			'repeatOfTitle' => $repeatOfId !== null ? ($titleById[$repeatOfId] ?? null) : null,
			'repeatAssessmentId' => $repeatChild?->getId(),
			'repeatAssessmentTitle' => $repeatChild?->getTitle(),
			'negativeCount' => $negativeCount,
			'gradedGradeCount' => $gradedGradeCount,
			'needsRepeat' => $needsRepeat,
			'totalStudents' => $studentCount,
			'gradedCount' => $gradedCount,
			'absentCount' => $absentCount,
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
	 * Student view: per-course graded assessments, returned homework + final grade. Further parts
	 * (Überprüfungen, Mitarbeit, Teilnoten, Notenvorschlag) only if the course releases them
	 * (`Course::getStudentVisiblePartList`). Never internal notes or Frühwarnungen.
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
			$courseId = $course->getId();
			$visible = $course->getStudentVisiblePartList();
			$show = static fn (string $part): bool => in_array($part, $visible, true);

			$customLabels = $this->courseGradeTypeMapper->findKeyLabelMap($courseId);
			$courseAssessments = $this->assessmentMapper->findByCourseId($courseId);
			$titleById = [];
			foreach ($courseAssessments as $a) {
				$titleById[$a->getId()] = $a->getTitle();
			}

			$graded = [];
			if ($show('arbeiten')) {
				foreach ($courseAssessments as $assessment) {
					$repeatOfId = $assessment->getRepeatOfId();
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
							'repeatOfTitle' => $repeatOfId !== null ? ($titleById[$repeatOfId] ?? null) : null,
							'date' => $assessment->getDate(),
							'maxPoints' => $assessment->getMaxPoints(),
							'points' => $res->getPoints(),
							'grade' => $res->getGrade(),
							'isAbsent' => $res->isAbsent(),
						];
					}
				}
			}

			$observations = null;
			if ($show('ueberpruefungen')) {
				$observations = [];
				foreach ($this->observationMapper->findByCourseId($courseId) as $obs) {
					$score = $this->observationScoreMapper->findByObservationStudent($obs->getId(), $studentKey);
					if ($score === null) {
						continue;
					}
					$observations[] = [
						'observationId' => $obs->getId(),
						'title' => $obs->getTitle(),
						'date' => $obs->getDate(),
						'points' => $score->getPoints(),
						'maxPoints' => $obs->getMaxPoints(),
					];
				}
			}

			$participation = null;
			if ($show('mitarbeit')) {
				$partTotals = $this->participationEntryMapper->countByCourseStudent($courseId, $studentKey);
				$participation = [
					...$partTotals,
					'score' => $this->gradingService->calculateParticipationScore($partTotals),
				];
			}

			$partAverages = null;
			$suggestedGrade = null;
			if ($show('teilnoten') || $show('notenvorschlag')) {
				$countedIds = [];
				$countedById = [];
				$allById = [];
				foreach ($courseAssessments as $a) {
					$allById[$a->getId()] = $a;
					if ($a->isCounted()) {
						$countedIds[] = $a->getId();
						$countedById[$a->getId()] = $a;
					}
				}
				$obsIds = array_map(
					static fn (object $o): int => (int)$o->getId(),
					$this->observationMapper->findByCourseId($courseId),
				);
				$hueRatios = [];
				foreach ($this->hueSubmissionMapper->findGradedByCourseId($courseId) as $hwRow) {
					// Schüler sehen HÜ-Bewertungen erst nach der Rückgabe – auch nicht indirekt über Teilnoten.
					if ($hwRow['studentUid'] === $studentKey && $hwRow['isReturned']) {
						$hueRatios[$studentKey][] = $hwRow['grade'] / $hwRow['maxPoints'];
					}
				}
				$customWeightByType = [];
				foreach ($this->courseGradeTypeMapper->findByCourseId($courseId) as $customRow) {
					$customWeightByType[$customRow->getTypeKey()] = (float)$customRow->getWeight();
				}
				$weights = [
					'weightSchularbeiten' => $course->getWeightSchularbeiten(),
					'weightTests' => $course->getWeightTests(),
					'weightMuendlichePruefungen' => $course->getWeightMuendlichePruefungen(),
					'weightParticipation' => $course->getWeightParticipation(),
					'weightObservations' => $course->getWeightObservations(),
					'weightHomework' => $course->getWeightHomework(),
					'customWeights' => $customWeightByType,
				];
				$gradeOptions = $course->getGradeOptions();
				$perf = $this->buildPerformance(
					$courseId,
					$studentKey,
					$countedIds,
					$obsIds,
					$hueRatios,
					$customWeightByType,
					$countedById,
					$allById,
					$gradeOptions,
				);
				$perf = $this->onlyGradeTypes($perf, $course->getGradeTypeList(), array_keys($customWeightByType));
				$breakdown = $this->gradingService->calculateGradeSuggestion($perf, $weights, $gradeOptions);

				if ($show('teilnoten')) {
					$customAvgList = [];
					foreach ($breakdown['customAverages'] as $cKey => $cAvg) {
						if ($cAvg !== null) {
							$customAvgList[] = [
								'typeKey' => $cKey,
								'label' => $customLabels[$cKey] ?? $cKey,
								'average' => $cAvg,
							];
						}
					}
					$partAverages = [
						'schularbeitenAverage' => $breakdown['schularbeitenAverage'],
						'testsAverage' => $breakdown['testsAverage'],
						'muendlichePruefungenAverage' => $breakdown['muendlichePruefungenAverage'],
						'customAverages' => $customAvgList,
						'participationScore' => $breakdown['participationScore'],
						'observationsScore' => $breakdown['observationsScore'],
						'homeworkScore' => $breakdown['homeworkScore'],
					];
				}
				if ($show('notenvorschlag')) {
					$suggestedGrade = $breakdown['suggestedGrade'];
				}
			}

			$finalRow = $finalByCourse[$courseId] ?? null;

			$snapshotsOut = [];
			$visibleSnapshots = $this->gradeSnapshotMapper->findVisibleByCourseIds([$courseId]);
			if ($visibleSnapshots !== []) {
				$snapIds = array_map(static fn($s): int => $s->getId(), $visibleSnapshots);
				$entryBySnap = [];
				foreach ($this->gradeSnapshotEntryMapper->findByStudentAndSnapshots($studentKey, $snapIds) as $entry) {
					$entryBySnap[$entry->getSnapshotId()] = $entry;
				}
				foreach ($visibleSnapshots as $snap) {
					$entry = $entryBySnap[$snap->getId()] ?? null;
					if ($entry === null || $entry->getGrade() === null) {
						continue;
					}
					$snapshotsOut[] = [
						'id' => $snap->getId(),
						'title' => $snap->getTitle(),
						'cutoffDate' => $snap->getCutoffDate(),
						'grade' => $entry->getGrade(),
					];
				}
			}

			$result[] = [
				'courseId' => $courseId,
				'className' => $course->getGroupId(),
				'subject' => $course->getSubject(),
				'schoolYear' => $course->getSchoolYear(),
				'visibleParts' => $visible,
				'assessments' => $graded,
				'homework' => $show('hausuebungen')
					? $this->hueSubmissionMapper->findReturnedByCourseAndStudent($courseId, $studentKey)
					: [],
				'observations' => $observations,
				'participation' => $participation,
				'partAverages' => $partAverages,
				'suggestedGrade' => $suggestedGrade,
				'finalGrade' => ($show('endnote') && $finalRow !== null && $finalRow->getManualGrade() !== null) ? [
					'semester' => $finalRow->getSemester(),
					'grade' => $finalRow->getManualGrade(),
				] : null,
				'snapshots' => $snapshotsOut,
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
	 * @param array<int, Assessment> $allAssessmentsById alle Arbeiten des Kurses (für repeat_of_id)
	 * @param array{gradeMethod: string, fiveBest: float, fiveFloorPercent: float, sixBelowPercent: float} $gradeOptions
	 * @return array{schularbeitGrades: int[], testGrades: int[], oralGrades: int[], customGrades: array<string, int[]>, participation: array{plus: int, tilde: int, minus: int}, observations: array<int, array{points: float, maxPoints: float}>, homeworkRatios: float[], assessmentItems: array<int, array{area: string, grade: int, decimal: float, percent: float|null}>}
	 */
	private function buildPerformance(int $courseId, string $studentUid, array $countedAssessmentIds, array $observationIds, array $hueGradesByStudent, array $customWeightByType, array $assessmentById, array $allAssessmentsById, array $gradeOptions, ?string $cutoffDate = null): array {
		$schularbeitGrades = [];
		$testGrades = [];
		$oralGrades = [];
		$customGrades = [];
		$assessmentItems = [];

		// Pro Original/Wiederholungs-Paar zählt insgesamt nur das bessere Ergebnis.
		/** @var array<int, array{effectiveType: string, area: string, grade: int, decimal: float, percent: float|null}> $bestByGroup */
		$bestByGroup = [];

		foreach ($this->assessmentResultMapper->findGradedByCourseStudent($studentUid, $countedAssessmentIds) as $row) {
			if ($row['grade'] === null || $row['isAbsent'] === 1) {
				continue;
			}
			$assessment = $assessmentById[$row['assessmentId']] ?? null;
			if ($assessment === null) {
				continue;
			}
			$repeatOfId = $assessment->getRepeatOfId();
			$original = $repeatOfId !== null ? ($allAssessmentsById[$repeatOfId] ?? null) : null;
			$groupKey = $original !== null ? $original->getId() : $assessment->getId();
			$effectiveType = $original !== null ? $original->getType() : $row['type'];

			if ($effectiveType === Assessment::TYPE_SCHULARBEIT) {
				$area = 'schularbeiten';
			} elseif ($effectiveType === Assessment::TYPE_MUENDLICH) {
				$area = 'muendlichePruefungen';
			} elseif (isset($customWeightByType[$effectiveType])) {
				$area = 'custom:' . $effectiveType;
			} elseif ($effectiveType === Assessment::TYPE_TEST || $effectiveType === Assessment::TYPE_WIEDERHOLUNG) {
				$area = 'tests';
			} else {
				continue;
			}

			$maxPoints = (float)$assessment->getMaxPoints();
			$scale = $assessment->getScaleThresholds();
			if ($scale === []) {
				$scale = GradingService::DEFAULT_AUSTRIAN_SCALE;
			}
			$hasPoints = $row['points'] !== null && $maxPoints > 0;
			$candidate = [
				'effectiveType' => $effectiveType,
				'area' => $area,
				'grade' => (int)$row['grade'],
				'decimal' => $this->gradingService->decimalGrade(
					(int)$row['grade'],
					$hasPoints ? $row['points'] : null,
					$maxPoints,
					$scale,
					$gradeOptions['fiveBest'],
					$gradeOptions['fiveFloorPercent'],
				),
				'percent' => $hasPoints ? $row['points'] / $maxPoints * 100 : null,
			];

			if (!isset($bestByGroup[$groupKey]) || $this->isBetterAssessmentResult($candidate, $bestByGroup[$groupKey])) {
				$bestByGroup[$groupKey] = $candidate;
			}
		}

		foreach ($bestByGroup as $item) {
			$effectiveType = $item['effectiveType'];
			if ($effectiveType === Assessment::TYPE_SCHULARBEIT) {
				$schularbeitGrades[] = $item['grade'];
			} elseif ($effectiveType === Assessment::TYPE_MUENDLICH) {
				$oralGrades[] = $item['grade'];
			} elseif (isset($customWeightByType[$effectiveType])) {
				$customGrades[$effectiveType][] = $item['grade'];
			} else {
				$testGrades[] = $item['grade'];
			}
			$assessmentItems[] = [
				'area' => $item['area'],
				'grade' => $item['grade'],
				'decimal' => $item['decimal'],
				'percent' => $item['percent'],
			];
		}

		return [
			'assessmentItems' => $assessmentItems,
			'schularbeitGrades' => $schularbeitGrades,
			'testGrades' => $testGrades,
			'oralGrades' => $oralGrades,
			'customGrades' => $customGrades,
			'participation' => $cutoffDate !== null
				? $this->participationEntryMapper->countByCourseStudentUntil($courseId, $studentUid, $cutoffDate)
				: $this->participationEntryMapper->countByCourseStudent($courseId, $studentUid),
			'observations' => $this->observationScoreMapper->findScoresByCourseStudent($studentUid, $observationIds),
			'homeworkRatios' => $hueGradesByStudent[$studentUid] ?? [],
		];
	}

	/**
	 * @param array{grade: int, decimal: float, percent: float|null} $candidate
	 * @param array{grade: int, decimal: float, percent: float|null} $current
	 */
	private function isBetterAssessmentResult(array $candidate, array $current): bool {
		if ($candidate['grade'] !== $current['grade']) {
			return $candidate['grade'] < $current['grade'];
		}
		if (abs($candidate['decimal'] - $current['decimal']) > 1e-6) {
			return $candidate['decimal'] < $current['decimal'];
		}
		if ($candidate['percent'] !== null && $current['percent'] !== null) {
			return $candidate['percent'] > $current['percent'];
		}
		return false;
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
