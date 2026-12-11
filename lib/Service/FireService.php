<?php

declare(strict_types=1);

namespace OCA\BudgetCheck\Service;

use OCA\BudgetCheck\Exception\WorkspaceTypeMismatchException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * FIRE mode (spec: planning/features/budgetcheck/fire-mode-2026-12-10).
 *
 * An opt-in household gimmick: FI number = annual spending / withdrawal rate,
 * progress against a user-declared invested amount, and years-to-go at the
 * trailing-12-month saving pace under a nominal expected return. Every figure
 * is an estimate and ships with its method string (NN-01) — never advice.
 *
 * `compute()` is pure and unit-pinned; `summary()` is a thin wrapper that
 * loads the same trailing-12m actuals shape AnalyticsService uses
 * (effective amounts, planned/specials/future excluded — NN-02).
 */
class FireService
{
	public const METHOD_TRAILING12 = 'fire_number_trailing12';
	public const METHOD_OVERRIDE = 'fire_number_override';
	public const METHOD_YOURS = 'fire_number_yours';
	public const PROJECTION_METHOD = 'compound_annual_contributions';
	public const WINDOW_MONTHS = 12;
	/** Lean/Fat spending factors (bp of the regular basis): 0.70× / 1.30×. */
	public const LEAN_FACTOR_BP = 7000;
	public const FAT_FACTOR_BP = 13000;

	public function __construct(
		private MoneyService $money,
		private SummaryService $summaries,
		private WorkspaceService $workspaces,
		private ITimeFactory $timeFactory,
		// Appended last (nullable): snapshot history reads. Null in DB-less
		// unit contexts → history degrades to [] instead of failing.
		private ?IDBConnection $db = null,
	) {
	}

	/**
	 * Pure FIRE calculator. All money in minor units; floats only in the
	 * display-grade outputs (progressRatio, savingsRateRatio, yearsToFi).
	 *
	 * @return array{fireNumberMinor:int, calculatedFireNumberMinor:int,
	 *   fireNumberOverrideMinor:?int, investedMinor:int, investedSet:bool,
	 *   progressRatio:?float, monthlySavingsMinor:int, savingsRateRatio:?float,
	 *   yearsToFi:?float, status:string, leanFireNumberMinor:int,
	 *   fatFireNumberMinor:int, coastFireNumberMinor:?int,
	 *   coastProgressRatio:?float, coastHorizonYears:?int}
	 */
	public static function compute(
		int $annualSpendingMinor,
		int $withdrawalRateBp,
		int $expectedReturnBp,
		?int $investedMinor,
		int $trailingIncomeMinor,
		int $trailingExpenseMinor,
		?int $coastHorizonYears = null,
		?int $fireNumberOverrideMinor = null,
	): array {
		$investedSet = $investedMinor !== null;
		$principal = max(0, $investedMinor ?? 0);
		$calculatedFireNumber = 0;
		if ($annualSpendingMinor > 0 && $withdrawalRateBp > 0) {
			$calculatedFireNumber = (int)round($annualSpendingMinor * 10000 / $withdrawalRateBp);
		}
		// Own FIRE number (fire-settings-block spec): a positive user-entered
		// target replaces the calculated hero number everywhere derived;
		// unset/zero keeps the exact 1.7.0 calculation.
		$ownNumber = ($fireNumberOverrideMinor !== null && $fireNumberOverrideMinor > 0)
			? $fireNumberOverrideMinor
			: null;
		$fireNumber = $ownNumber ?? $calculatedFireNumber;

		$trailingNet = $trailingIncomeMinor - $trailingExpenseMinor;
		$monthlySavings = (int)round($trailingNet / self::WINDOW_MONTHS);
		$savingsRateRatio = $trailingIncomeMinor > 0
			? round($trailingNet / $trailingIncomeMinor, 4)
			: null;
		$progressRatio = ($investedSet && $fireNumber > 0)
			? round($principal / $fireNumber, 4)
			: null;

		$status = 'projected';
		$yearsToFi = null;
		if ($fireNumber <= 0) {
			$status = 'no_data';
		} elseif ($principal >= $fireNumber) {
			$status = 'reached';
			$yearsToFi = 0.0;
		} else {
			$contributions = max(0, $trailingNet); // per year
			$r = $expectedReturnBp / 10000;
			if ($r <= 0.0) {
				if ($contributions > 0) {
					$yearsToFi = round(($fireNumber - $principal) / $contributions, 2);
				}
			} elseif ($contributions > 0) {
				$yearsToFi = round(
					log(($fireNumber + $contributions / $r) / ($principal + $contributions / $r))
					/ log(1 + $r),
					2,
				);
			} elseif ($principal > 0) {
				$yearsToFi = round(log($fireNumber / $principal) / log(1 + $r), 2);
			}
			if ($yearsToFi === null) {
				$status = 'never';
			}
		}

		// Variants (US-FIRE-5): same basis, named factors; Coast discounts the
		// regular target by the horizon's growth so "stop saving in N years"
		// becomes a reachable-today number. r=0 → coast equals regular.
		// With an own number the variants derive from that effective target;
		// without one the legacy spending formula is preserved exactly.
		$variant = static fn (int $factorBp): int => $ownNumber !== null
			? (int)round($fireNumber * $factorBp / 10000)
			: (($annualSpendingMinor > 0 && $withdrawalRateBp > 0)
				? (int)round($annualSpendingMinor * $factorBp / $withdrawalRateBp)
				: 0);
		$horizon = ($coastHorizonYears !== null && $coastHorizonYears >= 1 && $coastHorizonYears <= 60)
			? $coastHorizonYears
			: null;
		$coast = null;
		if ($horizon !== null && $fireNumber > 0) {
			$rCoast = $expectedReturnBp / 10000;
			$coast = $rCoast > 0.0
				? (int)round($fireNumber / (($rCoast + 1) ** $horizon))
				: $fireNumber;
		}
		$coastProgress = ($investedSet && $coast !== null && $coast > 0)
			? round($principal / $coast, 4)
			: null;

		return [
			'fireNumberMinor' => $fireNumber,
			'calculatedFireNumberMinor' => $calculatedFireNumber,
			'fireNumberOverrideMinor' => $ownNumber,
			'investedMinor' => $principal,
			'investedSet' => $investedSet,
			'progressRatio' => $progressRatio,
			'monthlySavingsMinor' => $monthlySavings,
			'savingsRateRatio' => $savingsRateRatio,
			'yearsToFi' => $yearsToFi,
			'status' => $status,
			'leanFireNumberMinor' => $variant(self::LEAN_FACTOR_BP),
			'fatFireNumberMinor' => $variant(self::FAT_FACTOR_BP),
			'coastFireNumberMinor' => $coast,
			'coastProgressRatio' => $coastProgress,
			'coastHorizonYears' => $horizon,
		];
	}

	/**
	 * Trailing-window totals with the FIRE semantics (NN-02): planned,
	 * soft-deleted, future-dated and special rows excluded; effective amounts;
	 * user-excluded categories (earning costs, US-FIRE-6) skipped from both
	 * sides symmetrically and reported separately so the card can disclose
	 * what was left out. Pure — unit-pinned (AC-NUM-10).
	 *
	 * @param list<array<string,mixed>> $rows raw bc_transactions rows
	 * @param array<string,mixed> $workspace hydrated workspace
	 * @param list<int> $excludedCategoryIds
	 * @return array{incomeMinor:int,expenseMinor:int,excludedIncomeMinor:int,excludedExpenseMinor:int}
	 */
	public static function aggregateTrailing(array $rows, array $workspace, array $excludedCategoryIds, string $today): array
	{
		$excluded = array_flip(array_map('intval', $excludedCategoryIds));
		$income = 0;
		$expense = 0;
		$excludedIncome = 0;
		$excludedExpense = 0;
		foreach ($rows as $row) {
			if (!empty($row['is_planned']) || !empty($row['deleted_at']) || (string)$row['booking_date'] > $today) {
				continue;
			}
			if ((bool)$row['is_special']) {
				continue; // one-offs never feed the run-rate (parity with month forecast)
			}
			$amount = AnalyticsService::effectiveAmountMinor($workspace, $row);
			$isExcluded = isset($row['category_id']) && $row['category_id'] !== null
				&& isset($excluded[(int)$row['category_id']]);
			if ((string)$row['direction'] === TransactionService::DIRECTION_INCOME) {
				if ($isExcluded) {
					$excludedIncome += $amount;
				} else {
					$income += $amount;
				}
			} elseif ($isExcluded) {
				$excludedExpense += $amount;
			} else {
				$expense += $amount;
			}
		}
		return [
			'incomeMinor' => $income,
			'expenseMinor' => $expense,
			'excludedIncomeMinor' => $excludedIncome,
			'excludedExpenseMinor' => $excludedExpense,
		];
	}

	/**
	 * Booked savings-transfer contributions in [fromDate,toDate] (tracker
	 * spec MH-FT-04): expense bookings in savings-transfer categories.
	 * Planned/future/deleted excluded; specials INCLUDED — a special-flagged
	 * transfer still moved real money. Pure — unit-pinned (AC-NUM-12).
	 *
	 * @param list<array<string,mixed>> $rows raw bc_transactions rows
	 * @param array<string,mixed> $workspace hydrated workspace
	 * @param list<int> $savingsTransferCategoryIds
	 */
	public static function savingsTransferMinor(array $rows, array $workspace, array $savingsTransferCategoryIds, string $fromDate, string $toDate, string $today): int
	{
		$ids = array_flip(array_map('intval', $savingsTransferCategoryIds));
		$total = 0;
		foreach ($rows as $row) {
			if (!empty($row['is_planned']) || !empty($row['deleted_at'])) {
				continue;
			}
			$date = (string)$row['booking_date'];
			if ($date < $fromDate || $date > $toDate || $date > $today) {
				continue;
			}
			if ((string)$row['direction'] !== TransactionService::DIRECTION_EXPENSE) {
				continue;
			}
			if (!isset($row['category_id']) || $row['category_id'] === null || !isset($ids[(int)$row['category_id']])) {
				continue;
			}
			$total += AnalyticsService::effectiveAmountMinor($workspace, $row);
		}
		return $total;
	}

	/**
	 * Change stats over recorded snapshots (pure): Δ invested vs first
	 * snapshot, minus booked contributions = growth. One snapshot → exact
	 * zeros (never a fabricated % return). Null only for zero snapshots.
	 *
	 * @param list<array{recordedAt:string,investedMinor:int,fireNumberMinor:int}> $snapshots ascending
	 * @return ?array{from:string,to:string,changeMinor:int,contributionsMinor:int,growthMinor:int,months:float,days:int}
	 */
	public static function changeStatsMinor(array $snapshots, int $contributionsMinor): ?array
	{
		if ($snapshots === []) {
			return null;
		}
		$first = $snapshots[0];
		$last = $snapshots[count($snapshots) - 1];
		$from = (string)$first['recordedAt'];
		$to = (string)$last['recordedAt'];
		$change = (int)$last['investedMinor'] - (int)$first['investedMinor'];
		$days = 0;
		try {
			$days = max(0, (int)(new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days);
		} catch (\Throwable $e) {
			$days = 0;
		}
		return [
			'from' => $from,
			'to' => $to,
			'changeMinor' => $change,
			'contributionsMinor' => $contributionsMinor,
			'growthMinor' => $change - $contributionsMinor,
			'months' => round($days / 30.44, 1),
			'days' => $days,
		];
	}

	/**
	 * Latest snapshots ascending (≤36), or [] pre-upgrade / without DB.
	 *
	 * @return list<array{recordedAt:string,investedMinor:int,fireNumberMinor:int}>
	 */
	private function loadSnapshots(int $workspaceId): array
	{
		if ($this->db === null) {
			return [];
		}
		try {
			if (!$this->db->tableExists('bc_fire_snapshots')) {
				return [];
			}
		} catch (\Throwable $e) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('invested_minor', 'fire_number_minor', 'created_at')
			->from('bc_fire_snapshots')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->orderBy('created_at', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults(36);
		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = $row;
		}
		$result->closeCursor();
		$rows = array_reverse($rows);
		return array_map(static fn (array $row): array => [
			'recordedAt' => substr((string)$row['created_at'], 0, 10),
			'investedMinor' => (int)$row['invested_minor'],
			'fireNumberMinor' => (int)$row['fire_number_minor'],
		], $rows);
	}

	/**
	 * First-ever snapshot (one LIMIT 1 ASC read), or null pre-upgrade /
	 * without DB. Only queried when the loaded window hit the 36 cap, so
	 * `changeSinceFirst` can baseline on the true first snapshot (MH-FT-03)
	 * instead of the first *loaded* row (DEV-FT-1 fix).
	 *
	 * @return ?array{recordedAt:string,investedMinor:int,fireNumberMinor:int}
	 */
	private function loadFirstSnapshot(int $workspaceId): ?array
	{
		if ($this->db === null) {
			return null;
		}
		try {
			if (!$this->db->tableExists('bc_fire_snapshots')) {
				return null;
			}
		} catch (\Throwable $e) {
			return null;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('invested_minor', 'fire_number_minor', 'created_at')
			->from('bc_fire_snapshots')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->orderBy('created_at', 'ASC')
			->addOrderBy('id', 'ASC')
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			return null;
		}
		return [
			'recordedAt' => substr((string)$row['created_at'], 0, 10),
			'investedMinor' => (int)$row['invested_minor'],
			'fireNumberMinor' => (int)$row['fire_number_minor'],
		];
	}

	/**
	 * Pure endpoint selection for `changeSinceFirst` (MH-FT-03): with ≥2
	 * snapshots the stats baseline is the first-*ever* snapshot and the
	 * target is the latest loaded one — even when the 36-row history cap
	 * hides the first-ever row from `history` itself. Falls back to the
	 * loaded window when no first-ever row was fetched (≤36 snapshots).
	 *
	 * @param list<array{recordedAt:string,investedMinor:int,fireNumberMinor:int}> $snapshots ascending, latest ≤36
	 * @param ?array{recordedAt:string,investedMinor:int,fireNumberMinor:int} $firstEver
	 * @return list<array{recordedAt:string,investedMinor:int,fireNumberMinor:int}>
	 */
	public static function snapshotChangeEndpoints(array $snapshots, ?array $firstEver): array
	{
		if ($snapshots === [] || $firstEver === null) {
			return $snapshots;
		}
		if (count($snapshots) < 2) {
			return [$snapshots[0]];
		}
		return [$firstEver, $snapshots[count($snapshots) - 1]];
	}

	/**
	 * @return list<int> ids of this workspace's savings-transfer categories
	 */
	private function savingsTransferCategoryIds(int $workspaceId): array
	{
		if ($this->db === null) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('bc_categories')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('is_savings_transfer', $qb->createNamedParameter(true, \PDO::PARAM_BOOL)));
		$result = $qb->executeQuery();
		$ids = [];
		while ($row = $result->fetch()) {
			$ids[] = (int)$row['id'];
		}
		$result->closeCursor();
		return $ids;
	}

	/**
	 * Read model for GET /api/fire-summary. Disabled mode short-circuits
	 * BEFORE any range scan (AC-API-3); project workspaces are a 422.
	 */
	public function summary(int $workspaceId, string $userId): array
	{
		$workspace = $this->workspaces->getForUser($workspaceId, $userId);
		if (($workspace['type'] ?? '') !== WorkspaceService::TYPE_HOUSEHOLD) {
			throw new WorkspaceTypeMismatchException('household', (string)$workspace['type'], 'fire_summary');
		}
		if (empty($workspace['fireModeEnabled'])) {
			return ['enabled' => false];
		}

		$now = \DateTimeImmutable::createFromInterface($this->timeFactory->getDateTime());
		$today = $now->format('Y-m-d');
		$start = (new \DateTimeImmutable($now->format('Y-m-01')))
			->modify('-' . (self::WINDOW_MONTHS - 1) . ' months');
		$rows = $this->summaries->loadTransactionsForRange($workspaceId, $start, $now);

		$excludedIds = isset($workspace['fireExcludedCategoryIds']) && is_array($workspace['fireExcludedCategoryIds'])
			? array_values(array_map('intval', $workspace['fireExcludedCategoryIds']))
			: [];
		$totals = self::aggregateTrailing($rows, $workspace, $excludedIds, $today);
		$income = $totals['incomeMinor'];
		$expense = $totals['expenseMinor'];

		$override = isset($workspace['fireAnnualSpendingOverrideMinor']) && $workspace['fireAnnualSpendingOverrideMinor'] !== null
			? (int)$workspace['fireAnnualSpendingOverrideMinor']
			: null;
		$annualSpending = $override ?? $expense;
		$source = $override !== null ? 'override' : 'trailing12';
		$invested = isset($workspace['fireInvestedMinor']) && $workspace['fireInvestedMinor'] !== null
			? (int)$workspace['fireInvestedMinor']
			: null;
		$withdrawalBp = (int)($workspace['fireWithdrawalRateBp'] ?? WorkspaceService::FIRE_DEFAULT_WITHDRAWAL_BP);
		$returnBp = (int)($workspace['fireExpectedReturnBp'] ?? WorkspaceService::FIRE_DEFAULT_RETURN_BP);
		$horizon = isset($workspace['fireCoastHorizonYears']) && $workspace['fireCoastHorizonYears'] !== null
			? (int)$workspace['fireCoastHorizonYears']
			: null;

		$ownFireNumber = isset($workspace['fireNumberOverrideMinor']) && $workspace['fireNumberOverrideMinor'] !== null
			? (int)$workspace['fireNumberOverrideMinor']
			: null;
		$calc = self::compute($annualSpending, $withdrawalBp, $returnBp, $invested, $income, $expense, $horizon, $ownFireNumber);
		$currency = (string)$workspace['currencyCode'];

		// Tracker history (spec fire-tracker-mobile): recorded snapshots only —
		// never modelled. Contributions split booked savings transfers out of
		// the capital change so "growth" never counts deposits as gains.
		$snapshots = $this->loadSnapshots($workspaceId);
		$history = [];
		foreach ($snapshots as $snap) {
			$history[] = [
				'recordedAt' => $snap['recordedAt'],
				'invested' => $this->money->envelope($snap['investedMinor'], $currency),
				'fireNumber' => $this->money->envelope($snap['fireNumberMinor'], $currency),
				'progressRatio' => $snap['fireNumberMinor'] > 0
					? round($snap['investedMinor'] / $snap['fireNumberMinor'], 4)
					: null,
			];
		}
		$changeSinceFirst = null;
		if ($snapshots !== []) {
			// Beyond the 36-row cap the stats baseline must still be the
			// first-ever snapshot (MH-FT-03), fetched with one ASC LIMIT 1.
			$firstEver = count($snapshots) >= 36 ? $this->loadFirstSnapshot($workspaceId) : null;
			$endpoints = self::snapshotChangeEndpoints($snapshots, $firstEver);
			$first = $endpoints[0];
			$last = $endpoints[count($endpoints) - 1];
			$contributions = 0;
			if (count($endpoints) >= 2) {
				$rangeRows = $this->summaries->loadTransactionsForRange(
					$workspaceId,
					new \DateTimeImmutable($first['recordedAt']),
					new \DateTimeImmutable($last['recordedAt'])
				);
				$contributions = self::savingsTransferMinor(
					$rangeRows,
					$workspace,
					$this->savingsTransferCategoryIds($workspaceId),
					$first['recordedAt'],
					$last['recordedAt'],
					$today
				);
			}
			$stats = self::changeStatsMinor($endpoints, $contributions);
			if ($stats !== null) {
				$changeSinceFirst = [
					'from' => $stats['from'],
					'to' => $stats['to'],
					'change' => $this->money->envelope($stats['changeMinor'], $currency),
					'contributions' => $this->money->envelope($stats['contributionsMinor'], $currency),
					'growth' => $this->money->envelope($stats['growthMinor'], $currency),
					'months' => $stats['months'],
				];
			}
		}

		return [
			'enabled' => true,
			'annualSpending' => $this->money->envelope($annualSpending, $currency),
			'annualSpendingSource' => $source,
			'invested' => $invested !== null ? $this->money->envelope($invested, $currency) : null,
			'investedSet' => $calc['investedSet'],
			'fireNumber' => $this->money->envelope($calc['fireNumberMinor'], $currency),
			'fireNumberSource' => $calc['fireNumberOverrideMinor'] !== null ? 'yours' : 'calculated',
			'fireNumberOverride' => $calc['fireNumberOverrideMinor'] !== null
				? $this->money->envelope($calc['fireNumberOverrideMinor'], $currency)
				: null,
			'calculatedFireNumber' => $this->money->envelope($calc['calculatedFireNumberMinor'], $currency),
			'progressRatio' => $calc['progressRatio'],
			'monthlySavings' => $this->money->envelope($calc['monthlySavingsMinor'], $currency),
			'savingsRateRatio' => $calc['savingsRateRatio'],
			'yearsToFi' => $calc['yearsToFi'],
			'status' => $calc['status'],
			'variants' => [
				'lean' => [
					'fireNumber' => $this->money->envelope($calc['leanFireNumberMinor'], $currency),
					'spendingFactorBp' => self::LEAN_FACTOR_BP,
				],
				'fat' => [
					'fireNumber' => $this->money->envelope($calc['fatFireNumberMinor'], $currency),
					'spendingFactorBp' => self::FAT_FACTOR_BP,
				],
				'coast' => [
					'fireNumber' => $calc['coastFireNumberMinor'] !== null
						? $this->money->envelope($calc['coastFireNumberMinor'], $currency)
						: null,
					'horizonYears' => $calc['coastHorizonYears'],
					'progressRatio' => $calc['coastProgressRatio'],
				],
			],
			'excludedSpending' => $this->money->envelope($totals['excludedExpenseMinor'], $currency),
			'excludedCategoryCount' => count($excludedIds),
			'history' => $history,
			'changeSinceFirst' => $changeSinceFirst,
			'withdrawalRateBp' => $withdrawalBp,
			'expectedReturnBp' => $returnBp,
			'window' => ['from' => $start->format('Y-m-d'), 'to' => $today],
			'method' => $calc['fireNumberOverrideMinor'] !== null
				? self::METHOD_YOURS
				: ($override !== null ? self::METHOD_OVERRIDE : self::METHOD_TRAILING12),
			'projectionMethod' => self::PROJECTION_METHOD,
		];
	}
}
