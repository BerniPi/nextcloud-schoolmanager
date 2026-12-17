<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<GradeSnapshotEntry>
 */
class GradeSnapshotEntryMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'sm_grade_snapshot_entries', GradeSnapshotEntry::class);
	}

	/**
	 * @return GradeSnapshotEntry[]
	 */
	public function findBySnapshotId(int $snapshotId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias('*', 'e')
			->from($this->getTableName(), 'e')
			->where($qb->expr()->eq('e.snapshot_id', $qb->createNamedParameter($snapshotId, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}

	public function findBySnapshotAndStudent(int $snapshotId, string $studentUid): ?GradeSnapshotEntry {
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias('*', 'e')
			->from($this->getTableName(), 'e')
			->where($qb->expr()->eq('e.snapshot_id', $qb->createNamedParameter($snapshotId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('e.student_uid', $qb->createNamedParameter($studentUid)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * @param int[] $snapshotIds
	 * @return GradeSnapshotEntry[]
	 */
	public function findByStudentAndSnapshots(string $studentUid, array $snapshotIds): array {
		if ($snapshotIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias('*', 'e')
			->from($this->getTableName(), 'e')
			->where($qb->expr()->eq('e.student_uid', $qb->createNamedParameter($studentUid)))
			->andWhere($qb->expr()->in('e.snapshot_id', $qb->createNamedParameter($snapshotIds, IQueryBuilder::PARAM_INT_ARRAY)));
		return $this->findEntities($qb);
	}

	public function deleteBySnapshotId(int $snapshotId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('snapshot_id', $qb->createNamedParameter($snapshotId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * @param int[] $snapshotIds
	 */
	public function deleteBySnapshotIds(array $snapshotIds): void {
		if ($snapshotIds === []) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->in('snapshot_id', $qb->createNamedParameter($snapshotIds, IQueryBuilder::PARAM_INT_ARRAY)));
		$qb->executeStatement();
	}
}
