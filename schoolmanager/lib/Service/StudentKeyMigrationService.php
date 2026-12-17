<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Service;

use OCA\SchoolManager\Db\Student;
use OCA\SchoolManager\Db\StudentMapper;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Schüler werden entweder über ihre Nextcloud-UID oder – nach CSV-Import und
 * Verknüpfung – über "s:<id>" angesprochen. Beim Verknüpfen müssen vorhandene
 * Daten auf den neuen Schlüssel wechseln, sonst verliert der Schüler Kurse,
 * Abgaben und Noten.
 */
class StudentKeyMigrationService {
	use TTransactional;

	/**
	 * Alle Tabellen mit student_uid und die Spalten, die zusammen mit
	 * student_uid eindeutig sein müssen (null = keine Eindeutigkeit).
	 */
	private const TABLES = [
		'sm_course_students' => ['course_id'],
		'sm_hue_submissions' => ['round_id'],
		'sm_hue_events' => null,
		'sm_participation_entries' => ['course_id', 'week_number', 'year'],
		'sm_assessment_results' => ['assessment_id'],
		'sm_assessment_returns' => ['assessment_id'],
		'sm_observation_scores' => ['observation_id'],
		'sm_early_warnings' => null,
		'sm_course_final_grades' => ['course_id', 'semester'],
		'sm_grade_snapshot_entries' => ['snapshot_id'],
		'sm_grade_audit_log' => null,
	];

	public function __construct(
		private readonly IDBConnection $db,
		private readonly StudentMapper $studentMapper,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Links a student to a Nextcloud account and takes over the account's data.
	 */
	public function link(Student $student, string $ncUid): void {
		$this->atomic(function () use ($student, $ncUid): void {
			$student->setNcUid($ncUid);
			$this->studentMapper->update($student);
			$this->moveKey($ncUid, $student->getStudentKey());
		}, $this->db);
	}

	/**
	 * Moves data still stored under the Nextcloud UID of linked, active students.
	 * Idempotent; used after CSV imports and as repair step on app upgrades.
	 *
	 * @return array{students: int, conflicts: int}
	 */
	public function migrateLinkedStudents(): array {
		$legacyKeys = $this->findLegacyKeys();
		$students = 0;
		$conflicts = 0;

		if ($legacyKeys !== []) {
			foreach ($this->studentMapper->findAllActive() as $student) {
				$ncUid = (string)$student->getNcUid();
				if ($ncUid === '' || !isset($legacyKeys[$ncUid])) {
					continue;
				}
				$result = $this->atomic(
					fn (): array => $this->moveKey($ncUid, $student->getStudentKey()),
					$this->db
				);
				$conflicts += $result['conflicts'];
				if ($result['moved'] > 0) {
					$students++;
				}
			}
		}

		return ['students' => $students, 'conflicts' => $conflicts];
	}

	/**
	 * If both keys have a row for the same scope, the row of the new key wins and
	 * the old one stays untouched in the database (never delete grades or work).
	 * Only a duplicate course membership is removed, as it carries no other data.
	 *
	 * @return array{moved: int, conflicts: int}
	 */
	private function moveKey(string $from, string $to): array {
		$moved = 0;
		$conflicts = 0;

		foreach (self::TABLES as $table => $scope) {
			if ($scope === null) {
				$qb = $this->db->getQueryBuilder();
				$qb->update($table)
					->set('student_uid', $qb->createNamedParameter($to))
					->where($qb->expr()->eq('student_uid', $qb->createNamedParameter($from)));
				$moved += $qb->executeStatement();
				continue;
			}

			$occupied = $this->findRows($table, $scope, $to);
			foreach ($this->findRows($table, $scope, $from) as $scopeKey => $id) {
				$qb = $this->db->getQueryBuilder();
				if (!isset($occupied[$scopeKey])) {
					$qb->update($table)->set('student_uid', $qb->createNamedParameter($to));
				} elseif ($table === 'sm_course_students') {
					$qb->delete($table);
				} else {
					$conflicts++;
					$this->logger->warning('SchoolManager: Eintrag in {table} (ID {id}) nicht übernommen, unter dem neuen Schülerschlüssel gibt es bereits einen.', [
						'app' => 'schoolmanager',
						'table' => $table,
						'id' => $id,
					]);
					continue;
				}
				$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
				$moved += $qb->executeStatement();
			}
		}

		return ['moved' => $moved, 'conflicts' => $conflicts];
	}

	/**
	 * @param string[] $scope
	 * @return array<string, int> row id by scope values
	 */
	private function findRows(string $table, array $scope, string $studentUid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', ...$scope)
			->from($table)
			->where($qb->expr()->eq('student_uid', $qb->createNamedParameter($studentUid)));

		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			// Präfix verhindert, dass PHP reine Zahlen zu int-Schlüsseln macht.
			$rows['k' . implode('|', array_map(static fn (string $col): string => (string)$row[$col], $scope))] = (int)$row['id'];
		}
		$result->closeCursor();
		return $rows;
	}

	/**
	 * @return array<array-key, true> all student keys in use that are not "s:<id>"
	 */
	private function findLegacyKeys(): array {
		$keys = [];
		foreach (array_keys(self::TABLES) as $table) {
			$qb = $this->db->getQueryBuilder();
			$qb->selectDistinct('student_uid')->from($table);
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$key = (string)$row['student_uid'];
				if (StudentMapper::parseStudentId($key) === null) {
					$keys[$key] = true;
				}
			}
			$result->closeCursor();
		}
		return $keys;
	}
}
