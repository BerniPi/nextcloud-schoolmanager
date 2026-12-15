<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Berechnungsart des Notenvorschlags je Kurs: gewichtetes Mittel (bisher, Default)
 * oder gewichteter Median über Kommanoten. Dazu die Kommanoten-Einstellungen für
 * Nicht genügend und die optionale 6er-Regel für das Mittel (0 = aus).
 * Die Defaults lassen bestehende Notenvorschläge unverändert.
 */
class Version0017Date20261215120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('sm_courses')) {
			$table = $schema->getTable('sm_courses');
			if (!$table->hasColumn('grade_method')) {
				$table->addColumn('grade_method', Types::STRING, [
					'notnull' => true,
					'length' => 16,
					'default' => 'mean',
				]);
			}
			if (!$table->hasColumn('five_best')) {
				$table->addColumn('five_best', Types::FLOAT, [
					'notnull' => true,
					'default' => 4.5,
				]);
			}
			if (!$table->hasColumn('five_floor_percent')) {
				$table->addColumn('five_floor_percent', Types::FLOAT, [
					'notnull' => true,
					'default' => 0,
				]);
			}
			if (!$table->hasColumn('six_below_percent')) {
				$table->addColumn('six_below_percent', Types::FLOAT, [
					'notnull' => true,
					'default' => 0,
				]);
			}
		}

		return $schema;
	}
}
