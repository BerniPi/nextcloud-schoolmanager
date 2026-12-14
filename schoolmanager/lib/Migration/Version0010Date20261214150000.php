<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version0010Date20261214150000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('sm_hue_rounds')) {
			$table = $schema->getTable('sm_hue_rounds');
			if (!$table->hasColumn('book_file_name')) {
				$table->addColumn('book_file_name', Types::STRING, [
					'notnull' => false,
					'length' => 255,
				]);
			}
			if (!$table->hasColumn('book_pages')) {
				$table->addColumn('book_pages', Types::STRING, [
					'notnull' => false,
					'length' => 64,
				]);
			}
			if (!$table->hasColumn('solution_book_file_name')) {
				$table->addColumn('solution_book_file_name', Types::STRING, [
					'notnull' => false,
					'length' => 255,
				]);
			}
			if (!$table->hasColumn('solution_book_pages')) {
				$table->addColumn('solution_book_pages', Types::STRING, [
					'notnull' => false,
					'length' => 64,
				]);
			}
		}

		return $schema;
	}
}
