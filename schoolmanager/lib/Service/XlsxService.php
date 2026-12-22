<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Service;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Reiner PHP-OOXML (.xlsx) Writer & Reader sowie intelligenter Text-/CSV-Tabellen-Parser
 * ohne externe Composer-Abhängigkeiten.
 */
class XlsxService {
	private const MAX_ZIP_ENTRY_BYTES = 20 * 1024 * 1024;
	private const MAX_TOTAL_UNCOMPRESSED_BYTES = 50 * 1024 * 1024;
	private const MAX_SHEETS = 20;
	private const MAX_ROWS = 5000;
	private const MAX_COLS = 200;

	/**
	 * @param array<int, array{name: string, rows: array<int, array<int, string|int|float|null>>}> $sheets
	 */
	public function buildWorkbook(array $sheets): string {
		if ($sheets === []) {
			throw new RuntimeException('Mindestens ein Tabellenblatt erforderlich.');
		}
		if (!class_exists(ZipArchive::class)) {
			throw new RuntimeException('PHP-Erweiterung zip (ZipArchive) ist nicht verfügbar.');
		}

		$tmp = tempnam(sys_get_temp_dir(), 'sm_xlsx_');
		if ($tmp === false) {
			throw new RuntimeException('Temporäre Datei konnte nicht erstellt werden.');
		}

		$zip = new ZipArchive();
		if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
			@unlink($tmp);
			throw new RuntimeException('XLSX-Archiv konnte nicht geöffnet werden.');
		}

		$normalizedSheets = [];
		$usedNames = [];
		foreach ($sheets as $idx => $sheet) {
			$name = $this->sanitizeSheetName((string)$sheet['name'], $idx + 1, $usedNames);
			$usedNames[$name] = true;
			$normalizedSheets[] = [
				'name' => $name,
				'rows' => $sheet['rows'],
			];
		}

		$zip->addFromString('[Content_Types].xml', $this->buildContentTypesXml(count($normalizedSheets)));
		$zip->addFromString('_rels/.rels', $this->buildRootRelsXml());
		$zip->addFromString('xl/workbook.xml', $this->buildWorkbookXml($normalizedSheets));
		$zip->addFromString('xl/_rels/workbook.xml.rels', $this->buildWorkbookRelsXml(count($normalizedSheets)));
		$zip->addFromString('xl/styles.xml', $this->buildStylesXml());

		foreach ($normalizedSheets as $idx => $sheet) {
			$sheetNum = $idx + 1;
			$zip->addFromString("xl/worksheets/sheet{$sheetNum}.xml", $this->buildWorksheetXml($sheet['rows']));
		}

		$zip->close();
		$bytes = file_get_contents($tmp);
		@unlink($tmp);

		if ($bytes === false) {
			throw new RuntimeException('XLSX-Datei konnte nicht gelesen werden.');
		}
		return $bytes;
	}

	/**
	 * Parst eine .xlsx-Datei oder einen Rohtext / eine CSV-Datei in Tabellenblätter.
	 *
	 * @return array<int, array{name: string, rows: array<int, array<int, string>>}>
	 */
	public function parseSpreadsheet(string $rawBytes, string $fileName = ''): array {
		$isZip = str_starts_with($rawBytes, "PK\x03\x04")
			|| str_ends_with(mb_strtolower($fileName), '.xlsx');

		if ($isZip) {
			return $this->parseXlsx($rawBytes);
		}

		return [[
			'name' => 'Eingabe',
			'rows' => $this->parseRawText($rawBytes),
		]];
	}

	/**
	 * Erkennt automatisch Tabellen- und Listenstrukturen aus kopiertem Text
	 * (Excel, LibreOffice, WebUntis, CSV, Doppelpunkt-/Leerzeichen-Listen).
	 *
	 * @return array<int, array<int, string>>
	 */
	public function parseRawText(string $rawText): array {
		$text = $this->normalizeUtf8($rawText);
		$text = str_replace(["\r\n", "\r"], "\n", $text);
		$rawLines = explode("\n", $text);

		$lines = [];
		foreach ($rawLines as $line) {
			if (trim($line) !== '') {
				$lines[] = $line;
			}
		}
		if ($lines === []) {
			return [];
		}

		$delimiter = $this->detectDelimiter($lines);
		$rows = [];

		if ($delimiter === "\t" || $delimiter === '|' || $delimiter === ';' || $delimiter === ',') {
			if ($delimiter === ';' || $delimiter === ',') {
				$rows = $this->parseCsvLines($lines, $delimiter);
			} else {
				foreach ($lines as $line) {
					$cells = array_map(static fn(string $c): string => trim($c), explode($delimiter, $line));
					$rows[] = $cells;
				}
			}
		} elseif ($delimiter === ':') {
			foreach ($lines as $line) {
				$pos = strpos($line, ':');
				if ($pos === false) {
					$rows[] = [trim($line)];
					continue;
				}
				$left = trim(substr($line, 0, $pos));
				$right = trim(substr($line, $pos + 1));
				$tokens = $right === '' ? [] : (preg_split('/\s+/', $right) ?: [$right]);
				$rows[] = [$left, ...$tokens];
			}
		} elseif ($delimiter === 'multi_space') {
			foreach ($lines as $line) {
				$parts = preg_split('/\s{2,}/', trim($line)) ?: [trim($line)];
				$rows[] = array_map(static fn(string $c): string => trim($c), $parts);
			}
		} else {
			// Freie Zeilen wie „Max Mustermann 18“ oder „Mustermann Max 2 1 x“
			foreach ($lines as $line) {
				$rows[] = $this->splitTrailingTokens(trim($line));
			}
		}

		$maxCols = 0;
		foreach ($rows as $row) {
			$maxCols = max($maxCols, count($row));
		}
		if ($maxCols === 0) {
			return [];
		}

		foreach ($rows as $i => $row) {
			while (count($row) < $maxCols) {
				$row[] = '';
			}
			$rows[$i] = $row;
		}

		return $rows;
	}

	/**
	 * @return array<int, array{name: string, rows: array<int, array<int, string>>}>
	 */
	private function parseXlsx(string $rawBytes): array {
		if (!class_exists(ZipArchive::class)) {
			throw new RuntimeException('PHP-Erweiterung zip (ZipArchive) ist nicht verfügbar.');
		}
		$tmp = tempnam(sys_get_temp_dir(), 'sm_read_');
		if ($tmp === false) {
			throw new RuntimeException('Temporäre Datei konnte nicht erstellt werden.');
		}
		file_put_contents($tmp, $rawBytes);

		$zip = new ZipArchive();
		if ($zip->open($tmp) !== true) {
			@unlink($tmp);
			throw new RuntimeException('Die XLSX-Datei konnte nicht geöffnet werden.');
		}

		try {
			$totalBytes = 0;
			$sharedStrings = $this->readSharedStrings($zip, $totalBytes);
			$sheetEntries = $this->readWorkbookSheetMap($zip, $totalBytes);
			$result = [];

			foreach ($sheetEntries as $entry) {
				$xmlStr = $this->readZipEntry($zip, $entry['path'], $totalBytes);
				if ($xmlStr === null) {
					continue;
				}
				$rows = $this->parseWorksheetXml($xmlStr, $sharedStrings);
				$result[] = [
					'name' => $entry['name'],
					'rows' => $rows,
				];
			}

			if ($result === []) {
				throw new RuntimeException('Keine Tabellenblätter in der XLSX-Datei gefunden.');
			}
			return $result;
		} finally {
			$zip->close();
			@unlink($tmp);
		}
	}

	/**
	 * @return string[]
	 */
	private function readSharedStrings(ZipArchive $zip, int &$totalBytes): array {
		$xmlStr = $this->readZipEntry($zip, 'xl/sharedStrings.xml', $totalBytes);
		if ($xmlStr === null) {
			return [];
		}
		$xml = $this->loadXml($xmlStr);
		if (!$xml instanceof SimpleXMLElement) {
			return [];
		}
		$strings = [];
		foreach ($xml->si as $si) {
			if (isset($si->t)) {
				$strings[] = (string)$si->t;
			} else {
				$buf = '';
				foreach ($si->r as $run) {
					$buf .= (string)($run->t ?? '');
				}
				$strings[] = $buf;
			}
		}
		return $strings;
	}

	/**
	 * @return array<int, array{name: string, path: string}>
	 */
	private function readWorkbookSheetMap(ZipArchive $zip, int &$totalBytes): array {
		$wbStr = $this->readZipEntry($zip, 'xl/workbook.xml', $totalBytes);
		$relsStr = $this->readZipEntry($zip, 'xl/_rels/workbook.xml.rels', $totalBytes);
		if ($wbStr === null) {
			return [];
		}

		$relTargets = [];
		if ($relsStr !== null) {
			$relsXml = $this->loadXml($relsStr);
			if ($relsXml instanceof SimpleXMLElement) {
				foreach ($relsXml->Relationship as $rel) {
					$id = (string)$rel['Id'];
					$target = ltrim((string)$rel['Target'], '/');
					if (!str_starts_with($target, 'xl/')) {
						$target = 'xl/' . $target;
					}
					$relTargets[$id] = $target;
				}
			}
		}

		$wbXml = $this->loadXml($wbStr);
		if (!$wbXml instanceof SimpleXMLElement) {
			return [];
		}

		$sheets = [];
		$fallbackIdx = 1;
		if (isset($wbXml->sheets->sheet)) {
			foreach ($wbXml->sheets->sheet as $sheetEl) {
				if (count($sheets) >= self::MAX_SHEETS) {
					throw new RuntimeException('Die XLSX-Datei enthält zu viele Tabellenblätter (max. ' . self::MAX_SHEETS . ').');
				}
				$name = (string)($sheetEl['name'] ?? ('Blatt ' . $fallbackIdx));
				$rAttrs = $sheetEl->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
				$rId = $rAttrs !== null ? (string)($rAttrs['id'] ?? '') : '';
				$path = $relTargets[$rId] ?? ("xl/worksheets/sheet{$fallbackIdx}.xml");
				$sheets[] = ['name' => $name, 'path' => $path];
				$fallbackIdx++;
			}
		}
		return $sheets;
	}

	/**
	 * @param string[] $sharedStrings
	 * @return array<int, array<int, string>>
	 */
	private function parseWorksheetXml(string $xmlStr, array $sharedStrings): array {
		$xml = $this->loadXml($xmlStr);
		if (!$xml instanceof SimpleXMLElement || !isset($xml->sheetData->row)) {
			return [];
		}

		$rows = [];
		$maxCol = 0;

		foreach ($xml->sheetData->row as $rowEl) {
			$rowValues = [];
			$fallbackCol = 0;
			foreach ($rowEl->c as $cellEl) {
				$ref = (string)($cellEl['r'] ?? '');
				$colIdx = $ref !== '' ? $this->colRefToIndex($ref) : $fallbackCol;
				$fallbackCol = $colIdx + 1;

				$type = (string)($cellEl['t'] ?? '');
				$val = '';
				if ($type === 's') {
					$idx = (int)($cellEl->v ?? -1);
					$val = $sharedStrings[$idx] ?? '';
				} elseif ($type === 'inlineStr') {
					if (isset($cellEl->is->t)) {
						$val = (string)$cellEl->is->t;
					} elseif (isset($cellEl->is->r)) {
						foreach ($cellEl->is->r as $run) {
							$val .= (string)($run->t ?? '');
						}
					}
				} elseif ($type === 'b') {
					$val = ((string)($cellEl->v ?? '0')) === '1' ? '1' : '0';
				} else {
					$val = (string)($cellEl->v ?? '');
				}
				$val = trim($val);
				// Leere Zellen, die nur formatiert sind, zählen nicht als Spalte.
				if ($val === '') {
					continue;
				}
				if ($colIdx >= self::MAX_COLS) {
					throw new RuntimeException('Die Tabelle enthält zu viele Spalten (max. ' . self::MAX_COLS . ').');
				}
				$maxCol = max($maxCol, $colIdx + 1);
				$rowValues[$colIdx] = $val;
			}

			// Komplett leere Zeilen überspringen
			$nonEmpty = false;
			foreach ($rowValues as $v) {
				if ($v !== '') {
					$nonEmpty = true;
					break;
				}
			}
			if (!$nonEmpty) {
				continue;
			}
			$rows[] = $rowValues;
			if (count($rows) > self::MAX_ROWS) {
				throw new RuntimeException('Die Tabelle enthält zu viele Zeilen (max. ' . self::MAX_ROWS . ').');
			}
		}

		if ($maxCol === 0) {
			return [];
		}

		$dense = [];
		foreach ($rows as $sparse) {
			$line = [];
			for ($c = 0; $c < $maxCol; $c++) {
				$line[] = $sparse[$c] ?? '';
			}
			$dense[] = $line;
		}
		return $dense;
	}

	private function colRefToIndex(string $cellRef): int {
		if (!preg_match('/^([A-Z]+)/i', $cellRef, $m)) {
			return 0;
		}
		$letters = strtoupper($m[1]);
		if (strlen($letters) > 4) {
			return self::MAX_COLS;
		}
		$idx = 0;
		for ($i = 0, $len = strlen($letters); $i < $len; $i++) {
			$idx = $idx * 26 + (ord($letters[$i]) - ord('A') + 1);
		}
		return max(0, $idx - 1);
	}

	private function readZipEntry(ZipArchive $zip, string $path, int &$totalBytes): ?string {
		$stat = $zip->statName($path);
		if ($stat === false) {
			return null;
		}
		$declaredSize = (int)($stat['size'] ?? 0);
		if (
			$declaredSize < 0
			|| $declaredSize > self::MAX_ZIP_ENTRY_BYTES
			|| $totalBytes + $declaredSize > self::MAX_TOTAL_UNCOMPRESSED_BYTES
		) {
			throw new RuntimeException('Die XLSX-Datei ist zu groß (entpacktes Limit überschritten).');
		}
		$content = $zip->getFromName($path);
		if ($content === false) {
			return null;
		}
		$actualSize = strlen($content);
		if (
			$actualSize > self::MAX_ZIP_ENTRY_BYTES
			|| $totalBytes + $actualSize > self::MAX_TOTAL_UNCOMPRESSED_BYTES
		) {
			throw new RuntimeException('Die XLSX-Datei ist zu groß (entpacktes Limit überschritten).');
		}
		$totalBytes += $actualSize;
		return $content;
	}

	private function loadXml(string $xmlStr): ?SimpleXMLElement {
		if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $xmlStr) === 1) {
			throw new RuntimeException('Ungültige XML-Struktur in der XLSX-Datei.');
		}
		$xml = @simplexml_load_string($xmlStr, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
		return $xml instanceof SimpleXMLElement ? $xml : null;
	}

	private function indexToColRef(int $index): string {
		$n = $index + 1;
		$ref = '';
		while ($n > 0) {
			$rem = ($n - 1) % 26;
			$ref = chr(65 + $rem) . $ref;
			$n = intdiv($n - 1, 26);
		}
		return $ref;
	}

	/**
	 * @param string[] $lines
	 */
	private function detectDelimiter(array $lines): string {
		$sample = array_slice($lines, 0, min(20, count($lines)));
		$count = count($sample);

		$tabLines = 0;
		$semiLines = 0;
		$pipeLines = 0;
		$colonLines = 0;
		$multiSpaceLines = 0;
		$commaCsvScore = 0;

		foreach ($sample as $line) {
			if (str_contains($line, "\t")) {
				$tabLines++;
			}
			if (str_contains($line, ';')) {
				$semiLines++;
			}
			if (str_contains($line, '|')) {
				$pipeLines++;
			}
			if (preg_match('/^[^:\d]+:\s*\S+/', $line) === 1) {
				$colonLines++;
			}
			if (preg_match('/\S\s{2,}\S/', $line) === 1) {
				$multiSpaceLines++;
			}
			// Komma als Trenner nur werten, wenn es kein deutsches Dezimalkomma ist
			$withoutDecimals = preg_replace('/\d,\d/', '', $line) ?? $line;
			$commaCount = substr_count($withoutDecimals, ',');
			if ($commaCount >= 2 || ($commaCount === 1 && preg_match('/,\s*[-+]?\d|,\s*(?:x|✓|abwesend|fehlt)\b/i', $withoutDecimals) === 1)) {
				$commaCsvScore++;
			}
		}

		$threshold = max(1, (int)ceil($count * 0.5));
		if ($tabLines >= $threshold) {
			return "\t";
		}
		if ($semiLines >= $threshold) {
			return ';';
		}
		if ($pipeLines >= $threshold) {
			return '|';
		}
		if ($commaCsvScore >= $threshold) {
			return ',';
		}
		if ($colonLines >= $threshold) {
			return ':';
		}
		if ($multiSpaceLines >= $threshold) {
			return 'multi_space';
		}
		return 'whitespace_trailing';
	}

	/**
	 * @param string[] $lines
	 * @return array<int, array<int, string>>
	 */
	private function parseCsvLines(array $lines, string $delimiter): array {
		$fh = fopen('php://temp', 'r+');
		if ($fh === false) {
			return [];
		}
		fwrite($fh, implode("\n", $lines));
		rewind($fh);

		$rows = [];
		while (($row = fgetcsv($fh, 0, $delimiter, '"', '\\')) !== false) {
			$cleaned = array_map(static fn($c): string => trim((string)$c), $row);
			$hasContent = false;
			foreach ($cleaned as $c) {
				if ($c !== '') {
					$hasContent = true;
					break;
				}
			}
			if ($hasContent) {
				$rows[] = $cleaned;
			}
		}
		fclose($fh);
		return $rows;
	}

	/**
	 * Trennt Werte-Tokens am Zeilenende ab (z. B. „Max Mustermann 2 1 x“ -> ["Max Mustermann", "2", "1", "x"]).
	 *
	 * @return array<int, string>
	 */
	private function splitTrailingTokens(string $line): array {
		$tokens = preg_split('/\s+/', $line) ?: [$line];
		if (count($tokens) <= 1) {
			return [$line];
		}

		$trailing = [];
		while (count($tokens) > 1) {
			$last = $tokens[count($tokens) - 1];
			if ($this->looksLikeValueToken($last)) {
				array_unshift($trailing, array_pop($tokens));
			} else {
				break;
			}
		}

		if ($trailing === []) {
			return [$line];
		}

		return [implode(' ', $tokens), ...$trailing];
	}

	private function looksLikeValueToken(string $token): bool {
		$low = mb_strtolower(trim($token));
		if ($low === '') {
			return false;
		}
		if (in_array($low, ['x', '-', '–', '✓', 'ok', 'ja', 'nein', 'fehlt', 'abwesend', 'a', 'krank', 'entschuldigt', 'n', 'f'], true)) {
			return true;
		}
		return preg_match('/^-?\d+(?:[.,]\d+)?$/', $low) === 1;
	}

	private function normalizeUtf8(string $raw): string {
		if (str_starts_with($raw, "\xEF\xBB\xBF")) {
			$raw = substr($raw, 3);
		}
		if (!mb_check_encoding($raw, 'UTF-8')) {
			$converted = @mb_convert_encoding($raw, 'UTF-8', 'Windows-1252, ISO-8859-1');
			if (is_string($converted)) {
				return $converted;
			}
		}
		return $raw;
	}

	/**
	 * @param array<string, bool> $usedNames
	 */
	private function sanitizeSheetName(string $name, int $index, array $usedNames): string {
		$clean = preg_replace('/[\\\\\\/?*:\\[\\]]+/', ' ', trim($name)) ?? '';
		$clean = trim($clean);
		if ($clean === '') {
			$clean = 'Blatt ' . $index;
		}
		$clean = mb_substr($clean, 0, 31);
		$base = $clean;
		$suffix = 2;
		while (isset($usedNames[$clean])) {
			$tag = ' (' . $suffix . ')';
			$clean = mb_substr($base, 0, 31 - mb_strlen($tag)) . $tag;
			$suffix++;
		}
		return $clean;
	}

	private function buildContentTypesXml(int $sheetCount): string {
		$overrides = '';
		for ($i = 1; $i <= $sheetCount; $i++) {
			$overrides .= "<Override PartName=\"/xl/worksheets/sheet{$i}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
		}
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
			. '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
			. '<Default Extension="xml" ContentType="application/xml"/>'
			. '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
			. '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
			. $overrides
			. '</Types>';
	}

	private function buildRootRelsXml(): string {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
			. '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
			. '</Relationships>';
	}

	/**
	 * @param array<int, array{name: string, rows: array<int, array<int, string|int|float|null>>}> $sheets
	 */
	private function buildWorkbookXml(array $sheets): string {
		$sheetNodes = '';
		foreach ($sheets as $idx => $sheet) {
			$id = $idx + 1;
			$escapedName = $this->xmlEscape($sheet['name']);
			$sheetNodes .= "<sheet name=\"{$escapedName}\" sheetId=\"{$id}\" r:id=\"rId{$id}\"/>";
		}
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
			. '<sheets>' . $sheetNodes . '</sheets>'
			. '</workbook>';
	}

	private function buildWorkbookRelsXml(int $sheetCount): string {
		$rels = '';
		for ($i = 1; $i <= $sheetCount; $i++) {
			$rels .= "<Relationship Id=\"rId{$i}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet{$i}.xml\"/>";
		}
		$styleId = $sheetCount + 1;
		$rels .= "<Relationship Id=\"rId{$styleId}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles\" Target=\"styles.xml\"/>";
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
			. $rels
			. '</Relationships>';
	}

	private function buildStylesXml(): string {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
			. '<fonts count="2">'
			. '<font><sz val="11"/><name val="Calibri"/></font>'
			. '<font><b/><sz val="11"/><name val="Calibri"/></font>'
			. '</fonts>'
			. '<fills count="3">'
			. '<fill><patternFill patternType="none"/></fill>'
			. '<fill><patternFill patternType="gray125"/></fill>'
			. '<fill><patternFill patternType="solid"><fgColor rgb="FFF2F4F7"/><bgColor indexed="64"/></patternFill></fill>'
			. '</fills>'
			. '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
			. '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
			. '<cellXfs count="2">'
			. '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
			. '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
			. '</cellXfs>'
			. '</styleSheet>';
	}

	/**
	 * @param array<int, array<int, string|int|float|null>> $rows
	 */
	private function buildWorksheetXml(array $rows): string {
		$colWidths = [];
		foreach ($rows as $row) {
			foreach ($row as $colIdx => $val) {
				$len = $val === null ? 0 : mb_strlen((string)$val);
				$colWidths[$colIdx] = max($colWidths[$colIdx] ?? 10, min(45, $len + 3));
			}
		}

		$colsXml = '';
		if ($colWidths !== []) {
			$colsXml = '<cols>';
			foreach ($colWidths as $idx => $w) {
				$cNum = $idx + 1;
				$colsXml .= "<col min=\"{$cNum}\" max=\"{$cNum}\" width=\"{$w}\" customWidth=\"1\"/>";
			}
			$colsXml .= '</cols>';
		}

		$sheetData = '<sheetData>';
		foreach ($rows as $rowIdx => $row) {
			$rNum = $rowIdx + 1;
			$styleAttr = $rowIdx === 0 ? ' s="1"' : '';
			$sheetData .= "<row r=\"{$rNum}\">";
			foreach ($row as $colIdx => $val) {
				if ($val === null || $val === '') {
					if ($rowIdx === 0) {
						$ref = $this->indexToColRef($colIdx) . $rNum;
						$sheetData .= "<c r=\"{$ref}\"{$styleAttr} t=\"inlineStr\"><is><t></t></is></c>";
					}
					continue;
				}
				$ref = $this->indexToColRef($colIdx) . $rNum;
				if (is_int($val) || is_float($val)) {
					$numStr = is_float($val) ? rtrim(rtrim(number_format($val, 4, '.', ''), '0'), '.') : (string)$val;
					if ($numStr === '' || $numStr === '-0') {
						$numStr = '0';
					}
					$sheetData .= "<c r=\"{$ref}\"{$styleAttr} t=\"n\"><v>{$numStr}</v></c>";
				} else {
					$escaped = $this->xmlEscape((string)$val);
					$sheetData .= "<c r=\"{$ref}\"{$styleAttr} t=\"inlineStr\"><is><t xml:space=\"preserve\">{$escaped}</t></is></c>";
				}
			}
			$sheetData .= '</row>';
		}
		$sheetData .= '</sheetData>';

		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
			. '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
			. $colsXml
			. $sheetData
			. '</worksheet>';
	}

	private function xmlEscape(string $value): string {
		$clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value) ?? '';
		return htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');
	}
}
