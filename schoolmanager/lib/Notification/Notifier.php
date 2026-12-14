<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Notification;

use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Db\Assessment;
use OCP\IURLGenerator;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

class Notifier implements INotifier {
	private const ASSESSMENT_TYPE_LABELS = [
		Assessment::TYPE_SCHULARBEIT => 'Schularbeit',
		Assessment::TYPE_TEST => 'Test',
		Assessment::TYPE_WIEDERHOLUNG => 'Wiederholung',
	];

	public function __construct(
		private readonly IURLGenerator $urlGenerator,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return 'SchoolManager';
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			throw new UnknownNotificationException('Wrong app');
		}

		$params = $notification->getSubjectParameters();
		$link = $this->urlGenerator->linkToRouteAbsolute('schoolmanager.page.index');
		$notification->setLink($link);
		$notification->setIcon($this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'app.svg')));

		switch ($notification->getSubject()) {
			case 'hue_created':
				$subject = (string)($params['subject'] ?? '');
				$title = (string)($params['title'] ?? '');
				$dueDate = (string)($params['dueDate'] ?? '');
				$notification
					->setParsedSubject(sprintf('Neue Hausübung in %s: %s', $subject, $title))
					->setParsedMessage(sprintf('Abgabefrist: %s', $dueDate));
				return $notification;

			case 'hue_submitted':
				$subject = (string)($params['subject'] ?? '');
				$title = (string)($params['title'] ?? '');
				$studentName = (string)($params['studentName'] ?? '');
				$notification
					->setParsedSubject(sprintf('Abgabe von %s (%s)', $studentName, $subject))
					->setParsedMessage(sprintf('Hausübung „%s“ wurde hochgeladen.', $title));
				return $notification;

			case 'hue_graded':
				$subject = (string)($params['subject'] ?? '');
				$title = (string)($params['title'] ?? '');
				$grade = (string)($params['grade'] ?? '');
				$maxPoints = (int)($params['maxPoints'] ?? 2);
				$header = ($maxPoints > 0 && $grade !== '')
					? sprintf('Hausübung bewertet (%s): %s/%d Punkte', $subject, $grade, $maxPoints)
					: sprintf('Hausübung zurückgegeben (%s)', $subject);
				$notification
					->setParsedSubject($header)
					->setParsedMessage(sprintf('Rückmeldung zu „%s“ liegt vor.', $title));
				return $notification;

			case 'assessment_graded':
				$subject = (string)($params['subject'] ?? '');
				$title = (string)($params['title'] ?? '');
				$type = (string)($params['type'] ?? '');
				$grade = (string)($params['grade'] ?? '');
				$typeLabel = self::ASSESSMENT_TYPE_LABELS[$type] ?? $type;
				$notification
					->setParsedSubject(sprintf('%s bewertet (%s): Note %s', $typeLabel, $subject, $grade))
					->setParsedMessage(sprintf('Deine Note für „%s“ wurde eingetragen.', $title));
				return $notification;

			default:
				throw new UnknownNotificationException('Unknown notification subject: ' . $notification->getSubject());
		}
	}
}
