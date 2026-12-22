<?php

declare(strict_types=1);

namespace OCA\BudgetCheck\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Shared closed-month write guard.
 *
 * A closed month is immutable evidence: its snapshot hash covers the ledger,
 * budgets, savings target and category flags. Every write path that can change
 * one of those figures must refuse while the month is closed, and writes that
 * apply retroactively (budget defaults, workspace savings defaults, tax mode)
 * must refuse while any month is closed.
 */
final class ClosedMonthGuard
{
	public static function monthIsClosed(IDBConnection $db, int $workspaceId, string $yearMonth): bool
	{
		if (!preg_match('/^\d{4}-\d{2}$/', $yearMonth)) {
			return false;
		}
		$qb = $db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'count'))
			->from('bc_monthly_snapshots')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('year_month', $qb->createNamedParameter($yearMonth)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return (int)($row['count'] ?? 0) > 0;
	}

	public static function workspaceHasClosedMonths(IDBConnection $db, int $workspaceId): bool
	{
		$qb = $db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'count'))
			->from('bc_monthly_snapshots')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return (int)($row['count'] ?? 0) > 0;
	}

	public static function assertMonthOpen(IDBConnection $db, int $workspaceId, string $yearMonth, string $message): void
	{
		if (self::monthIsClosed($db, $workspaceId, $yearMonth)) {
			throw new \InvalidArgumentException($message);
		}
	}

	public static function assertNoClosedMonths(IDBConnection $db, int $workspaceId, string $message): void
	{
		if (self::workspaceHasClosedMonths($db, $workspaceId)) {
			throw new \InvalidArgumentException($message);
		}
	}
}
