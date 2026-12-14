<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version0009Date20261214120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('sm_hue_rounds')) {
			$table = $schema->getTable('sm_hue_rounds');
			if (!$table->hasColumn('solution_file_path')) {
				$table->addColumn('solution_file_path', Types::STRING, [
					'notnull' => false,
					'length' => 512,
				]);
			}
			if (!$table->hasColumn('solution_file_name')) {
				$table->addColumn('solution_file_name', Types::STRING, [
					'notnull' => false,
					'length' => 255,
				]);
			}
			if (!$table->hasColumn('solution_notes')) {
				$table->addColumn('solution_notes', Types::TEXT, [
					'notnull' => false,
				]);
			}
		}

		return $schema;
	}
}
