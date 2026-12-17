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
 * Vollständiges Datenbankschema der App in einem Schritt (fasst die früheren
 * Migrationen Version0001 … Version0024 zusammen, 17.12.2026).
 *
 * - Frische Installation: legt alle Tabellen an.
 * - Bestehende Installation: ergänzt nur, was fehlt (Tabellen, Spalten, Indizes),
 *   und stellt die HÜ-Punkte auf Kommazahlen um. Vorhandenes wird nie verändert
 *   oder gelöscht; auf einem Stand mit allen alten Migrationen ändert sich nichts.
 *
 * Das Schema wurde aus den alten Migrationen erzeugt und mit ihnen verglichen.
 * Neue Schemaänderungen kommen als eigene, spätere Migration dazu – diese Datei
 * bleibt danach unverändert.
 */
class Version0025Date20261217200000 extends SimpleMigrationStep {
	/**
	 * Spalten, die früher ganzzahlig waren (Version0023: HÜ-Kommapunkte).
	 */
	private const FLOAT_UPGRADES = [
		'sm_hue_rounds' => ['max_points'],
		'sm_hue_submissions' => ['grade'],
	];

	/**
	 * Tabelle => Spalten [Typ, Optionen], Primärschlüssel, eindeutige und normale Indizes.
	 */
	private const TABLES = [
		'sm_assessment_files' => [
			'columns' => [
				'id' => [Types::BIGINT, ['notnull' => true, 'autoincrement' => true]],
				'assessment_id' => [Types::BIGINT, ['notnull' => true]],
				'label' => [Types::STRING, ['notnull' => false, 'length' => 64]],
				'file_path' => [Types::STRING, ['notnull' => true, 'length' => 1024]],
				'file_name' => [Types::STRING, ['notnull' => true, 'length' => 255]],
				'file_size' => [Types::BIGINT, ['notnull' => true, 'default' => 0]],
				'uploaded_at' => [Types::BIGINT, ['notnull' => true]],
				'file_id' => [Types::BIGINT, ['notnull' => false]],
			],
			'primary' => ['id'],
			'unique' => [],
			'indexes' => [
				'sm_asf_assessment_idx' => ['assessment_id'],
			],
		],
		'sm_assessment_results' => [
			'columns' => [
				'id' => [Types::BIGINT, ['notnull' => true, 'autoincrement' => true]],
				'assessment_id' => [Types::BIGINT, ['notnull' => true]],
				'student_uid' => [Types::STRING, ['notnull' => true, 'length' => 64]],
				'points' => [Types::FLOAT, ['notnull' => false]],
				'grade' => [Types::INTEGER, ['notnull' => false]],
				'is_absent' => [Types::INTEGER, ['notnull' => true, 'default' => 0]],
				'is_made_up' => [Types::INTEGER, ['notnull' => true, 'default' => 0]],
				'note' => [Types::TEXT, ['notnull' => false]],
			],
			'primary' => ['id'],
			'unique' => [
				'sm_assess_res_assess_student' => ['assessment_id', 'student_uid'],
			],
			'indexes' => [
				'sm_assess_res_student_idx' => ['student_uid'],
			],
		],
		'sm_assessment_returns' => [
			'columns' => [
				'id' => [Types::BIGINT, ['notnull' => true, 'autoincrement' => true]],
				'assessment_id' => [Types::BIGINT, ['notnull' => true]],
				'student_uid' => [Types::STRING, ['notnull' => true, 'length' => 64]],
				'returned_date' => [Types::STRING, ['notnull' => false, 'length' => 10]],
				'due_date' => [Types::STRING, ['notnull' => true, 'length' => 10]],
				'is_signed' => [Types::INTEGER, ['notnull' => true, 'default' => 0]],
				'signed_date' => [Types::STRING, ['notnull' => false, 'length' => 10]],
				'notified_at' => [Types::BIGINT, ['notnull' => false]],
			],
			'primary' => ['id'],
			'unique' => [
				'sm_assess_ret_assess_student' => ['assessment_id', 'student_uid'],
			],
			'indexes' => [
				'sm_assess_ret_student_idx' => ['student_uid'],
			],
		],
		'sm_assessments' => [
			'columns' => [
				'id' => [Types::BIGINT, ['notnull' => true, 'autoincrement' => true]],
				'course_id' => [Types::BIGINT, ['notnull' => true]],
				'title' => [Types::STRING, ['notnull' => true, 'length' => 255]],
				'type' => [Types::STRING, ['notnull' => true, 'length' => 16]],
				'date' => [Types::STRING, ['notnull' => true, 'length' => 10]],
				'max_points' => [Types::FLOAT, ['notnull' => true, 'default' => 0.0]],
				'grading_scale' => [Types::TEXT, ['notnull' => true]],
				'is_counted' => [Types::INTEGER, ['notnull' => true, 'default' => 1]],
				'note' => [Types::TEXT, ['notnull' => false]],
				'created_at' => [Types::BIGINT, ['notnull' => true]],
				'repeat_of_id' => [Types::BIGINT, ['notnull' => false]],
			],
			'primary' => ['id'],
			'unique' => [],
			'indexes' => [
				'sm_assess_course_idx' => ['course_id'],
				'sm_assessments_repeat_idx' => ['repeat_of_id'],
			],
		],
		'sm_course_final_grades' => [
			'columns' => [
				'id' => [Types::BIGINT, ['notnull' => true, 'autoincrement' => true]],
				'course_id' => [Types::BIGINT, ['notnull' => true]],
				'student_uid' => [Types::STRING, ['notnull' => true, 'length' => 64]],
				'semester' => [Types::INTEGER, ['notnull' => true, 'default' => 1]],
				'suggested_grade' => [Types::FLOAT, ['notnull' => false]],
				'manual_grade' => [Types::INTEGER, ['notnull' => false]],
				'note' => [Types::TEXT, ['notnull' => false]],
			],
			'primary' => ['id'],
			'unique' => [
				'sm_final_course_student_sem' => ['course_id', 'student_uid', 'semester'],
			],
			'indexes' => [],
		],
		'sm_course_grade_types' => [
			'columns' => [
				'id' => [Types::INTEGER, ['notnull' => true, 'autoincrement' => true]],
				'course_id' => [Types::INTEGER, ['notnull' => true]],
				'type_key' => [Types::STRING, ['notnull' => true, 'length' => 64]],
				'label' => [Types::STRING, ['notnull' => true, 'length' => 128]],
				'weight' => [Types::FLOAT, ['notnull' => true, 'default' => 10.0]],
				'created_at' => [Types::BIGINT, ['notnull' => true]],
			],
			'primary' => ['id'],
			'unique' => [
				'sm_cgt_course_key_idx' => ['course_id', 'type_key'],
			],
			'indexes' => [
				'sm_cgt_course_idx' => ['course_id'],
			],
		],
		'sm_course_students' => [
			'columns' => [
				'id' => [Types::BIGINT, ['notnull' => true, 'autoincrement' => true]],
				'course_id' => [Types::BIGINT, ['notnull' => true]],
				'student_uid' => [Types::STRING, ['notnull' => true, 'length' => 64]],
			],
			'primary' => ['id'],
			'unique' => [
				'sm_cs_course_student' => ['course_id', 'student_uid'],
			],
			'indexes' => [
				'sm_cs_course_idx' => ['course_id'],
				'sm_cs_student_idx' => ['student_uid'],
			],
		],
		'sm_course_teachers' => [
			'columns' => [
				'id' => [Types::BIGINT, ['notnull' => true, 'autoincrement' => true]],
				'course_id' => [Types::BIGINT, ['notnull' => true]],
				'teacher_uid' => [Types::STRING, ['notnull' => true, 'length' => 64]],
				'role' => [Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'co_teacher']],
				'created_at' => [Types::BIGINT, ['notnull' => true]],
			],
			'primary' => ['id'],
			'unique' => [
				'sm_ct_course_teacher_uniq' => ['course_id', 'teacher_uid'],
			],
			'indexes' => [
				'sm_ct_teacher_idx' => ['teacher_uid'],
			],
		],
		'sm_courses' => [
			'columns' => [
				'id' => [Types::BIGINT, ['notnull' => true, 'autoincrement' => true]],
				'teacher_uid' => [Types::STRING, ['notnull' => true, 'length' => 64]],
				'group_id' => [Types::STRING, ['notnull' => true, 'length' => 64]],
				'subject' => [Types::STRING, ['notnull' => true, 'length' => 128]],
				'school_year' => [Types::STRING, ['notnull' => true, 'length' => 32]],
				'weight_schularbeiten' => [Types::FLOAT, ['notnull' => true, 'default' => 40.0]],
				'weight_tests' => [Types::FLOAT, ['notnull' => true, 'default' => 20.0]],
				'weight_participation' => [Types::FLOAT, ['notnull' => true, 'default' => 25.0]],
				'weight_observations' => [Types::FLOAT, ['notnull' => true, 'default' => 10.0]],
				'weight_homework' => [Types::FLOAT, ['notnull' => true, 'default' => 5.0]],
				'created_at' => [Types::BIGINT, ['notnull' => true]],
				'ai_prompt' => [Types::TEXT, ['notnull' => false]],
				'grade_types' => [Types::STRING, ['notnull' => false, 'length' => 128]],
				'weight_muendliche_pruefungen' => [Types::FLOAT, ['notnull' => true, 'default' => 10.0]],
				'grade_method' => [Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'mean']],
				'five_best' => [Types::FLOAT, ['notnull' => true, 'default' => 4.5]],
				'five_floor_percent' => [Types::FLOAT, ['notnull' => true, 'default' => 0.0]],
				'six_below_percent' => [Types::FLOAT, ['notnull' => true, 'default' => 0.0]],
			],
			'primary' => ['id'],
			'unique' => [],
			'indexes' => [
				'sm_courses_teacher_idx' => ['teacher_uid'],
				'sm_courses_group_idx' => ['group_id'],
			],
		],
		'sm_early_warnings' => [
			'columns' => [
				'id' => [Types::BIGINT, ['notnull' => true, 'autoincrement' => true]],
				'course_id' => [Types::BIGINT, ['notnull' => true]],
				'student_uid' => [Types::STRING, ['notnull' => true, 'length' => 64]],
				'semester' => [Types::INTEGER, ['notnull' => true, 'default' => 1]],
				'issued_date' => [Types::STRING, ['notnull' => true, 'length' => 10]],
				'reason' => [Types::TEXT, ['notnull' => true]],
				'due_date' => [Types::STRING, ['notnull' => true, 'length' => 10]],
				'is_signed' => [Types::INTEGER, ['notnull' => true, 'default' => 0]],
				'signed_date' => [Types::STRING, ['notnull' => false, 'length' => 10]],
				'status' => [Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'issued']],
				'created_at' => [Types::BIGINT, ['notnull' => true]],
			],
			'primary' => ['id'],
			'unique' => [],
			'indexes' => [
				'sm_ew_course_idx' => ['course_id'],
				'sm_ew_student_idx' => ['student_uid'],
			],
		],
		'sm_grade_audit_log' => [
			'columns' => [
				'id' => [Types::BIGINT, ['notnull' => true, 'autoincrement' => true]],
				'course_id' => [Types::BIGINT, ['notnull' => true]],
				'entity_type' => [Types::STRING, ['notnull' => true, 'length' => 32]],
				'entity_id' => [Types::BIGINT, ['notnull' => true]],
				'student_uid' => [Types::STRING, ['notnull' => true, 'length' => 64]],
				'actor_uid' => [Types::STRING, ['notnull' => true, 'length' => 64]],
				'action' => [Types::STRING, ['notnull' => true, 'length' => 32]],
				'old_value' => [Types::TEXT, ['notnull' => false]],
				'new_value' => [Types::TEXT, ['notnull' => false]],
				'created_at' => [Types::BIGINT, ['notnull' => true]],
			],
			'primary' => ['id'],
			'unique' => [],
			'indexes' => [
				'sm_gal_course_idx' => ['course_id', 'created_at'],
				'sm_gal_entity_idx' => ['entity_type', 'entity_id', 'student_uid'],
				'sm_gal_student_idx' => ['student_uid'],
			],
		],
		'sm_hue_events' => [
			'columns' => [
				'id' => [Types::BIGINT, ['notnull' => true, 'autoincrement' => true]],
				'round_id' => [Types::BIGINT, ['notnull' => true]],
				'student_uid' => [Types::STRING, ['notnull' => true, 'length' => 64]],
				'event_type' => [Types::STRING, ['notnull' => true, 'length' => 32]],
				'actor_name' => [Types::STRING, ['notnull' => true, 'length' => 128]],
				'details' => [Types::TEXT, ['notnull' => false]],
				'created_at' => [Types::BIGINT, ['notnull' => true]],
			],
			'primary' => ['id'],
			'unique' => [],
			'indexes' => [
				'sm_hue_ev_round_idx' => ['round_id'],
				'sm_hue_ev_student_idx' => ['student_uid'],
			],
		],
		'sm_hue_rounds' => [
			'columns' => [
				'id' => [Types::BIGINT, ['notnull' => true, 'autoincrement' => true]],
				'course_id' => [Types::BIGINT, ['notnull' => true]],
				'title' => [Types::STRING, ['notnull' => true, 'length' => 255]],
				'due_date' => [Types::STRING, ['notnull' => true, 'length' => 10]],
				'due_time' => [Types::STRING, ['notnull' => false, 'length' => 5]],
				'description' => [Types::TEXT, ['notnull' => false]],
				'angabe_file_path' => [Types::STRING, ['notnull' => false, 'length' => 512]],
				'angabe_file_name' => [Types::STRING, ['notnull' => false, 'length' => 255]],
				'created_by' => [Types::STRING, ['notnull' => true, 'length' => 64]],
				'created_at' => [Types::BIGINT, ['notnull' => true]],
				'max_points' => [Types::FLOAT, ['notnull' => true, 'default' => 2.0]],
				'allow_late' => [Types::INTEGER, ['notnull' => true, 'default' => 1]],
				'solution_file_path' => [Types::STRING, ['notnull' => false, 'length' => 512]],
				'solution_file_name' => [Types::STRING, ['notnull' => false, 'length' => 255]],
				'solution_notes' => [Types::TEXT, ['notnull' => false]],
				'book_file_name' => [Types::STRING, ['notnull' => false, 'length' => 255]],
				'book_pages' => [Types::STRING, ['notnull' => false, 'length' => 64]],
				'solution_book_file_name' => [Types::STRING, ['notnull' => false, 'length' => 255]],
				'solution_book_pages' => [Types::STRING, ['notnull' => false, 'length' => 64]],
				'angabe_file_id' => [Types::BIGINT, ['notnull' => false]],
				'solution_file_id' => [Types::BIGINT, ['notnull' => false]],
			],
			'primary' => ['id'],
			'unique' => [],
			'indexes' => [
				'sm_hue_rounds_course_idx' => ['course_id'],
			],
		],
		'sm_hue_submission_files' => [
			'columns' => [
				'id' => [Types::BIGINT, ['notnull' => true, 'autoincrement' => true]],
				'submission_id' => [Types::BIGINT, ['notnull' => true]],
				'file_path' => [Types::STRING, ['notnull' => true, 'length' => 512]],
				'file_name' => [Types::STRING, ['notnull' => true, 'length' => 255]],
				'file_size' => [Types::BIGINT, ['notnull' => true]],
				'uploaded_at' => [Types::BIGINT, ['notnull' => true]],
				'file_id' => [Types::BIGINT, ['notnull' => false]],
			],
			'primary' => ['id'],
			'unique' => [],
			'indexes' => [
				'sm_hue_sf_sub_idx' => ['submission_id'],
			],
		],
		'sm_hue_submissions' => [
			'columns' => [
				'id' => [Types::BIGINT, ['notnull' => true, 'autoincrement' => true]],
				'round_id' => [Types::BIGINT, ['notnull' => true]],
				'student_uid' => [Types::STRING, ['notnull' => true, 'length' => 64]],
				'file_path' => [Types::STRING, ['notnull' => false, 'length' => 512]],
				'file_name' => [Types::STRING, ['notnull' => false, 'length' => 255]],
				'file_size' => [Types::BIGINT, ['notnull' => false]],
				'uploaded_at' => [Types::BIGINT, ['notnull' => false]],
				'grade' => [Types::FLOAT, ['notnull' => false]],
				'comment' => [Types::TEXT, ['notnull' => false]],
				'graded_at' => [Types::BIGINT, ['notnull' => false]],
				'graded_by' => [Types::STRING, ['notnull' => false, 'length' => 64]],
				'returned_at' => [Types::BIGINT, ['notnull' => false]],
				'not_done' => [Types::SMALLINT, ['notnull' => true, 'default' => 0]],
				'file_id' => [Types::BIGINT, ['notnull' => false]],
			],
			'primary' => ['id'],
			'unique' => [
				'sm_hue_sub_round_student' => ['round_id', 'student_uid'],
			],
			'indexes' => [
				'sm_hue_sub_round_idx' => ['round_id'],
				'sm_hue_sub_student_idx' => ['student_uid'],
			],
		],
		'sm_observation_scores' => [
			'columns' => [
				'id' => [Types::BIGINT, ['notnull' => true, 'autoincrement' => true]],
				'observation_id' => [Types::BIGINT, ['notnull' => true]],
				'student_uid' => [Types::STRING, ['notnull' => true, 'length' => 64]],
				'points' => [Types::FLOAT, ['notnull' => true, 'default' => 0.0]],
				'note' => [Types::TEXT, ['notnull' => false]],
			],
			'primary' => ['id'],
			'unique' => [
				'sm_obs_score_obs_student' => ['observation_id', 'student_uid'],
			],
			'indexes' => [],
		],
		'sm_observations' => [
			'columns' => [
				'id' => [Types::BIGINT, ['notnull' => true, 'autoincrement' => true]],
				'course_id' => [Types::BIGINT, ['notnull' => true]],
				'title' => [Types::STRING, ['notnull' => true, 'length' => 255]],
				'date' => [Types::STRING, ['notnull' => true, 'length' => 10]],
				'max_points' => [Types::FLOAT, ['notnull' => true, 'default' => 0.0]],
				'description' => [Types::TEXT, ['notnull' => false]],
				'note' => [Types::TEXT, ['notnull' => false]],
				'created_at' => [Types::BIGINT, ['notnull' => true]],
			],
			'primary' => ['id'],
			'unique' => [],
			'indexes' => [
				'sm_obs_course_idx' => ['course_id'],
			],
		],
		'sm_participation_entries' => [
			'columns' => [
				'id' => [Types::BIGINT, ['notnull' => true, 'autoincrement' => true]],
				'course_id' => [Types::BIGINT, ['notnull' => true]],
				'student_uid' => [Types::STRING, ['notnull' => true, 'length' => 64]],
				'entry_date' => [Types::STRING, ['notnull' => true, 'length' => 10]],
				'week_number' => [Types::INTEGER, ['notnull' => true]],
				'year' => [Types::INTEGER, ['notnull' => true]],
				'value' => [Types::STRING, ['notnull' => true, 'length' => 8]],
				'comment' => [Types::STRING, ['notnull' => false, 'length' => 512]],
				'created_at' => [Types::BIGINT, ['notnull' => true]],
			],
			'primary' => ['id'],
			'unique' => [
				'sm_part_course_student_week' => ['course_id', 'student_uid', 'week_number', 'year'],
			],
			'indexes' => [
				'sm_part_course_idx' => ['course_id'],
			],
		],
		'sm_students' => [
			'columns' => [
				'id' => [Types::BIGINT, ['notnull' => true, 'autoincrement' => true]],
				'class_name' => [Types::STRING, ['notnull' => true, 'length' => 64]],
				'first_name' => [Types::STRING, ['notnull' => true, 'length' => 128]],
				'last_name' => [Types::STRING, ['notnull' => true, 'length' => 128]],
				'email' => [Types::STRING, ['notnull' => true, 'length' => 255]],
				'schkz' => [Types::STRING, ['notnull' => false, 'length' => 64]],
				'nc_uid' => [Types::STRING, ['notnull' => false, 'length' => 128]],
				'is_active' => [Types::INTEGER, ['notnull' => true, 'default' => 1]],
				'created_at' => [Types::BIGINT, ['notnull' => true]],
			],
			'primary' => ['id'],
			'unique' => [
				'sm_students_email_uniq' => ['email'],
			],
			'indexes' => [
				'sm_students_class_idx' => ['class_name'],
				'sm_students_schkz_idx' => ['schkz'],
				'sm_students_nc_uid_idx' => ['nc_uid'],
			],
		],
	];

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		foreach (self::TABLES as $tableName => $def) {
			$isNew = !$schema->hasTable($tableName);
			$table = $isNew ? $schema->createTable($tableName) : $schema->getTable($tableName);

			foreach ($def['columns'] as $column => [$type, $columnOptions]) {
				if (!$table->hasColumn($column)) {
					$table->addColumn($column, $type, $columnOptions);
				}
			}
			if ($isNew) {
				$table->setPrimaryKey($def['primary']);
			}
			foreach ($def['unique'] as $indexName => $columns) {
				if (!$table->hasIndex($indexName)) {
					$table->addUniqueIndex($columns, $indexName);
				}
			}
			foreach ($def['indexes'] as $indexName => $columns) {
				if (!$table->hasIndex($indexName)) {
					$table->addIndex($columns, $indexName);
				}
			}
		}

		$float = Type::getType(Types::FLOAT);
		foreach (self::FLOAT_UPGRADES as $tableName => $columns) {
			$table = $schema->getTable($tableName);
			foreach ($columns as $column) {
				$col = $table->getColumn($column);
				if (get_class($col->getType()) !== get_class($float)) {
					$col->setType($float);
				}
			}
		}

		return $schema;
	}
}
