<?php

declare(strict_types=1);

namespace OCA\BudgetCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * FIRE own settings block (spec: planning/features/budgetcheck/fire-settings-block-2026-12-11).
 *
 * Additive nullable column on bc_workspaces: the user's own FIRE number
 * (minor units). NULL = "calculate it from spending" (the 1.7.0 behaviour);
 * a positive value replaces the calculated target everywhere (hero number,
 * progress, years-to-go, snapshots). Never coerced to 0 — NN-04 parity.
 */
class Version1029Date20261211120000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('bc_workspaces')) {
			$table = $schema->getTable('bc_workspaces');
			if (!$table->hasColumn('fire_number_override_minor')) {
				$table->addColumn('fire_number_override_minor', Types::BIGINT, [
					'notnull' => false,
					'default' => null,
				]);
			}
		}

		return $schema;
	}
}
