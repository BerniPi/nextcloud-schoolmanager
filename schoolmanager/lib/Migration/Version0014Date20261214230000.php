<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Notenarten je Kurs (kommagetrennt). NULL = alle, gilt für bestehende Kurse.
 */
class Version0014Date20261214230000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('sm_courses')) {
			$table = $schema->getTable('sm_courses');
			if (!$table->hasColumn('grade_types')) {
				$table->addColumn('grade_types', Types::STRING, [
					'notnull' => false,
					'length' => 128,
				]);
			}
		}

		return $schema;
	}
}
