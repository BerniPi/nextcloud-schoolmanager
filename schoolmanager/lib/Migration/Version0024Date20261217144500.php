<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Co-Lehrkräfte je Unterricht (Teamteaching, Vertretung, Übergabe).
 */
class Version0024Date20261217144500 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('sm_course_teachers')) {
			$table = $schema->createTable('sm_course_teachers');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('course_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('teacher_uid', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('role', Types::STRING, [
				'notnull' => true,
				'length' => 16,
				'default' => 'co_teacher',
			]);
			$table->addColumn('created_at', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['course_id', 'teacher_uid'], 'sm_ct_course_teacher_uniq');
			$table->addIndex(['teacher_uid'], 'sm_ct_teacher_idx');
		}

		return $schema;
	}
}
