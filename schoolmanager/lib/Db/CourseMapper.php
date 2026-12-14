<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<Course>
 */
class CourseMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'sm_courses', Course::class);
	}

	public function findById(int $id): ?Course {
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
	 * @return Course[]
	 */
	public function findByTeacher(string $teacherUid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('teacher_uid', $qb->createNamedParameter($teacherUid)))
			->orderBy('group_id', 'ASC')
			->addOrderBy('subject', 'ASC');

		return $this->findEntities($qb);
	}

	/**
	 * @param string[] $groupIds
	 * @return Course[]
	 */
	public function findByGroupIds(array $groupIds): array {
		if ($groupIds === []) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->in('group_id', $qb->createNamedParameter($groupIds, IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('subject', 'ASC');

		return $this->findEntities($qb);
	}

	/**
	 * @param int[] $ids
	 * @return Course[]
	 */
	public function findByIds(array $ids): array {
		if ($ids === []) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('subject', 'ASC');

		return $this->findEntities($qb);
	}

	/**
	 * @return Course[]
	 */
	public function findAll(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->orderBy('group_id', 'ASC')
			->addOrderBy('subject', 'ASC');

		return $this->findEntities($qb);
	}
}
