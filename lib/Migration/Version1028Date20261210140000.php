<?php

declare(strict_types=1);

namespace OCA\BudgetCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * FIRE tracker snapshots (spec: planning/features/budgetcheck/fire-tracker-mobile-2026-12-10).
 *
 * One row per user-entered invested-amount change while FIRE mode is on —
 * the honest history axis (no modelled/backfilled values). Additive table;
 * existing installs see zero change until they enable FIRE and save an amount.
 */
class Version1028Date20261210140000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('bc_fire_snapshots')) {
			$t = $schema->createTable('bc_fire_snapshots');
			$t->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$t->addColumn('workspace_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$t->addColumn('invested_minor', Types::BIGINT, [
				'notnull' => true,
			]);
			$t->addColumn('fire_number_minor', Types::BIGINT, [
				'notnull' => true,
				'default' => 0,
			]);
			$t->addColumn('created_at', Types::DATETIME, [
				'notnull' => true,
			]);
			$t->setPrimaryKey(['id'], 'bc_fire_snap_pk');
			$t->addIndex(['workspace_id', 'created_at'], 'bc_fire_snap_ws_idx');
		}

		return $schema;
	}
}
