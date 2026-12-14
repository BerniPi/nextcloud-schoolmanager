<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version0011Date20261214170000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('sm_courses')) {
			$table = $schema->getTable('sm_courses');
			if (!$table->hasColumn('ai_prompt')) {
				$table->addColumn('ai_prompt', Types::TEXT, [
					'notnull' => false,
				]);
			}
		}

		return $schema;
	}
}
