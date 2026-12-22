<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Controller;

use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Service\AiReviewService;
use OCA\SchoolManager\Service\BgbbAdminService;
use OCA\SchoolManager\Service\BrandingService;
use OCA\SchoolManager\Service\HueFileService;
use OCA\SchoolManager\Service\RoleService;
use OCA\SchoolManager\Service\WebUntisIcsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUserSession;
use RuntimeException;

class SettingsController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly IConfig $config,
		private readonly RoleService $roleService,
		private readonly HueFileService $fileService,
		private readonly AiReviewService $aiReviewService,
		private readonly BrandingService $branding,
		private readonly BgbbAdminService $bgbbAdminService,
		private readonly WebUntisIcsService $webUntisIcsService,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	public function get(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isAdmin($uid)) {
			return new JSONResponse(['error' => 'Nur Admins dürfen Einstellungen lesen.'], Http::STATUS_FORBIDDEN);
		}

		$apiKey = trim($this->config->getAppValue(Application::APP_ID, 'hue_api_key', ''));
		return new JSONResponse(array_merge([
			'appLabel' => $this->branding->getAppLabel(),
			'teacherGroup' => $this->roleService->getTeacherGroup(),
			'maxUploadMb' => $this->fileService->getMaxUploadMb(),
			'hasHueApiKey' => $apiKey !== '',
		], $this->aiReviewService->getAdminSettings(), $this->bgbbAdminService->getAdminSettings()));
	}

	public function update(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isAdmin($uid)) {
			return new JSONResponse(['error' => 'Nur Admins dürfen Einstellungen ändern.'], Http::STATUS_FORBIDDEN);
		}

		$appLabel = $this->request->getParam('appLabel');
		if ($appLabel !== null) {
			try {
				$this->branding->setAppLabel((string)$appLabel);
			} catch (\InvalidArgumentException $e) {
				return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
			}
		}

		$teacherGroup = $this->request->getParam('teacherGroup');
		if ($teacherGroup !== null) {
			$cleanedGroup = trim((string)$teacherGroup);
			if ($cleanedGroup === '' || mb_strlen($cleanedGroup) > 64) {
				return new JSONResponse(['error' => 'Ungültige Lehrergruppe.'], Http::STATUS_BAD_REQUEST);
			}
			$this->config->setAppValue(Application::APP_ID, 'teacher_group', $cleanedGroup);
		}

		$maxUploadMb = $this->request->getParam('maxUploadMb');
		if ($maxUploadMb !== null) {
			$mb = (int)$maxUploadMb;
			if ($mb < 1 || $mb > 100) {
				return new JSONResponse(['error' => 'Upload-Limit muss zwischen 1 und 100 MB liegen.'], Http::STATUS_BAD_REQUEST);
			}
			$this->config->setAppValue(Application::APP_ID, 'max_upload_mb', (string)$mb);
		}

		$generatedKey = null;
		if ($this->request->getParam('generateHueApiKey') === true) {
			$generatedKey = bin2hex(random_bytes(32));
			$this->config->setAppValue(Application::APP_ID, 'hue_api_key', $generatedKey);
		} elseif ($this->request->getParam('clearHueApiKey') === true) {
			$this->config->deleteAppValue(Application::APP_ID, 'hue_api_key');
		}

		$apiKey = trim($this->config->getAppValue(Application::APP_ID, 'hue_api_key', ''));

		try {
			$aiSettings = $this->aiReviewService->saveAdminSettings([
				'aiEnabled' => $this->request->getParam('aiEnabled'),
				'aiBaseUrl' => $this->request->getParam('aiBaseUrl'),
				'aiModel' => $this->request->getParam('aiModel'),
				'aiSystemPrompt' => $this->request->getParam('aiSystemPrompt'),
				'aiApiKey' => $this->request->getParam('aiApiKey'),
				'clearAiApiKey' => $this->request->getParam('clearAiApiKey'),
			]);
			$bgbbSettings = $this->bgbbAdminService->saveAdminSettings([
				'bgbbAdminUrl' => $this->request->getParam('bgbbAdminUrl'),
				'bgbbAdminApiKey' => $this->request->getParam('bgbbAdminApiKey'),
				'clearBgbbAdminApiKey' => $this->request->getParam('clearBgbbAdminApiKey'),
			]);
		} catch (RuntimeException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}

		return new JSONResponse(array_merge([
			'appLabel' => $this->branding->getAppLabel(),
			'teacherGroup' => $this->roleService->getTeacherGroup(),
			'maxUploadMb' => $this->fileService->getMaxUploadMb(),
			'hasHueApiKey' => $apiKey !== '',
			'generatedHueApiKey' => $generatedKey,
		], $aiSettings, $bgbbSettings));
	}

	public function testAi(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isAdmin($uid)) {
			return new JSONResponse(['error' => 'Nur Admins dürfen KI-Einstellungen testen.'], Http::STATUS_FORBIDDEN);
		}

		$overrideUrl = $this->request->getParam('aiBaseUrl');
		$overrideKey = $this->request->getParam('aiApiKey');

		try {
			$res = $this->aiReviewService->testConnection(
				$overrideUrl !== null ? (string)$overrideUrl : null,
				$overrideKey !== null ? (string)$overrideKey : null,
			);
			return new JSONResponse($res);
		} catch (RuntimeException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	#[NoAdminRequired]
	public function getTeacherAiPrompt(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen KI-Regeln abrufen.'], Http::STATUS_FORBIDDEN);
		}

		return new JSONResponse([
			'teacherPrompt' => $this->aiReviewService->getTeacherPrompt($uid),
			'defaultPrompt' => $this->aiReviewService->getSystemPrompt(),
		]);
	}

	#[NoAdminRequired]
	public function updateTeacherAiPrompt(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen KI-Regeln speichern.'], Http::STATUS_FORBIDDEN);
		}

		$prompt = (string)$this->request->getParam('teacherPrompt', '');
		$this->aiReviewService->setTeacherPrompt($uid, $prompt);

		return new JSONResponse([
			'teacherPrompt' => $this->aiReviewService->getTeacherPrompt($uid),
			'defaultPrompt' => $this->aiReviewService->getSystemPrompt(),
		]);
	}

	public function testBgbbAdmin(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isAdmin($uid)) {
			return new JSONResponse(['error' => 'Nur Admins dürfen BGBB_Admin-Einstellungen testen.'], Http::STATUS_FORBIDDEN);
		}

		$overrideUrl = $this->request->getParam('bgbbAdminUrl');
		$overrideKey = $this->request->getParam('bgbbAdminApiKey');

		try {
			$res = $this->bgbbAdminService->testConnection(
				$overrideUrl !== null ? (string)$overrideUrl : null,
				$overrideKey !== null ? (string)$overrideKey : null,
			);
			return new JSONResponse($res);
		} catch (RuntimeException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	#[NoAdminRequired]
	public function getTeacherWebUntisIcs(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen den WebUntis-Kalender abrufen.'], Http::STATUS_FORBIDDEN);
		}

		// Der Link ist geheim wie ein Passwort und wird nach dem Speichern nie wieder ausgegeben.
		return new JSONResponse(['configured' => $this->webUntisIcsService->getTeacherIcsUrl($uid) !== '']);
	}

	#[NoAdminRequired]
	public function updateTeacherWebUntisIcs(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen den WebUntis-Kalender speichern.'], Http::STATUS_FORBIDDEN);
		}

		$rawUrl = (string)$this->request->getParam('icsUrl', '');
		try {
			$res = $this->webUntisIcsService->testAndSaveIcsUrl($uid, $rawUrl);
			return new JSONResponse($res);
		} catch (RuntimeException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}
}
