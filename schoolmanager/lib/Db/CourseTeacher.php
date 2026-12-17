<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Co-Lehrkraft eines Unterrichts (Teamteaching, Vertretung).
 *
 * @method int getCourseId()
 * @method void setCourseId(int $courseId)
 * @method string getTeacherUid()
 * @method void setTeacherUid(string $teacherUid)
 * @method string getRole()
 * @method void setRole(string $role)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class CourseTeacher extends Entity {
	public const ROLE_CO_TEACHER = 'co_teacher';

	protected int $courseId = 0;
	protected string $teacherUid = '';
	protected string $role = self::ROLE_CO_TEACHER;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('courseId', 'integer');
		$this->addType('createdAt', 'integer');
	}
}
