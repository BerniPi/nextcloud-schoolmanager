<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Einzelner Schülereintrag einer Zwischennote / Schulnachricht.
 *
 * @method int getSnapshotId()
 * @method void setSnapshotId(int $snapshotId)
 * @method string getStudentUid()
 * @method void setStudentUid(string $studentUid)
 * @method int|null getSuggestedGrade()
 * @method void setSuggestedGrade(?int $suggestedGrade)
 * @method string|null getSuggestedDecimal()
 * @method void setSuggestedDecimal(?string $suggestedDecimal)
 * @method int|null getGrade()
 * @method void setGrade(?int $grade)
 * @method string|null getNote()
 * @method void setNote(?string $note)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class GradeSnapshotEntry extends Entity {
	protected $snapshotId = 0;
	protected $studentUid = '';
	protected $suggestedGrade = null;
	protected $suggestedDecimal = null;
	protected $grade = null;
	protected $note = null;
	protected $updatedAt = 0;

	public function __construct() {
		$this->addType('snapshotId', 'integer');
		$this->addType('suggestedGrade', 'integer');
		$this->addType('grade', 'integer');
		$this->addType('updatedAt', 'integer');
	}
}
