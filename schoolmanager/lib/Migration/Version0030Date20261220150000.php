<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Getrenntes Benachrichtigungs-Tracking für Lehrkräfte bei überfälligen Rückläufen,
 * damit Schüler- und Lehrer-Erinnerungen sich nicht gegenseitig unterdrücken.
 */
class Version0030Date20261220150000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('sm_assessment_returns')) {
			$table = $schema->getTable('sm_assessment_returns');
			if (!$table->hasColumn('teacher_notified_at')) {
				$table->addColumn('teacher_notified_at', Types::BIGINT, ['notnull' => false]);
			}
		}

		return $schema;
	}
}
