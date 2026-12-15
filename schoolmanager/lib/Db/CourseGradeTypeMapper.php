<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<CourseGradeType>
 */
class CourseGradeTypeMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'sm_course_grade_types', CourseGradeType::class);
	}

	/**
	 * @return CourseGradeType[]
	 */
	public function findByCourseId(int $courseId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');

		return $this->findEntities($qb);
	}

	/**
	 * @return array<string, string> typeKey => label
	 */
	public function findKeyLabelMap(int $courseId): array {
		$map = [];
		foreach ($this->findByCourseId($courseId) as $row) {
			$map[$row->getTypeKey()] = $row->getLabel();
		}
		return $map;
	}

	/**
	 * JSON-taugliche Zeilen für die Kurs-Antworten.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function toArrayRows(int $courseId): array {
		$rows = [];
		foreach ($this->findByCourseId($courseId) as $row) {
			$rows[] = [
				'typeKey' => $row->getTypeKey(),
				'label' => $row->getLabel(),
				'weight' => $row->getWeight(),
			];
		}
		return $rows;
	}

	/**
	 * Ersetzt die eigenen Notenarten eines Kurses vollständig (Snapshot der
	 * gewählten Lehrkraft-Vorlagen).
	 *
	 * @param array<int, array{typeKey: string, label: string, weight: float}> $rows
	 */
	public function replaceForCourse(int $courseId, array $rows): void {
		$this->deleteByCourseId($courseId);
		$createdAt = (int)(microtime(true) * 1000);
		foreach ($rows as $row) {
			$entity = new CourseGradeType();
			$entity->setCourseId($courseId);
			$entity->setTypeKey($row['typeKey']);
			$entity->setLabel($row['label']);
			$entity->setWeight($row['weight']);
			$entity->setCreatedAt($createdAt);
			$this->insert($entity);
		}
	}

	/**
	 * Gleicht die Zuweisungen eines Kurses ab, ohne bestehende Snapshots zu
	 * verändern: Zeilen mit Key in $keepKeys bleiben (inkl. Gewichtung), alle
	 * anderen werden gelöscht, $newRows werden ergänzt.
	 *
	 * @param string[] $keepKeys
	 * @param array<int, array{typeKey: string, label: string, weight: float}> $newRows
	 */
	public function syncForCourse(int $courseId, array $keepKeys, array $newRows): void {
		$keep = array_flip($keepKeys);
		foreach ($this->findByCourseId($courseId) as $existing) {
			if (!isset($keep[$existing->getTypeKey()])) {
				$this->delete($existing);
			}
		}
		$createdAt = (int)(microtime(true) * 1000);
		foreach ($newRows as $row) {
			if (isset($keep[$row['typeKey']])) {
				continue;
			}
			$entity = new CourseGradeType();
			$entity->setCourseId($courseId);
			$entity->setTypeKey($row['typeKey']);
			$entity->setLabel($row['label']);
			$entity->setWeight($row['weight']);
			$entity->setCreatedAt($createdAt);
			$this->insert($entity);
		}
	}

	public function updateWeight(int $courseId, string $typeKey, float $weight): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			// NC kennt kein PARAM_FLOAT; PARAM_STR + Numeric Affinity der Spalte.
			->set('weight', $qb->createNamedParameter($weight, IQueryBuilder::PARAM_STR))
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('type_key', $qb->createNamedParameter($typeKey)));
		$qb->executeStatement();
	}

	public function deleteByCourseId(int $courseId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}