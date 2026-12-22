<?php

declare(strict_types=1);

/*
 * Eigenständiger Test für die Grenzen des XLSX-Imports (Spalten, Zeilen, entpackte Größe, DTD),
 * ohne Nextcloud: php .github/scripts/test-xlsx-limits.php
 */

use OCA\SchoolManager\Service\XlsxService;

require __DIR__ . '/../../schoolmanager/lib/Service/XlsxService.php';

const NS = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';

function workbook(string $sheetXml): string {
	$file = tempnam(sys_get_temp_dir(), 'sm_test_');
	$zip = new ZipArchive();
	$zip->open($file, ZipArchive::OVERWRITE);
	$zip->addFromString('xl/workbook.xml', '<workbook ' . NS . '><sheets><sheet name="a" sheetId="1"/></sheets></workbook>');
	$zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
	$zip->close();
	$bytes = (string)file_get_contents($file);
	unlink($file);
	return $bytes;
}

function sheet(string $firstCol, int $rows): string {
	$xml = '';
	for ($i = 1; $i <= $rows; $i++) {
		$xml .= '<row><c r="' . ($i === 1 ? $firstCol : 'A') . $i . '"><v>1</v></c></row>';
	}
	return '<worksheet ' . NS . '><sheetData>' . $xml . '</sheetData></worksheet>';
}

$service = new XlsxService();
$failed = 0;
$check = static function (string $what, bool $ok) use (&$failed): void {
	echo ($ok ? 'OK: ' : 'FEHLER: ') . $what . "\n";
	$failed += $ok ? 0 : 1;
};
$rejected = static function (string $bytes, string $message) use ($service): bool {
	try {
		$service->parseSpreadsheet($bytes, 'test.xlsx');
	} catch (RuntimeException $e) {
		return str_contains($e->getMessage(), $message);
	}
	return false;
};

$own = $service->parseSpreadsheet($service->buildWorkbook([['name' => 'Test', 'rows' => [['Name', 'Punkte'], ['Muster', 1.5]]]]), 'test.xlsx');
$check('eigener Export lässt sich wieder einlesen', $own[0]['rows'][1] === ['Muster', '1.5']);
$check('200 Spalten erlaubt', count($service->parseSpreadsheet(workbook(sheet('GR', 2)), 'test.xlsx')[0]['rows'][0]) === 200);
$check('201 Spalten abgelehnt', $rejected(workbook(sheet('GS', 2)), 'zu viele Spalten'));
$styled = '<worksheet ' . NS . '><sheetData><row><c r="A1"><v>1</v></c><c r="GS1" s="1"/></row></sheetData></worksheet>';
$check('leere formatierte Zelle in Spalte 201 zählt nicht', $service->parseSpreadsheet(workbook($styled), 'test.xlsx')[0]['rows'] === [['1']]);
$check('Spalte ZZZZZ abgelehnt', $rejected(workbook(sheet('ZZZZZ', 2)), 'zu viele Spalten'));
$check('5001 Zeilen abgelehnt', $rejected(workbook(sheet('A', 5001)), 'zu viele Zeilen'));
$check('21 MB entpackt abgelehnt', $rejected(workbook(str_repeat(' ', 21 * 1024 * 1024)), 'zu groß'));
$check('DOCTYPE abgelehnt', $rejected(workbook('<!DOCTYPE foo>' . sheet('A', 1)), 'Ungültige XML-Struktur'));

exit($failed === 0 ? 0 : 1);
