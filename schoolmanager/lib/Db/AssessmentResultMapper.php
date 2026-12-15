<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<AssessmentResult>
 */
class AssessmentResultMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'sm_assessment_results', AssessmentResult::class);
	}

	/**
	 * @return AssessmentResult[]
	 */
	public function findByAssessmentId(int $assessmentId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('assessment_id', $qb->createNamedParameter($assessmentId, IQueryBuilder::PARAM_INT)))
			->orderBy('student_uid', 'ASC');

		return $this->findEntities($qb);
	}

	/**
	 * Results of all assessments of a course for one student (for grade evaluation).
	 *
	 * @param int[] $assessmentIds
	 * @return array<int, array{assessmentId: int, type: string, grade: int|null, points: float|null, isAbsent: int}>
	 */
	public function findGradedByCourseStudent(string $studentUid, array $assessmentIds): array {
		if ($assessmentIds === []) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('r.assessment_id', 'a.type', 'r.grade', 'r.points', 'r.is_absent')
			->from($this->getTableName(), 'r')
			->join('r', 'sm_assessments', 'a', $qb->expr()->eq('r.assessment_id', 'a.id'))
			->where($qb->expr()->eq('r.student_uid', $qb->createNamedParameter($studentUid)))
			->andWhere($qb->expr()->in('a.id', $qb->createNamedParameter($assessmentIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($qb->expr()->eq('a.is_counted', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));

		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = [
				'assessmentId' => (int)$row['assessment_id'],
				'type' => (string)$row['type'],
				'grade' => $row['grade'] !== null ? (int)$row['grade'] : null,
				'points' => $row['points'] !== null ? (float)$row['points'] : null,
				'isAbsent' => (int)$row['is_absent'],
			];
		}
		$result->closeCursor();
		return $rows;
	}

	public function findByAssessmentStudent(int $assessmentId, string $studentUid): ?AssessmentResult {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('assessment_id', $qb->createNamedParameter($assessmentId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('student_uid', $qb->createNamedParameter($studentUid)))
			->setMaxResults(1);

		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException $e) {
			return null;
		}
	}

	public function deleteByAssessmentId(int $assessmentId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('assessment_id', $qb->createNamedParameter($assessmentId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
