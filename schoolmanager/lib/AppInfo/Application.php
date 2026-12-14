<?php

declare(strict_types=1);

namespace OCA\SchoolManager\AppInfo;

use OCA\SchoolManager\Dashboard\HomeworkWidget;
use OCA\SchoolManager\Notification\Notifier;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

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
	}
}
