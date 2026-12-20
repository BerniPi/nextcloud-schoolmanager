<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * WebUntis-Verknüpfung je Unterricht: Fachkürzel, Klassen (kommagetrennt) und Schülergruppe.
 */
class Version0029Date20261220120000 extends SimpleMigrationStep {
	private const COLUMNS = ['untis_subject' => 64, 'untis_classes' => 255, 'untis_group' => 128];

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('sm_courses')) {
			$table = $schema->getTable('sm_courses');
			foreach (self::COLUMNS as $name => $length) {
				if (!$table->hasColumn($name)) {
					$table->addColumn($name, Types::STRING, ['notnull' => false, 'length' => $length]);
				}
			}
		}

		return $schema;
	}
}
