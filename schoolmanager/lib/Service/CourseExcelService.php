<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\SchoolManager\Db\Assessment;
use OCA\SchoolManager\Db\AssessmentMapper;
use OCA\SchoolManager\Db\AssessmentResult;
use OCA\SchoolManager\Db\AssessmentResultMapper;
use OCA\SchoolManager\Db\Course;
use OCA\SchoolManager\Db\CourseGradeTypeMapper;
use OCA\SchoolManager\Db\CourseStudentMapper;
use OCA\SchoolManager\Db\GradeSnapshotEntryMapper;
use OCA\SchoolManager\Db\GradeSnapshotMapper;
use OCA\SchoolManager\Db\HueEventMapper;
use OCA\SchoolManager\Db\HueRound;
use OCA\SchoolManager\Db\HueRoundMapper;
use OCA\SchoolManager\Db\HueSubmission;
use OCA\SchoolManager\Db\HueSubmissionMapper;
use OCA\SchoolManager\Db\Observation;
use OCA\SchoolManager\Db\ObservationMapper;
use OCA\SchoolManager\Db\ObservationScore;
use OCA\SchoolManager\Db\ObservationScoreMapper;
use OCA\SchoolManager\Db\ParticipationEntry;
use OCA\SchoolManager\Db\ParticipationEntryMapper;
use OCA\SchoolManager\Db\StudentMapper;
use OCP\IUserManager;
use RuntimeException;

/**
 * Gesamtexport eines Unterrichts als mehrblättrige Excel-Arbeitsmappe (.xlsx)
 * sowie intelligenter Import (kopierter Text oder .xlsx/.csv) für Hausübungen,
 * Überprüfungen und Arbeiten.
 */
class CourseExcelService {
	public const TARGET_HOMEWORK = 'homework';
	public const TARGET_OBSERVATIONS = 'observations';
	public const TARGET_ASSESSMENTS = 'assessments';

	public function __construct(
		private readonly XlsxService $xlsxService,
		private readonly GradeEvaluationService $gradeEvaluationService,
		private readonly GradeSnapshotMapper $gradeSnapshotMapper,
		private readonly GradeSnapshotEntryMapper $gradeSnapshotEntryMapper,
		private readonly AssessmentMapper $assessmentMapper,
		private readonly AssessmentResultMapper $assessmentResultMapper,
		private readonly ObservationMapper $observationMapper,
		private readonly ObservationScoreMapper $observationScoreMapper,
		private readonly HueRoundMapper $hueRoundMapper,
		private readonly HueSubmissionMapper $hueSubmissionMapper,
		private readonly ParticipationEntryMapper $participationEntryMapper,
		private readonly CourseStudentMapper $courseStudentMapper,
		private readonly CourseGradeTypeMapper $courseGradeTypeMapper,
		private readonly StudentService $studentService,
		private readonly StudentMapper $studentMapper,
		private readonly GradingService $gradingService,
		private readonly GradeAuditService $gradeAuditService,
		private readonly HueEventMapper $hueEventMapper,
		private readonly NotificationService $notificationService,
		private readonly IUserManager $userManager,
	) {
	}

	/**
	 * Erzeugt eine Excel-Arbeitsmappe mit 5 Blättern:
	 * Zusammenfassung, Arbeiten, Überprüfungen, Hausübungen, Mitarbeit.
	 */
	public function exportCourseWorkbook(Course $course): string {
		$courseId = $course->getId();
		$evaluation = $this->gradeEvaluationService->evaluateCourse($course);
		$students = $evaluation['students'];
		$schkzByUid = $this->buildSchkzMap($students);
		$customTypes = $this->courseGradeTypeMapper->findByCourseId($courseId);
		$snapshots = array_reverse($this->gradeSnapshotMapper->findByCourseId($courseId));

		$snapshotEntriesBySnap = [];
		foreach ($snapshots as $snap) {
			$map = [];
			foreach ($this->gradeSnapshotEntryMapper->findBySnapshotId($snap->getId()) as $entry) {
				$map[$entry->getStudentUid()] = $entry;
			}
			$snapshotEntriesBySnap[$snap->getId()] = $map;
		}

		// 1) Zusammenfassung
		$summaryHeader = [
			'SchKz',
			'Schüler',
			'E-Mail',
			'Schularbeiten Ø',
			'Tests Ø',
			'Mündl. Ø',
		];
		foreach ($customTypes as $ct) {
			$summaryHeader[] = $ct->getLabel() . ' Ø';
		}
		$summaryHeader[] = 'Mitarbeit';
		$summaryHeader[] = 'Überprüfungen';
		$summaryHeader[] = 'HÜ';
		$summaryHeader[] = 'Notenvorschlag';
		foreach ($snapshots as $snap) {
			$summaryHeader[] = $snap->getTitle() . ' (' . $snap->getCutoffDate() . ')';
		}
		$summaryHeader[] = 'Jahres-/Endnote';
		$summaryHeader[] = 'Bemerkung';

		$summaryRows = [$summaryHeader];
		foreach ($students as $stu) {
			$uid = (string)$stu['studentUid'];
			$bd = $stu['breakdown'];
			$final = $stu['finalGrade'];
			$row = [
				$schkzByUid[$uid] ?? '',
				(string)($stu['displayName'] ?? $uid),
				(string)($stu['email'] ?? ''),
				($bd['schularbeitenAverage'] ?? null) !== null ? round((float)$bd['schularbeitenAverage'], 2) : null,
				($bd['testsAverage'] ?? null) !== null ? round((float)$bd['testsAverage'], 2) : null,
				($bd['muendlichePruefungenAverage'] ?? null) !== null ? round((float)$bd['muendlichePruefungenAverage'], 2) : null,
			];
			foreach ($customTypes as $ct) {
				$cAvg = $bd['customAverages'][$ct->getTypeKey()] ?? null;
				$row[] = $cAvg !== null ? round((float)$cAvg, 2) : null;
			}
			$row[] = $bd['participationScore'] !== null ? round((float)$bd['participationScore'], 2) : null;
			$row[] = $bd['observationsScore'] !== null ? round((float)$bd['observationsScore'], 2) : null;
			$row[] = $bd['homeworkScore'] !== null ? round((float)$bd['homeworkScore'], 2) : null;
			$row[] = $bd['suggestedGrade'] !== null ? round((float)$bd['suggestedGrade'], 2) : null;
			foreach ($snapshots as $snap) {
				$entry = $snapshotEntriesBySnap[$snap->getId()][$uid] ?? null;
				$row[] = $entry?->getGrade();
			}
			$row[] = $final !== null ? $final['manualGrade'] : null;
			$row[] = $final !== null ? ($final['note'] ?? '') : '';
			$summaryRows[] = $row;
		}

		// 2) Arbeiten
		$assessments = $this->assessmentMapper->findByCourseId($courseId);
		usort(
			$assessments,
			static fn(Assessment $a, Assessment $b): int => strcmp($a->getDate(), $b->getDate()) ?: ($a->getId() <=> $b->getId()),
		);
		$assessmentResults = [];
		foreach ($assessments as $a) {
			$byUid = [];
			foreach ($this->assessmentResultMapper->findByAssessmentId($a->getId()) as $res) {
				$byUid[$res->getStudentUid()] = $res;
			}
			$assessmentResults[$a->getId()] = $byUid;
		}
		$assessmentHeader = ['SchKz', 'Schüler', 'E-Mail'];
		foreach ($assessments as $a) {
			$maxStr = rtrim(rtrim(number_format((float)$a->getMaxPoints(), 2, '.', ''), '0'), '.');
			$assessmentHeader[] = "{$a->getTitle()} ({$a->getDate()}, max {$maxStr} P.) [Punkte]";
			$assessmentHeader[] = "{$a->getTitle()} [Note]";
		}
		$assessmentRows = [$assessmentHeader];
		foreach ($students as $stu) {
			$uid = (string)$stu['studentUid'];
			$row = [
				$schkzByUid[$uid] ?? '',
				(string)($stu['displayName'] ?? $uid),
				(string)($stu['email'] ?? ''),
			];
			foreach ($assessments as $a) {
				$res = $assessmentResults[$a->getId()][$uid] ?? null;
				if ($res === null) {
					$row[] = null;
					$row[] = null;
				} elseif ($res->isAbsent()) {
					$row[] = 'abwesend';
					$row[] = null;
				} else {
					$row[] = $res->getPoints();
					$row[] = $res->getGrade();
				}
			}
			$assessmentRows[] = $row;
		}

		// 3) Überprüfungen
		$observations = $this->observationMapper->findByCourseId($courseId);
		usort(
			$observations,
			static fn(Observation $a, Observation $b): int => strcmp($a->getDate(), $b->getDate()) ?: ($a->getId() <=> $b->getId()),
		);
		$observationScores = [];
		foreach ($observations as $o) {
			$byUid = [];
			foreach ($this->observationScoreMapper->findByObservationId($o->getId()) as $sc) {
				$byUid[$sc->getStudentUid()] = $sc;
			}
			$observationScores[$o->getId()] = $byUid;
		}
		$obsHeader = ['SchKz', 'Schüler', 'E-Mail'];
		foreach ($observations as $o) {
			$maxStr = rtrim(rtrim(number_format((float)$o->getMaxPoints(), 2, '.', ''), '0'), '.');
			$obsHeader[] = "{$o->getTitle()} ({$o->getDate()}, max {$maxStr} P.)";
		}
		$obsHeader[] = 'Summe';
		$obsRows = [$obsHeader];
		foreach ($students as $stu) {
			$uid = (string)$stu['studentUid'];
			$row = [
				$schkzByUid[$uid] ?? '',
				(string)($stu['displayName'] ?? $uid),
				(string)($stu['email'] ?? ''),
			];
			$sum = 0.0;
			$hasAny = false;
			foreach ($observations as $o) {
				$sc = $observationScores[$o->getId()][$uid] ?? null;
				if ($sc !== null) {
					$pts = (float)$sc->getPoints();
					$row[] = $pts;
					$sum += $pts;
					$hasAny = true;
				} else {
					$row[] = null;
				}
			}
			$row[] = $hasAny ? round($sum, 2) : null;
			$obsRows[] = $row;
		}

		// 4) Hausübungen
		$rounds = $this->hueRoundMapper->findByCourseIds([$courseId]);
		usort(
			$rounds,
			static fn(HueRound $a, HueRound $b): int => strcmp($a->getDueDate(), $b->getDueDate()) ?: ($a->getId() <=> $b->getId()),
		);
		$roundIds = array_map(static fn(HueRound $r): int => $r->getId(), $rounds);
		$subByRoundStudent = [];
		foreach ($this->hueSubmissionMapper->findByRoundIds($roundIds) as $sub) {
			$subByRoundStudent[$sub->getRoundId()][$sub->getStudentUid()] = $sub;
		}
		$hueHeader = ['SchKz', 'Schüler', 'E-Mail'];
		foreach ($rounds as $r) {
			$maxStr = rtrim(rtrim(number_format((float)$r->getMaxPoints(), 2, '.', ''), '0'), '.');
			$hueHeader[] = "{$r->getTitle()} ({$r->getDueDate()}, max {$maxStr} P.)";
		}
		$hueHeader[] = 'Summe Punkte';
		$hueHeader[] = 'Nicht gemacht (x)';
		$hueRows = [$hueHeader];
		foreach ($students as $stu) {
			$uid = (string)$stu['studentUid'];
			$row = [
				$schkzByUid[$uid] ?? '',
				(string)($stu['displayName'] ?? $uid),
				(string)($stu['email'] ?? ''),
			];
			$sum = 0.0;
			$notDoneCount = 0;
			foreach ($rounds as $r) {
				$sub = $subByRoundStudent[$r->getId()][$uid] ?? null;
				if ($sub === null) {
					$row[] = null;
					continue;
				}
				if ((float)$r->getMaxPoints() <= 0) {
					// HÜ ohne Punkte: abgehakt = bewertet ohne Punkte (grade bleibt NULL).
					$row[] = $sub->getGradedAt() !== null ? '✓' : null;
				} elseif ($sub->getGrade() === null) {
					$row[] = null;
				} elseif ((int)$sub->getNotDone() === 1) {
					$row[] = 'x';
					$notDoneCount++;
				} else {
					$pts = (float)$sub->getGrade();
					$row[] = $pts;
					$sum += $pts;
				}
			}
			$row[] = round($sum, 2);
			$row[] = $notDoneCount;
			$hueRows[] = $row;
		}

		// 5) Mitarbeit
		$partEntries = $this->participationEntryMapper->findByCourse($courseId);
		$weeks = [];
		$partGrid = [];
		foreach ($partEntries as $pe) {
			$wkKey = sprintf('%04d-W%02d', $pe->getYear(), $pe->getWeekNumber());
			$weeks[$wkKey] = "KW {$pe->getWeekNumber()}/{$pe->getYear()}";
			$partGrid[$pe->getStudentUid()][$wkKey] = $pe->getValue();
		}
		ksort($weeks);
		$partHeader = ['SchKz', 'Schüler', 'E-Mail', ...array_values($weeks), 'Summe +', 'Summe ~', 'Summe −'];
		$partRows = [$partHeader];
		foreach ($students as $stu) {
			$uid = (string)$stu['studentUid'];
			$row = [
				$schkzByUid[$uid] ?? '',
				(string)($stu['displayName'] ?? $uid),
				(string)($stu['email'] ?? ''),
			];
			$plus = 0;
			$tilde = 0;
			$minus = 0;
			foreach (array_keys($weeks) as $wkKey) {
				$val = $partGrid[$uid][$wkKey] ?? '';
				$row[] = $val !== '' ? $val : null;
				if ($val === ParticipationEntry::VALUE_PLUS) {
					$plus++;
				} elseif ($val === ParticipationEntry::VALUE_TILDE) {
					$tilde++;
				} elseif ($val === ParticipationEntry::VALUE_MINUS) {
					$minus++;
				}
			}
			$row[] = $plus;
			$row[] = $tilde;
			$row[] = $minus;
			$partRows[] = $row;
		}

		return $this->xlsxService->buildWorkbook([
			['name' => 'Zusammenfassung', 'rows' => $summaryRows],
			['name' => 'Arbeiten', 'rows' => $assessmentRows],
			['name' => 'Überprüfungen', 'rows' => $obsRows],
			['name' => 'Hausübungen', 'rows' => $hueRows],
			['name' => 'Mitarbeit', 'rows' => $partRows],
		]);
	}

	/**
	 * Analysiert kopierten Rohtext oder eine hochgeladene .xlsx/.csv-Datei,
	 * erkennt Struktur, Schülerzuordnung sowie Spalten und liefert eine bearbeitbare Vorschau.
	 *
	 * @return array<string, mixed>
	 */
	public function previewImport(
		Course $course,
		string $targetType,
		string $rawBytes,
		string $fileName = '',
		?int $sheetIndex = null,
	): array {
		$this->assertValidTargetType($targetType);
		$sheets = $this->xlsxService->parseSpreadsheet($rawBytes, $fileName);
		if ($sheets === []) {
			throw new RuntimeException('Keine verwertbaren Daten gefunden.');
		}

		$selectedIdx = $sheetIndex;
		if ($selectedIdx === null || !isset($sheets[$selectedIdx])) {
			$selectedIdx = $this->autoSelectSheet($sheets, $targetType);
		}
		$rows = $sheets[$selectedIdx]['rows'];
		if ($rows === []) {
			throw new RuntimeException('Das ausgewählte Tabellenblatt bzw. der Text enthält keine Zeilen.');
		}

		$matcher = $this->buildStudentMatcher($course->getId());
		$colCount = count($rows[0]);

		// Prüfen, ob Zeile 0 bereits ein Schüler ist (kopierte Liste ohne Kopfzeile)
		$hasHeaderRow = !$this->rowMatchesStudent($rows[0], $matcher);
		$headerRow = $hasHeaderRow ? $rows[0] : [];
		$dataRows = $hasHeaderRow ? array_slice($rows, 1) : $rows;

		// Identifikations-Spalten vs. Datenspalten erkennen
		$idCols = [];
		$summaryCols = [];
		for ($c = 0; $c < $colCount; $c++) {
			$headerText = $hasHeaderRow ? trim($headerRow[$c] ?? '') : '';
			if ($this->isIdentifierHeader($headerText)) {
				$idCols[$c] = true;
			} elseif ($this->isSummaryHeader($headerText)) {
				$summaryCols[$c] = true;
			}
		}
		if ($idCols === []) {
			// Heuristik über Datenwerte: welche Spalten matchen Schüler oder enthalten Namenstext?
			for ($c = 0; $c < $colCount; $c++) {
				if (isset($summaryCols[$c])) {
					continue;
				}
				if ($this->columnLooksLikeStudentIdentifier($dataRows, $c, $matcher)) {
					$idCols[$c] = true;
				}
			}
		}
		if ($idCols === []) {
			$idCols[0] = true;
		}

		$today = $this->todayVienna();
		$columns = [];
		$autoNum = 1;
		for ($c = 0; $c < $colCount; $c++) {
			if (isset($idCols[$c]) || isset($summaryCols[$c])) {
				continue;
			}
			$rawHeader = $hasHeaderRow ? trim($headerRow[$c] ?? '') : '';
			$nonEmpty = 0;
			$maxObserved = 0.0;
			foreach ($dataRows as $r) {
				$cell = trim($r[$c] ?? '');
				if ($cell !== '') {
					$nonEmpty++;
					$num = $this->parseFloatOrNull($cell);
					if ($num !== null && $num > $maxObserved) {
						$maxObserved = $num;
					}
				}
			}

			$meta = $this->parseColumnMetadata(
				$rawHeader,
				$targetType,
				$autoNum,
				$today,
				$maxObserved,
				$course->getSchoolYear(),
			);
			$autoNum++;

			$columns[] = [
				'index' => $c,
				'header' => $rawHeader !== '' ? $rawHeader : $meta['title'],
				'include' => $nonEmpty > 0,
				'title' => $meta['title'],
				'date' => $meta['date'],
				'maxPoints' => $meta['maxPoints'],
				'assessmentType' => $meta['assessmentType'],
				'valueMode' => $meta['valueMode'],
				'nonEmptyCount' => $nonEmpty,
			];
		}

		$previewRows = [];
		$matchedCount = 0;
		$unmatchedCount = 0;
		$idColIndices = array_keys($idCols);

		foreach ($dataRows as $idx => $r) {
			$matched = $this->matchRowToStudent($r, $idColIndices, $matcher);
			$rawLabelParts = [];
			foreach ($idColIndices as $ic) {
				$val = trim($r[$ic] ?? '');
				if ($val !== '') {
					$rawLabelParts[] = $val;
				}
			}
			$rawLabel = $rawLabelParts !== [] ? implode(' · ', $rawLabelParts) : ('Zeile ' . ($idx + ($hasHeaderRow ? 2 : 1)));

			if ($matched !== null) {
				$matchedCount++;
			} else {
				$unmatchedCount++;
			}

			$values = [];
			foreach ($columns as $col) {
				$ci = $col['index'];
				$values[(string)$ci] = trim($r[$ci] ?? '');
			}

			$previewRows[] = [
				'rowNumber' => $idx + ($hasHeaderRow ? 2 : 1),
				'rawLabel' => $rawLabel,
				'studentUid' => $matched['uid'] ?? null,
				'studentName' => $matched['displayName'] ?? null,
				'values' => $values,
			];
		}

		$sheetSummaries = [];
		foreach ($sheets as $i => $sh) {
			$sheetSummaries[] = [
				'index' => $i,
				'name' => $sh['name'],
				'rowCount' => count($sh['rows']),
			];
		}

		return [
			'sheets' => $sheetSummaries,
			'selectedSheetIndex' => $selectedIdx,
			'hasHeaderRow' => $hasHeaderRow,
			'roster' => $matcher['roster'],
			'columns' => $columns,
			'previewRows' => $previewRows,
			'matchedCount' => $matchedCount,
			'unmatchedCount' => $unmatchedCount,
		];
	}

	/**
	 * Führt den bestätigten Import aus (für kopierten Text und hochgeladene Dateien identisch).
	 *
	 * @param array<int, array<string, mixed>> $columns
	 * @param array<int, array<string, mixed>> $rows
	 * @return array{createdItems: int, updatedItems: int, importedEntries: int, skippedRows: int}
	 */
	public function executeImport(
		Course $course,
		string $actorUid,
		string $targetType,
		array $columns,
		array $rows,
		bool $returnImmediately = false,
	): array {
		$this->assertValidTargetType($targetType);
		$courseId = $course->getId();
		$enrolledMap = array_flip($this->courseStudentMapper->findStudentUidsByCourseId($courseId));
		$validAssessmentTypes = $this->allowedAssessmentTypes($courseId);
		// Zeitstempel der App sind Millisekunden (wie microtime(true) * 1000 in den Controllern).
		$now = (int)(microtime(true) * 1000);
		$actorName = $this->userManager->get($actorUid)?->getDisplayName() ?: $actorUid;

		$createdItems = 0;
		$updatedItems = 0;
		$importedEntries = 0;
		$skippedRows = 0;

		foreach ($rows as $row) {
			$uid = trim((string)($row['studentUid'] ?? ''));
			if ($uid === '' || !isset($enrolledMap[$uid])) {
				$skippedRows++;
			}
		}

		foreach ($columns as $col) {
			if (empty($col['include'])) {
				continue;
			}
			$colIdx = (string)($col['index'] ?? '');
			$title = trim((string)($col['title'] ?? ''));
			$date = trim((string)($col['date'] ?? $this->todayVienna()));
			if ($title === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
				continue;
			}
			$maxPoints = max(0.0, (float)($col['maxPoints'] ?? 0));

			if ($targetType === self::TARGET_HOMEWORK) {
				[$round, $isNew] = $this->findOrCreateHomeworkRound($courseId, $actorUid, $title, $date, $maxPoints, $now);
				$isNew ? $createdItems++ : $updatedItems++;

				foreach ($rows as $row) {
					$uid = trim((string)($row['studentUid'] ?? ''));
					if ($uid === '' || !isset($enrolledMap[$uid])) {
						continue;
					}
					$rawVal = trim((string)($row['values'][$colIdx] ?? ''));
					if ($rawVal === '') {
						continue;
					}
					if ($this->upsertHomeworkEntry($course, $round, $uid, $actorUid, $actorName, $rawVal, $now, $returnImmediately)) {
						$importedEntries++;
					}
				}
			} elseif ($targetType === self::TARGET_OBSERVATIONS) {
				if ($maxPoints <= 0) {
					$maxPoints = 10.0;
				}
				[$obs, $isNew] = $this->findOrCreateObservation($courseId, $title, $date, $maxPoints, $now);
				$isNew ? $createdItems++ : $updatedItems++;

				foreach ($rows as $row) {
					$uid = trim((string)($row['studentUid'] ?? ''));
					if ($uid === '' || !isset($enrolledMap[$uid])) {
						continue;
					}
					$rawVal = trim((string)($row['values'][$colIdx] ?? ''));
					$pts = $this->parseFloatOrNull($rawVal);
					if ($pts === null) {
						continue;
					}
					$pts = round($pts, 2);
					if ($pts < 0 || $pts > (float)$obs->getMaxPoints()) {
						continue;
					}
					$existing = $this->observationScoreMapper->findByObservationStudent($obs->getId(), $uid);
					if ($existing === null) {
						$score = new ObservationScore();
						$score->setObservationId($obs->getId());
						$score->setStudentUid($uid);
						$score->setPoints($pts);
						$this->observationScoreMapper->insert($score);
					} else {
						$existing->setPoints($pts);
						$this->observationScoreMapper->update($existing);
					}
					$importedEntries++;
				}
			} elseif ($targetType === self::TARGET_ASSESSMENTS) {
				$type = (string)($col['assessmentType'] ?? Assessment::TYPE_SCHULARBEIT);
				if (!isset($validAssessmentTypes[$type])) {
					$type = Assessment::TYPE_SCHULARBEIT;
				}
				$valueMode = ((string)($col['valueMode'] ?? 'points')) === 'grade' ? 'grade' : 'points';
				if ($maxPoints <= 0) {
					$maxPoints = 100.0;
				}
				[$assessment, $isNew] = $this->findOrCreateAssessment($courseId, $type, $title, $date, $maxPoints, $now);
				$isNew ? $createdItems++ : $updatedItems++;

				foreach ($rows as $row) {
					$uid = trim((string)($row['studentUid'] ?? ''));
					if ($uid === '' || !isset($enrolledMap[$uid])) {
						continue;
					}
					$rawVal = trim((string)($row['values'][$colIdx] ?? ''));
					if ($rawVal === '') {
						continue;
					}
					if ($this->upsertAssessmentEntry($course, $assessment, $uid, $actorUid, $rawVal, $valueMode)) {
						$importedEntries++;
					}
				}
			}
		}

		return [
			'createdItems' => $createdItems,
			'updatedItems' => $updatedItems,
			'importedEntries' => $importedEntries,
			'skippedRows' => $skippedRows,
		];
	}

	/**
	 * @return array{0: HueRound, 1: bool}
	 */
	private function findOrCreateHomeworkRound(int $courseId, string $actorUid, string $title, string $dueDate, float $maxPoints, int $now): array {
		foreach ($this->hueRoundMapper->findByCourseIds([$courseId]) as $existing) {
			if (mb_strtolower(trim($existing->getTitle())) === mb_strtolower($title) && $existing->getDueDate() === $dueDate) {
				return [$existing, false];
			}
		}
		$round = new HueRound();
		$round->setCourseId($courseId);
		$round->setTitle($title);
		$round->setDueDate($dueDate);
		$round->setDueTime('23:59');
		$round->setMaxPoints(round($maxPoints, 2));
		$round->setAllowLate(0);
		$round->setCreatedBy($actorUid);
		$round->setCreatedAt($now);
		return [$this->hueRoundMapper->insert($round), true];
	}

	/**
	 * Trägt einen HÜ-Wert ein – mit denselben Regeln wie die HÜ-Tabelle (`HueRoundController::applyGrade`):
	 * Punkte nur von 0 bis Maximum, „nicht gemacht“ nur bei HÜ mit Punkten und ohne Abgabe,
	 * HÜ ohne Punkte werden nur abgehakt (geprüft). Ungültige Werte werden übersprungen.
	 */
	private function upsertHomeworkEntry(Course $course, HueRound $round, string $uid, string $actorUid, string $actorName, string $rawVal, int $now, bool $returnImmediately): bool {
		$low = mb_strtolower($rawVal);
		$maxPoints = (float)$round->getMaxPoints();
		$sub = $this->hueSubmissionMapper->findByRoundAndStudent($round->getId(), $uid);
		$notDone = false;

		if ($maxPoints <= 0) {
			if (!in_array($low, ['✓', '✔', 'ok', 'ja', 'erledigt', 'geprüft', '1'], true)) {
				return false;
			}
			$grade = null;
		} elseif (in_array($low, ['x', '-', '–', 'n', 'f', 'fehlt', 'nicht gemacht'], true)) {
			if ($sub !== null && $sub->getUploadedAt() !== null) {
				// Es liegt eine Abgabe vor: „nicht gemacht“ passt nicht (wie in der HÜ-Tabelle).
				return false;
			}
			$notDone = true;
			$grade = 0.0;
		} else {
			$pts = $this->parseFloatOrNull($rawVal);
			if ($pts === null) {
				return false;
			}
			$grade = round($pts, 2);
			if ($grade < 0 || $grade > $maxPoints) {
				return false;
			}
		}

		$isNew = $sub === null;
		if ($sub === null) {
			$sub = new HueSubmission();
			$sub->setRoundId($round->getId());
			$sub->setStudentUid($uid);
		}
		$sub->setGrade($grade);
		$sub->setNotDone($notDone ? 1 : 0);
		$sub->setGradedAt($now);
		$sub->setGradedBy($actorUid);
		$newlyReturned = false;
		if ($returnImmediately && $sub->getReturnedAt() === null) {
			$sub->setReturnedAt($now);
			$newlyReturned = true;
		}
		$sub = $isNew ? $this->hueSubmissionMapper->insert($sub) : $this->hueSubmissionMapper->update($sub);

		$maxStr = rtrim(rtrim(number_format($maxPoints, 2, '.', ''), '0'), '.');
		$gradeStr = $grade !== null ? rtrim(rtrim(number_format($grade, 2, '.', ''), '0'), '.') : '';
		$detail = $maxPoints > 0
			? ($notDone ? "Nicht gemacht (0/{$maxStr} Punkte)" : "{$gradeStr}/{$maxStr} Punkte")
			: 'Geprüft (ohne Punkte)';
		$this->hueEventMapper->logEvent($round->getId(), $uid, 'graded', $actorName, 'Import: ' . $detail);
		if ($newlyReturned) {
			$this->hueEventMapper->logEvent($round->getId(), $uid, 'returned', $actorName, 'Import: zurückgegeben');
		}
		if ($sub->getReturnedAt() !== null) {
			$this->notificationService->notifySubmissionGraded($course, $round, $uid, $grade);
		}
		return true;
	}

	/**
	 * @return array{0: Observation, 1: bool}
	 */
	private function findOrCreateObservation(int $courseId, string $title, string $date, float $maxPoints, int $now): array {
		foreach ($this->observationMapper->findByCourseId($courseId) as $existing) {
			if (mb_strtolower(trim($existing->getTitle())) === mb_strtolower($title) && $existing->getDate() === $date) {
				return [$existing, false];
			}
		}
		$obs = new Observation();
		$obs->setCourseId($courseId);
		$obs->setTitle($title);
		$obs->setDate($date);
		$obs->setMaxPoints(round($maxPoints, 2));
		$obs->setCreatedAt($now);
		return [$this->observationMapper->insert($obs), true];
	}

	/**
	 * @return array{0: Assessment, 1: bool}
	 */
	private function findOrCreateAssessment(int $courseId, string $type, string $title, string $date, float $maxPoints, int $now): array {
		foreach ($this->assessmentMapper->findByCourseId($courseId) as $existing) {
			if (mb_strtolower(trim($existing->getTitle())) === mb_strtolower($title) && $existing->getDate() === $date) {
				return [$existing, false];
			}
		}
		$a = new Assessment();
		$a->setCourseId($courseId);
		$a->setType($type);
		$a->setTitle($title);
		$a->setDate($date);
		$a->setMaxPoints(round($maxPoints, 2));
		$a->setGradingScale(json_encode(GradingService::DEFAULT_AUSTRIAN_SCALE, JSON_THROW_ON_ERROR));
		$a->setIsCounted(1);
		$a->setCreatedAt($now);
		return [$this->assessmentMapper->insert($a), true];
	}

	/**
	 * Trägt Punkte, eine direkte Note oder „abwesend“ ein – wie `AssessmentController::grade`
	 * (Protokoll, Benachrichtigung bei geänderter Note). „Nacharbeit / Ersatz“ und der
	 * interne Kommentar bleiben unverändert.
	 */
	private function upsertAssessmentEntry(Course $course, Assessment $assessment, string $uid, string $actorUid, string $rawVal, string $valueMode): bool {
		$low = mb_strtolower($rawVal);
		$isAbsent = false;
		$points = null;
		$grade = null;

		if (in_array($low, ['abwesend', 'a', 'entschuldigt', 'krank', 'fehlt'], true)) {
			$isAbsent = true;
		} elseif ($valueMode === 'grade') {
			$num = $this->parseFloatOrNull($rawVal);
			if ($num === null || floor($num) !== $num) {
				return false;
			}
			$intGrade = (int)$num;
			if ($intGrade < 1 || $intGrade > 5) {
				return false;
			}
			$grade = $intGrade;
		} else {
			$pts = $this->parseFloatOrNull($rawVal);
			if ($pts === null) {
				return false;
			}
			$points = round($pts, 2);
			if ($points < 0 || $points > (float)$assessment->getMaxPoints()) {
				return false;
			}
			$scale = $assessment->getScaleThresholds();
			if ($scale === []) {
				$scale = GradingService::DEFAULT_AUSTRIAN_SCALE;
			}
			$grade = $this->gradingService->calculateGradeFromPoints($points, (float)$assessment->getMaxPoints(), $scale);
		}

		$existing = $this->assessmentResultMapper->findByAssessmentStudent($assessment->getId(), $uid);
		$oldSnap = $existing !== null ? [
			'points' => $existing->getPoints(),
			'grade' => $existing->getGrade(),
			'isAbsent' => $existing->isAbsent(),
			'isMadeUp' => $existing->isMadeUp(),
			'note' => $existing->getNote(),
		] : null;
		$isNew = $existing === null;
		if ($existing === null) {
			$existing = new AssessmentResult();
			$existing->setAssessmentId($assessment->getId());
			$existing->setStudentUid($uid);
		}
		$previousGrade = $existing->getGrade();
		$existing->setPoints($points);
		$existing->setGrade($grade);
		$existing->setIsAbsent($isAbsent ? 1 : 0);
		if ($isNew) {
			$this->assessmentResultMapper->insert($existing);
		} else {
			$this->assessmentResultMapper->update($existing);
		}

		$newSnap = [
			'points' => $existing->getPoints(),
			'grade' => $existing->getGrade(),
			'isAbsent' => $existing->isAbsent(),
			'isMadeUp' => $existing->isMadeUp(),
			'note' => $existing->getNote(),
		];
		if ($oldSnap !== $newSnap) {
			$this->gradeAuditService->recordAssessmentChange(
				$assessment->getCourseId(),
				$assessment->getId(),
				$uid,
				$actorUid,
				$isNew ? 'created' : 'updated',
				$oldSnap,
				$newSnap,
			);
		}

		if ($grade !== null && $grade !== $previousGrade) {
			$this->notificationService->notifyAssessmentGraded($course, $assessment, $uid, $grade);
		}
		return true;
	}

	/**
	 * Erlaubte Arten beim Import. Wiederholungen nicht: Sie brauchen eine Verknüpfung
	 * mit dem Original (`repeat_of_id`), die der Import nicht herstellen kann.
	 *
	 * @return array<string, bool>
	 */
	private function allowedAssessmentTypes(int $courseId): array {
		$allowed = [
			Assessment::TYPE_SCHULARBEIT => true,
			Assessment::TYPE_TEST => true,
			Assessment::TYPE_MUENDLICH => true,
		];
		foreach ($this->courseGradeTypeMapper->findByCourseId($courseId) as $ct) {
			$allowed[$ct->getTypeKey()] = true;
		}
		return $allowed;
	}

	/**
	 * @param array<int, array{name: string, rows: array<int, array<int, string>>}> $sheets
	 */
	private function autoSelectSheet(array $sheets, string $targetType): int {
		$keywords = match ($targetType) {
			self::TARGET_HOMEWORK => ['hausübung', 'hausuebung', 'hü', 'hue'],
			self::TARGET_OBSERVATIONS => ['überprüfung', 'ueberpruefung', 'beobachtung'],
			self::TARGET_ASSESSMENTS => ['arbeiten', 'schularbeit', 'test', 'prüfung', 'pruefung'],
			default => [],
		};
		foreach ($sheets as $idx => $sheet) {
			$low = mb_strtolower($sheet['name']);
			foreach ($keywords as $kw) {
				if (str_contains($low, $kw)) {
					return $idx;
				}
			}
		}
		return 0;
	}

	/**
	 * @return array{
	 *   roster: array<int, array{uid: string, displayName: string}>,
	 *   byKey: array<string, array{uid: string, displayName: string}>,
	 *   byName: array<string, array{uid: string, displayName: string}>,
	 *   bySurname: array<string, array{uid: string, displayName: string}|null>
	 * }
	 */
	private function buildStudentMatcher(int $courseId): array {
		$uids = $this->courseStudentMapper->findStudentUidsByCourseId($courseId);
		$resolved = $this->studentService->resolveRosterByKeys($uids);
		$studentIds = [];
		foreach ($uids as $uid) {
			$id = StudentMapper::parseStudentId($uid);
			if ($id !== null) {
				$studentIds[] = $id;
			}
		}
		$dbStudents = [];
		if ($studentIds !== []) {
			foreach ($this->studentMapper->findByIds(array_values(array_unique($studentIds))) as $st) {
				$dbStudents[$st->getStudentKey()] = $st;
			}
		}

		$roster = [];
		$byKey = [];
		$byName = [];
		$bySurname = [];

		foreach ($resolved as $row) {
			$uid = (string)$row['uid'];
			$displayName = (string)$row['displayName'];
			$entry = ['uid' => $uid, 'displayName' => $displayName];
			$roster[] = $entry;

			$byKey[mb_strtolower($uid)] = $entry;
			if (!empty($row['email'])) {
				$byKey[mb_strtolower((string)$row['email'])] = $entry;
			}

			$normDisplay = $this->normalizeName($displayName);
			if ($normDisplay !== '') {
				$byName[$normDisplay] = $entry;
				$parts = explode(' ', $normDisplay);
				if (count($parts) >= 2) {
					$reversed = implode(' ', array_reverse($parts));
					$byName[$reversed] = $entry;
				}
			}

			$st = $dbStudents[$uid] ?? null;
			if ($st !== null) {
				if ($st->getSchkz() !== null && $st->getSchkz() !== '') {
					$byKey[mb_strtolower($st->getSchkz())] = $entry;
				}
				if ($st->getNcUid() !== null && $st->getNcUid() !== '') {
					$byKey[mb_strtolower($st->getNcUid())] = $entry;
				}
				$first = $this->normalizeName($st->getFirstName());
				$last = $this->normalizeName($st->getLastName());
				if ($first !== '' && $last !== '') {
					$byName["{$first} {$last}"] = $entry;
					$byName["{$last} {$first}"] = $entry;
				}
				if ($last !== '') {
					$bySurname[$last] = array_key_exists($last, $bySurname) ? null : $entry;
				}
			}
		}

		return [
			'roster' => $roster,
			'byKey' => $byKey,
			'byName' => $byName,
			'bySurname' => $bySurname,
		];
	}

	/**
	 * @param array<int, string> $row
	 * @param array<string, mixed> $matcher
	 */
	private function rowMatchesStudent(array $row, array $matcher): bool {
		foreach ($row as $cell) {
			if ($this->matchCellToStudent($cell, $matcher) !== null) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<int, array<int, string>> $dataRows
	 * @param array<string, mixed> $matcher
	 */
	private function columnLooksLikeStudentIdentifier(array $dataRows, int $colIdx, array $matcher): bool {
		$sample = array_slice($dataRows, 0, min(10, count($dataRows)));
		$matches = 0;
		$nonEmpty = 0;
		foreach ($sample as $r) {
			$val = trim($r[$colIdx] ?? '');
			if ($val === '') {
				continue;
			}
			$nonEmpty++;
			if ($this->matchCellToStudent($val, $matcher) !== null) {
				$matches++;
			}
		}
		if ($nonEmpty === 0) {
			return false;
		}
		return $matches >= max(1, (int)ceil($nonEmpty * 0.3));
	}

	/**
	 * @param array<int, string> $row
	 * @param int[] $idColIndices
	 * @param array<string, mixed> $matcher
	 * @return array{uid: string, displayName: string}|null
	 */
	private function matchRowToStudent(array $row, array $idColIndices, array $matcher): ?array {
		foreach ($idColIndices as $ic) {
			$cell = trim($row[$ic] ?? '');
			$hit = $this->matchCellToStudent($cell, $matcher);
			if ($hit !== null) {
				return $hit;
			}
		}
		// Kombinierte Vorname + Nachname Spalten probieren
		if (count($idColIndices) >= 2) {
			$combined = [];
			foreach ($idColIndices as $ic) {
				$val = trim($row[$ic] ?? '');
				if ($val !== '' && !str_contains($val, '@') && preg_match('/^\d+$/', $val) !== 1) {
					$combined[] = $val;
				}
			}
			if (count($combined) >= 2) {
				$hit = $this->matchCellToStudent(implode(' ', $combined), $matcher);
				if ($hit !== null) {
					return $hit;
				}
			}
		}
		return null;
	}

	/**
	 * @param array<string, mixed> $matcher
	 * @return array{uid: string, displayName: string}|null
	 */
	private function matchCellToStudent(string $raw, array $matcher): ?array {
		$trimmed = trim($raw);
		if ($trimmed === '') {
			return null;
		}
		$low = mb_strtolower($trimmed);
		if (isset($matcher['byKey'][$low])) {
			return $matcher['byKey'][$low];
		}
		$norm = $this->normalizeName($trimmed);
		if ($norm !== '' && isset($matcher['byName'][$norm])) {
			return $matcher['byName'][$norm];
		}
		if ($norm !== '' && !str_contains($norm, ' ') && isset($matcher['bySurname'][$norm]) && $matcher['bySurname'][$norm] !== null) {
			return $matcher['bySurname'][$norm];
		}
		return null;
	}

	private function normalizeName(string $name): string {
		$s = mb_strtolower(trim($name));
		$s = str_replace(['ä', 'ö', 'ü', 'ß'], ['ae', 'oe', 'ue', 'ss'], $s);
		$s = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $s) ?? $s;
		$s = preg_replace('/\s+/', ' ', $s) ?? $s;
		return trim($s);
	}

	private function isIdentifierHeader(string $header): bool {
		$low = mb_strtolower(trim($header));
		if ($low === '') {
			return false;
		}
		return in_array($low, [
			'schkz', 'schüler', 'schueler', 'name', 'schülername', 'schuelername',
			'familienname', 'nachname', 'vorname', 'e-mail', 'email', 'mail', 'uid', 'id',
		], true);
	}

	private function isSummaryHeader(string $header): bool {
		$low = mb_strtolower(trim($header));
		if ($low === '') {
			return false;
		}
		foreach (['summe', 'nicht gemacht (x)', 'notenvorschlag', 'endnote', 'jahres-/endnote', 'bemerkung'] as $kw) {
			if ($low === $kw || str_starts_with($low, 'summe ')) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return array{title: string, date: string, maxPoints: float, assessmentType: string, valueMode: string}
	 */
	private function parseColumnMetadata(
		string $rawHeader,
		string $targetType,
		int $autoNum,
		string $today,
		float $maxObserved,
		string $schoolYear,
	): array {
		$title = trim($rawHeader);
		$valueMode = 'points';
		if (preg_match('/\[note\]/i', $title) === 1 || preg_match('/\bnote\b/i', $title) === 1) {
			$valueMode = 'grade';
		}
		$title = trim(preg_replace('/\[(punkte|note)\]/i', '', $title) ?? $title);

		$date = $today;
		$maxPoints = match ($targetType) {
			self::TARGET_HOMEWORK => $maxObserved > 2 ? ceil($maxObserved) : 2.0,
			self::TARGET_OBSERVATIONS => $maxObserved > 0 ? ceil($maxObserved) : 10.0,
			self::TARGET_ASSESSMENTS => $maxObserved > 0 ? ceil($maxObserved) : 100.0,
			default => 10.0,
		};

		// Format wie „HÜ 1 (2026-12-10, max 2 P.)“
		if (preg_match('/\(([^)]*)\)\s*$/', $title, $m)) {
			$inside = $m[1];
			$titleWithoutParen = trim(substr($title, 0, -strlen($m[0])));
			if ($titleWithoutParen !== '') {
				$title = $titleWithoutParen;
			}
			if (preg_match('/(\d{4}-\d{2}-\d{2})/', $inside, $dm)) {
				$date = $dm[1];
			} elseif (preg_match('/(\d{1,2})\.(\d{1,2})\.(\d{4})/', $inside, $dm)) {
				$date = sprintf('%04d-%02d-%02d', (int)$dm[3], (int)$dm[2], (int)$dm[1]);
			} elseif (preg_match('/(\d{1,2})\.(\d{1,2})\./', $inside, $dm)) {
				$date = $this->resolveDayMonthToSchoolYear((int)$dm[1], (int)$dm[2], $schoolYear);
			}
			if (preg_match('/max\s*([0-9]+(?:[.,][0-9]+)?)/i', $inside, $pm)) {
				$maxPoints = (float)str_replace(',', '.', $pm[1]);
			}
		} else {
			if (preg_match('/(\d{4}-\d{2}-\d{2})/', $title, $dm)) {
				$date = $dm[1];
			} elseif (preg_match('/(\d{1,2})\.(\d{1,2})\.(\d{4})/', $title, $dm)) {
				$date = sprintf('%04d-%02d-%02d', (int)$dm[3], (int)$dm[2], (int)$dm[1]);
			}
		}

		if ($title === '') {
			$prefix = match ($targetType) {
				self::TARGET_HOMEWORK => 'Hausübung',
				self::TARGET_OBSERVATIONS => 'Überprüfung',
				self::TARGET_ASSESSMENTS => 'Arbeit',
				default => 'Eintrag',
			};
			$title = "{$prefix} {$autoNum}";
		}

		$assessmentType = Assessment::TYPE_SCHULARBEIT;
		$lowTitle = mb_strtolower($title);
		if (str_contains($lowTitle, 'test')) {
			$assessmentType = Assessment::TYPE_TEST;
		} elseif (str_contains($lowTitle, 'mündl') || str_contains($lowTitle, 'muendl')) {
			$assessmentType = Assessment::TYPE_MUENDLICH;
		}

		return [
			'title' => $title,
			'date' => $date,
			'maxPoints' => $maxPoints,
			'assessmentType' => $assessmentType,
			'valueMode' => $valueMode,
		];
	}

	private function resolveDayMonthToSchoolYear(int $day, int $month, string $schoolYear): string {
		$startYear = (int)substr($schoolYear, 0, 4);
		if ($startYear < 2000) {
			$startYear = (int)date('Y');
		}
		$year = $month >= 8 ? $startYear : ($startYear + 1);
		return sprintf('%04d-%02d-%02d', $year, $month, $day);
	}

	private function parseFloatOrNull(string $raw): ?float {
		$clean = str_replace(',', '.', trim($raw));
		if ($clean === '' || !is_numeric($clean)) {
			return null;
		}
		return (float)$clean;
	}

	/**
	 * @param array<int, array<string, mixed>> $students
	 * @return array<string, string>
	 */
	private function buildSchkzMap(array $students): array {
		$ids = [];
		$map = [];
		foreach ($students as $stu) {
			$uid = (string)$stu['studentUid'];
			$id = StudentMapper::parseStudentId($uid);
			if ($id !== null) {
				$ids[] = $id;
			}
		}
		if ($ids !== []) {
			foreach ($this->studentMapper->findByIds(array_values(array_unique($ids))) as $student) {
				$map[$student->getStudentKey()] = $student->getSchkz() ?? '';
			}
		}
		return $map;
	}

	private function assertValidTargetType(string $targetType): void {
		if (!in_array($targetType, [self::TARGET_HOMEWORK, self::TARGET_OBSERVATIONS, self::TARGET_ASSESSMENTS], true)) {
			throw new RuntimeException('Ungültiger Import-Bereich.');
		}
	}

	private function todayVienna(): string {
		return (new DateTimeImmutable('now', new DateTimeZone('Europe/Vienna')))->format('Y-m-d');
	}
}
