<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A Schularbeit, Test, Wiederholung or Mündliche Prüfung (assessment) in a course,
 * with its grading scale (JSON).
 *
 * @method int getCourseId()
 * @method void setCourseId(int $courseId)
 * @method string getTitle()
 * @method void setTitle(string $title)
 * @method string getType()
 * @method string getDate()
 * @method void setDate(string $date)
 * @method float getMaxPoints()
 * @method void setMaxPoints(float $maxPoints)
 * @method string getGradingScale()
 * @method void setGradingScale(string $gradingScale)
 * @method int getIsCounted()
 * @method void setIsCounted(int $isCounted)
 * @method string|null getNote()
 * @method void setNote(?string $note)
 * @method int|null getRepeatOfId()
 * @method void setRepeatOfId(?int $repeatOfId)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class Assessment extends Entity {
	public const TYPE_SCHULARBEIT = 'schularbeit';
	public const TYPE_TEST = 'test';
	public const TYPE_WIEDERHOLUNG = 'wiederholung';
	public const TYPE_MUENDLICH = 'muendlich';

	protected int $courseId = 0;
	protected string $title = '';
	protected string $type = self::TYPE_SCHULARBEIT;
	protected string $date = '';
	protected float $maxPoints = 0.0;
	protected string $gradingScale = '';
	protected int $isCounted = 1;
	protected ?string $note = null;
	protected ?int $repeatOfId = null;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('courseId', 'integer');
		$this->addType('maxPoints', 'float');
		$this->addType('isCounted', 'integer');
		$this->addType('repeatOfId', 'integer');
		$this->addType('createdAt', 'integer');
	}

	/**
	 * Entity::setter() skips change-marking when the new value equals the
	 * current property value. The `type` column is NOT NULL without a database
	 * default and QBMapper::insert() only persists updated fields, so a
	 * Schularbeit (the entity default) would otherwise be dropped from the
	 * INSERT statement. Force-marking the field keeps inserts reliable.
	 */
	public function setType(string $type): void {
		$this->setter('type', [$type]);
		$this->markFieldUpdated('type');
	}

	public function isCounted(): bool {
		return $this->getIsCounted() === 1;
	}

	/**
	 * Entries carry `minPoints` as well if the scale is defined by points.
	 *
	 * @return array<int, array{grade: int, minPercent: float, minPoints?: float}>
	 */
	public function getScaleThresholds(): array {
		$decoded = json_decode($this->getGradingScale(), true);
		return is_array($decoded) ? $decoded : [];
	}

	public function toArray(): array {
		return [
			'id' => $this->getId(),
			'courseId' => $this->getCourseId(),
			'title' => $this->getTitle(),
			'type' => $this->getType(),
			'date' => $this->getDate(),
			'maxPoints' => $this->getMaxPoints(),
			'gradingScale' => $this->getScaleThresholds(),
			'isCounted' => $this->isCounted(),
			'note' => $this->getNote(),
			'repeatOfId' => $this->getRepeatOfId(),
			'createdAt' => $this->getCreatedAt(),
		];
	}
}
