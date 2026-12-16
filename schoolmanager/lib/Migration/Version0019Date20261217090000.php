<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * HÜ „nicht gemacht“ (`not_done`): wird in der HÜ-Tabelle mit „x“ bzw. „-“ eingetragen und zählt
 * wie 0 Punkte. Eine eingetragene 0 bedeutet dagegen „gemacht, aber 0 Punkte“.
 */
class Version0019Date20261217090000 extends SimpleMigrationStep {
	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('sm_hue_submissions')) {
			$table = $schema->getTable('sm_hue_submissions');
			if (!$table->hasColumn('not_done')) {
				$table->addColumn('not_done', Types::SMALLINT, [
					'notnull' => true,
					'default' => 0,
				]);
			}
		}

		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		// Bisher hieß „0 Punkte ohne Abgabe“ immer „nicht gemacht“ – diese Bedeutung bleibt erhalten.
		$qb = $this->db->getQueryBuilder();
		$qb->update('sm_hue_submissions')
			->set('not_done', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('grade', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('uploaded_at'));
		$count = $qb->executeStatement();
		if ($count > 0) {
			$output->info("{$count} HÜ-Einträge mit 0 Punkten ohne Abgabe als „nicht gemacht“ markiert.");
		}
	}
}
