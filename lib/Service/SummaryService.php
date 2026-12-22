<?php

declare(strict_types=1);

namespace OCA\BudgetCheck\Service;

use OCA\BudgetCheck\Exception\ValidationException;
use OCA\BudgetCheck\Exception\WorkspaceTypeMismatchException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Deterministic financial calculations consumed by the dashboard, monthly
 * planner, yearly overview, and project-period overview.
 *
 * Hard rules (§9 of the spec):
 *  - All sums use minor units; nothing here ever sees a float.
 *  - `total_income`, `total_expense`, `net_result`, `available_after_savings`
 *    are computed from live ledger rows, then optionally compared with the
 *    immutable monthly snapshot for evidence.
 *  - Tax-aware workspaces switch budget consumption from gross amounts to net
 *    amounts based on `tax_budget_basis`.
 *
 * The service is the **only** place where these numbers are produced. The
 * SnapshotService consumes this same method to ensure the close evidence
 * matches what the dashboard reports.
 */
class SummaryService
{
	public function __construct(
		private IDBConnection $db,
		private AccessControlService $access,
		private MoneyService $money,
		private BudgetService $budgets,
		private SavingsTargetService $savings,
		private WorkspaceService $workspaces,
		private CategoryService $categories,
		private WarningEngine $warnings,
		private ITimeFactory $timeFactory,
		private TransactionService $transactions,
	) {
	}

	/**
	 * Household monthly summary. Rejects project workspaces with a marker
	 * exception code that the controller maps to HTTP 422 + `NOT_APPLICABLE_FOR_WORKSPACE_TYPE`.
	 */
	public function household(int $workspaceId, string $userId, string $yearMonth, ?bool $includeSpecialsInTotals = null): array
	{
		$workspace = $this->workspaces->getForUser($workspaceId, $userId);
		if ($workspace['type'] !== WorkspaceService::TYPE_HOUSEHOLD) {
			throw new WorkspaceTypeMismatchException('household', $workspace['type'], 'monthly_summary');
		}
		if ($includeSpecialsInTotals !== null) {
			$workspace['includeSpecialsInTotals'] = $includeSpecialsInTotals;
		}
		$ym = $this->validateYearMonth($yearMonth);
		[$start, $end] = $this->monthBounds($ym);

		$rows = $this->loadTransactionsForRange($workspaceId, $start, $end);
		$uncatIds = $this->categories->internalUncategorizedCategoryIds($workspaceId);
		$workspaceCategories = $this->workspaceCategoryMeta($workspaceId);
		$savingsCategoryIds = $this->savingsTransferCategoryIds($workspaceCategories);
		$tracksSavingsTransfers = $savingsCategoryIds !== [];
		$figures = $this->aggregateMonth($workspace, $rows, $uncatIds, $savingsCategoryIds);
		$savingsRow = $this->savings->load($workspaceId, $userId, $ym, $workspace['currencyCode']);
		$plannedMap = $this->budgets->plannedMapForMonth($workspaceId, $ym);
		$consumption = $this->categoryConsumption($workspace, $rows, $plannedMap, $uncatIds, $savingsCategoryIds);
		$plannedTotalMinor = 0;
		foreach ($plannedMap as $cid => $plannedAmt) {
			$cid = (int)$cid;
			if ($cid <= 0 || in_array($cid, $uncatIds, true)) {
				continue;
			}
			if (in_array($cid, $savingsCategoryIds, true)) {
				continue;
			}
			$type = $workspaceCategories[$cid]['type'] ?? '';
			if ($type !== CategoryService::TYPE_EXPENSE) {
				continue;
			}
			$plannedTotalMinor += (int)$plannedAmt;
		}
		$figures['plannedTotalMinor'] = $plannedTotalMinor;
		$savingsTargetMinor = $this->savings->computeTargetValue($savingsRow, $figures['totalIncomeMinor']);
		$savingsTransferredMinor = (int)($figures['savingsTransferredMinor'] ?? 0);
		$savingsAboveTargetMinor = max(0, $savingsTransferredMinor - $savingsTargetMinor);
		$availableAfterSavingsMinor = $figures['totalIncomeMinor'] - $figures['totalExpenseMinor'] - $savingsTargetMinor;
		$snapshot = $this->loadSnapshot($workspaceId, $ym);

		$uncategorizedExpenseCount = 0;
		$uncategorizedExpenseMinor = 0;
		$excludeSpecials = $this->excludeSpecialsFromPlanningTotals($workspace);
		foreach ($rows as $row) {
			if ((string)$row['direction'] !== TransactionService::DIRECTION_EXPENSE) {
				continue;
			}
			if ($excludeSpecials && (bool)$row['is_special']) {
				continue;
			}
			if (!in_array((int)$row['category_id'], $uncatIds, true)) {
				continue;
			}
			$uncategorizedExpenseCount++;
			$uncategorizedExpenseMinor += (int)$row['amount_minor'];
		}

		$monthlyForWarnings = [
			'totalIncomeMinor' => $figures['totalIncomeMinor'],
			'totalExpenseMinor' => $figures['totalExpenseMinor'],
			'savingsTargetMinor' => $savingsTargetMinor,
			'availableAfterSavingsMinor' => $availableAfterSavingsMinor,
			'uncategorizedExpenseCount' => $uncategorizedExpenseCount,
			'uncategorizedExpenseMinor' => $uncategorizedExpenseMinor,
			'largestSpecialMinor' => $figures['largestSpecialMinor'],
			'largestSpecialTitle' => $figures['largestSpecialTitle'],
			'overspendThresholdMinor' => $workspace['overspendThresholdMinor'],
			'yearMonth' => $ym,
		];
		// Categories never come back null in our model — every row has a
		// category id — but we keep the warning hook in the engine for future
		// soft-deleted-category states.
		$everydayConsumption = array_values(array_filter(
			$consumption,
			static fn (array $row): bool => !($row['isSavingsTransfer'] ?? false),
		));
		$warnings = $this->warnings->household($monthlyForWarnings, $everydayConsumption);
		$activity = $this->monthlyActivity($rows);
		$monthTransactions = $this->monthlyTransactions($rows, $workspace['currencyCode']);
		$plannedLedger = $this->aggregatePlannedLedger($workspace, $rows);
		$incomeTargetMinor = $this->sumPlannedMapByDirection(
			$plannedMap,
			$workspaceCategories,
			$uncatIds,
			$savingsCategoryIds,
			CategoryService::TYPE_INCOME,
		);

		return [
			'workspace' => $workspace,
			'yearMonth' => $ym,
			'ledgerYearMonthSpan' => $this->transactions->ledgerYearMonthBounds($workspaceId),
			'monthLedger' => [
				'transactionCount' => count($rows),
				'hasIncomeOrExpense' => ($figures['ledgerIncomeMinor'] ?? $figures['totalIncomeMinor']) > 0
					|| ($figures['ledgerExpenseMinor'] ?? $figures['totalExpenseMinor']) > 0,
			],
			'activity' => $activity,
			'monthTransactions' => $monthTransactions,
			'isClosed' => $snapshot !== null,
			'snapshot' => $snapshot,
			'totals' => $this->buildHouseholdTotalsEnvelope(
				$workspace,
				$figures,
				$savingsTargetMinor,
				$availableAfterSavingsMinor,
				$savingsTransferredMinor,
				$savingsAboveTargetMinor,
				$tracksSavingsTransfers,
			),
			'savings' => $savingsRow,
			'budget' => [
				'plannedTotal' => $this->money->envelope($figures['plannedTotalMinor'], $workspace['currencyCode']),
				'actualTotal' => $this->money->envelope($figures['budgetedActualMinor'], $workspace['currencyCode']),
				'remaining' => $this->money->envelope($figures['plannedTotalMinor'] - $figures['budgetedActualMinor'], $workspace['currencyCode']),
				'byCategory' => array_values(array_map(fn ($row) => [
					'categoryId' => $row['categoryId'],
					'name' => $row['name'],
					'direction' => $row['direction'],
					'isSavingsTransfer' => (bool)($row['isSavingsTransfer'] ?? false),
					'hasBudget' => $row['plannedMinor'] !== null,
					'planned' => $row['plannedMinor'] !== null
						? $this->money->envelope($row['plannedMinor'], $workspace['currencyCode'])
						: null,
					'actual' => $this->money->envelope($row['actualMinor'], $workspace['currencyCode']),
					'remaining' => $row['plannedMinor'] !== null
						? $this->money->envelope($row['plannedMinor'] - $row['actualMinor'], $workspace['currencyCode'])
						: null,
				], $consumption)),
			],
			'specials' => array_map(fn ($row) => [
				'id' => $row['id'],
				'title' => $row['title'],
				'date' => $row['date'],
				'amount' => $this->money->envelope($row['amountMinor'], $workspace['currencyCode']),
				'direction' => $row['direction'],
			], $figures['specials']),
			'warnings' => $warnings,
			'planned' => [
				'ledger' => [
					'income' => $this->money->envelope($plannedLedger['incomeMinor'], $workspace['currencyCode']),
					'expense' => $this->money->envelope($plannedLedger['expenseMinor'], $workspace['currencyCode']),
					'netResult' => $this->money->envelope($plannedLedger['netResultMinor'], $workspace['currencyCode']),
					'entryCount' => $plannedLedger['entryCount'],
				],
				'incomeTarget' => $this->money->envelope($incomeTargetMinor, $workspace['currencyCode']),
			],
		];
	}

	/**
	 * Project workspace period overview. When `yearMonth` is supplied, returns
	 * the slice for that calendar month clipped to the project window; without
	 * it, returns the full project totals.
	 */
	public function projectPeriod(int $workspaceId, string $userId, ?string $yearMonth = null): array
	{
		$workspace = $this->workspaces->getForUser($workspaceId, $userId);
		if ($workspace['type'] !== WorkspaceService::TYPE_PROJECT) {
			throw new WorkspaceTypeMismatchException('project', $workspace['type'], 'project_period_summary');
		}
		// A set billing bound replaces the project bound on that side — the
		// summary must cover bookings that are valid under the billing period,
		// or post-project invoices would vanish from totals and exports.
		$effStartRaw = $workspace['billingStartDate'] ?? $workspace['projectStartDate'];
		$effEndRaw = $workspace['billingEndDate'] ?? $workspace['projectEndDate'];
		if ($yearMonth !== null && $yearMonth !== '') {
			$ym = $this->validateYearMonth($yearMonth);
			[$monthStart, $monthEnd] = $this->monthBounds($ym);
			$windowStart = $effStartRaw !== null ? new \DateTimeImmutable($effStartRaw) : $monthStart;
			$windowEnd = $effEndRaw !== null ? new \DateTimeImmutable($effEndRaw) : $monthEnd;
			$start = $monthStart > $windowStart ? $monthStart : $windowStart;
			$end = $monthEnd < $windowEnd ? $monthEnd : $windowEnd;
			if ($end < $start) {
				$hasBilling = ($workspace['billingStartDate'] ?? null) !== null
					|| ($workspace['billingEndDate'] ?? null) !== null;
				throw new ValidationException(
					$hasBilling
						? 'This calendar month does not overlap the billing period.'
						: 'This calendar month does not overlap the project date window.',
					['yearMonth' => $hasBilling
						? 'Pick a month that intersects the billing period.'
						: 'Pick a month that intersects the project start and end dates.'],
				);
			}
		} else {
			$ym = null;
			$start = $effStartRaw !== null ? new \DateTimeImmutable($effStartRaw) : new \DateTimeImmutable('1970-01-01');
			$end = $effEndRaw !== null ? new \DateTimeImmutable($effEndRaw) : $this->timeFactory->getDateTime('now')->setTime(0, 0)->modify('+10 years');
		}
		$uncatIds = $this->categories->internalUncategorizedCategoryIds($workspaceId);
		$workspaceCategories = $this->workspaceCategoryMeta($workspaceId);
		$savingsCategoryIds = $this->savingsTransferCategoryIds($workspaceCategories);
		$rows = $this->loadTransactionsForRange($workspaceId, $start, $end);
		$figures = $this->aggregateMonth($workspace, $rows, $uncatIds);

		$allTimeRows = $this->loadTransactionsForRange(
			$workspaceId,
			$effStartRaw !== null ? new \DateTimeImmutable($effStartRaw) : new \DateTimeImmutable('1970-01-01'),
			$effEndRaw !== null ? new \DateTimeImmutable($effEndRaw) : $this->timeFactory->getDateTime('now')->setTime(23, 59, 59)
		);
		$allTimeFigures = $this->aggregateMonth($workspace, $allTimeRows, $uncatIds);

		$warnings = $this->warnings->project(
			$allTimeFigures['totalExpenseMinor'],
			$workspace['projectTotalCapMinor']
		);

		// Project workspaces get the same budget / uncategorized / large-special
		// warnings as households for a calendar month inside the project window
		// (T3.3). Without an explicit month, the active calendar month is used
		// when it overlaps the window; otherwise only cap warnings apply.
		$warnYm = $ym;
		if ($warnYm === null) {
			$active = (string)($workspace['activeCalendarYearMonth'] ?? '');
			$startYm = $effStartRaw !== null ? substr((string)$effStartRaw, 0, 7) : '';
			$endYm = $effEndRaw !== null ? substr((string)$effEndRaw, 0, 7) : '';
			if ($active !== '' && ($startYm === '' || $active >= $startYm) && ($endYm === '' || $active <= $endYm)) {
				$warnYm = $active;
			}
		}
		if ($warnYm !== null) {
			[$wStart, $wEnd] = $this->monthBounds($warnYm);
			$warnRows = $ym !== null ? $rows : $this->loadTransactionsForRange($workspaceId, $wStart, $wEnd);
			$plannedMap = $this->budgets->plannedMapForMonth($workspaceId, $warnYm);
			$consumption = $this->categoryConsumption($workspace, $warnRows, $plannedMap, $uncatIds, $savingsCategoryIds);
			$excludeSpecials = $this->excludeSpecialsFromPlanningTotals($workspace);
			$uncatCount = 0;
			$uncatMinor = 0;
			foreach ($warnRows as $row) {
				if ((string)$row['direction'] !== TransactionService::DIRECTION_EXPENSE) {
					continue;
				}
				if ($excludeSpecials && (bool)$row['is_special']) {
					continue;
				}
				if (!in_array((int)$row['category_id'], $uncatIds, true)) {
					continue;
				}
				$uncatCount++;
				$uncatMinor += (int)$row['amount_minor'];
			}
			$warnFigures = $ym !== null ? $figures : $this->aggregateMonth($workspace, $warnRows, $uncatIds);
			$monthlyForWarnings = [
				'totalIncomeMinor' => $warnFigures['totalIncomeMinor'],
				'totalExpenseMinor' => $warnFigures['totalExpenseMinor'],
				'savingsTargetMinor' => 0,
				'availableAfterSavingsMinor' => $warnFigures['netResultMinor'],
				'uncategorizedExpenseCount' => $uncatCount,
				'uncategorizedExpenseMinor' => $uncatMinor,
				'largestSpecialMinor' => $warnFigures['largestSpecialMinor'],
				'largestSpecialTitle' => $warnFigures['largestSpecialTitle'],
				'overspendThresholdMinor' => $workspace['overspendThresholdMinor'],
				'yearMonth' => $warnYm,
			];
			$everyday = array_values(array_filter(
				$consumption,
				static fn (array $row): bool => !($row['isSavingsTransfer'] ?? false),
			));
			foreach ($this->warnings->household($monthlyForWarnings, $everyday) as $warning) {
				// Available-after-savings is household-only semantics.
				if (($warning['code'] ?? '') === 'available_after_savings_negative') {
					continue;
				}
				$warnings[] = $warning;
			}
		}

		return [
			'workspace' => $workspace,
			'yearMonth' => $ym,
			'ledgerYearMonthSpan' => $this->transactions->ledgerYearMonthBounds($workspaceId),
			'monthLedger' => [
				'transactionCount' => count($rows),
				'hasIncomeOrExpense' => $figures['totalIncomeMinor'] > 0 || $figures['totalExpenseMinor'] > 0,
			],
			'window' => [
				'from' => $start->format('Y-m-d'),
				'to' => $end->format('Y-m-d'),
			],
			'totals' => [
				'income' => $this->money->envelope($figures['totalIncomeMinor'], $workspace['currencyCode']),
				'expense' => $this->money->envelope($figures['totalExpenseMinor'], $workspace['currencyCode']),
				'netResult' => $this->money->envelope($figures['netResultMinor'], $workspace['currencyCode']),
				'specialIncome' => $this->money->envelope($figures['specialIncomeMinor'], $workspace['currencyCode']),
				'specialExpense' => $this->money->envelope($figures['specialExpenseMinor'], $workspace['currencyCode']),
				'taxBasis' => $workspace['taxModeEnabled'] ? $workspace['taxBudgetBasis'] : null,
				'tax' => $workspace['taxModeEnabled'] ? [
					'net' => $this->money->envelope($figures['totalNetMinor'], $workspace['currencyCode']),
					'vat' => $this->money->envelope($figures['totalVatMinor'], $workspace['currencyCode']),
					'gross' => $this->money->envelope($figures['totalGrossMinor'], $workspace['currencyCode']),
				] : null,
			],
			'allTime' => [
				'expense' => $this->money->envelope($allTimeFigures['totalExpenseMinor'], $workspace['currencyCode']),
				'income' => $this->money->envelope($allTimeFigures['totalIncomeMinor'], $workspace['currencyCode']),
				'cap' => $workspace['projectTotalCapMinor'] !== null
					? $this->money->envelope($workspace['projectTotalCapMinor'], $workspace['currencyCode'])
					: null,
				'remainingHeadroom' => $workspace['projectTotalCapMinor'] !== null
					? $this->money->envelope($workspace['projectTotalCapMinor'] - $allTimeFigures['totalExpenseMinor'], $workspace['currencyCode'])
					: null,
			],
			'specials' => array_map(fn ($row) => [
				'id' => $row['id'],
				'title' => $row['title'],
				'date' => $row['date'],
				'amount' => $this->money->envelope($row['amountMinor'], $workspace['currencyCode']),
				'direction' => $row['direction'],
			], $figures['specials']),
			'warnings' => $warnings,
			'warningsMonth' => $warnYm,
		];
	}

	public function yearly(int $workspaceId, string $userId, int $year): array
	{
		$workspace = $this->workspaces->getForUser($workspaceId, $userId);
		if ($workspace['type'] !== WorkspaceService::TYPE_HOUSEHOLD) {
			throw new WorkspaceTypeMismatchException('household', $workspace['type'], 'yearly_summary');
		}
		if ($year < 1900 || $year > 9999) {
			throw new \InvalidArgumentException('year is out of range.');
		}
		$months = [];
		$totalIncome = 0;
		$totalExpense = 0;
		$totalLedgerIncome = 0;
		$totalLedgerExpense = 0;
		$savingsAchievedTotal = 0;
		$savingsTowardTargetTotal = 0;
		$savingsTargetTotal = 0;
		$budgetPlannedTotal = 0;
		$budgetActualTotal = 0;
		$budgetUnspentTotal = 0;
		$budgetOverspentTotal = 0;
		$overBudgetMonths = 0;
		$plannedLedgerIncomeTotal = 0;
		$plannedLedgerExpenseTotal = 0;
		$plannedLedgerEntryTotal = 0;
		$incomeTargetTotal = 0;
		$specialIncomeTotal = 0;
		$specialExpenseTotal = 0;
		$uncatIds = $this->categories->internalUncategorizedCategoryIds($workspaceId);
		$workspaceCategories = $this->workspaceCategoryMeta($workspaceId);
		$savingsCategoryIds = $this->savingsTransferCategoryIds($workspaceCategories);
		$tracksSavingsTransfers = $savingsCategoryIds !== [];
		for ($month = 1; $month <= 12; $month++) {
			$ym = sprintf('%04d-%02d', $year, $month);
			[$start, $end] = $this->monthBounds($ym);
			$rows = $this->loadTransactionsForRange($workspaceId, $start, $end);
			$figures = $this->aggregateMonth($workspace, $rows, $uncatIds, $savingsCategoryIds);
			$savingsRow = $this->savings->load($workspaceId, $userId, $ym, $workspace['currencyCode']);
			$savingsTargetMinor = $this->savings->computeTargetValue($savingsRow, $figures['totalIncomeMinor']);
			$availableAfterSavingsMinor = $figures['totalIncomeMinor'] - $figures['totalExpenseMinor'] - $savingsTargetMinor;
			$plannedMap = $this->budgets->plannedMapForMonth($workspaceId, $ym);
			$consumption = $this->categoryConsumption($workspace, $rows, $plannedMap, $uncatIds, $savingsCategoryIds);
			$plannedTotalMinor = 0;
			foreach ($plannedMap as $cid => $plannedAmt) {
				$cid = (int)$cid;
				if ($cid <= 0 || in_array($cid, $uncatIds, true)) {
					continue;
				}
				if (in_array($cid, $savingsCategoryIds, true)) {
					continue;
				}
				if (($workspaceCategories[$cid]['type'] ?? '') !== CategoryService::TYPE_EXPENSE) {
					continue;
				}
				$plannedTotalMinor += (int)$plannedAmt;
			}
			$budgetActualMinor = (int)$figures['budgetedActualMinor'];
			$budgetRemainingMinor = $plannedTotalMinor - $budgetActualMinor;
			$budgetUnspentMinor = $budgetRemainingMinor > 0 ? $budgetRemainingMinor : 0;
			$budgetOverspentMinor = $budgetRemainingMinor < 0 ? abs($budgetRemainingMinor) : 0;
			$overBudget = false;
			foreach ($consumption as $row) {
				if (($row['isSavingsTransfer'] ?? false) || ($row['direction'] ?? '') === CategoryService::TYPE_INCOME) {
					continue;
				}
				if ($row['plannedMinor'] > 0 && $row['actualMinor'] > $row['plannedMinor']) {
					$overBudget = true;
					break;
				}
			}
			if ($overBudget) {
				$overBudgetMonths++;
			}
			$totalIncome += $figures['totalIncomeMinor'];
			$totalExpense += $figures['totalExpenseMinor'];
			$totalLedgerIncome += (int)$figures['ledgerIncomeMinor'];
			$totalLedgerExpense += (int)$figures['ledgerExpenseMinor'];
			$specialIncomeTotal += (int)$figures['specialIncomeMinor'];
			$specialExpenseTotal += (int)$figures['specialExpenseMinor'];
			$savingsTargetTotal += $savingsTargetMinor;
			$budgetPlannedTotal += $plannedTotalMinor;
			$budgetActualTotal += $budgetActualMinor;
			$budgetUnspentTotal += $budgetUnspentMinor;
			$budgetOverspentTotal += $budgetOverspentMinor;
			$savingsTransferredMinor = (int)($figures['savingsTransferredMinor'] ?? 0);
			$plannedLedger = $this->aggregatePlannedLedger($workspace, $rows);
			$incomeTargetMinor = $this->sumPlannedMapByDirection(
				$plannedMap,
				$workspaceCategories,
				$uncatIds,
				$savingsCategoryIds,
				CategoryService::TYPE_INCOME,
			);
			$plannedLedgerIncomeTotal += $plannedLedger['incomeMinor'];
			$plannedLedgerExpenseTotal += $plannedLedger['expenseMinor'];
			$plannedLedgerEntryTotal += $plannedLedger['entryCount'];
			$incomeTargetTotal += $incomeTargetMinor;
			$monthSavings = $this->yearlySavingsMonthContributions(
				$savingsTargetMinor,
				$savingsTransferredMinor,
				$figures['totalIncomeMinor'],
				$figures['totalExpenseMinor'],
				$tracksSavingsTransfers,
			);
			$savingsAchievedTotal += $monthSavings['achievedMinor'];
			$savingsTowardTargetTotal += $monthSavings['towardTargetMinor'];
			$months[] = [
				'yearMonth' => $ym,
				'income' => $this->money->envelope($figures['totalIncomeMinor'], $workspace['currencyCode']),
				'expense' => $this->money->envelope($figures['totalExpenseMinor'], $workspace['currencyCode']),
				'netResult' => $this->money->envelope($figures['netResultMinor'], $workspace['currencyCode']),
				'hasSpecialTransactions' => $this->hasSpecialTransactions($figures),
				'withSpecials' => $this->buildWithSpecialsEnvelope($workspace, $figures, $savingsTargetMinor),
				'savingsTarget' => $this->money->envelope($savingsTargetMinor, $workspace['currencyCode']),
				'savingsAchieved' => $this->money->envelope($monthSavings['achievedMinor'], $workspace['currencyCode']),
				'availableAfterSavings' => $this->money->envelope($availableAfterSavingsMinor, $workspace['currencyCode']),
				'budget' => [
					'plannedTotal' => $this->money->envelope($plannedTotalMinor, $workspace['currencyCode']),
					'actualTotal' => $this->money->envelope($budgetActualMinor, $workspace['currencyCode']),
					'saldo' => $this->money->envelope($budgetRemainingMinor, $workspace['currencyCode']),
					'unspent' => $this->money->envelope($budgetUnspentMinor, $workspace['currencyCode']),
					'overspent' => $this->money->envelope($budgetOverspentMinor, $workspace['currencyCode']),
				],
				'overBudget' => $overBudget,
				'isClosed' => $this->loadSnapshot($workspaceId, $ym) !== null,
				'planned' => [
					'ledger' => [
						'income' => $this->money->envelope($plannedLedger['incomeMinor'], $workspace['currencyCode']),
						'expense' => $this->money->envelope($plannedLedger['expenseMinor'], $workspace['currencyCode']),
						'netResult' => $this->money->envelope($plannedLedger['netResultMinor'], $workspace['currencyCode']),
						'entryCount' => $plannedLedger['entryCount'],
					],
					'incomeTarget' => $this->money->envelope($incomeTargetMinor, $workspace['currencyCode']),
				],
			];
		}
		$achievementRatio = $savingsTargetTotal > 0 ? min(1.0, $savingsTowardTargetTotal / $savingsTargetTotal) : null;
		$yearFigures = [
			'totalIncomeMinor' => $totalIncome,
			'totalExpenseMinor' => $totalExpense,
			'netResultMinor' => $totalIncome - $totalExpense,
			'ledgerIncomeMinor' => $totalLedgerIncome,
			'ledgerExpenseMinor' => $totalLedgerExpense,
			'specialIncomeMinor' => $specialIncomeTotal,
			'specialExpenseMinor' => $specialExpenseTotal,
		];
		return [
			'workspace' => $workspace,
			'year' => $year,
			'totals' => [
				'income' => $this->money->envelope($totalIncome, $workspace['currencyCode']),
				'expense' => $this->money->envelope($totalExpense, $workspace['currencyCode']),
				'netResult' => $this->money->envelope($totalIncome - $totalExpense, $workspace['currencyCode']),
				'hasSpecialTransactions' => $this->hasSpecialTransactions($yearFigures),
				'withSpecials' => $this->buildWithSpecialsEnvelope($workspace, $yearFigures, $savingsTargetTotal),
				'specialIncome' => $this->money->envelope($specialIncomeTotal, $workspace['currencyCode']),
				'specialExpense' => $this->money->envelope($specialExpenseTotal, $workspace['currencyCode']),
				'savingsTarget' => $this->money->envelope($savingsTargetTotal, $workspace['currencyCode']),
				'savingsAchieved' => $this->money->envelope($savingsAchievedTotal, $workspace['currencyCode']),
				'savingsAchievementRatio' => $achievementRatio,
				'budgetPlanned' => $this->money->envelope($budgetPlannedTotal, $workspace['currencyCode']),
				'budgetActual' => $this->money->envelope($budgetActualTotal, $workspace['currencyCode']),
				'budgetSaldo' => $this->money->envelope($budgetPlannedTotal - $budgetActualTotal, $workspace['currencyCode']),
				'budgetUnspent' => $this->money->envelope($budgetUnspentTotal, $workspace['currencyCode']),
				'budgetOverspent' => $this->money->envelope($budgetOverspentTotal, $workspace['currencyCode']),
				'overBudgetMonths' => $overBudgetMonths,
				'planned' => [
					'ledger' => [
						'income' => $this->money->envelope($plannedLedgerIncomeTotal, $workspace['currencyCode']),
						'expense' => $this->money->envelope($plannedLedgerExpenseTotal, $workspace['currencyCode']),
						'netResult' => $this->money->envelope($plannedLedgerIncomeTotal - $plannedLedgerExpenseTotal, $workspace['currencyCode']),
						'entryCount' => $plannedLedgerEntryTotal,
					],
					'incomeTarget' => $this->money->envelope($incomeTargetTotal, $workspace['currencyCode']),
				],
			],
			'months' => $months,
		];
	}

	/**
	 * Household year-over-year category comparison (spec: yearly-category-compare).
	 *
	 * Two indexed range scans total (one per year) — never a per-month loop.
	 * Amount semantics are identical to {@see categoryConsumption()}: planned and
	 * soft-deleted rows excluded, tax-basis resolution applied, internal
	 * uncategorized buckets excluded, specials reported in a separate field so
	 * the client's includeSpecials view toggle works without a refetch.
	 *
	 * @return array<string, mixed>
	 */
	public function yearlyCategoryCompare(int $workspaceId, string $userId, int $year, int $compareYear): array
	{
		$workspace = $this->workspaces->getForUser($workspaceId, $userId);
		if ($workspace['type'] !== WorkspaceService::TYPE_HOUSEHOLD) {
			throw new WorkspaceTypeMismatchException('household', $workspace['type'], 'yearly_category_compare');
		}
		foreach ([$year, $compareYear] as $y) {
			if ($y < 1900 || $y > 9999) {
				throw new \InvalidArgumentException('year is out of range.');
			}
		}
		if ($year === $compareYear) {
			throw new \InvalidArgumentException('year and compareYear must differ.');
		}

		$uncatIds = $this->categories->internalUncategorizedCategoryIds($workspaceId);
		$meta = $this->workspaceCategoryMeta($workspaceId);
		$savingsIds = $this->savingsTransferCategoryIds($meta);
		$currency = $workspace['currencyCode'];

		$perYear = [];
		foreach ([$year, $compareYear] as $y) {
			$rows = $this->loadTransactionsForRange(
				$workspaceId,
				new \DateTimeImmutable(sprintf('%04d-01-01', $y)),
				new \DateTimeImmutable(sprintf('%04d-12-31', $y)),
			);
			$perYear[$y] = $this->aggregateYearByCategory($workspace, $rows, $uncatIds);
		}
		$planned = $this->plannedByCategoryForYears($workspaceId, [$year, $compareYear]);

		// Union: active categories ∪ activity in either year ∪ planned budget in either year.
		$catIds = [];
		foreach ($meta as $cid => $m) {
			if (!in_array($cid, $uncatIds, true) && ($m['isActive'] ?? false)) {
				$catIds[$cid] = true;
			}
		}
		foreach ([$perYear[$year], $perYear[$compareYear], $planned[$year] ?? [], $planned[$compareYear] ?? []] as $set) {
			foreach ($set as $cid => $_) {
				if (!in_array($cid, $uncatIds, true)) {
					$catIds[$cid] = true;
				}
			}
		}

		$categories = [];
		foreach (array_keys($catIds) as $cid) {
			$cid = (int)$cid;
			$m = $meta[$cid] ?? null;
			$a = $perYear[$year][$cid] ?? ['actual' => 0, 'specials' => 0, 'count' => 0, 'months' => []];
			$b = $perYear[$compareYear][$cid] ?? ['actual' => 0, 'specials' => 0, 'count' => 0, 'months' => []];
			$deltaMinor = $a['actual'] - $b['actual'];
			$percent = $b['actual'] === 0 ? null : round($deltaMinor / abs($b['actual']) * 100, 1);
			$kind = $b['actual'] === 0
				? ($a['actual'] !== 0 ? 'new' : 'flat')
				: ($a['actual'] === 0 ? 'removed' : ($deltaMinor > 0 ? 'up' : ($deltaMinor < 0 ? 'down' : 'flat')));
			$months = [];
			for ($mo = 1; $mo <= 12; $mo++) {
				$am = $a['months'][$mo] ?? ['actual' => 0, 'specials' => 0];
				$bm = $b['months'][$mo] ?? ['actual' => 0, 'specials' => 0];
				$months[] = [
					'month' => $mo,
					'year' => ['actual' => $this->money->envelope($am['actual'], $currency), 'specials' => $this->money->envelope($am['specials'], $currency)],
					'compareYear' => ['actual' => $this->money->envelope($bm['actual'], $currency), 'specials' => $this->money->envelope($bm['specials'], $currency)],
					'delta' => $this->money->envelope($am['actual'] - $bm['actual'], $currency),
				];
			}
			$categories[] = [
				'categoryId' => $cid,
				'name' => $m !== null ? (string)$m['name'] : ('#' . $cid),
				'direction' => $m !== null ? (string)$m['type'] : '',
				'isActive' => $m !== null ? (bool)$m['isActive'] : false,
				'isSavingsTransfer' => in_array($cid, $savingsIds, true),
				'year' => [
					'actual' => $this->money->envelope($a['actual'], $currency),
					'specials' => $this->money->envelope($a['specials'], $currency),
					'planned' => $this->money->envelope((int)($planned[$year][$cid] ?? 0), $currency),
					'entryCount' => $a['count'],
				],
				'compareYear' => [
					'actual' => $this->money->envelope($b['actual'], $currency),
					'specials' => $this->money->envelope($b['specials'], $currency),
					'planned' => $this->money->envelope((int)($planned[$compareYear][$cid] ?? 0), $currency),
					'entryCount' => $b['count'],
				],
				'delta' => [
					'absolute' => $this->money->envelope($deltaMinor, $currency),
					'percent' => $percent,
					'kind' => $kind,
				],
				'months' => $months,
			];
		}
		usort($categories, static function (array $x, array $y): int {
			$d = strcmp((string)$x['direction'], (string)$y['direction']);
			return $d !== 0 ? $d : strcmp((string)$x['name'], (string)$y['name']);
		});

		// Direction-level rollups for the section header rows.
		$totals = [];
		foreach ($categories as $row) {
			$dir = $row['direction'] !== '' ? $row['direction'] : 'expense';
			foreach (['year', 'compareYear'] as $k) {
				$totals[$dir][$k]['actual'] = ($totals[$dir][$k]['actual'] ?? 0) + $row[$k]['actual']['minor'];
				$totals[$dir][$k]['specials'] = ($totals[$dir][$k]['specials'] ?? 0) + $row[$k]['specials']['minor'];
			}
		}
		foreach ($totals as $dir => &$t) {
			foreach (['year', 'compareYear'] as $k) {
				$t[$k]['actual'] = $this->money->envelope($t[$k]['actual'], $currency);
				$t[$k]['specials'] = $this->money->envelope($t[$k]['specials'], $currency);
			}
		}
		unset($t);

		return [
			'workspace' => $workspace,
			'year' => $year,
			'compareYear' => $compareYear,
			'categories' => $categories,
			'totals' => $totals,
		];
	}

	/**
	 * Per-category, per-month actual+special sums for one year. One caller range
	 * scan; identical exclusion/basis rules to {@see categoryConsumption()}.
	 *
	 * @return array<int, array{actual:int, specials:int, count:int, months:array<int, array{actual:int, specials:int}>}>
	 */
	private function aggregateYearByCategory(array $workspace, array $rows, array $uncatIds): array
	{
		$out = [];
		$basis = $workspace['taxBudgetBasis'] ?? 'gross';
		$taxModeEnabled = (bool)($workspace['taxModeEnabled'] ?? false);
		foreach ($rows as $row) {
			if (!empty($row['is_planned'])) {
				continue;
			}
			$cid = (int)$row['category_id'];
			if (in_array($cid, $uncatIds, true)) {
				continue;
			}
			$amount = (int)$row['amount_minor'];
			if ($taxModeEnabled && (string)$row['entry_amount_basis'] !== TransactionService::BASIS_SIMPLE) {
				if ($basis === 'net' && $row['net_amount_minor'] !== null) {
					$amount = (int)$row['net_amount_minor'];
				} elseif ($basis === 'gross' && $row['gross_amount_minor'] !== null) {
					$amount = (int)$row['gross_amount_minor'];
				}
			}
			$mo = (int)substr((string)$row['booking_date'], 5, 2);
			$bucket = &$out[$cid];
			$bucket ??= ['actual' => 0, 'specials' => 0, 'count' => 0, 'months' => []];
			$bucket['months'][$mo] ??= ['actual' => 0, 'specials' => 0];
			$special = (bool)$row['is_special'];
			if ($special) {
				$bucket['specials'] += $amount;
				$bucket['months'][$mo]['specials'] = ($bucket['months'][$mo]['specials'] ?? 0) + $amount;
			} else {
				$bucket['actual'] += $amount;
				$bucket['months'][$mo]['actual'] = ($bucket['months'][$mo]['actual'] ?? 0) + $amount;
			}
			$bucket['count']++;
		}
		return $out;
	}

	/**
	 * Planned budget per category per year — one grouped query for all years,
	 * not 12 plannedMapForMonth calls (NN-04 of the spec).
	 *
	 * @param list<int> $years
	 * @return array<int, array<int, int>> year => categoryId => plannedMinor
	 */
	private function plannedByCategoryForYears(int $workspaceId, array $years): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('category_id', 'year_month')
			->selectAlias($qb->createFunction('SUM(planned_minor)'), 'planned_sum')
			->from('bc_budgets')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('category_id'))
			->groupBy('category_id', 'year_month');
		$result = $qb->executeQuery();
		$out = array_fill_keys($years, []);
		while ($row = $result->fetch()) {
			$y = (int)substr((string)$row['year_month'], 0, 4);
			if (!isset($out[$y])) {
				continue;
			}
			$cid = (int)$row['category_id'];
			$out[$y][$cid] = ($out[$y][$cid] ?? 0) + (int)$row['planned_sum'];
		}
		$result->closeCursor();
		return $out;
	}

	/**
	 * Household Start-dashboard span (calendar year or all-time).
	 * Returns the same envelope shape `budgetChipsFromSummary` expects from monthly home.
	 *
	 * @return array<string, mixed>
	 */
	public function householdSpan(int $workspaceId, string $userId, string $fromYearMonth, string $toYearMonth, bool $includeMonthlyPlans): array
	{
		$workspace = $this->workspaces->getForUser($workspaceId, $userId);
		if ($workspace['type'] !== WorkspaceService::TYPE_HOUSEHOLD) {
			throw new WorkspaceTypeMismatchException('household', $workspace['type'], 'household_span');
		}
		$fromYm = $this->validateYearMonth($fromYearMonth);
		$toYm = $this->validateYearMonth($toYearMonth);
		if ($fromYm > $toYm) {
			throw new \InvalidArgumentException('fromYearMonth must be on or before toYearMonth.');
		}
		[$start] = $this->monthBounds($fromYm);
		[, $end] = $this->monthBounds($toYm);
		$uncatIds = $this->categories->internalUncategorizedCategoryIds($workspaceId);
		$workspaceCategories = $this->workspaceCategoryMeta($workspaceId);
		$savingsCategoryIds = $this->savingsTransferCategoryIds($workspaceCategories);
		$rows = $this->loadTransactionsForRange($workspaceId, $start, $end);
		$figures = $this->aggregateMonth($workspace, $rows, $uncatIds, $savingsCategoryIds);

		$byMonth = [];
		foreach ($rows as $row) {
			$booking = (string)($row['booking_date'] ?? '');
			if (strlen($booking) < 7) {
				continue;
			}
			$ym = substr($booking, 0, 7);
			$byMonth[$ym][] = $row;
		}

		$plannedMap = [];
		$savingsTargetTotal = 0;
		if ($includeMonthlyPlans) {
			$cursor = $fromYm;
			while ($cursor <= $toYm) {
				$monthPlanned = $this->budgets->plannedMapForMonth($workspaceId, $cursor);
				foreach ($monthPlanned as $cid => $amt) {
					$cid = (int)$cid;
					$plannedMap[$cid] = ($plannedMap[$cid] ?? 0) + (int)$amt;
				}
				$monthRows = $byMonth[$cursor] ?? [];
				$monthFigures = $this->aggregateMonth($workspace, $monthRows, $uncatIds, $savingsCategoryIds);
				$savingsRow = $this->savings->load($workspaceId, $userId, $cursor, $workspace['currencyCode']);
				$savingsTargetTotal += $this->savings->computeTargetValue($savingsRow, $monthFigures['totalIncomeMinor']);
				$next = \DateTimeImmutable::createFromFormat('Y-m-d', $cursor . '-01');
				if ($next === false) {
					break;
				}
				$cursor = $next->modify('first day of next month')->format('Y-m');
			}
		}

		$consumption = $this->categoryConsumption($workspace, $rows, $plannedMap, $uncatIds, $savingsCategoryIds);
		$plannedTotalMinor = 0;
		foreach ($plannedMap as $cid => $plannedAmt) {
			$cid = (int)$cid;
			if ($cid <= 0 || in_array($cid, $uncatIds, true)) {
				continue;
			}
			if (in_array($cid, $savingsCategoryIds, true)) {
				continue;
			}
			if (($workspaceCategories[$cid]['type'] ?? '') !== CategoryService::TYPE_EXPENSE) {
				continue;
			}
			$plannedTotalMinor += (int)$plannedAmt;
		}
		$figures['plannedTotalMinor'] = $plannedTotalMinor;
		$availableAfterSavingsMinor = $figures['totalIncomeMinor'] - $figures['totalExpenseMinor'] - $savingsTargetTotal;

		return [
			'workspace' => $workspace,
			'yearMonth' => $fromYm === $toYm ? $fromYm : null,
			'fromYearMonth' => $fromYm,
			'toYearMonth' => $toYm,
			'isClosed' => false,
			'totals' => [
				'income' => $this->money->envelope($figures['totalIncomeMinor'], $workspace['currencyCode']),
				'expense' => $this->money->envelope($figures['totalExpenseMinor'], $workspace['currencyCode']),
				'netResult' => $this->money->envelope($figures['netResultMinor'], $workspace['currencyCode']),
				'availableAfterSavings' => $this->money->envelope($availableAfterSavingsMinor, $workspace['currencyCode']),
			],
			'budget' => [
				'plannedTotal' => $this->money->envelope($plannedTotalMinor, $workspace['currencyCode']),
				'actualTotal' => $this->money->envelope($figures['budgetedActualMinor'], $workspace['currencyCode']),
				'remaining' => $this->money->envelope($plannedTotalMinor - $figures['budgetedActualMinor'], $workspace['currencyCode']),
				'byCategory' => array_values(array_map(fn ($row) => [
					'categoryId' => $row['categoryId'],
					'name' => $row['name'],
					'direction' => $row['direction'],
					'isSavingsTransfer' => (bool)($row['isSavingsTransfer'] ?? false),
					'hasBudget' => $includeMonthlyPlans && $row['plannedMinor'] !== null && (int)$row['plannedMinor'] > 0,
					'planned' => ($includeMonthlyPlans && $row['plannedMinor'] !== null)
						? $this->money->envelope($row['plannedMinor'], $workspace['currencyCode'])
						: null,
					'actual' => $this->money->envelope($row['actualMinor'], $workspace['currencyCode']),
					'remaining' => ($includeMonthlyPlans && $row['plannedMinor'] !== null)
						? $this->money->envelope($row['plannedMinor'] - $row['actualMinor'], $workspace['currencyCode'])
						: null,
				], $consumption)),
			],
			'warnings' => [],
		];
	}

	/**
	 * Aggregate a list of transaction rows into the canonical figures bag used
	 * by every monthly/period summary.
	 *
	 * @param list<int> $uncategorizedCategoryIds expense categories excluded from budget consumption (§9)
	 * @return array{
	 *     totalIncomeMinor:int,
	 *     totalExpenseMinor:int,
	 *     netResultMinor:int,
	 *     ledgerIncomeMinor:int,
	 *     ledgerExpenseMinor:int,
	 *     specialIncomeMinor:int,
	 *     specialExpenseMinor:int,
	 *     largestSpecialMinor:int,
	 *     largestSpecialTitle:string,
	 *     budgetedActualMinor:int,
	 *     plannedTotalMinor:int,
	 *     totalNetMinor:int,
	 *     totalVatMinor:int,
	 *     totalGrossMinor:int,
	 *     specials:list<array<string,mixed>>
	 * }
	 */
	/**
	 * Sum placeholder ledger rows (`is_planned`) for forecast tiles. These never
	 * feed actual cash flow, budget actuals, or monthly-close evidence.
	 *
	 * @return array{incomeMinor:int, expenseMinor:int, netResultMinor:int, entryCount:int}
	 */
	private function aggregatePlannedLedger(array $workspace, array $rows): array
	{
		$excludeSpecials = $this->excludeSpecialsFromPlanningTotals($workspace);
		$income = 0;
		$expense = 0;
		$count = 0;
		foreach ($rows as $row) {
			if (empty($row['is_planned'])) {
				continue;
			}
			if ($excludeSpecials && (bool)$row['is_special']) {
				continue;
			}
			$amountMinor = (int)$row['amount_minor'];
			$count++;
			if ((string)$row['direction'] === TransactionService::DIRECTION_INCOME) {
				$income += $amountMinor;
			} else {
				$expense += $amountMinor;
			}
		}
		return [
			'incomeMinor' => $income,
			'expenseMinor' => $expense,
			'netResultMinor' => $income - $expense,
			'entryCount' => $count,
		];
	}

	/**
	 * @param array<int,int> $plannedMap
	 * @param array<int,array{name:string,type:string,isActive:bool,isSavingsTransfer?:bool}> $workspaceCategories
	 * @param list<int> $uncategorizedCategoryIds
	 * @param list<int> $savingsCategoryIds
	 */
	private function sumPlannedMapByDirection(
		array $plannedMap,
		array $workspaceCategories,
		array $uncategorizedCategoryIds,
		array $savingsCategoryIds,
		string $direction,
	): int {
		$total = 0;
		foreach ($plannedMap as $cid => $plannedAmt) {
			$cid = (int)$cid;
			if ($cid <= 0 || in_array($cid, $uncategorizedCategoryIds, true)) {
				continue;
			}
			if (in_array($cid, $savingsCategoryIds, true)) {
				continue;
			}
			if (($workspaceCategories[$cid]['type'] ?? '') !== $direction) {
				continue;
			}
			$total += max(0, (int)$plannedAmt);
		}
		return $total;
	}

	private function aggregateMonth(array $workspace, array $rows, array $uncategorizedCategoryIds = [], array $savingsCategoryIds = []): array
	{
		$uncategorizedCategoryIds = array_values(array_unique(array_map(static fn (int $id): int => $id, $uncategorizedCategoryIds)));
		$savingsCategoryIds = array_values(array_unique(array_map(static fn (int $id): int => $id, $savingsCategoryIds)));
		$savingsSet = array_fill_keys($savingsCategoryIds, true);
		$excludeSpecials = $this->excludeSpecialsFromPlanningTotals($workspace);
		$totalIncome = 0;
		$totalExpense = 0;
		$ledgerIncome = 0;
		$ledgerExpense = 0;
		$specialIncome = 0;
		$specialExpense = 0;
		$largestSpecialMinor = 0;
		$largestSpecialTitle = '';
		$budgetedActual = 0;
		$savingsTransferred = 0;
		$totalNet = 0;
		$totalVat = 0;
		$totalGross = 0;
		$ledgerNet = 0;
		$ledgerVat = 0;
		$ledgerGross = 0;
		$specials = [];
		$basis = $workspace['taxBudgetBasis'] ?? 'gross';
		$taxModeEnabled = (bool)($workspace['taxModeEnabled'] ?? false);

		foreach ($rows as $row) {
			if (!empty($row['is_planned'])) {
				// Planned placeholders live on the ledger for visibility but must not
				// inflate income, expense, budget actuals, or close evidence.
				continue;
			}
			$isSpecial = (bool)$row['is_special'];
			$countsForPlanning = !$excludeSpecials || !$isSpecial;
			$amountMinor = (int)$row['amount_minor'];
			$amountForBudget = $amountMinor;
			if ($taxModeEnabled && (string)$row['entry_amount_basis'] !== TransactionService::BASIS_SIMPLE) {
				if ($basis === 'net' && $row['net_amount_minor'] !== null) {
					$amountForBudget = (int)$row['net_amount_minor'];
				} elseif ($basis === 'gross' && $row['gross_amount_minor'] !== null) {
					$amountForBudget = (int)$row['gross_amount_minor'];
				}
				$rowNet = (int)($row['net_amount_minor'] ?? $amountMinor);
				$rowVat = (int)($row['vat_amount_minor'] ?? 0);
				$rowGross = (int)($row['gross_amount_minor'] ?? $amountMinor);
				$ledgerNet += $rowNet;
				$ledgerVat += $rowVat;
				$ledgerGross += $rowGross;
				if ($countsForPlanning) {
					$totalNet += $rowNet;
					$totalVat += $rowVat;
					$totalGross += $rowGross;
				}
			} else {
				$ledgerNet += $amountMinor;
				$ledgerGross += $amountMinor;
				if ($countsForPlanning) {
					$totalNet += $amountMinor;
					$totalGross += $amountMinor;
				}
			}
			if ((string)$row['direction'] === TransactionService::DIRECTION_INCOME) {
				$ledgerIncome += $amountMinor;
				if ($countsForPlanning) {
					$totalIncome += $amountMinor;
				}
				if ($isSpecial) {
					$specialIncome += $amountMinor;
				}
			} else {
				$ledgerExpense += $amountMinor;
				if ($countsForPlanning) {
					$totalExpense += $amountMinor;
				}
				if ($isSpecial) {
					$specialExpense += $amountMinor;
				}
				if ($countsForPlanning) {
					$cid = (int)$row['category_id'];
					if (isset($savingsSet[$cid])) {
						$savingsTransferred += $amountForBudget;
					} elseif (!in_array($cid, $uncategorizedCategoryIds, true)) {
						$budgetedActual += $amountForBudget;
					}
				}
			}
			if ($isSpecial) {
				if (
					(string)$row['direction'] === TransactionService::DIRECTION_EXPENSE
					&& $amountMinor > $largestSpecialMinor
				) {
					$largestSpecialMinor = $amountMinor;
					$largestSpecialTitle = (string)$row['title'];
				}
				$specials[] = [
					'id' => (int)$row['id'],
					'title' => (string)$row['title'],
					'date' => (string)$row['booking_date'],
					'amountMinor' => $amountMinor,
					'direction' => (string)$row['direction'],
				];
			}
		}
		return [
			'totalIncomeMinor' => $totalIncome,
			'totalExpenseMinor' => $totalExpense,
			'netResultMinor' => $totalIncome - $totalExpense,
			'ledgerIncomeMinor' => $ledgerIncome,
			'ledgerExpenseMinor' => $ledgerExpense,
			'ledgerNetResultMinor' => $ledgerIncome - $ledgerExpense,
			'specialIncomeMinor' => $specialIncome,
			'specialExpenseMinor' => $specialExpense,
			'largestSpecialMinor' => $largestSpecialMinor,
			'largestSpecialTitle' => $largestSpecialTitle,
			'budgetedActualMinor' => $budgetedActual,
			'savingsTransferredMinor' => $savingsTransferred,
			'plannedTotalMinor' => 0, // filled by category consumption helper
			'totalNetMinor' => $taxModeEnabled ? $totalNet : 0,
			'totalVatMinor' => $taxModeEnabled ? $totalVat : 0,
			'totalGrossMinor' => $taxModeEnabled ? $totalGross : 0,
			'ledgerNetMinor' => $taxModeEnabled ? $ledgerNet : 0,
			'ledgerVatMinor' => $taxModeEnabled ? $ledgerVat : 0,
			'ledgerGrossMinor' => $taxModeEnabled ? $ledgerGross : 0,
			'specials' => $specials,
		];
	}

	/**
	 * @param list<int> $uncategorizedCategoryIds excluded from planned-vs-actual rows (§9)
	 * @return list<array{categoryId:int, name:string, direction:string, plannedMinor:?int, actualMinor:int}>
	 */
	private function categoryConsumption(array $workspace, array $rows, array $plannedMap, array $uncategorizedCategoryIds = [], array $savingsCategoryIds = []): array
	{
		$savingsSet = array_fill_keys($savingsCategoryIds, true);
		$excludeSpecials = $this->excludeSpecialsFromPlanningTotals($workspace);
		// Build a category id set from active categories, planned budgets, and
		// rows with actual activity so the monthly table stays complete.
		$categoryIds = [];
		$workspaceCategories = $this->workspaceCategoryMeta((int)$workspace['id']);
		foreach ($workspaceCategories as $cid => $metaRow) {
			if (in_array($cid, $uncategorizedCategoryIds, true)) {
				continue;
			}
			if ((bool)($metaRow['isActive'] ?? false)) {
				$categoryIds[$cid] = true;
			}
		}
		foreach ($rows as $row) {
			$cid = (int)$row['category_id'];
			if (in_array($cid, $uncategorizedCategoryIds, true)) {
				continue;
			}
			$categoryIds[$cid] = true;
		}
		foreach ($plannedMap as $cid => $_) {
			$cid = (int)$cid;
			if ($cid > 0 && !in_array($cid, $uncategorizedCategoryIds, true)) {
				$categoryIds[$cid] = true;
			}
		}
		$meta = $this->categoryMetaById(array_keys($categoryIds), (int)$workspace['id']);

		// Compute actual per category. The monthly "category consumption" table is
		// now a full category activity table, so both income and expense rows are
		// aggregated. The warnings engine still only evaluates rows with a positive
		// planned amount, so income-only rows with no budget do not trigger alerts.
		$actuals = [];
		$basis = $workspace['taxBudgetBasis'] ?? 'gross';
		$taxModeEnabled = (bool)($workspace['taxModeEnabled'] ?? false);
		foreach ($rows as $row) {
			if (!empty($row['is_planned'])) {
				continue;
			}
			if ($excludeSpecials && (bool)$row['is_special']) {
				continue;
			}
			$cid = (int)$row['category_id'];
			if (in_array($cid, $uncategorizedCategoryIds, true)) {
				continue;
			}
			$amount = (int)$row['amount_minor'];
			if ($taxModeEnabled && (string)$row['entry_amount_basis'] !== TransactionService::BASIS_SIMPLE) {
				if ($basis === 'net' && $row['net_amount_minor'] !== null) {
					$amount = (int)$row['net_amount_minor'];
				} elseif ($basis === 'gross' && $row['gross_amount_minor'] !== null) {
					$amount = (int)$row['gross_amount_minor'];
				}
			}
			$actuals[$cid] = ($actuals[$cid] ?? 0) + $amount;
		}

		$out = [];
		foreach ($categoryIds as $cid => $_) {
			if ($cid <= 0) {
				continue;
			}
			$plannedRaw = array_key_exists($cid, $plannedMap) ? (int)$plannedMap[$cid] : null;
			$category = $meta[$cid] ?? null;
			$direction = is_array($category) ? (string)($category['type'] ?? '') : '';
			$out[] = [
				'categoryId' => $cid,
				'name' => is_array($category) ? (string)($category['name'] ?? ('#' . $cid)) : ('#' . $cid),
				'direction' => $direction,
				'isSavingsTransfer' => isset($savingsSet[$cid]),
				'plannedMinor' => $plannedRaw,
				'actualMinor' => (int)($actuals[$cid] ?? 0),
			];
		}
		usort($out, static function (array $a, array $b): int {
			return strcmp($a['name'], $b['name']);
		});
		return $out;
	}

	/**
	 * @param list<int> $ids
	 * @return array<int,array{name:string,type:string,isActive:bool}>
	 */
	private function categoryMetaById(array $ids, int $workspaceId): array
	{
		if ($ids === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'name', 'type', 'is_active')
			->from('bc_categories')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->in('id', $qb->createNamedParameter($ids, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
		$result = $qb->executeQuery();
		$out = [];
		while ($row = $result->fetch()) {
			$out[(int)$row['id']] = [
				'name' => (string)$row['name'],
				'type' => (string)$row['type'],
				'isActive' => (bool)$row['is_active'],
			];
		}
		$result->closeCursor();
		return $out;
	}

	/**
	 * @return array<int,array{name:string,type:string,isActive:bool}>
	 */
	public function workspaceCategoryMeta(int $workspaceId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'name', 'type', 'is_active', 'is_savings_transfer')
			->from('bc_categories')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)));
		$result = $qb->executeQuery();
		$out = [];
		while ($row = $result->fetch()) {
			$out[(int)$row['id']] = [
				'name' => (string)$row['name'],
				'type' => (string)$row['type'],
				'isActive' => (bool)$row['is_active'],
				'isSavingsTransfer' => (bool)($row['is_savings_transfer'] ?? false),
			];
		}
		$result->closeCursor();
		return $out;
	}

	/**
	 * @param array<int,array{name:string,type:string,isActive:bool,isSavingsTransfer?:bool}> $workspaceCategories
	 * @return list<int>
	 */
	public function savingsTransferCategoryIds(array $workspaceCategories): array
	{
		$ids = [];
		foreach ($workspaceCategories as $cid => $meta) {
			if (!empty($meta['isSavingsTransfer'])) {
				$ids[] = (int)$cid;
			}
		}
		sort($ids);

		return $ids;
	}

	/**
	 * Activity counters for the monthly planner. Actual booking counts exclude
	 * planned placeholders so they align with cash-flow tiles above.
	 *
	 * @return array{
	 *     count:int,
	 *     incomeCount:int,
	 *     expenseCount:int,
	 *     specialCount:int,
	 *     plannedCount:int,
	 *     ledgerCount:int,
	 *     firstDate:?string,
	 *     lastDate:?string
	 * }
	 */
	private function monthlyActivity(array $rows): array
	{
		$incomeCount = 0;
		$expenseCount = 0;
		$specialCount = 0;
		$plannedCount = 0;
		$firstDate = null;
		$lastDate = null;
		foreach ($rows as $row) {
			$date = (string)$row['booking_date'];
			if ($firstDate === null || strcmp($date, $firstDate) < 0) {
				$firstDate = $date;
			}
			if ($lastDate === null || strcmp($date, $lastDate) > 0) {
				$lastDate = $date;
			}
			if (!empty($row['is_planned'])) {
				$plannedCount++;
				continue;
			}
			if ((string)$row['direction'] === TransactionService::DIRECTION_INCOME) {
				$incomeCount++;
			} else {
				$expenseCount++;
			}
			if ((bool)$row['is_special']) {
				$specialCount++;
			}
		}
		$actualCount = $incomeCount + $expenseCount;
		return [
			'count' => $actualCount,
			'incomeCount' => $incomeCount,
			'expenseCount' => $expenseCount,
			'specialCount' => $specialCount,
			'plannedCount' => $plannedCount,
			'ledgerCount' => $actualCount + $plannedCount,
			'firstDate' => $firstDate,
			'lastDate' => $lastDate,
		];
	}

	/**
	 * @return list<array{id:int,date:string,title:string,direction:string,isSpecial:bool,amount:array{minor:int,currency:string,decimals:int}}|mixed>
	 */
	private function monthlyTransactions(array $rows, string $currencyCode): array
	{
		usort($rows, static function (array $a, array $b): int {
			$cmp = strcmp((string)$b['booking_date'], (string)$a['booking_date']);
			if ($cmp !== 0) {
				return $cmp;
			}
			return ((int)$b['id']) <=> ((int)$a['id']);
		});
		$out = [];
		foreach ($rows as $row) {
			$out[] = [
				'id' => (int)$row['id'],
				'date' => (string)$row['booking_date'],
				'title' => (string)$row['title'],
				'direction' => (string)$row['direction'],
				'isSpecial' => (bool)$row['is_special'],
				'isPlanned' => (bool)($row['is_planned'] ?? false),
				'amount' => $this->money->envelope((int)$row['amount_minor'], $currencyCode),
			];
		}
		return $out;
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	public function loadTransactionsForRange(int $workspaceId, \DateTimeImmutable $start, \DateTimeImmutable $end): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from('bc_transactions')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->isNull('deleted_at'))
			->andWhere($qb->expr()->gte('booking_date', $qb->createNamedParameter($start->format('Y-m-d'))))
			->andWhere($qb->expr()->lte('booking_date', $qb->createNamedParameter($end->format('Y-m-d'))));
		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = $row;
		}
		$result->closeCursor();
		return $rows;
	}

	private function loadSnapshot(int $workspaceId, string $yearMonth): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from('bc_monthly_snapshots')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('year_month', $qb->createNamedParameter($yearMonth)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			return null;
		}
		return [
			'id' => (int)$row['id'],
			'workspaceId' => (int)$row['workspace_id'],
			'yearMonth' => (string)$row['year_month'],
			'calcHash' => (string)$row['calc_hash'],
			'generatedBy' => (string)$row['generated_by'],
			'generatedAt' => (string)$row['generated_at'],
		];
	}

	/**
	 * @return array{0:\DateTimeImmutable, 1:\DateTimeImmutable}
	 */
	public function monthBounds(string $yearMonth): array
	{
		$start = new \DateTimeImmutable($yearMonth . '-01');
		$end = $start->modify('last day of this month');
		return [$start, $end];
	}

	public function validateYearMonth(string $value): string
	{
		$value = trim($value);
		if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value)) {
			throw new \InvalidArgumentException('yearMonth must be in YYYY-MM format with a valid month.');
		}
		return $value;
	}

	public function excludeSpecialsFromPlanningTotals(array $workspace): bool
	{
		// Household workspaces can opt-in to including one-off "special" transactions
		// in planning totals (and therefore in the monthly category consumption table).
		// For projects we always include specials (no per-user toggle exists).
		if (($workspace['type'] ?? '') !== WorkspaceService::TYPE_HOUSEHOLD) {
			return false;
		}
		return !(bool)($workspace['includeSpecialsInTotals'] ?? false);
	}

	/**
	 * Yearly savings tiles use two distinct figures:
	 *  - achievedMinor: actual money set aside (savings-transfer categories, or income surplus)
	 *  - towardTargetMinor: capped per month for the achievement ratio vs the yearly target
	 *
	 * @return array{achievedMinor:int, towardTargetMinor:int}
	 */
	private function yearlySavingsMonthContributions(
		int $savingsTargetMinor,
		int $savingsTransferredMinor,
		int $totalIncomeMinor,
		int $totalExpenseMinor,
		bool $tracksSavingsTransfers,
	): array {
		if ($tracksSavingsTransfers) {
			return [
				'achievedMinor' => $savingsTransferredMinor,
				'towardTargetMinor' => min($savingsTargetMinor, $savingsTransferredMinor),
			];
		}
		$surplusMinor = max(0, $totalIncomeMinor - $totalExpenseMinor);
		return [
			'achievedMinor' => $surplusMinor,
			'towardTargetMinor' => min($savingsTargetMinor, $surplusMinor),
		];
	}

	/**
	 * @param array{specialIncomeMinor?:int,specialExpenseMinor?:int} $figures
	 */
	private function hasSpecialTransactions(array $figures): bool
	{
		return ((int)($figures['specialIncomeMinor'] ?? 0)) > 0
			|| ((int)($figures['specialExpenseMinor'] ?? 0)) > 0;
	}

	/**
	 * @param array{
	 *     ledgerIncomeMinor?:int,
	 *     ledgerExpenseMinor?:int,
	 *     ledgerNetMinor?:int,
	 *     ledgerVatMinor?:int,
	 *     ledgerGrossMinor?:int
	 * } $figures
	 * @return array<string,mixed>|null
	 */
	private function buildWithSpecialsEnvelope(array $workspace, array $figures, int $savingsTargetMinor = 0): ?array
	{
		if (!$this->excludeSpecialsFromPlanningTotals($workspace)) {
			return null;
		}
		$currencyCode = (string)$workspace['currencyCode'];
		$ledgerIncome = (int)($figures['ledgerIncomeMinor'] ?? 0);
		$ledgerExpense = (int)($figures['ledgerExpenseMinor'] ?? 0);
		$ledgerNet = $ledgerIncome - $ledgerExpense;
		$out = [
			'income' => $this->money->envelope($ledgerIncome, $currencyCode),
			'expense' => $this->money->envelope($ledgerExpense, $currencyCode),
			'netResult' => $this->money->envelope($ledgerNet, $currencyCode),
			'availableAfterSavings' => $this->money->envelope($ledgerNet - $savingsTargetMinor, $currencyCode),
		];
		if (!empty($workspace['taxModeEnabled'])) {
			$out['tax'] = [
				'net' => $this->money->envelope((int)($figures['ledgerNetMinor'] ?? 0), $currencyCode),
				'vat' => $this->money->envelope((int)($figures['ledgerVatMinor'] ?? 0), $currencyCode),
				'gross' => $this->money->envelope((int)($figures['ledgerGrossMinor'] ?? 0), $currencyCode),
			];
		}
		return $out;
	}

	/**
	 * @param array{
	 *     totalIncomeMinor:int,
	 *     totalExpenseMinor:int,
	 *     netResultMinor:int,
	 *     specialIncomeMinor:int,
	 *     specialExpenseMinor:int,
	 *     totalNetMinor?:int,
	 *     totalVatMinor?:int,
	 *     totalGrossMinor?:int,
	 *     ledgerNetMinor?:int,
	 *     ledgerVatMinor?:int,
	 *     ledgerGrossMinor?:int
	 * } $figures
	 * @return array<string,mixed>
	 */
	private function buildHouseholdTotalsEnvelope(
		array $workspace,
		array $figures,
		int $savingsTargetMinor,
		int $availableAfterSavingsMinor,
		int $savingsTransferredMinor,
		int $savingsAboveTargetMinor,
		bool $tracksSavingsTransfers,
	): array {
		$currencyCode = (string)$workspace['currencyCode'];
		$totals = [
			'income' => $this->money->envelope($figures['totalIncomeMinor'], $currencyCode),
			'expense' => $this->money->envelope($figures['totalExpenseMinor'], $currencyCode),
			'netResult' => $this->money->envelope($figures['netResultMinor'], $currencyCode),
			'savingsTarget' => $this->money->envelope($savingsTargetMinor, $currencyCode),
			'savingsTransferred' => $this->money->envelope($savingsTransferredMinor, $currencyCode),
			'savingsAboveTarget' => $this->money->envelope($savingsAboveTargetMinor, $currencyCode),
			// Actual money set aside this month, same semantics as the yearly
			// cards (savings transfers when tracked, else the income surplus).
			'savingsAchieved' => $this->money->envelope(
				$tracksSavingsTransfers
					? $savingsTransferredMinor
					: max(0, $figures['totalIncomeMinor'] - $figures['totalExpenseMinor']),
				$currencyCode,
			),
			'tracksSavingsTransfers' => $tracksSavingsTransfers,
			'availableAfterSavings' => $this->money->envelope($availableAfterSavingsMinor, $currencyCode),
			'specialIncome' => $this->money->envelope($figures['specialIncomeMinor'], $currencyCode),
			'specialExpense' => $this->money->envelope($figures['specialExpenseMinor'], $currencyCode),
			'hasSpecialTransactions' => $this->hasSpecialTransactions($figures),
			'withSpecials' => $this->buildWithSpecialsEnvelope($workspace, $figures, $savingsTargetMinor),
			'taxBasis' => $workspace['taxModeEnabled'] ? $workspace['taxBudgetBasis'] : null,
			'tax' => $workspace['taxModeEnabled'] ? [
				'net' => $this->money->envelope($figures['totalNetMinor'], $currencyCode),
				'vat' => $this->money->envelope($figures['totalVatMinor'], $currencyCode),
				'gross' => $this->money->envelope($figures['totalGrossMinor'], $currencyCode),
			] : null,
		];
		return $totals;
	}

}
