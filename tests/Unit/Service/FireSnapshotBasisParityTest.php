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
 * The tracker snapshot basis must equal the live hero FI number for the same
 * post-save settings (spec fire-tracker-mobile MH-FT-02 "FI basis at save
 * time" + fire-planning-model-2026-12-21). A snapshot that disagrees with the
 * card is silent history corruption.
 */
final class FireSnapshotBasisParityTest extends TestCase
{
	/** @param array<string,mixed> $workspace */
	private function hero(array $workspace): array
	{
		$money = $this->createMock(MoneyService::class);
		$money->method('envelope')->willReturnCallback(
			static fn (int $minor, string $currency): array => ['minor' => $minor, 'currency' => $currency],
		);
		$summaries = $this->createMock(SummaryService::class);
		$summaries->method('loadTransactionsForRange')->willReturn([]);
		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->method('getForUser')->willReturn($workspace);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-21 12:00:00'));
		return (new FireService($money, $summaries, $workspaces, $time, null))->summary(7, 'alice');
	}

	/** @return array<string,mixed> */
	private function workspaceBeforeSave(): array
	{
		return [
			'id' => 7,
			'type' => WorkspaceService::TYPE_HOUSEHOLD,
			'currencyCode' => 'EUR',
			'fireModeEnabled' => true,
			'fireWithdrawalRateBp' => 400,
			'fireExpectedReturnBp' => 700,
			'fireInvestedMinor' => 10_000_000,
			'fireAnnualSpendingOverrideMinor' => null,
			'fireNumberOverrideMinor' => null,
			'fireCoastHorizonYears' => null,
			'fireExcludedCategoryIds' => [],
			'fireRetirementLines' => [],
			'fireSecureIncomeMonthlyMinor' => null,
			'fireSecureIncomeStartsYears' => null,
			'fireInflationBp' => 200,
		];
	}

	public function testSnapshotBasisEqualsHeroForPlanningModelVector(): void
	{
		$updates = [
			'fire_annual_override_minor' => 4_000_000,
			'fire_withdrawal_rate_bp' => 400,
			'fire_retirement_lines' => '[{"label":"Health insurance","amountMinor":2400000},{"label":"Commute","amountMinor":-600000}]',
			'fire_secure_monthly_minor' => 100_000,
			'fire_secure_starts_years' => 10,
			'fire_inflation_bp' => 300,
		];
		$after = WorkspaceService::fireWorkspaceAfterUpdates($this->workspaceBeforeSave(), $updates);
		$hero = $this->hero($after);

		$service = (new \ReflectionClass(WorkspaceService::class))->newInstanceWithoutConstructor();
		$method = new \ReflectionMethod(WorkspaceService::class, 'fireNumberMinorAtSnapshot');
		$snapshotBasis = $method->invoke($service, 7, $this->workspaceBeforeSave(), $updates);

		self::assertSame($hero['fireNumber']['minor'], $snapshotBasis);
		// Independent literal: S = 4,000,000 + 2,400,000 − 600,000 = 5,800,000,
		// P = 1,200,000/yr, N = 10, w = 4% → (5,800,000 − 1,200,000·1.04⁻¹⁰)/0.04.
		self::assertSame(124_733_075, $snapshotBasis);
	}

	public function testSnapshotBasisEqualsHeroForOwnNumber(): void
	{
		$updates = [
			'fire_number_override_minor' => 85_000_000,
			'fire_secure_monthly_minor' => 100_000,
			'fire_secure_starts_years' => 10,
		];
		$after = WorkspaceService::fireWorkspaceAfterUpdates($this->workspaceBeforeSave(), $updates);
		$hero = $this->hero($after);

		$service = (new \ReflectionClass(WorkspaceService::class))->newInstanceWithoutConstructor();
		$method = new \ReflectionMethod(WorkspaceService::class, 'fireNumberMinorAtSnapshot');
		$snapshotBasis = $method->invoke($service, 7, $this->workspaceBeforeSave(), $updates);

		self::assertSame($hero['fireNumber']['minor'], $snapshotBasis);
		self::assertSame(85_000_000, $snapshotBasis);
	}
}
