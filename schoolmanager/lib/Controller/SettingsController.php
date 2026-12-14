<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Controller;

use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Service\HueFileService;
use OCA\SchoolManager\Service\RoleService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUserSession;

class SettingsController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly IConfig $config,
		private readonly RoleService $roleService,
		private readonly HueFileService $fileService,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	public function get(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isAdmin($uid)) {
			return new JSONResponse(['error' => 'Nur Admins dürfen Einstellungen lesen.'], Http::STATUS_FORBIDDEN);
		}

		$apiKey = trim($this->config->getAppValue(Application::APP_ID, 'hue_api_key', ''));
		return new JSONResponse([
			'teacherGroup' => $this->roleService->getTeacherGroup(),
			'maxUploadMb' => $this->fileService->getMaxUploadMb(),
			'hasHueApiKey' => $apiKey !== '',
		]);
	}

	public function update(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isAdmin($uid)) {
			return new JSONResponse(['error' => 'Nur Admins dürfen Einstellungen ändern.'], Http::STATUS_FORBIDDEN);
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

		return new JSONResponse([
			'teacherGroup' => $this->roleService->getTeacherGroup(),
			'maxUploadMb' => $this->fileService->getMaxUploadMb(),
			'hasHueApiKey' => $apiKey !== '',
			'generatedHueApiKey' => $generatedKey,
		]);
	}
}
