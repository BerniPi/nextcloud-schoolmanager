<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<Student>
 */
class StudentMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'sm_students', Student::class);
	}

	public static function studentKey(int $id): string {
		return 's:' . $id;
	}

	public static function parseStudentId(string $key): ?int {
		if (!str_starts_with($key, 's:')) {
			return null;
		}
		$raw = substr($key, 2);
		if ($raw === '' || !ctype_digit($raw)) {
			return null;
		}
		return (int)$raw;
	}

	public function findById(int $id): ?Student {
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
	 * @param int[] $ids
	 * @return Student[]
	 */
	public function findByIds(array $ids): array {
		if ($ids === []) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));

		return $this->findEntities($qb);
	}

	public function findByEmail(string $email): ?Student {
		$normalized = strtolower(trim($email));
		if ($normalized === '') {
			return null;
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('email', $qb->createNamedParameter($normalized)));

		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function findBySchkz(string $schkz): ?Student {
		$trimmed = trim($schkz);
		if ($trimmed === '') {
			return null;
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('schkz', $qb->createNamedParameter($trimmed)));

		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function findByNcUid(string $ncUid): ?Student {
		$trimmed = trim($ncUid);
		if ($trimmed === '') {
			return null;
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('nc_uid', $qb->createNamedParameter($trimmed)));

		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * @return Student[]
	 */
	public function findAllActive(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('is_active', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->orderBy('class_name', 'ASC')
			->addOrderBy('last_name', 'ASC')
			->addOrderBy('first_name', 'ASC');

		return $this->findEntities($qb);
	}
}
