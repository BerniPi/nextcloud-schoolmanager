<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Service;

use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Db\Assessment;
use OCA\SchoolManager\Db\Course;
use OCA\SchoolManager\Db\CourseGradeTypeMapper;
use OCA\SchoolManager\Db\CourseStudentMapper;
use OCA\SchoolManager\Db\HueRound;
use OCP\Notification\IManager;

class NotificationService {
	public function __construct(
		private readonly IManager $notificationManager,
		private readonly CourseStudentMapper $courseStudentMapper,
		private readonly CourseGradeTypeMapper $courseGradeTypeMapper,
		private readonly StudentService $studentService,
	) {
	}

	public function notifyRoundCreated(Course $course, HueRound $round): void {
		$studentKeys = $this->courseStudentMapper->findStudentUidsByCourseId($course->getId());
		foreach ($studentKeys as $studentKey) {
			$ncUid = $this->studentService->resolveNotificationUid($studentKey);
			if ($ncUid === null) {
				continue;
			}
			$notification = $this->notificationManager->createNotification();
			$notification
				->setApp(Application::APP_ID)
				->setUser($ncUid)
				->setDateTime(new \DateTime())
				->setObject('hue_round', (string)$round->getId())
				->setSubject('hue_created', [
					'subject' => $course->getSubject(),
					'title' => $round->getTitle(),
					'dueDate' => $round->getDueDate(),
				]);
			$this->notificationManager->notify($notification);
		}
	}

	public function notifySubmissionUploaded(Course $course, HueRound $round, string $studentName): void {
		$notification = $this->notificationManager->createNotification();
		$notification
			->setApp(Application::APP_ID)
			->setUser($course->getTeacherUid())
			->setDateTime(new \DateTime())
			->setObject('hue_round', (string)$round->getId())
			->setSubject('hue_submitted', [
				'subject' => $course->getSubject(),
				'title' => $round->getTitle(),
				'studentName' => $studentName,
			]);
		$this->notificationManager->notify($notification);
	}

	/**
	 * Punkte ohne überflüssige Nachkommastellen (2 → „2“, 1.5 → „1.5“).
	 */
	private static function formatPoints(float $points): string {
		$text = number_format(round($points, 2), 2, '.', '');
		return rtrim(rtrim($text, '0'), '.');
	}

	public function notifySubmissionGraded(Course $course, HueRound $round, string $studentKey, ?float $grade): void {
		$ncUid = $this->studentService->resolveNotificationUid($studentKey);
		if ($ncUid === null) {
			return;
		}
		$notification = $this->notificationManager->createNotification();
		$notification
			->setApp(Application::APP_ID)
			->setUser($ncUid)
			->setDateTime(new \DateTime())
			->setObject('hue_round', (string)$round->getId())
			->setSubject('hue_graded', [
				'subject' => $course->getSubject(),
				'title' => $round->getTitle(),
				'grade' => $grade !== null ? self::formatPoints($grade) : '',
				'maxPoints' => self::formatPoints($round->getMaxPoints()),
			]);
		$this->notificationManager->notify($notification);
	}

	public function notifyAssessmentGraded(Course $course, Assessment $assessment, string $studentKey, int $grade): void {
		$ncUid = $this->studentService->resolveNotificationUid($studentKey);
		if ($ncUid === null) {
			return;
		}
		$notification = $this->notificationManager->createNotification();
		$notification
			->setApp(Application::APP_ID)
			->setUser($ncUid)
			->setDateTime(new \DateTime())
			->setObject('assessment', (string)$assessment->getId())
			->setSubject('assessment_graded', [
				'subject' => $course->getSubject(),
				'title' => $assessment->getTitle(),
				'type' => $assessment->getType(),
				// Eigene Notenarten tragen ihr Label aus dem Kurs-Snapshot mit.
				'typeLabel' => $this->courseGradeTypeMapper->findKeyLabelMap($course->getId())[$assessment->getType()] ?? '',
				'grade' => (string)$grade,
			]);
		$this->notificationManager->notify($notification);
	}

	public function notifyReturnDue(string $ncUid, int $assessmentId, string $subject, string $title, string $dueDate, bool $overdue): void {
		$notification = $this->notificationManager->createNotification();
		$notification
			->setApp(Application::APP_ID)
			->setUser($ncUid)
			->setDateTime(new \DateTime())
			->setObject('assessment', (string)$assessmentId)
			->setSubject('assessment_return_due', [
				'subject' => $subject,
				'title' => $title,
				'dueDate' => $dueDate,
				'overdue' => $overdue ? '1' : '0',
			]);
		$this->notificationManager->notify($notification);
	}

	public function notifyReturnsOverdue(string $ncUid, int $assessmentId, string $subject, string $title, int $openCount, string $dueDate): void {
		$notification = $this->notificationManager->createNotification();
		$notification
			->setApp(Application::APP_ID)
			->setUser($ncUid)
			->setDateTime(new \DateTime())
			->setObject('assessment', (string)$assessmentId)
			->setSubject('assessment_returns_overdue', [
				'subject' => $subject,
				'title' => $title,
				'dueDate' => $dueDate,
				'openCount' => (string)$openCount,
			]);
		$this->notificationManager->notify($notification);
	}
}
