<?php

declare(strict_types=1);

/*
 * Eigenständiger Test für WebUntisIcsService (Termin-Zuordnung und Prüfungserkennung),
 * ohne Nextcloud: php .github/scripts/test-webuntis-ics.php
 * Nur erfundene Termine verwenden.
 */

namespace OCP\AppFramework\Db {
	class Entity {
		public function __call(string $name, array $args): mixed {
			$field = lcfirst(substr($name, 3));
			if (str_starts_with($name, 'set')) {
				$this->$field = $args[0];
				return null;
			}
			return $this->$field;
		}
		protected function addType(string $field, string $type): void {
		}
	}
}

namespace {
	use OCA\SchoolManager\Db\Course;
	use OCA\SchoolManager\Service\WebUntisIcsService;

	$lib = __DIR__ . '/../../schoolmanager/lib';
	require $lib . '/Db/Course.php';
	require $lib . '/Service/WebUntisIcsService.php';

	$service = (new ReflectionClass(WebUntisIcsService::class))->newInstanceWithoutConstructor();
	$failed = 0;
	$check = static function (string $what, mixed $expected, mixed $actual) use (&$failed): void {
		if ($expected === $actual) {
			echo "OK: {$what}\n";
			return;
		}
		$failed++;
		echo "FEHLER: {$what}\n  erwartet: " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n  erhalten: " . json_encode($actual, JSON_UNESCAPED_UNICODE) . "\n";
	};

	$parse = static function (array $titles) use ($service): array {
		$ics = "BEGIN:VCALENDAR\r\n";
		foreach ($titles as $i => $title) {
			$day = sprintf('202701%02d', $i + 1);
			$ics .= "BEGIN:VEVENT\r\nDTSTART:{$day}T070000Z\r\nDTEND:{$day}T075000Z\r\nSUMMARY:{$title}\r\nEND:VEVENT\r\n";
		}
		return $service->parseIcs($ics . "END:VCALENDAR\r\n");
	};
	$course = static function (string $label, string $subject, string $code = '', array $classes = [], string $group = ''): Course {
		$c = new Course();
		$c->setGroupId($label);
		$c->setSubject($subject);
		if ($c->applyUntisLink($code, $classes, $group) !== null) {
			throw new RuntimeException('Verknüpfung abgelehnt');
		}
		return $c;
	};
	$titles = static fn (array $events): array => array_column($events, 'summary');

	$events = $parse(['M 3b', 'PH 3b', 'PHIL 3b', 'M 4a', 'Mathematiktest 3b', 'RK 3b 3c', 'RK 3b', 'INF 3b_INF1', 'INF 3b_INF2']);
	$match = static function (Course $c) use ($service, &$events): array {
		return $service->filterEventsForCourse($events, $c);
	};

	$m = $match($course('3B', 'Mathematik', 'M', ['3b']));
	$check('Mathematik mit Kürzel M', ['M 3b', 'Mathematiktest 3b'], $titles($m['lessons']));
	$check('Mathematik: Test erkannt', ['Mathematiktest 3b'], $titles($m['exams']));
	$check('Physik mit Kürzel PH, ohne PHIL', ['PH 3b'], $titles($match($course('3B', 'Physik', 'PH', ['3b']))['lessons']));
	$check('Physik ohne Kürzel: keine fremden Stunden', [], $titles($match($course('3B', 'Physik'))['lessons']));
	$m = $match($course('3B', 'Mathematik'));
	$check('Mathematik ohne Kürzel: Test ist keine nächste Stunde', [], $titles($m['lessons']));
	$check('Mathematik ohne Kürzel: Test trotzdem erkannt', ['Mathematiktest 3b'], $titles($m['exams']));
	$check('Fach direkt als Kürzel, Klasse aus „3B Gr. 1“', ['PH 3b'], $titles($match($course('3B Gr. 1', 'PH'))['lessons']));
	$check('Mehrklassen-Gruppe: Termin mit allen Klassen', ['RK 3b 3c'], $titles($match($course('3bc', 'Religion', 'RK', ['3b', '3c']))['lessons']));
	$check('Schülergruppe', ['INF 3b_INF2'], $titles($match($course('3B', 'Informatik', 'INF', ['3b'], '3b_INF2'))['lessons']));

	$events = $parse([
		'INF 3b_INF1', 'INF 3b_INF2', 'INF-Test 3b_INF1', 'INF-Test 3b_INF2', '1. SA INF 3b',
		'RK 3b 3c', 'RK-Test 3b', 'RK-Test 3b 3c', 'GZ 3b', 'GZ-Test 3b',
	]);
	$check('Prüfungen: andere Gruppe weg, ohne Gruppe bleibt', ['INF-Test 3b_INF2', '1. SA INF 3b'], $titles($match($course('3B', 'Informatik', 'INF', ['3b'], '3b_INF2'))['exams']));
	$check('Prüfungen: nur mit allen Klassen', ['RK-Test 3b 3c'], $titles($match($course('3bc', 'Religion', 'RK', ['3b', '3c']))['exams']));
	$check('Prüfungen: Kalender nennt nie alle Klassen', ['GZ-Test 3b'], $titles($match($course('3bc', 'GZ', 'GZ', ['3b', '3c']))['exams']));

	foreach ([
		'1. SA M 3b' => 'schularbeit', 'M 3b Sa 10.1.' => null, 'Nachschularbeit M 3b' => 'schularbeit',
		'Physiktest 3b' => 'test', 'M-Test 3b' => 'test', 'Protest 3b' => null, 'Attest 3b' => null,
		'MÜ 3b' => 'ueberpruefung', 'Mündliche Prüfung 3b' => 'muendlich', 'M 3b' => null,
	] as $title => $kind) {
		$check("Erkennung „{$title}“", $kind, $service->detectExamKind($title, '', ''));
	}

	exit($failed === 0 ? 0 : 1);
}
