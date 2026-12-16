<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<AssessmentFile>
 */
class AssessmentFileMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'sm_assessment_files', AssessmentFile::class);
	}

	public function findById(int $id): ?AssessmentFile {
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
	 * @return AssessmentFile[]
	 */
	public function findByAssessmentId(int $assessmentId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('assessment_id', $qb->createNamedParameter($assessmentId, IQueryBuilder::PARAM_INT)))
			->orderBy('uploaded_at', 'ASC')
			->addOrderBy('id', 'ASC');

		return $this->findEntities($qb);
	}

	public function deleteByAssessmentId(int $assessmentId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('assessment_id', $qb->createNamedParameter($assessmentId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
