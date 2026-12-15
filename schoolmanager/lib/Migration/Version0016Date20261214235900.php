<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Kurs-eigene Notenarten (Lehrkraft-Vorlagen, einem Kurs zugewiesen):
 * freies Label + eigene Gewichtung. Bestehende Kurse erhalten keine Zeilen,
 * der Notenvorschlag bleibt dadurch unverändert.
 */
class Version0016Date20261214235900 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('sm_course_grade_types')) {
			$table = $schema->createTable('sm_course_grade_types');
			$table->addColumn('id', Types::INTEGER, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('course_id', Types::INTEGER, [
				'notnull' => true,
			]);
			$table->addColumn('type_key', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('label', Types::STRING, [
				'notnull' => true,
				'length' => 128,
			]);
			$table->addColumn('weight', Types::FLOAT, [
				'notnull' => true,
				'default' => 10,
			]);
			$table->addColumn('created_at', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['course_id'], 'sm_cgt_course_idx');
			$table->addUniqueIndex(['course_id', 'type_key'], 'sm_cgt_course_key_idx');
		}

		return $schema;
	}
}