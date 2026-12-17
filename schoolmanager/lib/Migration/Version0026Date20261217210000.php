<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Konfigurierbare Sichtbarkeit von Teilbereichen im Tab „Noten“ der Schüler
 * je Unterricht (kommagetrennt, NULL = Standard: arbeiten,hausuebungen,endnote).
 */
class Version0026Date20261217210000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('sm_courses')) {
			$table = $schema->getTable('sm_courses');
			if (!$table->hasColumn('student_visible_parts')) {
				$table->addColumn('student_visible_parts', Types::STRING, [
					'notnull' => false,
					'length' => 255,
					'default' => null,
				]);
			}
		}

		return $schema;
	}
}
