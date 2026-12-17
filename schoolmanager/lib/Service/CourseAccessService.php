<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Service;

use OCA\SchoolManager\Db\Course;
use OCA\SchoolManager\Db\CourseMapper;
use OCA\SchoolManager\Db\CourseTeacherMapper;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;

/**
 * Zentrale Zugriffs- und Teamteaching-Prüfung für Unterrichte (Besitzer + Co-Lehrkräfte).
 */
class CourseAccessService {
	public function __construct(
		private readonly CourseMapper $courseMapper,
		private readonly CourseTeacherMapper $courseTeacherMapper,
		private readonly RoleService $roleService,
		private readonly IGroupManager $groupManager,
	) {
	}

	public function isOwner(Course $course, string $uid): bool {
		return $uid !== '' && $course->getTeacherUid() === $uid;
	}

	public function canTeachCourse(Course $course, string $uid): bool {
		if ($uid === '') {
			return false;
		}
		if ($course->getTeacherUid() === $uid) {
			return true;
		}
		return $this->courseTeacherMapper->isTeacherOfCourse($course->getId(), $uid);
	}

	/**
	 * Alle Unterrichte, die eine Lehrkraft leitet oder als Co-Lehrkraft begleitet.
	 *
	 * @return Course[]
	 */
	public function findCoursesForTeacher(string $uid): array {
		$owned = $this->courseMapper->findByTeacher($uid);
		$coIds = $this->courseTeacherMapper->findCourseIdsByTeacherUid($uid);
		if ($coIds === []) {
			return $owned;
		}

		$byId = [];
		foreach ($owned as $course) {
			$byId[$course->getId()] = $course;
		}
		foreach ($this->courseMapper->findByIds($coIds) as $course) {
			if (!isset($byId[$course->getId()])) {
				$byId[$course->getId()] = $course;
			}
		}

		$list = array_values($byId);
		usort($list, static function (Course $a, Course $b): int {
			$cmp = strnatcasecmp($a->getGroupId(), $b->getGroupId());
			return $cmp !== 0 ? $cmp : strnatcasecmp($a->getSubject(), $b->getSubject());
		});
		return $list;
	}

	/**
	 * @return string[]
	 */
	public function getCoTeacherUids(int $courseId): array {
		return $this->courseTeacherMapper->findTeacherUidsByCourseId($courseId);
	}

	/**
	 * Alle aktiven Lehrkräfte (Mitglieder der Lehrergruppe + Admins), sortiert nach Name.
	 *
	 * @return array<int, array{uid: string, displayName: string}>
	 */
	public function listAllTeachers(): array {
		$groupIds = array_unique(['admin', $this->roleService->getTeacherGroup()]);
		$byUid = [];
		foreach ($groupIds as $gid) {
			$group = $this->groupManager->get($gid);
			if (!$group instanceof IGroup) {
				continue;
			}
			foreach ($group->getUsers() as $user) {
				if (!$user instanceof IUser || !$user->isEnabled()) {
					continue;
				}
				$uid = $user->getUID();
				$byUid[$uid] = [
					'uid' => $uid,
					'displayName' => $user->getDisplayName() !== '' ? $user->getDisplayName() : $uid,
				];
			}
		}

		$list = array_values($byUid);
		usort($list, static fn(array $a, array $b): int => strnatcasecmp($a['displayName'], $b['displayName']));
		return $list;
	}
}
