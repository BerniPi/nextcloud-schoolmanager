<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Milestone 2: Mitarbeit, Tests & Schularbeiten, Überprüfungen (Beobachtungen),
 * Noten & Frühwarnungen. Mirrors Notenmanager's schema (participation_entries,
 * assessments, assessment_results, assessment_returns, observations,
 * observation_scores, early_warnings, course_final_grades) with SchoolManager
 * conventions: sm_ prefix, BIGINT autoincrement ids, student_uid keys.
 */
class Version0012Date20261214190000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('sm_participation_entries')) {
			$table = $schema->createTable('sm_participation_entries');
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
			$table->addColumn('entry_date', Types::STRING, [
				'notnull' => true,
				'length' => 10,
			]);
			$table->addColumn('week_number', Types::INTEGER, [
				'notnull' => true,
			]);
			$table->addColumn('year', Types::INTEGER, [
				'notnull' => true,
			]);
			$table->addColumn('value', Types::STRING, [
				'notnull' => true,
				'length' => 8,
			]);
			$table->addColumn('comment', Types::STRING, [
				'notnull' => false,
				'length' => 512,
			]);
			$table->addColumn('created_at', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['course_id', 'student_uid', 'week_number', 'year'], 'sm_part_course_student_week');
			$table->addIndex(['course_id'], 'sm_part_course_idx');
		}

		if (!$schema->hasTable('sm_assessments')) {
			$table = $schema->createTable('sm_assessments');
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
			$table->addColumn('type', Types::STRING, [
				'notnull' => true,
				'length' => 16,
			]);
			$table->addColumn('date', Types::STRING, [
				'notnull' => true,
				'length' => 10,
			]);
			$table->addColumn('max_points', Types::FLOAT, [
				'notnull' => true,
				'default' => 0,
			]);
			$table->addColumn('grading_scale', Types::TEXT, [
				'notnull' => true,
			]);
			$table->addColumn('is_counted', Types::INTEGER, [
				'notnull' => true,
				'default' => 1,
			]);
			$table->addColumn('note', Types::TEXT, [
				'notnull' => false,
			]);
			$table->addColumn('created_at', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['course_id'], 'sm_assess_course_idx');
		}

		if (!$schema->hasTable('sm_assessment_results')) {
			$table = $schema->createTable('sm_assessment_results');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('assessment_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('student_uid', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('points', Types::FLOAT, [
				'notnull' => false,
			]);
			$table->addColumn('grade', Types::INTEGER, [
				'notnull' => false,
			]);
			$table->addColumn('is_absent', Types::INTEGER, [
				'notnull' => true,
				'default' => 0,
			]);
			$table->addColumn('is_made_up', Types::INTEGER, [
				'notnull' => true,
				'default' => 0,
			]);
			$table->addColumn('note', Types::TEXT, [
				'notnull' => false,
			]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['assessment_id', 'student_uid'], 'sm_assess_res_assess_student');
			$table->addIndex(['student_uid'], 'sm_assess_res_student_idx');
		}

		if (!$schema->hasTable('sm_assessment_returns')) {
			$table = $schema->createTable('sm_assessment_returns');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('assessment_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('student_uid', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('returned_date', Types::STRING, [
				'notnull' => false,
				'length' => 10,
			]);
			$table->addColumn('due_date', Types::STRING, [
				'notnull' => true,
				'length' => 10,
			]);
			$table->addColumn('is_signed', Types::INTEGER, [
				'notnull' => true,
				'default' => 0,
			]);
			$table->addColumn('signed_date', Types::STRING, [
				'notnull' => false,
				'length' => 10,
			]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['assessment_id', 'student_uid'], 'sm_assess_ret_assess_student');
		}

		if (!$schema->hasTable('sm_observations')) {
			$table = $schema->createTable('sm_observations');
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
			$table->addColumn('date', Types::STRING, [
				'notnull' => true,
				'length' => 10,
			]);
			$table->addColumn('max_points', Types::FLOAT, [
				'notnull' => true,
				'default' => 0,
			]);
			$table->addColumn('description', Types::TEXT, [
				'notnull' => false,
			]);
			$table->addColumn('note', Types::TEXT, [
				'notnull' => false,
			]);
			$table->addColumn('created_at', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['course_id'], 'sm_obs_course_idx');
		}

		if (!$schema->hasTable('sm_observation_scores')) {
			$table = $schema->createTable('sm_observation_scores');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('observation_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('student_uid', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('points', Types::FLOAT, [
				'notnull' => true,
				'default' => 0,
			]);
			$table->addColumn('note', Types::TEXT, [
				'notnull' => false,
			]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['observation_id', 'student_uid'], 'sm_obs_score_obs_student');
		}

		if (!$schema->hasTable('sm_early_warnings')) {
			$table = $schema->createTable('sm_early_warnings');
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
			$table->addColumn('semester', Types::INTEGER, [
				'notnull' => true,
				'default' => 1,
			]);
			$table->addColumn('issued_date', Types::STRING, [
				'notnull' => true,
				'length' => 10,
			]);
			$table->addColumn('reason', Types::TEXT, [
				'notnull' => true,
			]);
			$table->addColumn('due_date', Types::STRING, [
				'notnull' => true,
				'length' => 10,
			]);
			$table->addColumn('is_signed', Types::INTEGER, [
				'notnull' => true,
				'default' => 0,
			]);
			$table->addColumn('signed_date', Types::STRING, [
				'notnull' => false,
				'length' => 10,
			]);
			$table->addColumn('status', Types::STRING, [
				'notnull' => true,
				'length' => 16,
				'default' => 'issued',
			]);
			$table->addColumn('created_at', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['course_id'], 'sm_ew_course_idx');
			$table->addIndex(['student_uid'], 'sm_ew_student_idx');
		}

		if (!$schema->hasTable('sm_course_final_grades')) {
			$table = $schema->createTable('sm_course_final_grades');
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
			$table->addColumn('semester', Types::INTEGER, [
				'notnull' => true,
				'default' => 1,
			]);
			$table->addColumn('suggested_grade', Types::FLOAT, [
				'notnull' => false,
			]);
			$table->addColumn('manual_grade', Types::INTEGER, [
				'notnull' => false,
			]);
			$table->addColumn('note', Types::TEXT, [
				'notnull' => false,
			]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['course_id', 'student_uid', 'semester'], 'sm_final_course_student_sem');
		}

		return $schema;
	}
}
