<?php

declare(strict_types=1);

namespace OCA\BudgetCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * FIRE planning model (spec: planning/features/budgetcheck/fire-planning-model-2026-12-21).
 *
 * Additive columns on bc_workspaces:
 *  - fire_retirement_lines: JSON list of {label, amountMinor} yearly deltas on
 *    top of the annual spending (NULL = no plan);
 *  - fire_secure_monthly_minor: pension/rental floor in today's money
 *    (NULL = no floor, never 0-for-unset);
 *  - fire_secure_starts_years: whole years until that income starts
 *    (NULL = starts at retirement);
 *  - fire_inflation_bp: assumption in basis points used ONLY for the
 *    years-to-go projection (the FI number stays today's money).
 */
class Version1030Date20261221120000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('bc_workspaces')) {
			$table = $schema->getTable('bc_workspaces');
			if (!$table->hasColumn('fire_retirement_lines')) {
				$table->addColumn('fire_retirement_lines', Types::TEXT, [
					'notnull' => false,
					'default' => null,
				]);
			}
			if (!$table->hasColumn('fire_secure_monthly_minor')) {
				$table->addColumn('fire_secure_monthly_minor', Types::BIGINT, [
					'notnull' => false,
					'default' => null,
				]);
			}
			if (!$table->hasColumn('fire_secure_starts_years')) {
				$table->addColumn('fire_secure_starts_years', Types::INTEGER, [
					'notnull' => false,
					'default' => null,
				]);
			}
			if (!$table->hasColumn('fire_inflation_bp')) {
				$table->addColumn('fire_inflation_bp', Types::INTEGER, [
					'notnull' => true,
					'default' => 200,
				]);
			}
		}

		return $schema;
	}
}
