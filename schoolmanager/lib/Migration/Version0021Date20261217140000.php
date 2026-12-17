<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Unveränderliches Änderungsprotokoll für Bewertungen von Arbeiten und
 * Semester-Endnoten (Nachvollziehbarkeit bei Noteneinsprüchen).
 */
class Version0021Date20261217140000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('sm_grade_audit_log')) {
			$table = $schema->createTable('sm_grade_audit_log');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('course_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('entity_type', Types::STRING, [
				'notnull' => true,
				'length' => 32,
			]);
			$table->addColumn('entity_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('student_uid', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('actor_uid', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('action', Types::STRING, [
				'notnull' => true,
				'length' => 32,
			]);
			$table->addColumn('old_value', Types::TEXT, [
				'notnull' => false,
				'default' => null,
			]);
			$table->addColumn('new_value', Types::TEXT, [
				'notnull' => false,
				'default' => null,
			]);
			$table->addColumn('created_at', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['course_id', 'created_at'], 'sm_gal_course_idx');
			$table->addIndex(['entity_type', 'entity_id', 'student_uid'], 'sm_gal_entity_idx');
			$table->addIndex(['student_uid'], 'sm_gal_student_idx');
		}

		return $schema;
	}
}
