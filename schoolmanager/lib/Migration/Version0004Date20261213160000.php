<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version0004Date20261213160000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('sm_hue_submission_files')) {
			$table = $schema->createTable('sm_hue_submission_files');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('submission_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('file_path', Types::STRING, [
				'notnull' => true,
				'length' => 512,
			]);
			$table->addColumn('file_name', Types::STRING, [
				'notnull' => true,
				'length' => 255,
			]);
			$table->addColumn('file_size', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('uploaded_at', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['submission_id'], 'sm_hue_sf_sub_idx');
		}

		return $schema;
	}
}
