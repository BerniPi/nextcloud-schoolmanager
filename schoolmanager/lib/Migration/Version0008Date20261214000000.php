<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version0008Date20261214000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('sm_hue_rounds')) {
			$table = $schema->getTable('sm_hue_rounds');
			if (!$table->hasColumn('allow_late')) {
				$table->addColumn('allow_late', Types::INTEGER, [
					'notnull' => true,
					'default' => 1,
				]);
			}
		}

		return $schema;
	}
}
