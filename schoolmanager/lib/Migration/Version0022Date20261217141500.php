<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Speichert zusätzlich zum Pfad die Nextcloud-Datei-ID (`file_id`), damit
 * Verknüpfungen beim Umbenennen oder Verschieben von Ordnern erhalten bleiben.
 */
class Version0022Date20261217141500 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('sm_hue_rounds')) {
			$table = $schema->getTable('sm_hue_rounds');
			if (!$table->hasColumn('angabe_file_id')) {
				$table->addColumn('angabe_file_id', Types::BIGINT, [
					'notnull' => false,
					'default' => null,
				]);
			}
			if (!$table->hasColumn('solution_file_id')) {
				$table->addColumn('solution_file_id', Types::BIGINT, [
					'notnull' => false,
					'default' => null,
				]);
			}
		}

		if ($schema->hasTable('sm_hue_submissions')) {
			$table = $schema->getTable('sm_hue_submissions');
			if (!$table->hasColumn('file_id')) {
				$table->addColumn('file_id', Types::BIGINT, [
					'notnull' => false,
					'default' => null,
				]);
			}
		}

		if ($schema->hasTable('sm_hue_submission_files')) {
			$table = $schema->getTable('sm_hue_submission_files');
			if (!$table->hasColumn('file_id')) {
				$table->addColumn('file_id', Types::BIGINT, [
					'notnull' => false,
					'default' => null,
				]);
			}
		}

		if ($schema->hasTable('sm_assessment_files')) {
			$table = $schema->getTable('sm_assessment_files');
			if (!$table->hasColumn('file_id')) {
				$table->addColumn('file_id', Types::BIGINT, [
					'notnull' => false,
					'default' => null,
				]);
			}
		}

		return $schema;
	}
}
