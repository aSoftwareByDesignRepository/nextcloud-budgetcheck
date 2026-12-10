<?php

declare(strict_types=1);

namespace OCA\BudgetCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * FIRE mode (spec: planning/features/budgetcheck/fire-mode-2026-12-10).
 *
 * Additive columns on bc_workspaces; mode is OFF by default so existing
 * installs see zero change. Rates are basis points (400 = 4.00% withdrawal,
 * 700 = 7.00% expected return). Invested/override stay NULL = "not set"
 * (never coerced to 0 — NN-04 of the spec).
 */
class Version1027Date20261210120000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('bc_workspaces')) {
			$table = $schema->getTable('bc_workspaces');
			if (!$table->hasColumn('fire_mode_enabled')) {
				$table->addColumn('fire_mode_enabled', 'boolean', [
					'notnull' => false,
					'default' => false,
				]);
			}
			if (!$table->hasColumn('fire_withdrawal_rate_bp')) {
				$table->addColumn('fire_withdrawal_rate_bp', Types::INTEGER, [
					'notnull' => true,
					'default' => 400,
				]);
			}
			if (!$table->hasColumn('fire_expected_return_bp')) {
				$table->addColumn('fire_expected_return_bp', Types::INTEGER, [
					'notnull' => true,
					'default' => 700,
				]);
			}
			if (!$table->hasColumn('fire_invested_minor')) {
				$table->addColumn('fire_invested_minor', Types::BIGINT, [
					'notnull' => false,
					'default' => null,
				]);
			}
			if (!$table->hasColumn('fire_annual_spending_override_minor')) {
				$table->addColumn('fire_annual_spending_override_minor', Types::BIGINT, [
					'notnull' => false,
					'default' => null,
				]);
			}
			if (!$table->hasColumn('fire_coast_horizon_years')) {
				$table->addColumn('fire_coast_horizon_years', Types::INTEGER, [
					'notnull' => false,
					'default' => null,
				]);
			}
			if (!$table->hasColumn('fire_excluded_category_ids')) {
				// JSON list of bc_categories ids (workspace-scoped, validated on write).
				$table->addColumn('fire_excluded_category_ids', Types::TEXT, [
					'notnull' => false,
					'default' => null,
				]);
			}
		}

		return $schema;
	}
}
