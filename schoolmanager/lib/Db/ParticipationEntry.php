<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Weekly participation entry (+ / ~ / -), unique per course + student + ISO week.
 *
 * @method int getCourseId()
 * @method void setCourseId(int $courseId)
 * @method string getStudentUid()
 * @method void setStudentUid(string $studentUid)
 * @method string getEntryDate()
 * @method void setEntryDate(string $entryDate)
 * @method int getWeekNumber()
 * @method void setWeekNumber(int $weekNumber)
 * @method int getYear()
 * @method void setYear(int $year)
 * @method string getValue()
 * @method string|null getComment()
 * @method void setComment(?string $comment)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class ParticipationEntry extends Entity {
	public const VALUE_PLUS = 'plus';
	public const VALUE_TILDE = 'tilde';
	public const VALUE_MINUS = 'minus';

	protected int $courseId = 0;
	protected string $studentUid = '';
	protected string $entryDate = '';
	protected int $weekNumber = 0;
	protected int $year = 0;
	protected string $value = self::VALUE_PLUS;
	protected ?string $comment = null;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('courseId', 'integer');
		$this->addType('weekNumber', 'integer');
		$this->addType('year', 'integer');
		$this->addType('createdAt', 'integer');
	}

	/**
	 * Entity::setter() skips change-marking when the new value equals the
	 * current property value. The `value` column is NOT NULL without a
	 * database default and QBMapper::insert() only persists updated fields,
	 * so a 'plus' entry (the entity default) would otherwise be dropped from
	 * the INSERT statement. Force-marking the field keeps inserts reliable.
	 */
	public function setValue(string $value): void {
		$this->setter('value', [$value]);
		$this->markFieldUpdated('value');
	}

	public function toArray(): array {
		return [
			'id' => $this->getId(),
			'courseId' => $this->getCourseId(),
			'studentUid' => $this->getStudentUid(),
			'entryDate' => $this->getEntryDate(),
			'weekNumber' => $this->getWeekNumber(),
			'year' => $this->getYear(),
			'value' => $this->getValue(),
			'comment' => $this->getComment(),
			'createdAt' => $this->getCreatedAt(),
		];
	}
}
