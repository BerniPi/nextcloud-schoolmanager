<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Notification;

use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Db\Assessment;
use OCA\SchoolManager\Service\BrandingService;
use OCP\IURLGenerator;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

class Notifier implements INotifier {
	private const ASSESSMENT_TYPE_LABELS = [
		Assessment::TYPE_SCHULARBEIT => 'Schularbeit',
		Assessment::TYPE_TEST => 'Test',
		Assessment::TYPE_WIEDERHOLUNG => 'Wiederholung',
		Assessment::TYPE_MUENDLICH => 'Mündliche Prüfung',
	];

	public function __construct(
		private readonly IURLGenerator $urlGenerator,
		private readonly BrandingService $branding,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return $this->branding->getAppLabel();
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			throw new UnknownNotificationException('Wrong app');
		}

		$params = $notification->getSubjectParameters();
		$link = $this->urlGenerator->linkToRouteAbsolute('schoolmanager.page.index');
		$notification->setLink($link);
		$notification->setIcon($this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg')));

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
				// Punkte können Dezimalwerte sein (z. B. „1,5“); ältere Benachrichtigungen tragen ganze Zahlen.
				$maxPointsRaw = str_replace(',', '.', (string)($params['maxPoints'] ?? '2'));
				$maxPoints = is_numeric($maxPointsRaw) ? (float)$maxPointsRaw : 2.0;
				$header = ($maxPoints > 0 && $grade !== '')
					? sprintf('Hausübung bewertet (%s): %s/%s Punkte', $subject, str_replace('.', ',', $grade), str_replace('.', ',', (string)($params['maxPoints'] ?? '2')))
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
				// Eigene Notenarten tragen ihr Label bereits im Benachrichtigungs-Parameter.
				$typeLabel = (string)($params['typeLabel'] ?? '') !== ''
					? (string)$params['typeLabel']
					: (self::ASSESSMENT_TYPE_LABELS[$type] ?? $type);
				$notification
					->setParsedSubject(sprintf('%s bewertet (%s): Note %s', $typeLabel, $subject, $grade))
					->setParsedMessage(sprintf('Deine Note für „%s“ wurde eingetragen.', $title));
				return $notification;

			case 'assessment_return_due':
				$subject = (string)($params['subject'] ?? '');
				$title = (string)($params['title'] ?? '');
				$dueDate = (string)($params['dueDate'] ?? '');
				$overdue = ($params['overdue'] ?? '0') === '1';
				if ($overdue) {
					$notification
						->setParsedSubject(sprintf('Rücklauf überfällig (%s)', $subject))
						->setParsedMessage(sprintf('Das Blatt zur „%s“ wurde nicht unterschrieben – Frist war: %s. Bitte zeitnah nachholen.', $title, $dueDate));
				} else {
					$notification
						->setParsedSubject(sprintf('Rücklauf-Frist heute (%s)', $subject))
						->setParsedMessage(sprintf('Bitte unterschreibe das Blatt zur „%s“ heute und bring es in der Schule ab.', $title));
				}
				return $notification;

			case 'assessment_returns_overdue':
				$subject = (string)($params['subject'] ?? '');
				$title = (string)($params['title'] ?? '');
				$openCount = (int)($params['openCount'] ?? 0);
				$dueDate = (string)($params['dueDate'] ?? '');
				$notification
					->setParsedSubject(sprintf('Offene Rückläufe (%s): %s', $subject, $title))
					->setParsedMessage(sprintf('%d Schüler ohne Unterschrift – Rücklauf-Frist: %s.', $openCount, $dueDate));
				return $notification;

			default:
				throw new UnknownNotificationException('Unknown notification subject: ' . $notification->getSubject());
		}
	}
}
