<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<GradeSnapshot>
 */
class GradeSnapshotMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'sm_grade_snapshots', GradeSnapshot::class);
	}

	public function findById(int $id): ?GradeSnapshot {
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias('*', 's')
			->from($this->getTableName(), 's')
			->where($qb->expr()->eq('s.id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * @return GradeSnapshot[]
	 */
	public function findByCourseId(int $courseId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias('*', 's')
			->from($this->getTableName(), 's')
			->where($qb->expr()->eq('s.course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->orderBy('s.cutoff_date', 'DESC')
			->addOrderBy('s.id', 'DESC');
		return $this->findEntities($qb);
	}

	/**
	 * @param int[] $courseIds
	 * @return GradeSnapshot[]
	 */
	public function findVisibleByCourseIds(array $courseIds): array {
		if ($courseIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias('*', 's')
			->from($this->getTableName(), 's')
			->where($qb->expr()->in('s.course_id', $qb->createNamedParameter($courseIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($qb->expr()->eq('s.visible_to_students', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->orderBy('s.cutoff_date', 'DESC')
			->addOrderBy('s.id', 'DESC');
		return $this->findEntities($qb);
	}

	public function deleteByCourseId(int $courseId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
