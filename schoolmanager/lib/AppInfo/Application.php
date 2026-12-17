<?php

declare(strict_types=1);

namespace OCA\SchoolManager\AppInfo;

use OCA\SchoolManager\Dashboard\HomeworkWidget;
use OCA\SchoolManager\Notification\Notifier;
use OCA\SchoolManager\Service\BrandingService;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\INavigationManager;
use OCP\IURLGenerator;

class Application extends App implements IBootstrap {
	public const APP_ID = 'schoolmanager';

	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerNotifierService(Notifier::class);
		$context->registerDashboardWidget(HomeworkWidget::class);
	}

	public function boot(IBootContext $context): void {
		// Menüeintrag zur Laufzeit statt in info.xml, damit der Admin den Namen
		// („Unterricht“, „Kurse“ …) in den App-Einstellungen festlegen kann.
		$context->injectFn(static function (INavigationManager $navigation, IURLGenerator $urlGenerator, BrandingService $branding): void {
			$navigation->add(static fn (): array => [
				'id' => self::APP_ID,
				'app' => self::APP_ID,
				'order' => 10,
				'href' => $urlGenerator->linkToRoute('schoolmanager.page.index'),
				'icon' => $urlGenerator->imagePath(self::APP_ID, 'app.svg'),
				'name' => $branding->getAppLabel(),
			]);
		});
	}
}
