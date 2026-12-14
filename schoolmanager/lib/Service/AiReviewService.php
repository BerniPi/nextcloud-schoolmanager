<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Service;

use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Db\Course;
use OCA\SchoolManager\Db\HueRound;
use OCA\SchoolManager\Db\HueSubmission;
use OCP\IConfig;
use RuntimeException;

class AiReviewService {
	public const DEFAULT_SYSTEM_PROMPT =
		"Du bist eine hilfsbereite Lehrkraft an einer österreichischen Schule. Prüfe die abgegebene Hausübung anhand der Aufgabenstellung auf Vollständigkeit, nachvollziehbaren Lösungsweg und Sauberkeit.\n"
		. "Antworte ausschließlich als gültiges JSON-Objekt ohne zusätzlichen Text im Format:\n"
		. '{"grade": <ganze Zahl von 0 bis maxPoints, oder null falls maxPoints 0 ist>, "comment": "<kurzes, konstruktives Feedback auf Deutsch für den Schüler/die Schülerin>"}';

	public function __construct(
		private readonly IConfig $config,
	) {
	}

	public function isEnabled(): bool {
		return $this->config->getAppValue(Application::APP_ID, 'ai_enabled', '0') === '1';
	}

	public function getBaseUrl(): string {
		return trim($this->config->getAppValue(Application::APP_ID, 'ai_base_url', ''));
	}

	public function getApiKey(): string {
		return trim($this->config->getAppValue(Application::APP_ID, 'ai_api_key', ''));
	}

	public function getModel(): string {
		return trim($this->config->getAppValue(Application::APP_ID, 'ai_model', ''));
	}

	public function getSystemPrompt(): string {
		$val = trim($this->config->getAppValue(Application::APP_ID, 'ai_system_prompt', ''));
		return $val !== '' ? $val : self::DEFAULT_SYSTEM_PROMPT;
	}

	public function getTeacherPrompt(string $teacherUid): string {
		return trim($this->config->getUserValue($teacherUid, Application::APP_ID, 'ai_prompt', ''));
	}

	public function setTeacherPrompt(string $teacherUid, string $prompt): void {
		$clean = trim($prompt);
		if ($clean === '') {
			$this->config->deleteUserValue($teacherUid, Application::APP_ID, 'ai_prompt');
		} else {
			$this->config->setUserValue($teacherUid, Application::APP_ID, 'ai_prompt', mb_substr($clean, 0, 8000));
		}
	}

	public function resolveSystemPromptForCourse(Course $course): string {
		$coursePrompt = trim((string)($course->getAiPrompt() ?? ''));
		$teacherPrompt = $this->getTeacherPrompt($course->getTeacherUid());
		$chosen = $coursePrompt !== '' ? $coursePrompt : ($teacherPrompt !== '' ? $teacherPrompt : $this->getSystemPrompt());

		if (!str_contains($chosen, '"grade"') || !str_contains($chosen, '"comment"')) {
			$chosen .= "\n\nAntworte ausschließlich als gültiges JSON-Objekt ohne zusätzlichen Text im Format:\n"
				. '{"grade": <ganze Zahl von 0 bis maxPoints, oder null falls maxPoints 0 ist>, "comment": "<kurzes, konstruktives Feedback auf Deutsch für den Schüler/die Schülerin>"}';
		}
		return $chosen;
	}

	public function isReady(): bool {
		return $this->isEnabled() && $this->getBaseUrl() !== '' && $this->getModel() !== '';
	}

	/**
	 * @return array{aiEnabled: bool, aiBaseUrl: string, aiModel: string, aiSystemPrompt: string, hasAiApiKey: bool}
	 */
	public function getAdminSettings(): array {
		return [
			'aiEnabled' => $this->isEnabled(),
			'aiBaseUrl' => $this->getBaseUrl(),
			'aiModel' => $this->getModel(),
			'aiSystemPrompt' => $this->getSystemPrompt(),
			'hasAiApiKey' => $this->getApiKey() !== '',
		];
	}

	/**
	 * @param array<string, mixed> $params
	 * @return array{aiEnabled: bool, aiBaseUrl: string, aiModel: string, aiSystemPrompt: string, hasAiApiKey: bool}
	 */
	public function saveAdminSettings(array $params): array {
		if (array_key_exists('aiEnabled', $params) && $params['aiEnabled'] !== null) {
			$enabled = filter_var($params['aiEnabled'], FILTER_VALIDATE_BOOLEAN);
			$this->config->setAppValue(Application::APP_ID, 'ai_enabled', $enabled ? '1' : '0');
		}

		if (array_key_exists('aiBaseUrl', $params) && $params['aiBaseUrl'] !== null) {
			$url = rtrim(trim((string)$params['aiBaseUrl']), '/');
			if ($url !== '' && !preg_match('#^https?://#i', $url)) {
				throw new RuntimeException('Die KI-Server-URL muss mit http:// oder https:// beginnen.');
			}
			$this->config->setAppValue(Application::APP_ID, 'ai_base_url', $url);
		}

		if (array_key_exists('aiModel', $params) && $params['aiModel'] !== null) {
			$this->config->setAppValue(Application::APP_ID, 'ai_model', trim((string)$params['aiModel']));
		}

		if (array_key_exists('aiSystemPrompt', $params) && $params['aiSystemPrompt'] !== null) {
			$prompt = trim((string)$params['aiSystemPrompt']);
			if ($prompt === '') {
				$this->config->deleteAppValue(Application::APP_ID, 'ai_system_prompt');
			} else {
				$this->config->setAppValue(Application::APP_ID, 'ai_system_prompt', $prompt);
			}
		}

		if (array_key_exists('aiApiKey', $params) && $params['aiApiKey'] !== null) {
			$key = trim((string)$params['aiApiKey']);
			if ($key !== '') {
				$this->config->setAppValue(Application::APP_ID, 'ai_api_key', $key);
			}
		}

		if (!empty($params['clearAiApiKey'])) {
			$this->config->deleteAppValue(Application::APP_ID, 'ai_api_key');
		}

		return $this->getAdminSettings();
	}

	public function resolveChatCompletionsUrl(string $baseUrl): string {
		$trimmed = rtrim(trim($baseUrl), '/');
		if ($trimmed === '') {
			return '';
		}
		if (str_ends_with($trimmed, '/chat/completions')) {
			return $trimmed;
		}
		if (str_ends_with($trimmed, '/v1') || str_ends_with($trimmed, '/api')) {
			return $trimmed . '/chat/completions';
		}
		return $trimmed . '/api/chat/completions';
	}

	/**
	 * @return string[]
	 */
	private function resolveModelsUrls(string $baseUrl): array {
		$trimmed = rtrim(trim($baseUrl), '/');
		if ($trimmed === '') {
			return [];
		}
		if (str_ends_with($trimmed, '/chat/completions')) {
			$trimmed = substr($trimmed, 0, -strlen('/chat/completions'));
		}
		if (str_ends_with($trimmed, '/v1')) {
			$root = substr($trimmed, 0, -3);
			return [$trimmed . '/models', $root . '/api/models'];
		}
		if (str_ends_with($trimmed, '/api')) {
			$root = substr($trimmed, 0, -4);
			return [$trimmed . '/models', $root . '/v1/models'];
		}
		return [$trimmed . '/api/models', $trimmed . '/v1/models'];
	}

	/**
	 * @return array{ok: bool, models: string[]}
	 */
	public function testConnection(?string $overrideUrl = null, ?string $overrideKey = null): array {
		$baseUrl = $overrideUrl !== null ? rtrim(trim($overrideUrl), '/') : $this->getBaseUrl();
		if ($baseUrl === '') {
			throw new RuntimeException('Bitte zuerst eine KI-Server-URL angeben.');
		}
		if (!preg_match('#^https?://#i', $baseUrl)) {
			throw new RuntimeException('Die KI-Server-URL muss mit http:// oder https:// beginnen.');
		}
		$apiKey = ($overrideKey !== null && trim($overrideKey) !== '') ? trim($overrideKey) : $this->getApiKey();

		$lastError = 'Verbindung fehlgeschlagen.';
		foreach ($this->resolveModelsUrls($baseUrl) as $modelsUrl) {
			try {
				$json = $this->httpJson('GET', $modelsUrl, $apiKey, null, 15);
				$models = $this->extractModelIds($json);
				return [
					'ok' => true,
					'models' => $models,
				];
			} catch (RuntimeException $e) {
				$lastError = $e->getMessage();
			}
		}

		throw new RuntimeException($lastError);
	}

	/**
	 * @param string[] $pageDataUrls
	 * @param string[] $angabeImages
	 * @param string[] $solutionImages
	 * @return array{grade: ?int, comment: string, rawContent: string}
	 */
	public function reviewSubmission(
		HueRound $round,
		Course $course,
		HueSubmission $submission,
		array $pageDataUrls,
		string $extractedText = '',
		array $angabeImages = [],
		string $angabeText = '',
		array $solutionImages = [],
		string $solutionText = '',
	): array {
		if (!$this->isReady()) {
			throw new RuntimeException('KI-Vorkontrolle ist nicht konfiguriert oder deaktiviert.');
		}

		$filterImages = static function (array $urls, int $maxCount): array {
			$out = [];
			foreach ($urls as $url) {
				if (!is_string($url)) {
					continue;
				}
				$trimmedUrl = trim($url);
				if (str_starts_with($trimmedUrl, 'data:image/')) {
					$out[] = $trimmedUrl;
				}
				if (count($out) >= $maxCount) {
					break;
				}
			}
			return $out;
		};

		$validImages = $filterImages($pageDataUrls, 6);
		$validAngabeImages = $filterImages($angabeImages, 4);
		$validSolutionImages = $filterImages($solutionImages, 4);

		$cleanText = mb_substr(trim($extractedText), 0, 12000);
		if ($validImages === [] && $cleanText === '') {
			throw new RuntimeException('Keine auswertbaren Seiten oder Texte in dieser Abgabe gefunden.');
		}

		$maxPoints = max(0, $round->getMaxPoints());
		$taskLines = [
			"Fach: {$course->getSubject()} ({$course->getGroupId()})",
			"Hausübung: {$round->getTitle()}",
			"Maximalpunkte: {$maxPoints}" . ($maxPoints === 0 ? ' (ohne Punkte, grade = null)' : ''),
		];
		if ($round->getDescription() !== null && trim($round->getDescription()) !== '') {
			$taskLines[] = "Aufgabenstellung:\n" . trim($round->getDescription());
		}
		$cleanAngabeText = mb_substr(trim($angabeText), 0, 6000);
		if ($cleanAngabeText !== '') {
			$taskLines[] = "Text aus der Angabe-Datei:\n{$cleanAngabeText}";
		}
		if ($round->getSolutionNotes() !== null && trim($round->getSolutionNotes()) !== '') {
			$taskLines[] = "Musterlösung / Korrekturhinweise der Lehrkraft:\n" . trim($round->getSolutionNotes());
		}
		$cleanSolutionText = mb_substr(trim($solutionText), 0, 6000);
		if ($cleanSolutionText !== '') {
			$taskLines[] = "Text aus der Musterlösungs-Datei:\n{$cleanSolutionText}";
		}
		if ($submission->getFileName() !== null) {
			$taskLines[] = "Dateiname der Schülerabgabe: {$submission->getFileName()}";
		}
		if ($cleanText !== '') {
			$taskLines[] = "Extrahierter Text der Schülerabgabe:\n{$cleanText}";
		}
		$taskLines[] = 'Bitte vergleiche die Schülerabgabe mit Aufgabenstellung und Musterlösung (falls vorhanden) und gib ausschließlich das JSON-Objekt {"grade": ..., "comment": "..."} zurück.';

		$userContent = [
			[
				'type' => 'text',
				'text' => implode("\n\n", $taskLines),
			],
		];
		if ($validAngabeImages !== []) {
			$userContent[] = ['type' => 'text', 'text' => '--- ANGABE (Aufgabenblatt) ---'];
			foreach ($validAngabeImages as $imgUrl) {
				$userContent[] = [
					'type' => 'image_url',
					'image_url' => ['url' => $imgUrl],
				];
			}
		}
		if ($validSolutionImages !== []) {
			$userContent[] = ['type' => 'text', 'text' => '--- MUSTERLÖSUNG ---'];
			foreach ($validSolutionImages as $imgUrl) {
				$userContent[] = [
					'type' => 'image_url',
					'image_url' => ['url' => $imgUrl],
				];
			}
		}
		if ($validImages !== []) {
			$userContent[] = ['type' => 'text', 'text' => '--- SCHÜLERABGABE ---'];
			foreach ($validImages as $imgUrl) {
				$userContent[] = [
					'type' => 'image_url',
					'image_url' => ['url' => $imgUrl],
				];
			}
		}

		$payload = [
			'model' => $this->getModel(),
			'messages' => [
				[
					'role' => 'system',
					'content' => $this->resolveSystemPromptForCourse($course),
				],
				[
					'role' => 'user',
					'content' => $userContent,
				],
			],
			'temperature' => 0.2,
		];

		$endpoint = $this->resolveChatCompletionsUrl($this->getBaseUrl());
		$response = $this->httpJson('POST', $endpoint, $this->getApiKey(), $payload, 120);

		$content = $this->extractAssistantContent($response);
		$parsed = $this->parseReviewJson($content);

		$grade = null;
		if ($maxPoints > 0 && isset($parsed['grade']) && is_numeric($parsed['grade'])) {
			$grade = max(0, min($maxPoints, (int)round((float)$parsed['grade'])));
		}

		$comment = '';
		if (isset($parsed['comment']) && is_string($parsed['comment'])) {
			$comment = mb_substr(trim($parsed['comment']), 0, HueGradingService::COMMENT_MAX_LENGTH);
		} else {
			$comment = mb_substr(trim($content), 0, HueGradingService::COMMENT_MAX_LENGTH);
		}

		return [
			'grade' => $grade,
			'comment' => $comment,
			'rawContent' => $content,
		];
	}

	/**
	 * @param array<string, mixed>|null $payload
	 * @return array<string, mixed>
	 */
	private function httpJson(string $method, string $url, string $apiKey, ?array $payload, int $timeoutSec): array {
		if (!function_exists('curl_init')) {
			throw new RuntimeException('PHP cURL-Erweiterung ist nicht verfügbar.');
		}

		$ch = curl_init($url);
		if ($ch === false) {
			throw new RuntimeException('HTTP-Anfrage konnte nicht initialisiert werden.');
		}

		$headers = [
			'Accept: application/json',
		];
		if ($apiKey !== '') {
			$headers[] = 'Authorization: Bearer ' . $apiKey;
		}
		if ($payload !== null) {
			$headers[] = 'Content-Type: application/json';
			$body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
			if ($body === false) {
				curl_close($ch);
				throw new RuntimeException('Anfrage konnte nicht als JSON kodiert werden.');
			}
			curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
		}

		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
		curl_setopt($ch, CURLOPT_TIMEOUT, $timeoutSec);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);

		$raw = curl_exec($ch);
		$errno = curl_errno($ch);
		$errStr = curl_error($ch);
		$status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);

		if ($errno !== 0 || !is_string($raw)) {
			throw new RuntimeException('KI-Server nicht erreichbar: ' . ($errStr !== '' ? $errStr : 'Verbindungsfehler'));
		}

		$decoded = json_decode($raw, true);
		if ($status < 200 || $status >= 300) {
			$msg = "KI-Server antwortete mit HTTP {$status}";
			if (is_array($decoded)) {
				$errDetail = $decoded['error']['message'] ?? $decoded['error'] ?? $decoded['detail'] ?? null;
				if (is_string($errDetail) && $errDetail !== '') {
					$msg .= ": {$errDetail}";
				}
			}
			throw new RuntimeException($msg);
		}

		if (!is_array($decoded)) {
			throw new RuntimeException('KI-Server hat kein gültiges JSON zurückgegeben.');
		}

		return $decoded;
	}

	/**
	 * @param array<string, mixed> $decoded
	 * @return string[]
	 */
	private function extractModelIds(array $decoded): array {
		$items = $decoded['data'] ?? $decoded['models'] ?? $decoded;
		if (!is_array($items)) {
			return [];
		}

		$ids = [];
		foreach ($items as $item) {
			if (is_string($item) && trim($item) !== '') {
				$ids[] = trim($item);
			} elseif (is_array($item)) {
				$id = $item['id'] ?? $item['name'] ?? $item['model'] ?? null;
				if (is_string($id) && trim($id) !== '') {
					$ids[] = trim($id);
				}
			}
		}

		$ids = array_values(array_unique($ids));
		sort($ids, SORT_NATURAL | SORT_FLAG_CASE);
		return $ids;
	}

	/**
	 * @param array<string, mixed> $response
	 */
	private function extractAssistantContent(array $response): string {
		$msgContent = $response['choices'][0]['message']['content'] ?? null;
		if (is_string($msgContent)) {
			return $msgContent;
		}
		if (is_array($msgContent)) {
			$parts = [];
			foreach ($msgContent as $part) {
				if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
					$parts[] = $part['text'];
				}
			}
			return implode("\n", $parts);
		}
		throw new RuntimeException('Unerwartete Antwortstruktur vom KI-Server.');
	}

	/**
	 * @return array<string, mixed>
	 */
	private function parseReviewJson(string $content): array {
		$trimmed = trim($content);
		if (preg_match('/```(?:json)?\s*(\{.*?\})\s*```/is', $trimmed, $m)) {
			$decoded = json_decode($m[1], true);
			if (is_array($decoded)) {
				return $decoded;
			}
		}

		$decoded = json_decode($trimmed, true);
		if (is_array($decoded)) {
			return $decoded;
		}

		if (preg_match('/\{[^{}]*"comment"[^{}]*\}/s', $trimmed, $m) || preg_match('/\{.*\}/s', $trimmed, $m)) {
			$decoded = json_decode($m[0], true);
			if (is_array($decoded)) {
				return $decoded;
			}
		}

		return [];
	}
}
