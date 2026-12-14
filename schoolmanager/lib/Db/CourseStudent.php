<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getCourseId()
 * @method void setCourseId(int $courseId)
 * @method string getStudentUid()
 * @method void setStudentUid(string $studentUid)
 */
class CourseStudent extends Entity {
	protected int $courseId = 0;
	protected string $studentUid = '';

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('courseId', 'integer');
	}
}
