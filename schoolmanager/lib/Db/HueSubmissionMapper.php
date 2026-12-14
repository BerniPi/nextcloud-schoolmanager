<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<HueSubmission>
 */
class HueSubmissionMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'sm_hue_submissions', HueSubmission::class);
	}

	public function findById(int $id): ?HueSubmission {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));

		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * @return HueSubmission[]
	 */
	public function findByRoundId(int $roundId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('round_id', $qb->createNamedParameter($roundId, IQueryBuilder::PARAM_INT)));

		return $this->findEntities($qb);
	}

	public function findByRoundAndStudent(int $roundId, string $studentUid): ?HueSubmission {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('round_id', $qb->createNamedParameter($roundId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('student_uid', $qb->createNamedParameter($studentUid)));

		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Graded submissions of all rounds of a course (for the grade suggestion).
	 *
	 * @return array<int, array{studentUid: string, grade: int, maxPoints: int}>
	 */
	public function findGradedByCourseId(int $courseId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('s.student_uid', 's.grade', 'r.max_points')
			->from($this->getTableName(), 's')
			->join('s', 'sm_hue_rounds', 'r', $qb->expr()->eq('s.round_id', 'r.id'))
			->where($qb->expr()->eq('r.course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('s.grade'));

		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$maxPoints = (int)$row['max_points'];
			if ($maxPoints <= 0) {
				continue;
			}
			$rows[] = [
				'studentUid' => (string)$row['student_uid'],
				'grade' => (int)$row['grade'],
				'maxPoints' => $maxPoints,
			];
		}
		$result->closeCursor();
		return $rows;
	}

	public function deleteByRoundId(int $roundId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('round_id', $qb->createNamedParameter($roundId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
