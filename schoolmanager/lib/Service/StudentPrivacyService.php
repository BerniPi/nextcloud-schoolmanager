<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Service;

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
use OCA\SchoolManager\Db\GradeSnapshotEntryMapper;
use OCA\SchoolManager\Db\GradeSnapshotMapper;
use OCA\SchoolManager\Db\HueEventMapper;
use OCA\SchoolManager\Db\HueRoundMapper;
use OCA\SchoolManager\Db\HueSubmissionFileMapper;
use OCA\SchoolManager\Db\HueSubmissionMapper;
use OCA\SchoolManager\Db\ObservationMapper;
use OCA\SchoolManager\Db\ObservationScoreMapper;
use OCA\SchoolManager\Db\ParticipationEntryMapper;
use OCA\SchoolManager\Db\StudentMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use RuntimeException;

/**
 * DSGVO-Auskunftsexport pro Schüler sowie endgültiges Löschen eines Schülers
 * oder Bereinigen eines abgeschlossenen Schuljahres (nur Admins).
 */
class StudentPrivacyService {
	public function __construct(
		private readonly IDBConnection $db,
		private readonly StudentMapper $studentMapper,
		private readonly CourseMapper $courseMapper,
		private readonly CourseStudentMapper $courseStudentMapper,
		private readonly CourseTeacherMapper $courseTeacherMapper,
		private readonly CourseGradeTypeMapper $courseGradeTypeMapper,
		private readonly HueRoundMapper $roundMapper,
		private readonly HueSubmissionMapper $submissionMapper,
		private readonly HueSubmissionFileMapper $submissionFileMapper,
		private readonly HueEventMapper $eventMapper,
		private readonly ParticipationEntryMapper $participationEntryMapper,
		private readonly AssessmentMapper $assessmentMapper,
		private readonly AssessmentFileMapper $assessmentFileMapper,
		private readonly AssessmentResultMapper $assessmentResultMapper,
		private readonly AssessmentReturnMapper $assessmentReturnMapper,
		private readonly ObservationMapper $observationMapper,
		private readonly ObservationScoreMapper $observationScoreMapper,
		private readonly EarlyWarningMapper $earlyWarningMapper,
		private readonly CourseFinalGradeMapper $courseFinalGradeMapper,
		private readonly GradeSnapshotMapper $gradeSnapshotMapper,
		private readonly GradeSnapshotEntryMapper $gradeSnapshotEntryMapper,
		private readonly GradeAuditLogMapper $gradeAuditLogMapper,
		private readonly HueFileService $fileService,
	) {
	}

	/**
	 * Vollständiger Auskunftsexport (Art. 15 DSGVO) zu einem Schüler.
	 *
	 * @return array<string, mixed>
	 */
	public function exportStudentData(int $studentId): array {
		$student = $this->studentMapper->findById($studentId);
		if ($student === null) {
			throw new RuntimeException('Schüler nicht gefunden.');
		}

		$keys = [$student->getStudentKey()];
		$ncUid = (string)$student->getNcUid();
		if ($ncUid !== '' && $ncUid !== $student->getStudentKey()) {
			$keys[] = $ncUid;
		}

		$courseIds = [];
		foreach ($keys as $key) {
			foreach ($this->courseStudentMapper->findCourseIdsByStudentUid($key) as $cid) {
				$courseIds[$cid] = true;
			}
		}
		$courses = array_map(
			static fn(Course $c): array => $c->toArray(),
			$this->courseMapper->findByIds(array_keys($courseIds)),
		);

		$auditLogs = array_map(static function ($log): array {
			return [
				'id' => $log->getId(),
				'courseId' => $log->getCourseId(),
				'entityType' => $log->getEntityType(),
				'entityId' => $log->getEntityId(),
				'studentUid' => $log->getStudentUid(),
				'actorUid' => $log->getActorUid(),
				'action' => $log->getAction(),
				'oldValue' => $log->getOldValue() !== null ? json_decode($log->getOldValue(), true) : null,
				'newValue' => $log->getNewValue() !== null ? json_decode($log->getNewValue(), true) : null,
				'createdAt' => $log->getCreatedAt(),
			];
		}, $this->gradeAuditLogMapper->findByStudentUids($keys, 1000));

		return [
			'exportedAt' => gmdate('c'),
			'student' => $student->toArray(),
			'keys' => $keys,
			'courses' => $courses,
			'homeworkSubmissions' => $this->fetchRowsByKeys('sm_hue_submissions', $keys),
			'homeworkEvents' => $this->fetchRowsByKeys('sm_hue_events', $keys),
			'participation' => $this->fetchRowsByKeys('sm_participation_entries', $keys),
			'assessmentResults' => $this->fetchRowsByKeys('sm_assessment_results', $keys),
			'assessmentReturns' => $this->fetchRowsByKeys('sm_assessment_returns', $keys),
			'observationScores' => $this->fetchRowsByKeys('sm_observation_scores', $keys),
			'earlyWarnings' => $this->fetchRowsByKeys('sm_early_warnings', $keys),
			'finalGrades' => $this->fetchRowsByKeys('sm_course_final_grades', $keys),
			'gradeSnapshots' => $this->fetchRowsByKeys('sm_grade_snapshot_entries', $keys),
			'gradeAuditLog' => $auditLogs,
		];
	}

	/**
	 * Löscht alle Daten und Abgabe-Dateien eines Schülers endgültig.
	 *
	 * @return array{deletedFiles: int, deletedRows: int}
	 */
	public function purgeStudent(int $studentId): array {
		$student = $this->studentMapper->findById($studentId);
		if ($student === null) {
			throw new RuntimeException('Schüler nicht gefunden.');
		}

		$keys = [$student->getStudentKey()];
		$ncUid = (string)$student->getNcUid();
		if ($ncUid !== '' && $ncUid !== $student->getStudentKey()) {
			$keys[] = $ncUid;
		}

		$deletedFiles = 0;
		$submissions = $this->fetchRowsByKeys('sm_hue_submissions', $keys);
		foreach ($submissions as $subRow) {
			$subId = (int)$subRow['id'];
			foreach ($this->submissionFileMapper->findBySubmissionId($subId) as $file) {
				$this->fileService->deleteFile($file->getFilePath(), $file->getFileId());
				$deletedFiles++;
			}
			$this->submissionFileMapper->deleteBySubmissionId($subId);
			// HÜ-Ereignisse hängen an Runde + Schüler und werden unten über student_uid gelöscht.
			if (!empty($subRow['file_path'])) {
				$this->fileService->deleteFile((string)$subRow['file_path'], isset($subRow['file_id']) ? (int)$subRow['file_id'] : null);
				$deletedFiles++;
			}
		}

		$deletedRows = 0;
		$tables = [
			'sm_course_students',
			'sm_hue_submissions',
			'sm_hue_events',
			'sm_participation_entries',
			'sm_assessment_results',
			'sm_assessment_returns',
			'sm_observation_scores',
			'sm_early_warnings',
			'sm_course_final_grades',
			'sm_grade_snapshot_entries',
			'sm_grade_audit_log',
		];
		foreach ($tables as $table) {
			$deletedRows += $this->deleteRowsByKeys($table, $keys);
		}
		$this->studentMapper->delete($student);
		$deletedRows++;

		return [
			'deletedFiles' => $deletedFiles,
			'deletedRows' => $deletedRows,
		];
	}

	/**
	 * @return array<int, array{schoolYear: string, courseCount: int}>
	 */
	public function listSchoolYears(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('school_year')
			->selectAlias($qb->createFunction('COUNT(id)'), 'cnt')
			->from('sm_courses')
			->groupBy('school_year')
			->orderBy('school_year', 'DESC');

		$res = $qb->executeQuery();
		$rows = [];
		while ($row = $res->fetch()) {
			$rows[] = [
				'schoolYear' => (string)$row['school_year'],
				'courseCount' => (int)($row['cnt'] ?? 0),
			];
		}
		$res->closeCursor();
		return $rows;
	}

	/**
	 * Löscht alle Unterrichte (inkl. verknüpfter Daten und Dateien) eines Schuljahres.
	 *
	 * @return array{deletedCourses: int}
	 */
	public function purgeSchoolYear(string $schoolYear): array {
		$clean = trim($schoolYear);
		if ($clean === '') {
			throw new RuntimeException('Schuljahr erforderlich.');
		}

		$deletedCourses = 0;
		foreach ($this->courseMapper->findAll() as $course) {
			if ($course->getSchoolYear() !== $clean) {
				continue;
			}
			$this->purgeCourse($course);
			$deletedCourses++;
		}

		return ['deletedCourses' => $deletedCourses];
	}

	public function purgeCourse(Course $course): void {
		$courseId = $course->getId();
		foreach ($this->roundMapper->findByCourseIds([$courseId]) as $round) {
			foreach ($this->submissionMapper->findByRoundId($round->getId()) as $sub) {
				foreach ($this->submissionFileMapper->findBySubmissionId($sub->getId()) as $f) {
					$this->fileService->deleteFile($f->getFilePath(), $f->getFileId());
				}
				$this->submissionFileMapper->deleteBySubmissionId($sub->getId());
				$this->fileService->deleteFile($sub->getFilePath(), $sub->getFileId());
			}
			$this->fileService->deleteFile($round->getAngabeFilePath(), $round->getAngabeFileId());
			$this->fileService->deleteFile($round->getSolutionFilePath(), $round->getSolutionFileId());
			$this->submissionMapper->deleteByRoundId($round->getId());
			$this->eventMapper->deleteByRoundId($round->getId());
			$this->fileService->deleteRoundFiles($round->getId());
			$this->roundMapper->delete($round);
		}

		foreach ($this->assessmentMapper->findByCourseId($courseId) as $assessment) {
			foreach ($this->assessmentFileMapper->findByAssessmentId($assessment->getId()) as $file) {
				$this->fileService->deleteFile($file->getFilePath(), $file->getFileId());
			}
			$this->assessmentFileMapper->deleteByAssessmentId($assessment->getId());
			$this->assessmentResultMapper->deleteByAssessmentId($assessment->getId());
			$this->assessmentReturnMapper->deleteByAssessmentId($assessment->getId());
		}
		$this->assessmentMapper->deleteByCourseId($courseId);

		foreach ($this->observationMapper->findByCourseId($courseId) as $observation) {
			$this->observationScoreMapper->deleteByObservationId($observation->getId());
		}
		$this->observationMapper->deleteByCourseId($courseId);

		$this->participationEntryMapper->deleteByCourseId($courseId);
		$this->earlyWarningMapper->deleteByCourseId($courseId);
		$this->courseFinalGradeMapper->deleteByCourseId($courseId);
		$snapshotIds = array_map(
			static fn($s): int => $s->getId(),
			$this->gradeSnapshotMapper->findByCourseId($courseId),
		);
		$this->gradeSnapshotEntryMapper->deleteBySnapshotIds($snapshotIds);
		$this->gradeSnapshotMapper->deleteByCourseId($courseId);
		$this->courseGradeTypeMapper->deleteByCourseId($courseId);
		$this->gradeAuditLogMapper->deleteByCourseId($courseId);
		$this->courseTeacherMapper->deleteByCourseId($courseId);
		$this->courseStudentMapper->deleteByCourseId($courseId);
		$this->courseMapper->delete($course);
	}

	/**
	 * @param string[] $keys
	 * @return array<int, array<string, mixed>>
	 */
	private function fetchRowsByKeys(string $table, array $keys): array {
		if ($keys === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($table)
			->where($qb->expr()->in('student_uid', $qb->createNamedParameter($keys, IQueryBuilder::PARAM_STR_ARRAY)));
		$res = $qb->executeQuery();
		$rows = [];
		while ($row = $res->fetch()) {
			$rows[] = $row;
		}
		$res->closeCursor();
		return $rows;
	}

	/**
	 * @param string[] $keys
	 */
	private function deleteRowsByKeys(string $table, array $keys): int {
		if ($keys === []) {
			return 0;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete($table)
			->where($qb->expr()->in('student_uid', $qb->createNamedParameter($keys, IQueryBuilder::PARAM_STR_ARRAY)));
		return (int)$qb->executeStatement();
	}
}
