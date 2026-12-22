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
