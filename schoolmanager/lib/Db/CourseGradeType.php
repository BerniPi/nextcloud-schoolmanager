<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Eine dem Kurs zugewiesene eigene Notenart (Snapshot einer Lehrkraft-Vorlage:
 * freies Label + eigene Gewichtung in Prozent).
 *
 * @method int getId()
 * @method void setId(int $id)
 * @method int getCourseId()
 * @method void setCourseId(int $courseId)
 * @method string getTypeKey()
 * @method void setTypeKey(string $typeKey)
 * @method string getLabel()
 * @method void setLabel(string $label)
 * @method float getWeight()
 * @method void setWeight(float $weight)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class CourseGradeType extends Entity {
	protected int $courseId = 0;
	protected string $typeKey = '';
	protected string $label = '';
	protected float $weight = 10.0;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('courseId', 'integer');
		$this->addType('weight', 'float');
		$this->addType('createdAt', 'integer');
	}
}