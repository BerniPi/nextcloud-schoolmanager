<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Dateien zu Arbeiten und Prüfungen (Angabe Gruppe A/B, Lösung …), nur für Lehrkräfte.
 * Die Dateien selbst liegen im Nextcloud-Ordner der Lehrkraft.
 */
class Version0020Date20261217120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('sm_assessment_files')) {
			$table = $schema->createTable('sm_assessment_files');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('assessment_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('label', Types::STRING, [
				'notnull' => false,
				'length' => 64,
				'default' => null,
			]);
			$table->addColumn('file_path', Types::STRING, [
				'notnull' => true,
				'length' => 1024,
			]);
			$table->addColumn('file_name', Types::STRING, [
				'notnull' => true,
				'length' => 255,
			]);
			$table->addColumn('file_size', Types::BIGINT, [
				'notnull' => true,
				'default' => 0,
			]);
			$table->addColumn('uploaded_at', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['assessment_id'], 'sm_asf_assessment_idx');
		}

		return $schema;
	}
}
