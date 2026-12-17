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
	 * @param int[] $roundIds
	 * @return HueSubmission[]
	 */
	public function findByRoundIds(array $roundIds): array {
		if ($roundIds === []) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->in('round_id', $qb->createNamedParameter($roundIds, IQueryBuilder::PARAM_INT_ARRAY)));

		return $this->findEntities($qb);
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
	 * @return array<int, array{studentUid: string, roundId: int, title: string, dueDate: string, grade: float, maxPoints: float, isReturned: bool}>
	 */
	public function findGradedByCourseId(int $courseId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('s.student_uid', 's.round_id', 's.grade', 's.returned_at', 'r.title', 'r.due_date', 'r.max_points')
			->from($this->getTableName(), 's')
			->join('s', 'sm_hue_rounds', 'r', $qb->expr()->eq('s.round_id', 'r.id'))
			->where($qb->expr()->eq('r.course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('s.grade'))
			->orderBy('r.due_date', 'ASC')
			->addOrderBy('r.id', 'ASC');

		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$maxPoints = (float)$row['max_points'];
			if ($maxPoints <= 0) {
				continue;
			}
			$rows[] = [
				'studentUid' => (string)$row['student_uid'],
				'roundId' => (int)$row['round_id'],
				'title' => (string)$row['title'],
				'dueDate' => (string)$row['due_date'],
				'grade' => (float)$row['grade'],
				'maxPoints' => $maxPoints,
				'isReturned' => $row['returned_at'] !== null,
			];
		}
		$result->closeCursor();
		return $rows;
	}

	/**
	 * Homework of one student that was returned (only returned reviews are
	 * visible to students). Rounds without points have maxPoints 0.
	 *
	 * @return array<int, array{roundId: int, title: string, dueDate: string, points: float|null, maxPoints: float, comment: string|null}>
	 */
	public function findReturnedByCourseAndStudent(int $courseId, string $studentUid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('s.round_id', 's.grade', 's.comment', 'r.title', 'r.due_date', 'r.max_points')
			->from($this->getTableName(), 's')
			->join('s', 'sm_hue_rounds', 'r', $qb->expr()->eq('s.round_id', 'r.id'))
			->where($qb->expr()->eq('r.course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('s.student_uid', $qb->createNamedParameter($studentUid)))
			->andWhere($qb->expr()->isNotNull('s.returned_at'))
			->orderBy('r.due_date', 'ASC')
			->addOrderBy('r.id', 'ASC');

		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = [
				'roundId' => (int)$row['round_id'],
				'title' => (string)$row['title'],
				'dueDate' => (string)$row['due_date'],
				'points' => $row['grade'] !== null ? (float)$row['grade'] : null,
				'maxPoints' => (float)$row['max_points'],
				'comment' => $row['comment'] !== null ? (string)$row['comment'] : null,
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
