<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Zwischennote / Schulnachricht (Snapshot mit Stichtag je Unterricht).
 *
 * @method int getCourseId()
 * @method void setCourseId(int $courseId)
 * @method string getTitle()
 * @method void setTitle(string $title)
 * @method string getCutoffDate()
 * @method void setCutoffDate(string $cutoffDate)
 * @method int getVisibleToStudents()
 * @method void setVisibleToStudents(int $visibleToStudents)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $createdBy)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class GradeSnapshot extends Entity {
	protected $courseId = 0;
	protected $title = '';
	protected $cutoffDate = '';
	protected $visibleToStudents = 0;
	protected $createdBy = '';
	protected $createdAt = 0;

	public function __construct() {
		$this->addType('courseId', 'integer');
		$this->addType('visibleToStudents', 'integer');
		$this->addType('createdAt', 'integer');
	}

	public function isVisibleToStudents(): bool {
		return (int)$this->getVisibleToStudents() === 1;
	}

	public function toArray(): array {
		return [
			'id' => $this->getId(),
			'courseId' => $this->getCourseId(),
			'title' => $this->getTitle(),
			'cutoffDate' => $this->getCutoffDate(),
			'visibleToStudents' => $this->isVisibleToStudents(),
			'createdBy' => $this->getCreatedBy(),
			'createdAt' => $this->getCreatedAt(),
		];
	}
}
