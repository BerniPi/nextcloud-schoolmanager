<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<AssessmentReturn>
 */
class AssessmentReturnMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'sm_assessment_returns', AssessmentReturn::class);
	}

	/**
	 * @return AssessmentReturn[]
	 */
	public function findByAssessmentId(int $assessmentId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('assessment_id', $qb->createNamedParameter($assessmentId, IQueryBuilder::PARAM_INT)))
			->orderBy('student_uid', 'ASC');

		return $this->findEntities($qb);
	}

	public function findByAssessmentStudent(int $assessmentId, string $studentUid): ?AssessmentReturn {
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
