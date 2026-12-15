<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Gewichtung für die neue Prüfungsart "Mündliche Prüfung". Bestehende Kurse
 * erhalten den Defaultwert (10 %); der Notenvorschlag zählt nur Bereiche mit
 * Daten und Gewicht > 0, besteht also keine Auswirkung auf bestehende Noten.
 */
class Version0015Date20261214234500 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('sm_courses')) {
			$table = $schema->getTable('sm_courses');
			if (!$table->hasColumn('weight_muendliche_pruefungen')) {
				$table->addColumn('weight_muendliche_pruefungen', Types::FLOAT, [
					'notnull' => true,
					'default' => 10,
				]);
			}
		}

		return $schema;
	}
}