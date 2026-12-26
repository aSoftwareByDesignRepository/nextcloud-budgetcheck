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

	// ── planning model (spec fire-planning-model-2026-12-21) ─────────────
	public function testSecureIncomeBridgeClosedForm(): void
	{
		// S=€40k, w=4%, P=€1,000/mo (=€12k/yr), N=10 → (S − P·v^10)/w.
		// v = 1.04^-10 = 0.675564…; (4,000,000 − 810,677)/0.04 = 79,733,075 minor.
		$calc = FireService::compute(4_000_000, 400, 700, null, 0, 0, null, null, 100_000, 10);
		self::assertSame(79_733_075, $calc['fireNumberMinor']);
		self::assertSame(10, $calc['bridgeYears']);
		// Bridge + discounted remaining gap must equal the closed form exactly.
		$w = 0.04;
		$v = 1 / (1.04 ** 10);
		$bridge = (int)round(4_000_000 * (1 - $v) / $w);
		$rest = (int)round(max(0, 4_000_000 - 1_200_000) / $w * $v);
		self::assertSame($calc['bridgeCapitalMinor'], $bridge);
		self::assertSame($calc['fireNumberMinor'], $bridge + $rest);
	}

	public function testSecureIncomeExceedingSpendingCannotFakeReached(): void
	{
		// S=€40k/yr, P=€500k/mo (€6M/yr) > S, w=4%, N=10. The pension cannot
		// pay during the bridge years, so the target is the bridge capital:
		// round(4,000,000 × (1 − 1.04^-10) / 0.04) = 32,443,583.
		$calc = FireService::compute(4_000_000, 400, 700, 0, 0, 0, null, null, 500_000, 10);
		self::assertSame(32_443_583, $calc['bridgeCapitalMinor']);
		self::assertSame(32_443_583, $calc['fireNumberMinor']);
		self::assertNotSame('reached', $calc['status']);
		self::assertSame(10, $calc['bridgeYears']);
	}

	public function testSecureIncomeStartsTodayIsPlainOffset(): void
	{
		// N=0 → (S−P)/w = (€40k − €12k)/4% = €700k
		$calc = FireService::compute(4_000_000, 400, 700, null, 0, 0, null, null, 100_000, 0);
		self::assertSame(70_000_000, $calc['fireNumberMinor']);
		self::assertSame(0, $calc['bridgeYears']);
		self::assertSame(100_000_000, $calc['calculatedWithoutSecureIncomeMinor']);
	}

	public function testSecureIncomeCoveringSpendingIsReachedNotNoData(): void
	{
		// P covers S with N=0 → target 0 → reached, progress honestly absent.
		$calc = FireService::compute(4_000_000, 400, 700, 0, 0, 0, null, null, 333_334, 0);
		self::assertSame(0, $calc['fireNumberMinor']);
		self::assertSame('reached', $calc['status']);
		self::assertSame(0.0, $calc['yearsToFi']);
		self::assertNull($calc['progressRatio']);
	}

	public function testNoSpendingStillNoDataEvenWithSecureIncome(): void
	{
		$calc = FireService::compute(0, 400, 700, 0, 0, 0, null, null, 100_000, 0);
		self::assertSame('no_data', $calc['status']);
	}

	public function testRealReturnSubtractsInflation(): void
	{
		// 7% nominal, 3% inflation → 3.8835% real → 388 bp, years longer.
		$nominal = FireService::compute(4_000_000, 400, 700, 0, 5_200_000, 4_000_000);
		$real = FireService::compute(4_000_000, 400, 700, 0, 5_200_000, 4_000_000, null, null, null, 0, 300);
		self::assertSame(388, $real['realReturnBp']);
		self::assertGreaterThan($nominal['yearsToFi'], $real['yearsToFi']);
	}

	public function testZeroInflationKeepsLegacyYearsExactly(): void
	{
		$a = FireService::compute(4_000_000, 400, 700, 0, 5_200_000, 4_000_000);
		$b = FireService::compute(4_000_000, 400, 700, 0, 5_200_000, 4_000_000, null, null, null, 0, 0);
		self::assertSame($a['yearsToFi'], $b['yearsToFi']);
	}

	public function testInflationAboveReturnFallsBackToContributionPace(): void
	{
		// Real return negative → r=0 branch: (T−P)/contributions.
		$calc = FireService::compute(4_000_000, 400, 700, 0, 5_200_000, 4_000_000, null, null, null, 0, 900);
		self::assertLessThan(0, $calc['realReturnBp']);
		self::assertEqualsWithDelta(100_000_000 / 1_200_000, $calc['yearsToFi'], 0.01);
	}

	public function testVariantsDeriveFromTheEffectiveTargetWithSecureIncome(): void
	{
		$calc = FireService::compute(4_000_000, 400, 700, null, 0, 0, 10, null, 100_000, 5);
		self::assertSame((int)round($calc['fireNumberMinor'] * 0.7), $calc['leanFireNumberMinor']);
		self::assertSame((int)round($calc['fireNumberMinor'] * 1.3), $calc['fatFireNumberMinor']);
	}

	// ── spec vectors and boundaries (AC-03.2–4, AC-04.x, FM-03 failure modes) ──
	public function testPensionTargetMatchesSpecVectorExactly(): void
	{
		// AC-03.2: S=€40k, w=4%, P=€20k/yr, N=10 → €662,217.92.
		$target = FireService::pensionTarget(4_000_000, 2_000_000, 400, 10);
		self::assertSame(66_221_792, $target['targetMinor']);
		self::assertSame(32_443_583, $target['bridgeMinor']);
		self::assertSame(1_351_128, $target['discountedIncomeMinor']);
	}

	public function testPensionCoveringSpendingIsZeroTarget(): void
	{
		// AC-03.3: N=0 → (S−P)/w = 0; reached with progress honestly absent.
		$target = FireService::pensionTarget(4_000_000, 4_000_000, 400, 0);
		self::assertSame(0, $target['targetMinor']);
		self::assertSame(0, $target['bridgeMinor']);
		self::assertSame(4_000_000, $target['discountedIncomeMinor']);
		// The API takes monthly minor; 333,334 €/mo is just over €40k/yr.
		$calc = FireService::compute(4_000_000, 400, 700, 0, 0, 0, null, null, 333_334, 0);
		self::assertSame(0, $calc['fireNumberMinor']);
		self::assertSame('reached', $calc['status']);
		self::assertNull($calc['progressRatio']);
		self::assertNull($calc['leanFireNumberMinor']);
		self::assertNull($calc['fatFireNumberMinor']);
	}

	public function testBridgePlusDiscountedGapIdentityOverOneHundredVectors(): void
	{
		// AC-03.4: for P ≤ S, bridge + (S−P)/w·v^N == closed form (±1 minor,
		// separately rounded terms). Deterministic pseudo-random vectors.
		$state = 20261221;
		$next = static function (int $max) use (&$state): int {
			$state = ($state * 1103515245 + 12345) & 0x7FFFFFFF;
			return $state % $max;
		};
		for ($i = 0; $i < 100; $i++) {
			$wBp = 100 + $next(901);                 // 1–10 %
			$spending = 100_000 + $next(10_000_000); // €1k–€101k
			$income = $next($spending + 1);          // P ≤ S
			$years = $next(61);                     // 0–60
			$t = FireService::pensionTarget($spending, $income, $wBp, $years);
			$w = $wBp / 10000;
			$v = 1 / ((1 + $w) ** $years);
			$closed = (int)round(($spending - $income * $v) / $w);
			$split = $t['bridgeMinor'] + (int)round(($spending - $income) / $w * $v);
			self::assertEqualsWithDelta($closed, $split, 1, 'vector ' . $i);
			self::assertSame(max($closed, $t['bridgeMinor']), $t['targetMinor'], 'vector ' . $i);
		}
	}

	public function testPensionAboveSpendingIsFlooredAtBridge(): void
	{
		// P > S can never fake `reached`: the target is the bridge capital.
		$t = FireService::pensionTarget(4_000_000, 60_000_000, 400, 10);
		self::assertSame(32_443_583, $t['targetMinor']);
		self::assertSame(32_443_583, $t['bridgeMinor']);
		$calc = FireService::compute(4_000_000, 400, 700, 0, 0, 0, null, null, 5_000_000, 10);
		self::assertNotSame('reached', $calc['status']);
	}

	public function testPensionYearsAreBoundedAtSixty(): void
	{
		self::assertSame(
			FireService::pensionTarget(4_000_000, 2_000_000, 400, 60),
			FireService::pensionTarget(4_000_000, 2_000_000, 400, 61),
		);
		self::assertSame(60, FireService::compute(4_000_000, 400, 700, 0, 0, 0, null, null, 100_000, 61)['bridgeYears']);
	}

	public function testWithdrawalRateBoundariesAndZero(): void
	{
		// Validated rate is 1–10 %; w=0 is defensive (never divides).
		self::assertGreaterThan(0, FireService::pensionTarget(4_000_000, 2_000_000, 100, 10)['targetMinor']);
		self::assertGreaterThan(0, FireService::pensionTarget(4_000_000, 2_000_000, 1000, 10)['targetMinor']);
		self::assertSame(0, FireService::pensionTarget(4_000_000, 2_000_000, 0, 10)['targetMinor']);
	}

	public function testZeroOrNegativeSecureIncomeKeepsLegacyTarget(): void
	{
		$legacy = FireService::compute(4_000_000, 400, 700, null, 0, 0);
		$zero = FireService::compute(4_000_000, 400, 700, null, 0, 0, null, null, 0, 10);
		$negative = FireService::compute(4_000_000, 400, 700, null, 0, 0, null, null, -500_000, 10);
		self::assertSame(100_000_000, $legacy['fireNumberMinor']);
		self::assertSame($legacy['fireNumberMinor'], $zero['fireNumberMinor']);
		self::assertSame($legacy['fireNumberMinor'], $negative['fireNumberMinor']);
		self::assertSame(0, $zero['bridgeYears']);
	}

	public function testRealReturnRoundingPins(): void
	{
		// AC-04.1 exact; a second vector rounds up (679.61 → 680).
		self::assertSame(388, FireService::compute(4_000_000, 400, 700, 0, 0, 0, null, null, null, 0, 300)['realReturnBp']);
		self::assertSame(680, FireService::compute(4_000_000, 400, 1000, 0, 0, 0, null, null, null, 0, 300)['realReturnBp']);
	}

	public function testNegativeIncomeHasNoSavingsRate(): void
	{
		$calc = FireService::compute(4_000_000, 400, 700, null, -1_000_000, 4_000_000);
		self::assertNull($calc['savingsRateRatio']);
	}

	public function testOwnNumberAndPensionTogetherKeepTheCalculatedComparison(): void
	{
		// Boundary from §9: own number + secure income together. The hero is
		// the own number; the calculated (bridge) target stays for the
		// comparison row and variants derive from the hero.
		$calc = FireService::compute(4_000_000, 400, 700, null, 0, 0, null, 85_000_000, 100_000, 10);
		self::assertSame(85_000_000, $calc['fireNumberMinor']);
		self::assertSame(79_733_075, $calc['calculatedFireNumberMinor']);
		self::assertSame(100_000_000, $calc['calculatedWithoutSecureIncomeMinor']);
		self::assertSame(59_500_000, $calc['leanFireNumberMinor']);
	}

	public function testProjectionSeriesStopsAtTargetYear(): void
	{
		// €100k growing alone at 4.9 % real crosses €200k in year 15
		// (1.049¹⁴ ≈ 1.954 < 2, 1.049¹⁵ ≈ 2.049 ≥ 2); the series ends there.
		$proj = FireService::projectionSeries(10_000_000, 0, 490, 20_000_000);
		self::assertSame(15, $proj['reachedYearIndex']);
		self::assertCount(16, $proj['points']);
		self::assertSame(['years' => 0, 'valueMinor' => 10_000_000], $proj['points'][0]);
		self::assertGreaterThanOrEqual(20_000_000, $proj['points'][15]['valueMinor']);
	}

	public function testProjectionSeriesLinearWhenReturnIsZero(): void
	{
		// r=0 → pure accumulation: €1,200/yr reaches €3,600 in year 3.
		$proj = FireService::projectionSeries(0, 1_200_000, 0, 3_600_000);
		self::assertSame(3, $proj['reachedYearIndex']);
		self::assertSame(1_200_000, $proj['points'][1]['valueMinor']);
		self::assertSame(3_600_000, $proj['points'][3]['valueMinor']);
	}

	public function testProjectionSeriesClampsNegativeReturn(): void
	{
		// Negative real return clamps to zero like compute() does — the pile
		// can never shrink in the projection.
		$proj = FireService::projectionSeries(0, 1_000, -500, 1_000);
		self::assertSame(1, $proj['reachedYearIndex']);
	}

	public function testProjectionSeriesAlreadyReachedEmitsMarginWindow(): void
	{
		$proj = FireService::projectionSeries(20_000_000, 0, 490, 20_000_000);
		self::assertSame(0, $proj['reachedYearIndex']);
		self::assertCount(6, $proj['points']); // years 0..5
		self::assertGreaterThanOrEqual(20_000_000, $proj['points'][5]['valueMinor']);
	}

	public function testProjectionSeriesHonoursHorizonCap(): void
	{
		$proj = FireService::projectionSeries(0, 0, 0, 1_000_000, 10);
		self::assertCount(11, $proj['points']);
		self::assertNull($proj['reachedYearIndex']);
		// Out-of-range horizons clamp into 1..60.
		self::assertCount(61, FireService::projectionSeries(0, 0, 0, 1_000_000, 99)['points']);
		self::assertCount(2, FireService::projectionSeries(0, 0, 0, 1_000_000, 0)['points']);
	}

	public function testProjectionHistoryMapsSnapshotsToNegativeYears(): void
	{
		// AC-08.1: real snapshots land at fractional years ≤ 0 vs today.
		$now = new \DateTimeImmutable('2026-12-26 12:00:00');
		$points = FireService::projectionHistory([
			['recordedAt' => '2025-12-26 12:00:00', 'investedMinor' => 10_000_000, 'fireNumberMinor' => 80_000_000],
			['recordedAt' => '2026-12-26 12:00:00', 'investedMinor' => 12_000_000, 'fireNumberMinor' => 80_000_000],
		], $now);
		self::assertCount(2, $points);
		self::assertEqualsWithDelta(-1.0, $points[0]['years'], 0.01);
		self::assertSame(0.0, $points[1]['years']);
		self::assertSame(10_000_000, $points[0]['valueMinor']);
		self::assertSame('2025-12-26 12:00:00', $points[0]['recordedAt']);
	}

	public function testProjectionHistoryClampsFutureAndDropsOutsideWindow(): void
	{
		$now = new \DateTimeImmutable('2026-12-26 12:00:00');
		$points = FireService::projectionHistory([
			// Future-dated snapshot clamps to today instead of going positive.
			['recordedAt' => '2027-06-01 00:00:00', 'investedMinor' => 9_000_000, 'fireNumberMinor' => 1],
			// Older than the −10y chart window: stays in the tracker table.
			['recordedAt' => '2010-01-01 00:00:00', 'investedMinor' => 5_000_000, 'fireNumberMinor' => 1],
			// Unparseable date and missing amount are skipped, never drawn.
			['recordedAt' => 'not-a-date', 'investedMinor' => 7_000_000, 'fireNumberMinor' => 1],
			['recordedAt' => '2026-01-01 00:00:00', 'fireNumberMinor' => 1],
		], $now);
		self::assertCount(1, $points);
		self::assertSame(0.0, $points[0]['years']);
		self::assertSame(9_000_000, $points[0]['valueMinor']);
	}

	public function testMilestonesSortAscendingAndMarkCrossingYear(): void
	{
		// €100k today, +€100k/yr, target €800k → quarter €200k lands year 1,
		// half €400k year 3, three-quarters €600k year 5, goal year 7.
		$proj = ['points' => array_map(
			static fn (int $y): array => ['years' => $y, 'valueMinor' => 10_000_000 + $y * 10_000_000],
			range(0, 7),
		)];
		$ms = FireService::milestones($proj, 80_000_000, null, new \DateTimeImmutable('2026-12-26'));
		self::assertSame(['quarter', 'half', 'threequarters', 'goal'], array_column($ms, 'key'));
		self::assertSame([20_000_000, 40_000_000, 60_000_000, 80_000_000], array_column($ms, 'targetMinor'));
		self::assertSame([1, 3, 5, 7], array_column($ms, 'reachedYear'));
		// Month ETAs follow the fiYearMonth convention: now + reachedYear×12.
		self::assertSame('2027-12', $ms[0]['reachedYearMonth']);
		self::assertSame('2033-12', $ms[3]['reachedYearMonth']);
	}

	public function testMilestonesAlreadyPassedGetReachedYearZero(): void
	{
		// AC-09.2: today's pile already covers the quarter → reachedYear 0
		// and no fake future month.
		$proj = ['points' => [['years' => 0, 'valueMinor' => 30_000_000], ['years' => 1, 'valueMinor' => 40_000_000]]];
		$ms = FireService::milestones($proj, 80_000_000, null, new \DateTimeImmutable('2026-12-26'));
		self::assertSame(0, $ms[0]['reachedYear']);
		self::assertNull($ms[0]['reachedYearMonth']);
		self::assertSame(1, $ms[1]['reachedYear']);
		// AC-10.2 horizon honesty: three-quarters and goal never arrive.
		self::assertNull($ms[2]['reachedYear']);
		self::assertNull($ms[2]['reachedYearMonth']);
	}

	public function testMilestonesCoastSlotsByAmountAndCollapsesDuplicates(): void
	{
		// Coast €400k == the half target → one row keeping the coast key (AC-09.1).
		$proj = ['points' => array_map(
			static fn (int $y): array => ['years' => $y, 'valueMinor' => $y * 10_000_000],
			range(0, 8),
		)];
		$ms = FireService::milestones($proj, 80_000_000, 40_000_000, new \DateTimeImmutable('2026-12-26'));
		self::assertSame(['quarter', 'coast', 'threequarters', 'goal'], array_column($ms, 'key'));
		self::assertSame([20_000_000, 40_000_000, 60_000_000, 80_000_000], array_column($ms, 'targetMinor'));
	}

	public function testMilestonesCoastEqualToGoalKeepsTheGoalName(): void
	{
		// Coast ≡ goal at 0 % real return: the top rung is the FIRE number
		// itself, not a second coast label (goal wins the collapse).
		$proj = ['points' => array_map(
			static fn (int $y): array => ['years' => $y, 'valueMinor' => $y * 10_000_000],
			range(0, 8),
		)];
		$ms = FireService::milestones($proj, 80_000_000, 80_000_000, new \DateTimeImmutable('2026-12-26'));
		self::assertSame(['quarter', 'half', 'threequarters', 'goal'], array_column($ms, 'key'));
	}

	public function testMilestonesCoastBetweenFractionsAndZeroTargetSkipped(): void
	{
		// Coast €300k sorts between quarter €200k and half €400k.
		$proj = ['points' => array_map(
			static fn (int $y): array => ['years' => $y, 'valueMinor' => $y * 10_000_000],
			range(0, 8),
		)];
		$ms = FireService::milestones($proj, 80_000_000, 30_000_000, new \DateTimeImmutable('2026-12-26'));
		self::assertSame(['quarter', 'coast', 'half', 'threequarters', 'goal'], array_column($ms, 'key'));
		// A degenerate zero target never produces a row.
		$zero = FireService::milestones($proj, 0, 0, new \DateTimeImmutable('2026-12-26'));
		self::assertSame([], $zero);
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
