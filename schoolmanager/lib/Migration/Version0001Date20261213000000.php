<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version0001Date20261213000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('sm_courses')) {
			$table = $schema->createTable('sm_courses');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('teacher_uid', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('group_id', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('subject', Types::STRING, [
				'notnull' => true,
				'length' => 128,
			]);
			$table->addColumn('school_year', Types::STRING, [
				'notnull' => true,
				'length' => 32,
			]);
			$table->addColumn('weight_schularbeiten', Types::FLOAT, [
				'notnull' => true,
				'default' => 40,
			]);
			$table->addColumn('weight_tests', Types::FLOAT, [
				'notnull' => true,
				'default' => 20,
			]);
			$table->addColumn('weight_participation', Types::FLOAT, [
				'notnull' => true,
				'default' => 25,
			]);
			$table->addColumn('weight_observations', Types::FLOAT, [
				'notnull' => true,
				'default' => 10,
			]);
			$table->addColumn('weight_homework', Types::FLOAT, [
				'notnull' => true,
				'default' => 5,
			]);
			$table->addColumn('created_at', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['teacher_uid'], 'sm_courses_teacher_idx');
			$table->addIndex(['group_id'], 'sm_courses_group_idx');
		}

		if (!$schema->hasTable('sm_hue_rounds')) {
			$table = $schema->createTable('sm_hue_rounds');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('course_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('title', Types::STRING, [
				'notnull' => true,
				'length' => 255,
			]);
			$table->addColumn('due_date', Types::STRING, [
				'notnull' => true,
				'length' => 10,
			]);
			$table->addColumn('due_time', Types::STRING, [
				'notnull' => false,
				'length' => 5,
			]);
			$table->addColumn('description', Types::TEXT, [
				'notnull' => false,
			]);
			$table->addColumn('angabe_file_path', Types::STRING, [
				'notnull' => false,
				'length' => 512,
			]);
			$table->addColumn('angabe_file_name', Types::STRING, [
				'notnull' => false,
				'length' => 255,
			]);
			$table->addColumn('created_by', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('created_at', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['course_id'], 'sm_hue_rounds_course_idx');
		}

		if (!$schema->hasTable('sm_hue_submissions')) {
			$table = $schema->createTable('sm_hue_submissions');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('round_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('student_uid', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('file_path', Types::STRING, [
				'notnull' => false,
				'length' => 512,
			]);
			$table->addColumn('file_name', Types::STRING, [
				'notnull' => false,
				'length' => 255,
			]);
			$table->addColumn('file_size', Types::BIGINT, [
				'notnull' => false,
			]);
			$table->addColumn('uploaded_at', Types::BIGINT, [
				'notnull' => false,
			]);
			$table->addColumn('grade', Types::INTEGER, [
				'notnull' => false,
			]);
			$table->addColumn('comment', Types::TEXT, [
				'notnull' => false,
			]);
			$table->addColumn('graded_at', Types::BIGINT, [
				'notnull' => false,
			]);
			$table->addColumn('graded_by', Types::STRING, [
				'notnull' => false,
				'length' => 64,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['round_id'], 'sm_hue_sub_round_idx');
			$table->addIndex(['student_uid'], 'sm_hue_sub_student_idx');
			$table->addUniqueIndex(['round_id', 'student_uid'], 'sm_hue_sub_round_student');
		}

		return $schema;
	}
}
