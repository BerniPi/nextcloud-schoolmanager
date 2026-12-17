<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Service;

use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Db\Assessment;
use OCA\SchoolManager\Db\Course;
use OCA\SchoolManager\Db\HueRound;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IAppData;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IConfig;
use RuntimeException;

class HueFileService {
	public const DEFAULT_MAX_UPLOAD_MB = 25;

	private const ALLOWED_EXTENSIONS = [
		'pdf', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'docx', 'odt', 'txt',
	];

	private const CONTENT_TYPES = [
		'pdf' => 'application/pdf',
		'png' => 'image/png',
		'jpg' => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'webp' => 'image/webp',
		'gif' => 'image/gif',
		'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'odt' => 'application/vnd.oasis.opendocument.text',
		'txt' => 'text/plain; charset=utf-8',
	];

	public function __construct(
		private readonly IAppData $appData,
		private readonly IRootFolder $rootFolder,
		private readonly IConfig $config,
	) {
	}

	public function getMaxUploadMb(): int {
		$mb = (int)$this->config->getAppValue(Application::APP_ID, 'max_upload_mb', (string)self::DEFAULT_MAX_UPLOAD_MB);
		return max(1, min(100, $mb));
	}

	public function getMaxUploadBytes(): int {
		return $this->getMaxUploadMb() * 1024 * 1024;
	}

	public function sanitizeFileName(string $name): string {
		$base = basename(str_replace('\\', '/', $name));
		$cleaned = preg_replace('/[<>:"\/\\\\|?*\x00-\x1f]/', '_', $base) ?? 'datei';
		$cleaned = trim($cleaned, ". \t\n\r\0\x0B");
		if ($cleaned === '') {
			return 'datei';
		}

		$ext = pathinfo($cleaned, PATHINFO_EXTENSION);
		$stem = pathinfo($cleaned, PATHINFO_FILENAME);
		$extPart = $ext !== '' ? '.' . $ext : '';
		$maxStem = max(1, 120 - strlen($extPart));
		$stemLimited = substr($stem, 0, $maxStem);
		if ($stemLimited === '') {
			$stemLimited = 'datei';
		}

		return trim($stemLimited . $extPart, ". \t\n\r\0\x0B") ?: 'datei';
	}

	public function sanitizeFolderSegment(string $name): string {
		$cleaned = preg_replace('/[<>:"\/\\\\|?*\x00-\x1f]/', '-', $name) ?? '';
		$cleaned = trim($cleaned, ". \t\n\r\0\x0B");
		if ($cleaned === '') {
			return 'Unbenannt';
		}
		return mb_substr($cleaned, 0, 80);
	}

	public function isAllowedExtension(string $name): bool {
		$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		return in_array($ext, self::ALLOWED_EXTENSIONS, true);
	}

	public function contentTypeForFileName(string $fileName): string {
		$ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
		return self::CONTENT_TYPES[$ext] ?? 'application/octet-stream';
	}

	/**
	 * Stores an Angabe file directly in the teacher's Nextcloud folder:
	 * SchoolManager/<SchoolYear>/<Class - Subject>/<RoundTitle>/_Angabe/<FileName>
	 *
	 * @param array{tmp_name: string, name: string, size: int, error: int} $uploadedFile
	 * @return array{path: string, name: string, size: int, fileId: int}
	 */
	public function storeAngabeForCourse(Course $course, HueRound $round, array $uploadedFile): array {
		$this->validateUpload($uploadedFile);
		$safeName = $this->sanitizeFileName((string)$uploadedFile['name']);
		$segments = $this->buildRoundSegments($course, $round);
		$segments[] = '_Angabe';

		$teacherUid = $course->getTeacherUid();
		$folder = $this->ensureUserFolder($teacherUid, $segments);
		$written = $this->writeUniqueToUserFolder($folder, $safeName, $uploadedFile['tmp_name']);
		$relPath = implode('/', $segments) . '/' . $written['name'];

		return [
			'path' => 'user:' . $teacherUid . ':/' . $relPath,
			'name' => $written['name'],
			'size' => (int)$uploadedFile['size'],
			'fileId' => $written['fileId'],
		];
	}

	/**
	 * Stores a teacher-only Musterlösung file directly in the teacher's Nextcloud folder:
	 * SchoolManager/<SchoolYear>/<Class - Subject>/<RoundTitle>/_Musterloesung/<FileName>
	 *
	 * @param array{tmp_name: string, name: string, size: int, error: int} $uploadedFile
	 * @return array{path: string, name: string, size: int, fileId: int}
	 */
	public function storeSolutionForCourse(Course $course, HueRound $round, array $uploadedFile): array {
		$this->validateUpload($uploadedFile);
		$safeName = $this->sanitizeFileName((string)$uploadedFile['name']);
		$segments = $this->buildRoundSegments($course, $round);
		$segments[] = '_Musterloesung';

		$teacherUid = $course->getTeacherUid();
		$folder = $this->ensureUserFolder($teacherUid, $segments);
		$written = $this->writeUniqueToUserFolder($folder, $safeName, $uploadedFile['tmp_name']);
		$relPath = implode('/', $segments) . '/' . $written['name'];

		return [
			'path' => 'user:' . $teacherUid . ':/' . $relPath,
			'name' => $written['name'],
			'size' => (int)$uploadedFile['size'],
			'fileId' => $written['fileId'],
		];
	}

	/**
	 * Stores a teacher-only file of an assessment (Angabe, Lösung …) in the teacher's Nextcloud folder:
	 * SchoolManager/<SchoolYear>/<Class - Subject>/Arbeiten/<Date Title>/<FileName>
	 *
	 * @param array{tmp_name: string, name: string, size: int, error: int} $uploadedFile
	 * @return array{path: string, name: string, size: int, fileId: int}
	 */
	public function storeAssessmentFile(Course $course, Assessment $assessment, array $uploadedFile): array {
		$this->validateUpload($uploadedFile);
		$safeName = $this->sanitizeFileName((string)$uploadedFile['name']);
		$segments = [
			'SchoolManager',
			$this->sanitizeFolderSegment($course->getSchoolYear()),
			$this->sanitizeFolderSegment($course->getGroupId() . ' - ' . $course->getSubject()),
			'Arbeiten',
			$this->sanitizeFolderSegment(trim($assessment->getDate() . ' ' . $assessment->getTitle())),
		];

		$teacherUid = $course->getTeacherUid();
		$folder = $this->ensureUserFolder($teacherUid, $segments);
		$written = $this->writeUniqueToUserFolder($folder, $safeName, $uploadedFile['tmp_name']);
		$relPath = implode('/', $segments) . '/' . $written['name'];

		return [
			'path' => 'user:' . $teacherUid . ':/' . $relPath,
			'name' => $written['name'],
			'size' => (int)$uploadedFile['size'],
			'fileId' => $written['fileId'],
		];
	}

	/**
	 * Stores a student submission directly in the teacher's Nextcloud folder:
	 * SchoolManager/<SchoolYear>/<Class - Subject>/<RoundTitle>/<StudentName>/<FileName>
	 *
	 * @param array{tmp_name: string, name: string, size: int, error: int} $uploadedFile
	 * @return array{path: string, name: string, size: int, fileId: int}
	 */
	public function storeSubmissionForCourse(
		Course $course,
		HueRound $round,
		string $studentDisplayName,
		array $uploadedFile,
	): array {
		$this->validateUpload($uploadedFile);
		$safeName = $this->sanitizeFileName((string)$uploadedFile['name']);
		$segments = $this->buildRoundSegments($course, $round);
		$segments[] = $this->sanitizeFolderSegment($studentDisplayName);

		$teacherUid = $course->getTeacherUid();
		$folder = $this->ensureUserFolder($teacherUid, $segments);
		$written = $this->writeUniqueToUserFolder($folder, $safeName, $uploadedFile['tmp_name']);
		$relPath = implode('/', $segments) . '/' . $written['name'];

		return [
			'path' => 'user:' . $teacherUid . ':/' . $relPath,
			'name' => $written['name'],
			'size' => (int)$uploadedFile['size'],
			'fileId' => $written['fileId'],
		];
	}

	/**
	 * @param array{tmp_name: string, name: string, size: int, error: int} $uploadedFile
	 * @return array{path: string, name: string, size: int}
	 */
	public function storeAngabe(int $roundId, array $uploadedFile): array {
		$this->validateUpload($uploadedFile);
		$safeName = $this->sanitizeFileName((string)$uploadedFile['name']);
		$folder = $this->ensureFolder(['angaben', (string)$roundId]);
		$this->writeOrUpdateFile($folder, $safeName, $uploadedFile['tmp_name']);

		return [
			'path' => 'angaben/' . $roundId . '/' . $safeName,
			'name' => $safeName,
			'size' => (int)$uploadedFile['size'],
		];
	}

	/**
	 * @param array{tmp_name: string, name: string, size: int, error: int} $uploadedFile
	 * @return array{path: string, name: string, size: int}
	 */
	public function storeSubmission(int $roundId, string $studentUid, array $uploadedFile, ?string $previousPath = null): array {
		$this->validateUpload($uploadedFile);
		$safeName = $this->sanitizeFileName((string)$uploadedFile['name']);
		$safeUid = preg_replace('/[^a-zA-Z0-9._-]/', '_', $studentUid) ?: 'student';
		$relativePath = 'submissions/' . $roundId . '/' . $safeUid . '/' . $safeName;

		if ($previousPath !== null && $previousPath !== $relativePath) {
			$this->deleteFile($previousPath);
		}

		$folder = $this->ensureFolder(['submissions', (string)$roundId, $safeUid]);
		$this->writeOrUpdateFile($folder, $safeName, $uploadedFile['tmp_name']);

		return [
			'path' => $relativePath,
			'name' => $safeName,
			'size' => (int)$uploadedFile['size'],
		];
	}

	/**
	 * @param array{tmp_name: string, name: string, size: int, error: int} $uploadedFile
	 * @return array{path: string, name: string, size: int}
	 */
	public function storeSubmissionFile(int $roundId, string $studentKey, array $uploadedFile): array {
		$this->validateUpload($uploadedFile);
		$safeName = $this->sanitizeFileName((string)$uploadedFile['name']);
		$safeKey = preg_replace('/[^a-zA-Z0-9._-]/', '_', $studentKey) ?: 'student';
		$uniqueName = (int)(microtime(true) * 1000) . '_' . bin2hex(random_bytes(3)) . '_' . $safeName;
		$relativePath = 'submissions/' . $roundId . '/' . $safeKey . '/' . $uniqueName;

		$folder = $this->ensureFolder(['submissions', (string)$roundId, $safeKey]);
		$this->writeOrUpdateFile($folder, $uniqueName, $uploadedFile['tmp_name']);

		return [
			'path' => $relativePath,
			'name' => $safeName,
			'size' => (int)$uploadedFile['size'],
		];
	}

	public function readFile(string $storedPath, ?int $fileId = null): string {
		$userRef = $this->parseUserPath($storedPath);
		if ($userRef !== null) {
			try {
				$userFolder = $this->rootFolder->getUserFolder($userRef['uid']);
				if ($fileId !== null && $fileId > 0) {
					foreach ($userFolder->getById($fileId) as $nodeById) {
						if ($nodeById instanceof File) {
							return $nodeById->getContent();
						}
					}
				}
				$node = $userFolder->get($userRef['relPath']);
				if (!$node instanceof File) {
					throw new RuntimeException('Datei nicht gefunden.');
				}
				return $node->getContent();
			} catch (NotFoundException | NotPermittedException) {
				throw new RuntimeException('Datei nicht gefunden.');
			}
		}

		$segments = $this->parseRelativeSegments($storedPath);
		$fileName = array_pop($segments);
		if ($fileName === null) {
			throw new RuntimeException('Ungültiger Dateipfad.');
		}

		$folder = $this->getFolder($segments);
		$file = $folder->getFile($fileName);
		return $file->getContent();
	}

	public function deleteFile(?string $storedPath, ?int $fileId = null): void {
		if ($storedPath === null || $storedPath === '') {
			return;
		}

		$userRef = $this->parseUserPath($storedPath);
		if ($userRef !== null) {
			try {
				$userFolder = $this->rootFolder->getUserFolder($userRef['uid']);
				if ($fileId !== null && $fileId > 0) {
					foreach ($userFolder->getById($fileId) as $nodeById) {
						if ($nodeById instanceof File) {
							$nodeById->delete();
							return;
						}
					}
				}
				$node = $userFolder->get($userRef['relPath']);
				$node->delete();
			} catch (NotFoundException | NotPermittedException) {
				// Ignore already deleted files
			}
			return;
		}

		try {
			$segments = $this->parseRelativeSegments($storedPath);
			$fileName = array_pop($segments);
			if ($fileName === null) {
				return;
			}
			$folder = $this->getFolder($segments);
			$file = $folder->getFile($fileName);
			$file->delete();
		} catch (NotFoundException | RuntimeException) {
			// Ignore already deleted files
		}
	}

	public function deleteRoundFiles(int $roundId): void {
		$this->deleteFolderIfExists(['angaben', (string)$roundId]);
		$this->deleteFolderIfExists(['submissions', (string)$roundId]);
	}

	/**
	 * @return string[]
	 */
	private function buildCourseMaterialSegments(Course $course): array {
		return [
			'SchoolManager',
			$this->sanitizeFolderSegment($course->getSchoolYear()),
			$this->sanitizeFolderSegment($course->getGroupId() . ' - ' . $course->getSubject()),
			'_Material',
		];
	}

	public function getCourseMaterialFolderPath(Course $course): string {
		return implode('/', $this->buildCourseMaterialSegments($course));
	}

	/**
	 * Ensures the per-course _Material folder exists in the teacher's Nextcloud files
	 * and lists available PDF/image/text files.
	 *
	 * @return array<int, array{name: string, size: int}>
	 */
	public function listCourseMaterials(Course $course): array {
		$folder = $this->ensureUserFolder($course->getTeacherUid(), $this->buildCourseMaterialSegments($course));
		$files = [];
		$this->collectMaterialFiles($folder, '', 0, $files);
		usort($files, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
		return $files;
	}

	/**
	 * @param array<int, array{name: string, size: int}> $out
	 */
	private function collectMaterialFiles(Folder $folder, string $prefix, int $depth, array &$out): void {
		if ($depth > 4) {
			return;
		}
		foreach ($folder->getDirectoryListing() as $node) {
			$name = $node->getName();
			$relPath = $prefix !== '' ? $prefix . '/' . $name : $name;
			if ($node instanceof Folder) {
				$this->collectMaterialFiles($node, $relPath, $depth + 1, $out);
				continue;
			}
			if (!($node instanceof File) || !$this->isAllowedExtension($name)) {
				continue;
			}
			$out[] = [
				'name' => $relPath,
				'size' => (int)$node->getSize(),
			];
		}
	}

	public function readCourseMaterial(Course $course, string $fileName): string {
		$clean = trim($fileName);
		if (
			$clean === ''
			|| str_starts_with($clean, '/')
			|| str_ends_with($clean, '/')
			|| str_contains($clean, '\\')
			|| str_contains($clean, '..')
			|| preg_match('/[\x00-\x1f]/', $clean) === 1
		) {
			throw new RuntimeException('Ungültiger Dateiname.');
		}
		$segments = explode('/', $clean);
		foreach ($segments as $seg) {
			if ($seg === '' || $seg === '.' || $seg === '..') {
				throw new RuntimeException('Ungültiger Dateiname.');
			}
		}

		$folder = $this->ensureUserFolder($course->getTeacherUid(), $this->buildCourseMaterialSegments($course));
		try {
			$fileNameOnly = array_pop($segments);
			foreach ($segments as $sub) {
				$subNode = $folder->get($sub);
				if (!$subNode instanceof Folder) {
					throw new RuntimeException('Material-Datei nicht gefunden.');
				}
				$folder = $subNode;
			}
			// OCP\Files\Folder has no getFile(); get() throws NotFoundException
			// (handled below) and may return a non-file node, so the node type
			// must be verified explicitly (mirrors the listing above).
			$node = $folder->get($fileNameOnly);
			if (!$node instanceof File) {
				throw new RuntimeException('Material-Datei nicht gefunden.');
			}
			return (string)$node->getContent();
		} catch (NotFoundException | NotPermittedException) {
			throw new RuntimeException('Material-Datei nicht gefunden.');
		}
	}

	/**
	 * @return string[]
	 */
	private function buildRoundSegments(Course $course, HueRound $round): array {
		return [
			'SchoolManager',
			$this->sanitizeFolderSegment($course->getSchoolYear()),
			$this->sanitizeFolderSegment($course->getGroupId() . ' - ' . $course->getSubject()),
			$this->sanitizeFolderSegment($round->getTitle()),
		];
	}

	/**
	 * @return array{uid: string, relPath: string}|null
	 */
	private function parseUserPath(string $storedPath): ?array {
		if (preg_match('/^user:([^:]+):\/(.+)$/', $storedPath, $m) === 1) {
			return ['uid' => $m[1], 'relPath' => $m[2]];
		}
		return null;
	}

	/**
	 * @param string[] $segments
	 */
	private function ensureUserFolder(string $teacherUid, array $segments): Folder {
		try {
			$folder = $this->rootFolder->getUserFolder($teacherUid);
		} catch (NotFoundException | NotPermittedException) {
			throw new RuntimeException('Benutzerordner der Lehrperson nicht verfügbar.');
		}

		foreach ($segments as $seg) {
			try {
				$node = $folder->get($seg);
				if (!$node instanceof Folder) {
					throw new RuntimeException('Pfadkonflikt im Ordner der Lehrperson: ' . $seg);
				}
				$folder = $node;
			} catch (NotFoundException) {
				$folder = $folder->newFolder($seg);
			}
		}
		return $folder;
	}

	/**
	 * @return array{name: string, fileId: int}
	 */
	private function writeUniqueToUserFolder(Folder $folder, string $safeName, string $tmpPath): array {
		$content = file_get_contents($tmpPath);
		if ($content === false) {
			throw new RuntimeException('Hochgeladene Datei konnte nicht gelesen werden.');
		}

		$candidate = $safeName;
		$ext = pathinfo($safeName, PATHINFO_EXTENSION);
		$stem = pathinfo($safeName, PATHINFO_FILENAME);
		$extPart = $ext !== '' ? '.' . $ext : '';
		$counter = 2;

		while ($folder->nodeExists($candidate)) {
			$candidate = $stem . '_' . $counter . $extPart;
			$counter++;
		}

		$file = $folder->newFile($candidate);
		$file->putContent($content);
		return ['name' => $candidate, 'fileId' => (int)$file->getId()];
	}

	/**
	 * @param array{tmp_name?: string, name?: string, size?: int, error?: int} $uploadedFile
	 */
	private function validateUpload(array $uploadedFile): void {
		$error = $uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE;
		if ($error !== UPLOAD_ERR_OK) {
			throw new RuntimeException('Datei-Upload fehlgeschlagen (Fehlercode ' . $error . ').');
		}

		$name = (string)($uploadedFile['name'] ?? '');
		if (!$this->isAllowedExtension($name)) {
			throw new RuntimeException('Dateityp nicht erlaubt. Erlaubt: PDF, Bilder (PNG/JPG/WEBP/GIF), DOCX, ODT, TXT.');
		}

		$size = (int)($uploadedFile['size'] ?? 0);
		if ($size <= 0) {
			throw new RuntimeException('Die hochgeladene Datei ist leer.');
		}
		$maxBytes = $this->getMaxUploadBytes();
		if ($size > $maxBytes) {
			throw new RuntimeException('Die Datei überschreitet das Limit von ' . $this->getMaxUploadMb() . ' MB.');
		}

		$tmp = (string)($uploadedFile['tmp_name'] ?? '');
		if ($tmp === '' || !is_file($tmp)) {
			throw new RuntimeException('Temporäre Upload-Datei nicht gefunden.');
		}
	}

	private function writeOrUpdateFile(ISimpleFolder $folder, string $fileName, string $tmpPath): void {
		$content = file_get_contents($tmpPath);
		if ($content === false) {
			throw new RuntimeException('Hochgeladene Datei konnte nicht gelesen werden.');
		}
		try {
			$file = $folder->getFile($fileName);
			$file->putContent($content);
		} catch (NotFoundException) {
			$file = $folder->newFile($fileName);
			$file->putContent($content);
		}
	}

	/**
	 * @param string[] $segments
	 */
	private function ensureFolder(array $segments): ISimpleFolder {
		$folder = $this->appData->getFolder('/');
		foreach ($segments as $seg) {
			try {
				$folder = $folder->getFolder($seg);
			} catch (NotFoundException) {
				$folder = $folder->newFolder($seg);
			}
		}
		return $folder;
	}

	/**
	 * @param string[] $segments
	 */
	private function getFolder(array $segments): ISimpleFolder {
		$folder = $this->appData->getFolder('/');
		foreach ($segments as $seg) {
			$folder = $folder->getFolder($seg);
		}
		return $folder;
	}

	/**
	 * @param string[] $segments
	 */
	private function deleteFolderIfExists(array $segments): void {
		try {
			$folder = $this->getFolder($segments);
			$folder->delete();
		} catch (NotFoundException) {
			// Ignore
		}
	}

	/**
	 * @return string[]
	 */
	private function parseRelativeSegments(string $relativePath): array {
		$cleaned = ltrim(str_replace('\\', '/', $relativePath), '/');
		if ($cleaned === '') {
			throw new RuntimeException('Leerer Dateipfad.');
		}
		$segments = explode('/', $cleaned);
		foreach ($segments as $seg) {
			if ($seg === '' || $seg === '.' || $seg === '..') {
				throw new RuntimeException('Ungültiges Pfadsegment.');
			}
		}
		return $segments;
	}
}
