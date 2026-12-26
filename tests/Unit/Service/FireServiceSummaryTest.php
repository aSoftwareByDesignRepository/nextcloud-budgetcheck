<?php

declare(strict_types=1);

namespace OCA\BudgetCheck\Tests\Unit\Service;

use OCA\BudgetCheck\Service\FireService;
use OCA\BudgetCheck\Service\MoneyService;
use OCA\BudgetCheck\Service\SummaryService;
use OCA\BudgetCheck\Service\WorkspaceService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;

/**
 * Read-model contract for GET /api/fire-summary (spec fire-planning-model-2026-12-21).
 *
 * Pins the retirement-plan payload assembly: the line mapping runs inside the
 * service instance (a `static fn` that touches $this is fatal), unset fields
 * stay null, and the bridge target equals the closed-form pension formula.
 */
final class FireServiceSummaryTest extends TestCase
{
	private function service(array $workspace): FireService
	{
		$money = $this->createMock(MoneyService::class);
		$money->method('envelope')->willReturnCallback(
			static fn (int $minor, string $currency): array => [
				'minor' => $minor,
				'currency' => $currency,
				'decimal' => number_format($minor / 100, 2, '.', ''),
				'decimals' => 2,
			],
		);
		$summaries = $this->createMock(SummaryService::class);
		$summaries->method('loadTransactionsForRange')->willReturn([]);
		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->method('getForUser')->willReturn($workspace);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-21 12:00:00'));
		return new FireService($money, $summaries, $workspaces, $time, null);
	}

	/** @return array<string,mixed> */
	private function workspace(array $overrides = []): array
	{
		return array_merge([
			'id' => 7,
			'type' => WorkspaceService::TYPE_HOUSEHOLD,
			'currencyCode' => 'EUR',
			'fireModeEnabled' => true,
			'fireWithdrawalRateBp' => 400,
			'fireExpectedReturnBp' => 700,
			'fireInvestedMinor' => 10_000_000,
			'fireAnnualSpendingOverrideMinor' => 4_000_000,
			'fireNumberOverrideMinor' => null,
			'fireCoastHorizonYears' => null,
			'fireExcludedCategoryIds' => [],
			'fireRetirementLines' => [],
			'fireSecureIncomeMonthlyMinor' => null,
			'fireSecureIncomeStartsYears' => null,
			'fireInflationBp' => 200,
		], $overrides);
	}

	public function testPlanLinesAreMappedInsideTheInstance(): void
	{
		$summary = $this->service($this->workspace([
			'fireRetirementLines' => [
				['label' => 'Health insurance', 'amountMinor' => 2_400_000],
				['label' => 'Commute', 'amountMinor' => -600_000],
			],
		]))->summary(7, 'alice');

		self::assertTrue($summary['enabled']);
		self::assertSame(2, count($summary['retirementPlan']['lines']));
		self::assertSame('Health insurance', $summary['retirementPlan']['lines'][0]['label']);
		self::assertSame(2_400_000, $summary['retirementPlan']['lines'][0]['amount']['minor']);
		self::assertSame(-600_000, $summary['retirementPlan']['lines'][1]['amount']['minor']);
		// 4,000,000 base + 2,400,000 − 600,000
		self::assertSame(5_800_000, $summary['retirementPlan']['retirementSpending']['minor']);
		self::assertSame(5_800_000, $summary['retirementPlan']['rawRetirementSpending']['minor']);
	}

	public function testUnsetPlanFieldsStayNull(): void
	{
		$summary = $this->service($this->workspace())->summary(7, 'alice');
		self::assertNull($summary['retirementPlan']['secureIncomeMonthly']);
		self::assertNull($summary['retirementPlan']['secureIncomeStartsYears']);
		self::assertSame([], $summary['retirementPlan']['lines']);
		self::assertSame(200, $summary['retirementPlan']['inflationBp']);
		self::assertSame(490, $summary['retirementPlan']['realReturnBp']);
		// Legacy target unchanged without secure income.
		self::assertSame(100_000_000, $summary['fireNumber']['minor']);
	}

	public function testSecureIncomeBridgesTheGap(): void
	{
		$summary = $this->service($this->workspace([
			'fireSecureIncomeMonthlyMinor' => 100_000,
			'fireSecureIncomeStartsYears' => 10,
		]))->summary(7, 'alice');

		// (S − P·v^10)/w with S=4,000,000, P=1,200,000, w=0.04 → 79,733,075.
		self::assertSame(79_733_075, $summary['fireNumber']['minor']);
		self::assertSame(100_000_000, $summary['retirementPlan']['fireNumberWithoutSecureIncome']['minor']);
		self::assertSame(10, $summary['retirementPlan']['bridgeYears']);
		self::assertSame(32_443_583, $summary['retirementPlan']['bridgeCapital']['minor']);
	}

	public function testDisabledModeShortCircuits(): void
	{
		$summary = $this->service($this->workspace(['fireModeEnabled' => false]))->summary(7, 'alice');
		self::assertSame(['enabled' => false], $summary);
	}

	public function testNegativePlanKeepsRawSumAndClampsSpending(): void
	{
		// AC-01.4 / NN-07: compute uses 0, the payload carries the raw sum.
		$summary = $this->service($this->workspace([
			'fireAnnualSpendingOverrideMinor' => 1_000_000,
			'fireRetirementLines' => [['label' => 'Big cut', 'amountMinor' => -5_000_000]],
		]))->summary(7, 'alice');
		self::assertSame(-4_000_000, $summary['retirementPlan']['rawRetirementSpending']['minor']);
		self::assertSame(0, $summary['retirementPlan']['retirementSpending']['minor']);
	}

	public function testLinesRaiseSpendingExactly(): void
	{
		// AC-01.1: base €10k + €8k − €2k = €16k, each line with its envelope.
		$summary = $this->service($this->workspace([
			'fireAnnualSpendingOverrideMinor' => 1_000_000,
			'fireRetirementLines' => [
				['label' => 'Health insurance', 'amountMinor' => 800_000],
				['label' => 'Commute', 'amountMinor' => -200_000],
			],
		]))->summary(7, 'alice');
		self::assertSame(1_600_000, $summary['retirementPlan']['retirementSpending']['minor']);
		self::assertSame(1_600_000, $summary['retirementPlan']['rawRetirementSpending']['minor']);
		self::assertSame(800_000, $summary['retirementPlan']['lines'][0]['amount']['minor']);
		self::assertSame(-200_000, $summary['retirementPlan']['lines'][1]['amount']['minor']);
	}

	public function testStartsYearsWithoutIncomeShipButStayInert(): void
	{
		$summary = $this->service($this->workspace([
			'fireSecureIncomeMonthlyMinor' => null,
			'fireSecureIncomeStartsYears' => 10,
		]))->summary(7, 'alice');
		self::assertSame(10, $summary['retirementPlan']['secureIncomeStartsYears']);
		self::assertNull($summary['retirementPlan']['secureIncomeMonthly']);
		self::assertNull($summary['retirementPlan']['secureIncomeDiscounted']);
		self::assertSame(0, $summary['retirementPlan']['bridgeYears']);
		self::assertSame(100_000_000, $summary['fireNumber']['minor']);
	}

	public function testInflationFeedsRealReturnOnly(): void
	{
		$summary = $this->service($this->workspace(['fireInflationBp' => 300]))->summary(7, 'alice');
		self::assertSame(388, $summary['retirementPlan']['realReturnBp']);
		self::assertSame(300, $summary['retirementPlan']['inflationBp']);
		// The FI target stays today's money: same as at 0 % inflation.
		self::assertSame(100_000_000, $summary['fireNumber']['minor']);
	}

	public function testProjectedStateShipsFiDateProjectionAndLevers(): void
	{
		// Default workspace: €100k invested, €1M target, real 4.9 %, no
		// contributions → ln(10)/ln(1.049) ≈ 48.13 y → FI month 2075-02.
		$summary = $this->service($this->workspace())->summary(7, 'alice');

		self::assertSame('projected', $summary['status']);
		self::assertSame(48.13, $summary['yearsToFi']);
		self::assertSame('2075-02', $summary['fiYearMonth']);

		$projection = $summary['projection'];
		self::assertIsArray($projection);
		self::assertSame(40, $projection['points'][40]['years']);
		self::assertCount(41, $projection['points']);
		self::assertNull($projection['reachedYearIndex']);
		self::assertLessThan(100_000_000, $projection['points'][40]['valueMinor']);
		self::assertSame('compound_annual_contributions', $summary['projectionMethod']);

		// Save-more lever: €100/mo floor on zero savings → ≈44 y, still earlier.
		$levers = $summary['levers'];
		self::assertIsArray($levers);
		self::assertSame(10_000, $levers['saveMore']['extraMonthlyMinor']);
		self::assertNotNull($levers['saveMore']['yearsToFi']);
		self::assertLessThan($summary['yearsToFi'], $levers['saveMore']['yearsToFi']);
		// Spend-less lever: retirement spending × 0.9 → target €900k.
		self::assertSame(9_000, $levers['spendLess']['factorBp']);
		self::assertSame(3_600_000, $levers['spendLess']['retirementSpendingMinor']);
		self::assertSame(90_000_000, $levers['spendLess']['fireNumberMinor']);
		self::assertSame(90_000_000, $levers['spendLess']['calculatedFireNumberMinor']);
	}

	public function testProjectedStateShipsMilestoneLadderAndChartHistory(): void
	{
		// fire-milestones-2026-12-26: same €100k/€1M/4.9% vector as above.
		// Growth-only crossing years: €250k in y20, €500k in y34; the top
		// two rungs stay honest nulls inside the 40-year horizon.
		$summary = $this->service($this->workspace())->summary(7, 'alice');

		$milestones = $summary['milestones'];
		self::assertIsArray($milestones);
		self::assertSame(['quarter', 'half', 'threequarters', 'goal'], array_column($milestones, 'key'));
		self::assertSame([25_000_000, 50_000_000, 75_000_000, 100_000_000], array_column($milestones, 'targetMinor'));
		self::assertSame([20, 34, null, null], array_column($milestones, 'reachedYear'));
		self::assertSame('2046-12', $milestones[0]['reachedYearMonth']);
		self::assertNull($milestones[2]['reachedYearMonth']);

		// DB-less unit context: recorded dots degrade to an empty list
		// instead of breaking the payload (mapper is null here).
		self::assertSame([], $summary['projection']['history']);
	}

	public function testOwnNumberKeepsComparisonAndLeverHonesty(): void
	{
		// Hero is the own €200k; the calculated €1M stays for comparison.
		$summary = $this->service($this->workspace([
			'fireNumberOverrideMinor' => 20_000_000,
		]))->summary(7, 'alice');

		self::assertSame('yours', $summary['fireNumberSource']);
		self::assertSame(20_000_000, $summary['fireNumber']['minor']);
		self::assertSame(100_000_000, $summary['calculatedFireNumber']['minor']);

		// ln(2)/ln(1.049) ≈ 14.49 y → FI month 2041-06; chart reaches in year 15.
		self::assertSame(14.49, $summary['yearsToFi']);
		self::assertSame('2041-06', $summary['fiYearMonth']);
		self::assertSame(15, $summary['projection']['reachedYearIndex']);
		self::assertCount(16, $summary['projection']['points']);

		// Own number stands under the spend-less lever; only the calculated
		// comparison drops.
		self::assertSame(20_000_000, $summary['levers']['spendLess']['fireNumberMinor']);
		self::assertSame(90_000_000, $summary['levers']['spendLess']['calculatedFireNumberMinor']);
	}

	public function testNeverStateGetsSaveMoreLeverButNoFiDate(): void
	{
		// Nothing invested + no savings pace → "never"; the save-more lever
		// shows a finite horizon, the FI date and spend-less stay honest.
		$summary = $this->service($this->workspace([
			'fireInvestedMinor' => 0,
		]))->summary(7, 'alice');

		self::assertSame('never', $summary['status']);
		self::assertNull($summary['yearsToFi']);
		self::assertNull($summary['fiYearMonth']);
		self::assertNotNull($summary['levers']['saveMore']['yearsToFi']);
		self::assertNull($summary['levers']['spendLess']['yearsToFi']);
		// Chart still ships: a flat €0 line under the goal, bounded by horizon.
		self::assertCount(41, $summary['projection']['points']);
		self::assertNull($summary['projection']['reachedYearIndex']);
	}

	public function testReachedStateEmitsNoLeversOrFiDate(): void
	{
		$summary = $this->service($this->workspace([
			'fireSecureIncomeMonthlyMinor' => 333_334,
			'fireSecureIncomeStartsYears' => 0,
		]))->summary(7, 'alice');

		self::assertSame('reached', $summary['status']);
		self::assertNull($summary['levers']);
		self::assertNull($summary['projection']);
		self::assertNull($summary['milestones']);
		self::assertNull($summary['fiYearMonth']);
	}

	public function testNoDataStateEmitsNoLeversOrProjection(): void
	{
		$summary = $this->service($this->workspace([
			'fireInvestedMinor' => null,
			'fireAnnualSpendingOverrideMinor' => null,
		]))->summary(7, 'alice');

		self::assertSame('no_data', $summary['status']);
		self::assertNull($summary['levers']);
		self::assertNull($summary['projection']);
		self::assertNull($summary['milestones']);
		self::assertNull($summary['fiYearMonth']);
	}

	public function testNoTargetEmitsNoVariantsAndPayloadStaysSmall(): void
	{
		$summary = $this->service($this->workspace([
			'fireSecureIncomeMonthlyMinor' => 333_334,
			'fireSecureIncomeStartsYears' => 0,
		]))->summary(7, 'alice');
		self::assertSame('reached', $summary['status']);
		self::assertNull($summary['variants']['lean']['fireNumber']);
		self::assertNull($summary['variants']['fat']['fireNumber']);
		// Payload budget (NFR Performance): < 4 KB.
		self::assertLessThan(4096, strlen((string)json_encode($summary)));
	}
}
