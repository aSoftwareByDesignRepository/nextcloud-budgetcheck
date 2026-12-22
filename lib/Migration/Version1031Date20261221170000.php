<?php

declare(strict_types=1);

namespace OCA\BudgetCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Shorten the three FIRE columns that exceeded the 30-char identifier
 * portability ceiling (Oracle / schema tooling, PRODUCT-SPEC §0.1).
 *
 * Idempotent per column: skips when the legacy column is absent (fresh
 * installs already create the short name) and when the target already
 * exists. Follows the Version1005 rename pattern: the table prefix comes
 * from the injected IConfig (`dbtableprefix`), never IDBConnection::getPrefix()
 * (not available on the migration adapter).
 *
 * @see Version1005Date20260506210000
 */
class Version1031Date20261221170000 extends SimpleMigrationStep
{
	private const LOGICAL_TABLE = 'bc_workspaces';

	/** @var array<string, string> legacy column => short column */
	private const RENAMES = [
		'fire_annual_spending_override_minor' => 'fire_annual_override_minor',
		'fire_secure_income_monthly_minor' => 'fire_secure_monthly_minor',
		'fire_secure_income_starts_years' => 'fire_secure_starts_years',
	];

	public function __construct(
		private IDBConnection $db,
		private IConfig $config,
	) {
	}

	/**
	 * Reads the configured table prefix from system config. The public
	 * `IDBConnection` interface does not expose `getPrefix()`, so calling
	 * it on the injected `ConnectionAdapter` would fail at runtime.
	 */
	private function tablePrefix(): string
	{
		return (string)$this->config->getSystemValue('dbtableprefix', 'oc_');
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		return null;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void
	{
		if (!$this->db->tableExists(self::LOGICAL_TABLE)) {
			return;
		}

		$table = $this->tablePrefix() . self::LOGICAL_TABLE;
		foreach (self::RENAMES as $old => $new) {
			if ($this->selectColumnFails(self::LOGICAL_TABLE, $old)) {
				continue;
			}
			if (!$this->selectColumnFails(self::LOGICAL_TABLE, $new)) {
				$output->info('BudgetCheck: column ' . $new . ' already exists; skipping rename of ' . $old . '.');
				continue;
			}

			$this->renameColumn($table, $old, $new);
			$output->info('BudgetCheck: renamed ' . $old . ' to ' . $new . ' on bc_workspaces.');
		}
	}

	private function renameColumn(string $table, string $old, string $new): void
	{
		$provider = $this->db->getDatabaseProvider();

		if ($provider === IDBConnection::PLATFORM_MYSQL) {
			$this->db->executeStatement(
				sprintf('ALTER TABLE `%s` RENAME COLUMN `%s` TO `%s`', $table, $old, $new)
			);
		} elseif ($provider === IDBConnection::PLATFORM_ORACLE) {
			$this->db->executeStatement(
				sprintf('ALTER TABLE %s RENAME COLUMN %s TO %s', $table, $old, $new)
			);
		} elseif ($provider === IDBConnection::PLATFORM_POSTGRES) {
			$this->db->executeStatement(
				sprintf('ALTER TABLE "%s" RENAME COLUMN "%s" TO "%s"', $table, $old, $new)
			);
		} elseif ($provider === IDBConnection::PLATFORM_SQLITE) {
			$this->db->executeStatement(
				sprintf('ALTER TABLE "%s" RENAME COLUMN "%s" TO "%s"', $table, $old, $new)
			);
		}
	}

	private function selectColumnFails(string $logicalTable, string $column): bool
	{
		if (!preg_match('/^[a-z0-9_]+$/', $column)) {
			return true;
		}

		try {
			$qb = $this->db->getQueryBuilder();
			$qb->select($column)->from($logicalTable)->setMaxResults(1);
			$rs = $qb->executeQuery();
			$rs->fetch();
			$rs->closeCursor();
			return false;
		} catch (\Throwable) {
			return true;
		}
	}
}
