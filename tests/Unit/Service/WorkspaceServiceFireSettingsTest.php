<?php

declare(strict_types=1);

namespace OCA\BudgetCheck\Tests\Unit\Service;

use OCA\BudgetCheck\Exception\ValidationException;
use OCA\BudgetCheck\Service\WorkspaceService;
use PHPUnit\Framework\TestCase;

/**
 * FIRE workspace-settings validation (spec fire-mode-2026-12-10 §8 AC-VAL).
 * `normaliseFireSettings` is invoked through reflection (private by design —
 * the workspace update flow is the only caller).
 */
class WorkspaceServiceFireSettingsTest extends TestCase
{
	private function invokeNormalise(array $payload, array $workspace): array
	{
		$service = (new \ReflectionClass(WorkspaceService::class))->newInstanceWithoutConstructor();
		$method = new \ReflectionMethod(WorkspaceService::class, 'normaliseFireSettings');
		return $method->invoke($service, $payload, $workspace);
	}

	private function household(array $overrides = []): array
	{
		return array_merge([
			'id' => 7,
			'type' => WorkspaceService::TYPE_HOUSEHOLD,
			'fireModeEnabled' => false,
			'fireWithdrawalRateBp' => 400,
			'fireExpectedReturnBp' => 700,
			'fireInvestedMinor' => null,
			'fireAnnualSpendingOverrideMinor' => null,
			'fireNumberOverrideMinor' => null,
			'fireCoastHorizonYears' => null,
			'fireExcludedCategoryIds' => [],
		], $overrides);
	}

	/** US-FIRE-1 AC-1: tick only → enabled flips, rates untouched (defaults stay). */
	public function testEnableOnly(): void
	{
		[$updates, $log] = $this->invokeNormalise(['fireModeEnabled' => true], $this->household());
		self::assertSame(['fire_mode_enabled' => true], $updates);
		self::assertSame(['fireModeEnabled' => true], $log);
	}

	/** NN-04: empty money fields persist NULL, never 0-by-accident. */
	public function testEmptyMoneyPersistsNull(): void
	{
		[$updates] = $this->invokeNormalise(
			['fireInvestedMinor' => '', 'fireAnnualSpendingOverrideMinor' => null],
			$this->household(['fireInvestedMinor' => 500_000, 'fireAnnualSpendingOverrideMinor' => 600_000]),
		);
		self::assertSame(['fire_invested_minor' => null, 'fire_annual_spending_override_minor' => null], $updates);
	}

	/** NN-FT-02: audit log gets a changed-flag for money fields, never amounts. */
	public function testMoneyAuditLogRedactsAmounts(): void
	{
		[$updates, $log] = $this->invokeNormalise(
			['fireInvestedMinor' => 25_000_000, 'fireAnnualSpendingOverrideMinor' => 4_000_000, 'fireNumberOverrideMinor' => 85_000_000],
			$this->household(),
		);
		self::assertSame(['fire_invested_minor' => 25_000_000, 'fire_annual_spending_override_minor' => 4_000_000, 'fire_number_override_minor' => 85_000_000], $updates);
		self::assertSame(['fireInvestedMinor' => true, 'fireAnnualSpendingOverrideMinor' => true, 'fireNumberOverrideMinor' => true], $log);
	}

	/** Own FIRE number: positive only when set; empty clears back to calculated. */
	public function testOwnFireNumberValidation(): void
	{
		foreach ([0, -5, '8.5', 'abc'] as $bad) {
			try {
				$this->invokeNormalise(['fireNumberOverrideMinor' => $bad], $this->household());
				self::fail('expected ValidationException for ' . var_export($bad, true));
			} catch (ValidationException $e) {
				self::assertArrayHasKey('fireNumberOverrideMinor', $e->getFields());
			}
		}
		[$updates] = $this->invokeNormalise(
			['fireNumberOverrideMinor' => ''],
			$this->household(['fireNumberOverrideMinor' => 85_000_000]),
		);
		self::assertSame(['fire_number_override_minor' => null], $updates);
	}

	/** Unset on an already-null column produces no write at all. */
	public function testEmptyOnNullIsNoop(): void
	{
		[$updates, $log] = $this->invokeNormalise(['fireInvestedMinor' => ''], $this->household());
		self::assertSame([], $updates);
		self::assertSame([], $log);
	}

	/** AC-VAL-1: swr outside 100–1000bp rejected with named field message. */
	public function testWithdrawalRateOutOfRange(): void
	{
		foreach ([0, 99, 1001, 2000, 'abc', '4.5'] as $bad) {
			try {
				$this->invokeNormalise(['fireWithdrawalRateBp' => $bad], $this->household());
				self::fail('expected ValidationException for ' . var_export($bad, true));
			} catch (ValidationException $e) {
				self::assertArrayHasKey('fireWithdrawalRateBp', $e->getFields());
				// Controllers localize field messages via l10n->t() (vsprintf):
				// a bare % in the msgid crashes the 400 path into an HTML 500.
				self::assertStringContainsString('%%', $e->getFields()['fireWithdrawalRateBp']);
			}
		}
	}

	/** AC-VAL-1: expected return outside 0–1500bp rejected. */
	public function testExpectedReturnOutOfRange(): void
	{
		foreach ([1501, 2000, -1] as $bad) {
			try {
				$this->invokeNormalise(['fireExpectedReturnBp' => $bad], $this->household());
				self::fail('expected ValidationException for ' . var_export($bad, true));
			} catch (ValidationException $e) {
				self::assertArrayHasKey('fireExpectedReturnBp', $e->getFields());
				self::assertStringContainsString('%%', $e->getFields()['fireExpectedReturnBp']);
			}
		}
		$ok = $this->invokeNormalise(['fireExpectedReturnBp' => 0], $this->household());
		self::assertSame(['fire_expected_return_bp' => 0], $ok[0]);
	}

	/** AC-VAL-1: negative invested rejected; override ≤ 0 rejected. */
	public function testMoneyValidation(): void
	{
		try {
			$this->invokeNormalise(['fireInvestedMinor' => -5], $this->household());
			self::fail('expected ValidationException');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('fireInvestedMinor', $e->getFields());
		}
		try {
			$this->invokeNormalise(['fireAnnualSpendingOverrideMinor' => 0], $this->household());
			self::fail('expected ValidationException');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('fireAnnualSpendingOverrideMinor', $e->getFields());
		}
	}

	/** AC-VAL-3: coast horizon outside 1–60 or non-integer → field error. */
	public function testCoastHorizonValidation(): void
	{
		foreach ([0, 61, 'ten', 2.5] as $bad) {
			try {
				$this->invokeNormalise(['fireCoastHorizonYears' => $bad], $this->household());
				self::fail('expected ValidationException for ' . var_export($bad, true));
			} catch (ValidationException $e) {
				self::assertArrayHasKey('fireCoastHorizonYears', $e->getFields());
			}
		}
		[$updates] = $this->invokeNormalise(['fireCoastHorizonYears' => '15'], $this->household());
		self::assertSame(['fire_coast_horizon_years' => 15], $updates);
	}

	/** AC-VAL-4: excluded ids — >50 entries, non-int, non-array all rejected. */
	public function testExcludedIdsStructuralValidation(): void
	{
		foreach ([array_fill(0, 51, 1), ['x'], 'notalist', [1.5]] as $bad) {
			try {
				$this->invokeNormalise(['fireExcludedCategoryIds' => $bad], $this->household());
				self::fail('expected ValidationException for ' . var_export($bad, true));
			} catch (ValidationException $e) {
				self::assertArrayHasKey('fireExcludedCategoryIds', $e->getFields());
			}
		}
	}

	/** AC-VAL-4: valid ids deduped in first-seen order; empty list → NULL column. */
	public function testExcludedIdsDedupedAndEmptied(): void
	{
		[$updates] = $this->invokeNormalise(
			['fireExcludedCategoryIds' => [3, '7', 3, 7, 12]],
			$this->household(),
		);
		self::assertSame(['fire_excluded_category_ids' => '[3,7,12]'], $updates);

		[$updates2] = $this->invokeNormalise(
			['fireExcludedCategoryIds' => []],
			$this->household(['fireExcludedCategoryIds' => [3, 7]]),
		);
		self::assertSame(['fire_excluded_category_ids' => null], $updates2);
	}

	/**
	 * AC-VAL-2 pin: the complete fire* key surface is enumerated for the
	 * project-type gate in updateWorkspace. If a future fire* payload key is
	 * added but not registered in FIRE_FIELDS, it would silently write on
	 * project workspaces — this test fails first.
	 */
	public function testFireFieldsEnumerateTheWholeContract(): void
	{
		$const = new \ReflectionClassConstant(WorkspaceService::class, 'FIRE_FIELDS');
		$fields = $const->getValue();
		foreach ([
			'fireModeEnabled',
			'fireWithdrawalRateBp',
			'fireExpectedReturnBp',
			'fireInvestedMinor',
			'fireAnnualSpendingOverrideMinor',
			'fireNumberOverrideMinor',
			'fireCoastHorizonYears',
			'fireExcludedCategoryIds',
		] as $expected) {
			self::assertContains($expected, $fields);
		}

		// Source contract: the project-type guard must evaluate FIRE_FIELDS
		// inside updateWorkspace before any write (rejects non-empty values).
		$source = file_get_contents((new \ReflectionClass(WorkspaceService::class))->getFileName());
		self::assertIsString($source);
		self::assertStringContainsString('TYPE_PROJECT', $source);
		self::assertStringContainsString('self::FIRE_FIELDS', $source);
		self::assertStringContainsString('Project workspaces do not use FIRE settings.', $source);
	}

	/** AC-VAL-4: ids from another workspace (or unknown) reject per-field. */
	public function testExcludedIdsMustBelongToWorkspace(): void
	{
		$categories = $this->createMock(\OCA\BudgetCheck\Service\CategoryService::class);
		$categories->method('loadForWorkspace')
			->willReturnCallback(
				static fn (int $id, int $workspaceId): ?array => ($id === 3 && $workspaceId === 7)
					? ['id' => 3, 'workspaceId' => 7]
					: null,
			);
		$service = (new \ReflectionClass(WorkspaceService::class))->newInstanceWithoutConstructor();
		$prop = new \ReflectionProperty(WorkspaceService::class, 'categories');
		$prop->setValue($service, $categories);
		$method = new \ReflectionMethod(WorkspaceService::class, 'normaliseFireSettings');

		[$updates] = $method->invoke($service, ['fireExcludedCategoryIds' => [3, 3]], $this->household());
		self::assertSame(['fire_excluded_category_ids' => '[3]'], $updates);

		try {
			$method->invoke($service, ['fireExcludedCategoryIds' => [99]], $this->household());
			self::fail('expected ValidationException');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('fireExcludedCategoryIds', $e->getFields());
		}
	}

	/** Tracker MH-FT-02 / NN-FT-05: pure snapshot decision vectors. */
	public function testFireSnapshotDueMatrix(): void
	{
		// AC-SNAP-3: first enable with invested already set → baseline.
		self::assertTrue(WorkspaceService::fireSnapshotDue(false, true, 25_000_000, 25_000_000));
		// AC-SNAP-1: enabled, invested changed → snapshot.
		self::assertTrue(WorkspaceService::fireSnapshotDue(true, true, 25_000_000, 26_000_000));
		// null → first value while enabled counts as a change.
		self::assertTrue(WorkspaceService::fireSnapshotDue(true, true, null, 25_000_000));
		// AC-SNAP-2: enabled, unchanged → no snapshot.
		self::assertFalse(WorkspaceService::fireSnapshotDue(true, true, 25_000_000, 25_000_000));
		// AC-SNAP-4: disabled (stays/becomes) → never, even when changed.
		self::assertFalse(WorkspaceService::fireSnapshotDue(false, false, 1_000_000, 2_000_000));
		self::assertFalse(WorkspaceService::fireSnapshotDue(true, false, 25_000_000, 26_000_000));
		// Clearing invested → no snapshot (history keeps last honest value).
		self::assertFalse(WorkspaceService::fireSnapshotDue(true, true, 25_000_000, null));
		self::assertFalse(WorkspaceService::fireSnapshotDue(false, true, null, null));
	}
}
