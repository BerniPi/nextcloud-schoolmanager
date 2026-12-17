<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Zwischennoten / Schulnachricht (Snapshots mit Stichtag je Unterricht).
 */
class Version0027Date20261217220000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('sm_grade_snapshots')) {
			$table = $schema->createTable('sm_grade_snapshots');
			$table->addColumn('id', Types::BIGINT, [
				'notnull' => true,
				'autoincrement' => true,
			]);
			$table->addColumn('course_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('title', Types::STRING, [
				'notnull' => true,
				'length' => 128,
			]);
			$table->addColumn('cutoff_date', Types::STRING, [
				'notnull' => true,
				'length' => 10,
			]);
			$table->addColumn('visible_to_students', Types::INTEGER, [
				'notnull' => true,
				'default' => 0,
			]);
			$table->addColumn('created_by', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('created_at', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['course_id', 'cutoff_date'], 'sm_gs_course_idx');
		}

		if (!$schema->hasTable('sm_grade_snapshot_entries')) {
			$table = $schema->createTable('sm_grade_snapshot_entries');
			$table->addColumn('id', Types::BIGINT, [
				'notnull' => true,
				'autoincrement' => true,
			]);
			$table->addColumn('snapshot_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('student_uid', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('suggested_grade', Types::INTEGER, [
				'notnull' => false,
			]);
			$table->addColumn('suggested_decimal', Types::STRING, [
				'notnull' => false,
				'length' => 16,
			]);
			$table->addColumn('grade', Types::INTEGER, [
				'notnull' => false,
			]);
			$table->addColumn('note', Types::TEXT, [
				'notnull' => false,
			]);
			$table->addColumn('updated_at', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['snapshot_id', 'student_uid'], 'sm_gse_snap_stu_uniq');
			$table->addIndex(['student_uid'], 'sm_gse_stu_idx');
		}

		return $schema;
	}
}
