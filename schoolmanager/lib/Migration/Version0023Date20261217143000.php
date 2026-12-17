<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use Doctrine\DBAL\Types\Type;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Erlaubt Dezimalpunkte (z. B. 1,5 von 2) bei Hausübungen.
 */
class Version0023Date20261217143000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('sm_hue_rounds')) {
			$table = $schema->getTable('sm_hue_rounds');
			if ($table->hasColumn('max_points')) {
				$table->getColumn('max_points')
					->setType(Type::getType(Types::FLOAT));
			}
		}

		if ($schema->hasTable('sm_hue_submissions')) {
			$table = $schema->getTable('sm_hue_submissions');
			if ($table->hasColumn('grade')) {
				$table->getColumn('grade')
					->setType(Type::getType(Types::FLOAT));
			}
		}

		return $schema;
	}
}
