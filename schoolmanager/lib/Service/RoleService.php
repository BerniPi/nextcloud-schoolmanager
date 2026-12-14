<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Service;

use OCA\SchoolManager\AppInfo\Application;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;

class RoleService {
	public const DEFAULT_TEACHER_GROUP = 'lehrer';

	public function __construct(
		private readonly IGroupManager $groupManager,
		private readonly IUserManager $userManager,
		private readonly IConfig $config,
	) {
	}

	public function getTeacherGroup(): string {
		$value = trim($this->config->getAppValue(Application::APP_ID, 'teacher_group', self::DEFAULT_TEACHER_GROUP));
		return $value !== '' ? $value : self::DEFAULT_TEACHER_GROUP;
	}

	public function isAdmin(string $uid): bool {
		$user = $this->userManager->get($uid);
		if ($user === null) {
			return false;
		}
		return $this->groupManager->isAdmin($user->getUID());
	}

	public function isTeacher(string $uid): bool {
		if ($this->isAdmin($uid)) {
			return true;
		}
		$user = $this->userManager->get($uid);
		if ($user === null) {
			return false;
		}
		return $this->groupManager->isInGroup($user->getUID(), $this->getTeacherGroup());
	}

	public function getRole(string $uid): string {
		return $this->isTeacher($uid) ? 'teacher' : 'student';
	}

	/**
	 * @return string[]
	 */
	public function getUserGroupIds(string $uid): array {
		$user = $this->userManager->get($uid);
		if ($user === null) {
			return [];
		}
		return $this->groupManager->getUserGroupIds($user);
	}

	public function getGroupDisplayName(string $groupId): string {
		$group = $this->groupManager->get($groupId);
		if ($group instanceof IGroup) {
			return $group->getDisplayName();
		}
		return $groupId;
	}

	public function groupExists(string $groupId): bool {
		return $this->groupManager->get($groupId) !== null;
	}

	/**
	 * Lists all Nextcloud groups suitable as class groups (excludes 'admin' and teacher group).
	 *
	 * @return array<int, array{id: string, displayName: string, studentCount: int}>
	 */
	public function getClassGroups(): array {
		$teacherGroup = $this->getTeacherGroup();
		$groups = $this->groupManager->search('');
		$result = [];

		foreach ($groups as $group) {
			$gid = $group->getGID();
			if ($gid === 'admin' || $gid === $teacherGroup) {
				continue;
			}
			$students = $this->getStudentsInGroup($gid);
			$result[] = [
				'id' => $gid,
				'displayName' => $group->getDisplayName(),
				'studentCount' => count($students),
			];
		}

		usort($result, static fn(array $a, array $b): int => strnatcasecmp($a['displayName'], $b['displayName']));
		return $result;
	}

	/**
	 * Lists all non-teacher, enabled users in a Nextcloud group, sorted by displayName.
	 *
	 * @return array<int, array{uid: string, displayName: string, email: string|null}>
	 */
	public function getStudentsInGroup(string $groupId): array {
		$group = $this->groupManager->get($groupId);
		if (!$group instanceof IGroup) {
			return [];
		}

		$users = $group->getUsers();
		$students = [];

		foreach ($users as $user) {
			if (!$user instanceof IUser || !$user->isEnabled()) {
				continue;
			}
			$uid = $user->getUID();
			if ($this->isTeacher($uid)) {
				continue;
			}
			$students[] = [
				'uid' => $uid,
				'displayName' => $user->getDisplayName() !== '' ? $user->getDisplayName() : $uid,
				'email' => $user->getEMailAddress(),
			];
		}

		usort($students, static fn(array $a, array $b): int => strnatcasecmp($a['displayName'], $b['displayName']));
		return $students;
	}

	/**
	 * Lists all Nextcloud class groups together with their non-teacher, enabled students.
	 *
	 * @return array<int, array{id: string, displayName: string, studentCount: int, students: array<int, array{uid: string, displayName: string, email: string|null}>}>
	 */
	public function getClassGroupsWithStudents(): array {
		$teacherGroup = $this->getTeacherGroup();
		$groups = $this->groupManager->search('');
		$result = [];

		foreach ($groups as $group) {
			$gid = $group->getGID();
			if ($gid === 'admin' || $gid === $teacherGroup) {
				continue;
			}
			$students = $this->getStudentsInGroup($gid);
			$result[] = [
				'id' => $gid,
				'displayName' => $group->getDisplayName(),
				'studentCount' => count($students),
				'students' => $students,
			];
		}

		usort($result, static fn(array $a, array $b): int => strnatcasecmp($a['displayName'], $b['displayName']));
		return $result;
	}

	/**
	 * Resolves student UIDs to display info, sorted by displayName.
	 *
	 * @param string[] $uids
	 * @return array<int, array{uid: string, displayName: string, email: string|null}>
	 */
	public function getStudentsByUids(array $uids): array {
		$students = [];
		foreach (array_unique($uids) as $uid) {
			$user = $this->userManager->get($uid);
			if (!$user instanceof IUser) {
				continue;
			}
			$students[] = [
				'uid' => $user->getUID(),
				'displayName' => $user->getDisplayName() !== '' ? $user->getDisplayName() : $user->getUID(),
				'email' => $user->getEMailAddress(),
			];
		}

		usort($students, static fn(array $a, array $b): int => strnatcasecmp($a['displayName'], $b['displayName']));
		return $students;
	}

	/**
	 * Filters an array of UIDs to existing, enabled, non-teacher users (deduplicated).
	 *
	 * @param mixed[] $uids
	 * @return string[]
	 */
	public function filterValidStudentUids(array $uids): array {
		$valid = [];
		foreach ($uids as $rawUid) {
			if (!is_string($rawUid)) {
				continue;
			}
			$uid = trim($rawUid);
			if ($uid === '' || isset($valid[$uid])) {
				continue;
			}
			$user = $this->userManager->get($uid);
			if (!$user instanceof IUser || !$user->isEnabled()) {
				continue;
			}
			if ($this->isTeacher($user->getUID())) {
				continue;
			}
			$valid[$user->getUID()] = true;
		}
		return array_keys($valid);
	}

	/**
	 * Lists all enabled Nextcloud users who are neither teachers nor admins.
	 *
	 * @return array<int, array{uid: string, displayName: string, email: string|null}>
	 */
	public function getAllNonTeacherUsers(): array {
		$users = $this->userManager->search('');
		$result = [];
		foreach ($users as $user) {
			if (!$user instanceof IUser || !$user->isEnabled()) {
				continue;
			}
			$uid = $user->getUID();
			if ($this->isTeacher($uid)) {
				continue;
			}
			$result[] = [
				'uid' => $uid,
				'displayName' => $user->getDisplayName() !== '' ? $user->getDisplayName() : $uid,
				'email' => $user->getEMailAddress(),
			];
		}

		usort($result, static fn(array $a, array $b): int => strnatcasecmp($a['displayName'], $b['displayName']));
		return $result;
	}
}
