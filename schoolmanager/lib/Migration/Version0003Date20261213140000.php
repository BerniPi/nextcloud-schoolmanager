<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version0003Date20261213140000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('sm_students')) {
			$table = $schema->createTable('sm_students');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('class_name', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('first_name', Types::STRING, [
				'notnull' => true,
				'length' => 128,
			]);
			$table->addColumn('last_name', Types::STRING, [
				'notnull' => true,
				'length' => 128,
			]);
			$table->addColumn('email', Types::STRING, [
				'notnull' => true,
				'length' => 255,
			]);
			$table->addColumn('schkz', Types::STRING, [
				'notnull' => false,
				'length' => 64,
			]);
			$table->addColumn('nc_uid', Types::STRING, [
				'notnull' => false,
				'length' => 128,
			]);
			$table->addColumn('is_active', Types::INTEGER, [
				'notnull' => true,
				'default' => 1,
			]);
			$table->addColumn('created_at', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['class_name'], 'sm_students_class_idx');
			$table->addUniqueIndex(['email'], 'sm_students_email_uniq');
			$table->addIndex(['schkz'], 'sm_students_schkz_idx');
			$table->addIndex(['nc_uid'], 'sm_students_nc_uid_idx');
		}

		return $schema;
	}
}
