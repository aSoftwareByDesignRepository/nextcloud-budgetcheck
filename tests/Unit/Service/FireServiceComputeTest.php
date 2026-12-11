<?php

declare(strict_types=1);

namespace OCA\BudgetCheck\Tests\Unit\Service;

use OCA\BudgetCheck\Service\FireService;
use PHPUnit\Framework\TestCase;

/**
 * Pins the FIRE calculator vectors (spec fire-mode-2026-12-10 §8/§9).
 * All money in minor units; expected values are independent literals.
 */
final class FireServiceComputeTest extends TestCase
{
	public function testClassicFourPercentRule(): void
	{
		// €40,000/yr at 4% → €1,000,000 FI number (AC-NUM-1)
		$calc = FireService::compute(4_000_000, 400, 700, null, 6_000_000, 4_000_000);
		self::assertSame(100_000_000, $calc['fireNumberMinor']);
		self::assertSame('projected', $calc['status']);
	}

	public function testProgressAndSavingsRate(): void
	{
		// Invested €250,000 of a €1M target → 25% (spec example vector)
		$calc = FireService::compute(4_000_000, 400, 700, 25_000_000, 6_000_000, 4_000_000);
		self::assertSame(0.25, $calc['progressRatio']);
		self::assertSame(0.3333, $calc['savingsRateRatio']);
		self::assertSame(166_667, $calc['monthlySavingsMinor']);
	}

	public function testUnsetInvestedHasNoProgress(): void
	{
		$calc = FireService::compute(4_000_000, 400, 700, null, 6_000_000, 4_000_000);
		self::assertFalse($calc['investedSet']);
		self::assertNull($calc['progressRatio']);
	}

	public function testZeroReturnLinearPace(): void
	{
		// T=€120k, save €12k/yr, 0% return → exactly 10 years (AC-NUM-2)
		$calc = FireService::compute(480_000, 400, 0, 0, 1_440_000, 240_000);
		self::assertSame(12_000_000, $calc['fireNumberMinor']);
		self::assertSame(10.0, $calc['yearsToFi']);
	}

	public function testCompoundPaceMatchesKnownVector(): void
	{
		// T=€1M, save €1k/mo, 7% return, nothing invested → ≈28.4 years
		$calc = FireService::compute(4_000_000, 400, 700, 0, 5_200_000, 4_000_000);
		self::assertSame(100_000, $calc['monthlySavingsMinor']);
		self::assertEqualsWithDelta(28.4, $calc['yearsToFi'], 0.05);
	}

	public function testGrowthOnlyPace(): void
	{
		// No contributions, €500k growing to €1M at 7% → ln2/ln1.07 ≈ 10.24y (AC-NUM-5)
		$calc = FireService::compute(4_000_000, 400, 700, 50_000_000, 4_000_000, 4_000_000);
		self::assertEqualsWithDelta(10.24, $calc['yearsToFi'], 0.01);
	}

	public function testReachedState(): void
	{
		$calc = FireService::compute(4_000_000, 400, 700, 100_000_000, 0, 9_999_999);
		self::assertSame('reached', $calc['status']);
		self::assertSame(0.0, $calc['yearsToFi']);
		self::assertSame(1.0, $calc['progressRatio']);
	}

	public function testNeverWhenNotSavingAndNothingInvested(): void
	{
		$calc = FireService::compute(4_000_000, 400, 700, 0, 3_000_000, 4_000_000);
		self::assertSame('never', $calc['status']);
		self::assertNull($calc['yearsToFi']);
		// Honest negative pace is still reported for display.
		self::assertSame(-83_333, $calc['monthlySavingsMinor']);
	}

	public function testNoDataWhenNoSpendingBasis(): void
	{
		$calc = FireService::compute(0, 400, 700, null, 5_000_000, 0);
		self::assertSame('no_data', $calc['status']);
		self::assertSame(0, $calc['fireNumberMinor']);
		self::assertNull($calc['yearsToFi']);
		self::assertNull($calc['progressRatio']);
	}

	public function testZeroWithdrawalRateNeverDivides(): void
	{
		$calc = FireService::compute(4_000_000, 0, 700, 0, 6_000_000, 4_000_000);
		self::assertSame(0, $calc['fireNumberMinor']);
		self::assertSame('no_data', $calc['status']);
	}

	public function testSavingsRateNullWithoutIncome(): void
	{
		$calc = FireService::compute(4_000_000, 400, 700, null, 0, 4_000_000);
		self::assertNull($calc['savingsRateRatio']);
	}

	public function testLeanAndFatVariants(): void
	{
		// 0.70× / 1.30× of the regular €1M basis at the same 4% (AC-NUM-8)
		$calc = FireService::compute(4_000_000, 400, 700, null, 6_000_000, 4_000_000);
		self::assertSame(70_000_000, $calc['leanFireNumberMinor']);
		self::assertSame(130_000_000, $calc['fatFireNumberMinor']);
	}

	public function testCoastDiscountsRegularByHorizonGrowth(): void
	{
		// €1M in 10 years at 7% → €508,349.29 (AC-NUM-9, verified independently)
		$calc = FireService::compute(4_000_000, 400, 700, 25_000_000, 6_000_000, 4_000_000, 10);
		self::assertSame(50_834_929, $calc['coastFireNumberMinor']);
		self::assertSame(10, $calc['coastHorizonYears']);
		self::assertSame(0.4918, $calc['coastProgressRatio']);
	}

	public function testCoastAtZeroReturnEqualsRegular(): void
	{
		$calc = FireService::compute(4_000_000, 400, 0, null, 6_000_000, 4_000_000, 25);
		self::assertSame($calc['fireNumberMinor'], $calc['coastFireNumberMinor']);
	}

	public function testCoastUnsetStaysNull(): void
	{
		$calc = FireService::compute(4_000_000, 400, 700, 25_000_000, 6_000_000, 4_000_000);
		self::assertNull($calc['coastFireNumberMinor']);
		self::assertNull($calc['coastProgressRatio']);
		self::assertNull($calc['coastHorizonYears']);
		// Hero number is never altered by variants.
		self::assertSame(100_000_000, $calc['fireNumberMinor']);
	}

	public function testOwnNumberReplacesCalculatedHeroAndDerivesVariants(): void
	{
		// Own target €850k replaces the calculated €1M hero; variants and
		// coast derive from the effective (own) target, calculated stays visible.
		$calc = FireService::compute(4_000_000, 400, 700, 25_000_000, 6_000_000, 4_000_000, 10, 85_000_000);
		self::assertSame(85_000_000, $calc['fireNumberMinor']);
		self::assertSame(100_000_000, $calc['calculatedFireNumberMinor']);
		self::assertSame(85_000_000, $calc['fireNumberOverrideMinor']);
		self::assertSame(0.2941, $calc['progressRatio']);
		self::assertSame(59_500_000, $calc['leanFireNumberMinor']);
		self::assertSame(110_500_000, $calc['fatFireNumberMinor']);
		self::assertSame(43_209_690, $calc['coastFireNumberMinor']);
	}

	public function testOwnNumberWithNoSpendingIsNotNoData(): void
	{
		// Zero spending basis + own number: honest never/reached, never no_data.
		$calc = FireService::compute(0, 400, 700, 0, 0, 0, null, 85_000_000);
		self::assertSame('never', $calc['status']);
		self::assertSame(85_000_000, $calc['fireNumberMinor']);
		self::assertSame(0, $calc['calculatedFireNumberMinor']);

		$reached = FireService::compute(0, 400, 700, 85_000_000, 0, 0, null, 85_000_000);
		self::assertSame('reached', $reached['status']);
		self::assertSame(0.0, $reached['yearsToFi']);
	}

	public function testZeroOwnNumberFallsBackToCalculated(): void
	{
		$calc = FireService::compute(4_000_000, 400, 700, null, 6_000_000, 4_000_000, null, 0);
		self::assertNull($calc['fireNumberOverrideMinor']);
		self::assertSame(100_000_000, $calc['fireNumberMinor']);
		self::assertSame(70_000_000, $calc['leanFireNumberMinor']);
	}

	public function testAggregateTrailingExcludesEarningCostCategories(): void
	{
		// €20k side-business tax (cat 9) is not a living cost (AC-NUM-10):
		// excluded from expense AND income sides, reported separately;
		// specials/planned/future rows never enter either bucket.
		$rows = [
			$this->row('income', 5_000_000, 1, '2026-01-10'),
			$this->row('expense', 3_000_000, 2, '2026-01-11'),
			$this->row('expense', 2_000_000, 9, '2026-02-01'),
			$this->row('income', 500_000, 8, '2026-02-02'),
			$this->row('expense', 999_999, 2, '2026-02-03', special: true),
			$this->row('expense', 888_888, 2, '2026-02-04', planned: true),
			$this->row('expense', 777_777, 2, '2027-01-01'),
			$this->row('expense', 666_666, 2, '2026-02-05', deleted: true),
			$this->row('expense', 555_555, 9, '2026-02-06', deleted: true),
		];
		$totals = FireService::aggregateTrailing(
			$rows,
			['taxModeEnabled' => false],
			[9, 8],
			'2026-06-15',
		);
		self::assertSame(5_000_000, $totals['incomeMinor']);
		self::assertSame(3_000_000, $totals['expenseMinor']);
		self::assertSame(2_000_000, $totals['excludedExpenseMinor']);
		self::assertSame(500_000, $totals['excludedIncomeMinor']);
	}

	public function testSavingsTransferMinorCountsOnlyBookedExpenseTransfersInWindow(): void
	{
		// AC-NUM-12 contributions leg: €12,000 booked to savings-transfer
		// categories between the snapshots (specials included — real money
		// moved), planned/income/other/outside-window rows excluded.
		$rows = [
			$this->row('expense', 700_000, 9, '2026-02-01'),
			$this->row('expense', 500_000, 9, '2026-03-01', special: true),
			$this->row('expense', 300_000, 9, '2026-04-01', planned: true),
			$this->row('income', 400_000, 9, '2026-05-01'),
			$this->row('expense', 200_000, 2, '2026-05-02'),
			$this->row('expense', 100_000, 9, '2025-12-31'),
			$this->row('expense', 100_000, 9, '2026-07-02'),
		];
		$total = FireService::savingsTransferMinor($rows, ['taxModeEnabled' => false], [9], '2026-01-01', '2026-07-01', '2026-07-01');
		self::assertSame(1_200_000, $total);
	}

	public function testChangeStatsMinorSplitsChangeIntoContributionsAndGrowth(): void
	{
		// AC-NUM-12: €250k (2026-01-01) → €270k (2026-07-01), transfers €12k.
		$stats = FireService::changeStatsMinor([
			['recordedAt' => '2026-01-01', 'investedMinor' => 25_000_000, 'fireNumberMinor' => 100_000_000],
			['recordedAt' => '2026-07-01', 'investedMinor' => 27_000_000, 'fireNumberMinor' => 100_000_000],
		], 1_200_000);
		self::assertNotNull($stats);
		self::assertSame('2026-01-01', $stats['from']);
		self::assertSame('2026-07-01', $stats['to']);
		self::assertSame(2_000_000, $stats['changeMinor']);
		self::assertSame(1_200_000, $stats['contributionsMinor']);
		self::assertSame(800_000, $stats['growthMinor']);
		self::assertSame(5.9, $stats['months']);
	}

	public function testChangeStatsMinorSingleSnapshotIsExactZeros(): void
	{
		$stats = FireService::changeStatsMinor([
			['recordedAt' => '2026-03-15', 'investedMinor' => 25_000_000, 'fireNumberMinor' => 100_000_000],
		], 0);
		self::assertNotNull($stats);
		self::assertSame(0, $stats['changeMinor']);
		self::assertSame(0, $stats['growthMinor']);
		self::assertSame(0.0, $stats['months']);
		self::assertNull(FireService::changeStatsMinor([], 0));
	}

	public function testSnapshotChangeEndpointsUsesFirstEverBeyondLoadedWindow(): void
	{
		// MH-FT-03 / DEV-FT-1: history caps at the latest 36, but
		// changeSinceFirst baselines on the first-EVER snapshot. Simulate
		// 44 recorded snapshots: loaded window = rows 9..44 ascending.
		$loaded = [];
		for ($i = 9; $i <= 44; $i++) {
			$loaded[] = [
				'recordedAt' => sprintf('2026-%02d-01', intdiv($i - 1, 4) + 1),
				'investedMinor' => 1_000_000 + $i * 100_000,
				'fireNumberMinor' => 100_000_000,
			];
		}
		$firstEver = ['recordedAt' => '2025-01-01', 'investedMinor' => 1_100_000, 'fireNumberMinor' => 100_000_000];
		$endpoints = FireService::snapshotChangeEndpoints($loaded, $firstEver);
		self::assertSame([$firstEver, $loaded[count($loaded) - 1]], $endpoints);
		$stats = FireService::changeStatsMinor($endpoints, 0);
		self::assertNotNull($stats);
		self::assertSame('2025-01-01', $stats['from']);
		// 44th row invested (1,000,000 + 44*100,000) minus first-ever 1,100,000.
		self::assertSame(5_400_000 - 1_100_000, $stats['changeMinor']);
	}

	public function testSnapshotChangeEndpointsFallsBackToLoadedWindow(): void
	{
		$loaded = [
			['recordedAt' => '2026-01-01', 'investedMinor' => 25_000_000, 'fireNumberMinor' => 0],
			['recordedAt' => '2026-07-01', 'investedMinor' => 27_000_000, 'fireNumberMinor' => 0],
		];
		self::assertSame($loaded, FireService::snapshotChangeEndpoints($loaded, null));
		self::assertSame([], FireService::snapshotChangeEndpoints([], ['recordedAt' => '2026-01-01', 'investedMinor' => 1, 'fireNumberMinor' => 0]));
		$single = [$loaded[0]];
		self::assertSame($single, FireService::snapshotChangeEndpoints($single, $loaded[0]));
	}

	/** @return array<string,mixed> */
	private function row(
		string $direction,
		int $amountMinor,
		int $categoryId,
		string $bookingDate,
		bool $special = false,
		bool $planned = false,
		bool $deleted = false,
	): array {
		return [
			'direction' => $direction,
			'amount_minor' => $amountMinor,
			'category_id' => $categoryId,
			'booking_date' => $bookingDate,
			'deleted_at' => $deleted ? '2026-06-01 00:00:00' : null,
			'is_special' => $special ? 1 : 0,
			'is_planned' => $planned ? 1 : 0,
			'entry_amount_basis' => 'simple',
			'net_amount_minor' => null,
			'gross_amount_minor' => null,
		];
	}
}
