<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Verknüpft eine Wiederholung (Test oder Schularbeit bei > 50 % Note 5)
 * mit der ursprünglichen Arbeit (`repeat_of_id`).
 */
class Version0018Date20261216234500 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('sm_assessments')) {
			$table = $schema->getTable('sm_assessments');
			if (!$table->hasColumn('repeat_of_id')) {
				$table->addColumn('repeat_of_id', Types::BIGINT, [
					'notnull' => false,
					'default' => null,
				]);
			}
			if (!$table->hasIndex('sm_assessments_repeat_idx')) {
				$table->addIndex(['repeat_of_id'], 'sm_assessments_repeat_idx');
			}
		}

		return $schema;
	}
}
