<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Point-based participation check (Mitarbeitsbeobachtung: Tafelübung, Stationenarbeit …).
 *
 * @method int getCourseId()
 * @method void setCourseId(int $courseId)
 * @method string getTitle()
 * @method void setTitle(string $title)
 * @method string getDate()
 * @method void setDate(string $date)
 * @method float getMaxPoints()
 * @method void setMaxPoints(float $maxPoints)
 * @method string|null getDescription()
 * @method void setDescription(?string $description)
 * @method string|null getNote()
 * @method void setNote(?string $note)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class Observation extends Entity {
	protected int $courseId = 0;
	protected string $title = '';
	protected string $date = '';
	protected float $maxPoints = 0.0;
	protected ?string $description = null;
	protected ?string $note = null;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('courseId', 'integer');
		$this->addType('maxPoints', 'float');
		$this->addType('createdAt', 'integer');
	}

	public function toArray(): array {
		return [
			'id' => $this->getId(),
			'courseId' => $this->getCourseId(),
			'title' => $this->getTitle(),
			'date' => $this->getDate(),
			'maxPoints' => $this->getMaxPoints(),
			'description' => $this->getDescription(),
			'note' => $this->getNote(),
			'createdAt' => $this->getCreatedAt(),
		];
	}
}
