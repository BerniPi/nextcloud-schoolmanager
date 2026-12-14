<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use OCA\SchoolManager\Service\StudentKeyMigrationService;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Stellt Schülern, die durch einen früheren CSV-Import den Zugriff verloren
 * haben, beim App-Update Kurse, Abgaben und Noten wieder her.
 */
class MigrateStudentKeys implements IRepairStep {
	public function __construct(
		private readonly StudentKeyMigrationService $migrationService,
	) {
	}

	public function getName(): string {
		return 'SchoolManager: Daten verknüpfter Schüler zusammenführen';
	}

	public function run(IOutput $output): void {
		$result = $this->migrationService->migrateLinkedStudents();
		$output->info("Schüler übernommen: {$result['students']}, nicht übernommene Einträge: {$result['conflicts']}");
	}
}
