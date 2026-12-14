<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<EarlyWarning>
 */
class EarlyWarningMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'sm_early_warnings', EarlyWarning::class);
	}

	public function findById(int $id): ?EarlyWarning {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));

		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException $e) {
			return null;
		}
	}

	/**
	 * @return EarlyWarning[]
	 */
	public function findByCourseId(int $courseId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->orderBy('issued_date', 'DESC')
			->addOrderBy('id', 'DESC');

		return $this->findEntities($qb);
	}

	public function countActiveByCourseStudent(int $courseId, string $studentUid): int {
		// selectAlias() instead of select($expr, 'cnt'): select() would quote
		// the second argument as a plain column reference (`cnt`).
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->createFunction('COUNT(*)'), 'cnt')
			->from($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('student_uid', $qb->createNamedParameter($studentUid)))
			->andWhere($qb->expr()->eq('is_signed', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('status', $qb->createNamedParameter(EarlyWarning::STATUS_RESOLVED)));

		$result = $qb->executeQuery();
		$row = $result->fetch() ?: [];
		$result->closeCursor();
		return (int)($row['cnt'] ?? 0);
	}

	public function deleteByCourseId(int $courseId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
