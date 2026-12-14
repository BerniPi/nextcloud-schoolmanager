<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version0006Date20261213190000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('sm_hue_submissions')) {
			$table = $schema->getTable('sm_hue_submissions');
			if (!$table->hasColumn('returned_at')) {
				$table->addColumn('returned_at', Types::BIGINT, [
					'notnull' => false,
				]);
			}
		}

		return $schema;
	}
}
