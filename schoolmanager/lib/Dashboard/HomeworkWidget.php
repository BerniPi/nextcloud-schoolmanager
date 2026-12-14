<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Dashboard;

use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Db\Course;
use OCA\SchoolManager\Db\CourseMapper;
use OCA\SchoolManager\Db\CourseStudentMapper;
use OCA\SchoolManager\Db\HueRound;
use OCA\SchoolManager\Db\HueRoundMapper;
use OCA\SchoolManager\Db\HueSubmissionMapper;
use OCA\SchoolManager\Service\RoleService;
use OCA\SchoolManager\Service\StudentService;
use OCP\Dashboard\IAPIWidget;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IURLGenerator;
use OCP\IUserManager;

class HomeworkWidget implements IAPIWidget, IAPIWidgetV2, IIconWidget {
	public function __construct(
		private readonly IURLGenerator $urlGenerator,
		private readonly IUserManager $userManager,
		private readonly RoleService $roleService,
		private readonly StudentService $studentService,
		private readonly CourseMapper $courseMapper,
		private readonly CourseStudentMapper $courseStudentMapper,
		private readonly HueRoundMapper $roundMapper,
		private readonly HueSubmissionMapper $submissionMapper,
	) {
	}

	public function getId(): string {
		return 'schoolmanager-homework';
	}

	public function getTitle(): string {
		return 'Anstehende Hausübungen';
	}

	public function getOrder(): int {
		return 15;
	}

	public function getIconClass(): string {
		return 'icon-schoolmanager';
	}

	public function getIconUrl(): string {
		return $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'widget-icon.svg'));
	}

	public function getUrl(): ?string {
		return $this->urlGenerator->linkToRouteAbsolute('schoolmanager.page.index');
	}

	public function load(): void {
	}

	public function getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems {
		return new WidgetItems(
			$this->getItems($userId, $since, $limit),
			'Keine offenen Hausübungen',
		);
	}

	/**
	 * @return list<WidgetItem>
	 */
	public function getItems(string $userId, ?string $since = null, int $limit = 7): array {
		$user = $this->userManager->get($userId);
		if ($user === null) {
			return [];
		}

		$appUrl = $this->urlGenerator->linkToRouteAbsolute('schoolmanager.page.index');
		$iconUrl = $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'widget-icon.svg'));

		if ($this->roleService->isTeacher($userId)) {
			return $this->getTeacherItems($userId, $appUrl, $iconUrl, $limit);
		}

		$studentKey = $this->studentService->resolveStudentKeyForUser($user);
		return $this->getStudentItems($studentKey, $appUrl, $iconUrl, $limit);
	}

	/**
	 * @return list<WidgetItem>
	 */
	private function getStudentItems(string $studentKey, string $appUrl, string $iconUrl, int $limit): array {
		$courseIds = $this->courseStudentMapper->findCourseIdsByStudentUid($studentKey);
		if ($courseIds === []) {
			return [];
		}

		$courses = $this->courseMapper->findByIds($courseIds);
		$courseMap = [];
		foreach ($courses as $c) {
			$courseMap[$c->getId()] = $c;
		}

		$rounds = $this->roundMapper->findByCourseIds(array_keys($courseMap));
		usort($rounds, static function (HueRound $a, HueRound $b): int {
			$cmp = strcmp($a->getDueDate(), $b->getDueDate());
			if ($cmp !== 0) {
				return $cmp;
			}
			return strcmp($a->getDueTime() ?? '23:59', $b->getDueTime() ?? '23:59');
		});

		$items = [];
		foreach ($rounds as $round) {
			$sub = $this->submissionMapper->findByRoundAndStudent($round->getId(), $studentKey);
			$hasFile = $sub !== null && $sub->getFilePath() !== null;
			$isReturned = $sub !== null && $sub->getGrade() !== null && $sub->getReturnedAt() !== null;
			if ($hasFile || $isReturned) {
				continue;
			}

			$course = $courseMap[$round->getCourseId()] ?? null;
			if ($course === null) {
				continue;
			}

			$items[] = new WidgetItem(
				$course->getSubject() . ' · ' . $round->getTitle(),
				'Frist: ' . $this->formatDueDate($round->getDueDate(), $round->getDueTime()),
				$appUrl,
				$iconUrl,
				(string)$round->getId(),
			);

			if (count($items) >= $limit) {
				break;
			}
		}

		return $items;
	}

	/**
	 * @return list<WidgetItem>
	 */
	private function getTeacherItems(string $teacherUid, string $appUrl, string $iconUrl, int $limit): array {
		$courses = $this->courseMapper->findByTeacher($teacherUid);
		if ($courses === []) {
			return [];
		}

		$courseMap = [];
		$studentCountMap = [];
		foreach ($courses as $c) {
			$courseMap[$c->getId()] = $c;
			$studentCountMap[$c->getId()] = count($this->courseStudentMapper->findStudentUidsByCourseId($c->getId()));
		}

		$rounds = $this->roundMapper->findByCourseIds(array_keys($courseMap));
		usort($rounds, static function (HueRound $a, HueRound $b): int {
			$cmp = strcmp($a->getDueDate(), $b->getDueDate());
			if ($cmp !== 0) {
				return $cmp;
			}
			return strcmp($a->getDueTime() ?? '23:59', $b->getDueTime() ?? '23:59');
		});

		$items = [];
		foreach ($rounds as $round) {
			$course = $courseMap[$round->getCourseId()] ?? null;
			if ($course === null) {
				continue;
			}

			$total = $studentCountMap[$course->getId()] ?? 0;
			$subs = $this->submissionMapper->findByRoundId($round->getId());
			$uploaded = 0;
			$graded = 0;
			foreach ($subs as $sub) {
				if ($sub->getFilePath() !== null) {
					$uploaded++;
				}
				if ($sub->getGradedAt() !== null || $sub->getGrade() !== null) {
					$graded++;
				}
			}

			if ($total > 0 && $graded >= $total) {
				continue;
			}

			$items[] = new WidgetItem(
				$course->getClassName() . ' ' . $course->getSubject() . ' · ' . $round->getTitle(),
				sprintf('%d/%d abgegeben · %d unbewertet', $uploaded, $total, max(0, $total - $graded)),
				$appUrl,
				$iconUrl,
				(string)$round->getId(),
			);

			if (count($items) >= $limit) {
				break;
			}
		}

		return $items;
	}

	private function formatDueDate(string $dueDate, ?string $dueTime): string {
		$parts = explode('-', $dueDate);
		$dateStr = count($parts) === 3 ? ($parts[2] . '.' . $parts[1] . '.' . $parts[0]) : $dueDate;
		$timeStr = ($dueTime !== null && $dueTime !== '') ? $dueTime : '23:59';
		return $dateStr . ', ' . $timeStr . ' Uhr';
	}
}
