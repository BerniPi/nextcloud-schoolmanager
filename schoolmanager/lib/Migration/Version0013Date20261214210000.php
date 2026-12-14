<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Rücklauf-Benachrichtigungen beim Öffnen der App: merkt pro Rücklauf-Eintrag,
 * wann der Hinweis ausgelöst wurde (notified_at, Millisekunden), damit nicht
 * bei jedem App-Öffnen erneut benachrichtigt wird. Zusätzlich ein Index für
 * die Schüler-Abfrage (die Unique-Index-Kombination beginnt mit assessment_id
 * und reicht für eine reine student_uid-Suche nicht aus).
 */
class Version0013Date20261214210000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('sm_assessment_returns')) {
			$table = $schema->getTable('sm_assessment_returns');
			if (!$table->hasColumn('notified_at')) {
				$table->addColumn('notified_at', Types::BIGINT, [
					'notnull' => false,
				]);
			}
			$table->addIndex(['student_uid'], 'sm_assess_ret_student_idx');
		}

		return $schema;
	}
}