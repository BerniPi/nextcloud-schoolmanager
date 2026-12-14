<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version0002Date20261213120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('sm_course_students')) {
			$table = $schema->createTable('sm_course_students');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('course_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('student_uid', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['course_id'], 'sm_cs_course_idx');
			$table->addIndex(['student_uid'], 'sm_cs_student_idx');
			$table->addUniqueIndex(['course_id', 'student_uid'], 'sm_cs_course_student');
		}

		return $schema;
	}
}
