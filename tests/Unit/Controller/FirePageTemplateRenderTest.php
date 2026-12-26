<?php

declare(strict_types=1);

namespace OCA\BudgetCheck\Tests\Unit\Controller;

use PHPUnit\Framework\TestCase;

/**
 * Renders templates/fire.php through real PHP includes (no Nextcloud kernel)
 * and asserts the tracker-history block emits interpolated values.
 *
 * Guards the {placeholder} + vsprintf footgun: PHP t() routes parameters
 * through vsprintf only, so a {name} msgid passed as second t() argument is
 * echoed literally (2026-12-25 regression: "{amount} nach gebuchten
 * Sparüberträgen ({contributions} eingezahlt)" shipped verbatim on /fire).
 */
final class FirePageTemplateRenderTest extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		require_once dirname(__DIR__, 2) . '/Unit/Support/template_stubs.php';
	}

	private function l10n(): object
	{
		// Faithful to OC\L10N\L10NString::__toString(): the parameter array goes
		// through vsprintf only; {name} placeholders are never substituted.
		return new class {
			/** @param array<int|string, mixed> $parameters */
			public function t(string $text, array $parameters = []): string
			{
				return $parameters === [] ? $text : vsprintf($text, $parameters);
			}

			public function l(string $type, mixed $data = null, array $options = []): string
			{
				return (string)$data;
			}

			public function getLanguageCode(): string
			{
				return 'en';
			}
		};
	}

	private function localeFormat(): object
	{
		return new class {
			public function locale(): string
			{
				return 'en';
			}

			public function formatDate(string $isoDate, string $width = 'long'): string
			{
				return $isoDate === '' ? '' : '[' . $isoDate . ']';
			}

			public function formatYearMonth(string $yearMonth): string
			{
				return $yearMonth;
			}

			public function formatMoney(int $minor, string $currency, int $decimals = 2): string
			{
				$sign = $minor < 0 ? '-' : '';
				return $sign . '€' . number_format(abs($minor) / (10 ** $decimals), $decimals, '.', ',');
			}
		};
	}

	private function envelope(int $minor): array
	{
		return [
			'minor' => $minor,
			'currency' => 'EUR',
			'decimal' => number_format($minor / 100, 2, '.', ''),
			'decimals' => 2,
		];
	}

	private function renderPage(array $fire): string
	{
		$_ = [
			'pageId' => 'fire',
			'pageTitle' => 'FIRE',
			'workspace' => ['id' => 1, 'name' => 'Home', 'type' => 'household', 'currencyCode' => 'EUR'],
			'workspaces' => [],
			'navigation' => [],
			'urls' => ['settingsSections' => ['fire' => '/settings/fire']],
			'canManageWorkspace' => true,
			'clientHints' => ['locale' => 'en', 'htmlLang' => 'en-US', 'timezone' => 'Europe/Berlin'],
			'localeFormat' => $this->localeFormat(),
			'fire' => $fire,
		];
		$l = $this->l10n();
		ob_start();
		try {
			include dirname(__DIR__, 3) . '/templates/fire.php';
		} finally {
			$html = (string)ob_get_clean();
		}
		return $html;
	}

	private function firePayload(array $overrides = []): array
	{
		return array_merge([
			'enabled' => true,
			'status' => 'projected',
			'investedSet' => true,
			'invested' => $this->envelope(26_000_00),
			'fireNumber' => $this->envelope(100_000_00),
			'fireNumberSource' => 'calculated',
			'calculatedFireNumber' => $this->envelope(100_000_00),
			'progressRatio' => 0.26,
			'withdrawalRateBp' => 400,
			'expectedReturnBp' => 700,
			'retirementPlan' => ['lines' => [], 'inflationBp' => 200],
			'history' => [],
			'changeSinceFirst' => null,
		], $overrides);
	}

	public function testTrackerHistoryInterpolatesChangeAndGrowth(): void
	{
		$html = $this->renderPage($this->firePayload([
			'history' => [
				['recordedAt' => '2026-12-20', 'invested' => $this->envelope(25_000_00), 'fireNumber' => $this->envelope(100_000_00), 'progressRatio' => 0.25],
				['recordedAt' => '2026-12-24', 'invested' => $this->envelope(26_000_00), 'fireNumber' => $this->envelope(100_000_00), 'progressRatio' => 0.26],
			],
			'changeSinceFirst' => [
				'from' => '2026-12-20',
				'to' => '2026-12-24',
				'change' => $this->envelope(1_000_00),
				'contributions' => $this->envelope(600_00),
				'growth' => $this->envelope(400_00),
				'months' => 0.1,
			],
		]));

		// The regression this guards: {amount}/{contributions}/{date} are
		// interpolated server-side, never echoed literally.
		self::assertStringNotContainsString('{amount}', $html);
		self::assertStringNotContainsString('{contributions}', $html);
		self::assertStringNotContainsString('{date}', $html);
		// Change line carries signed Δ and the baseline date; the growth line
		// carries growth (Δ − contributions) — never raw change (NN-FT-04).
		self::assertStringContainsString('+€1,000.00 since [2026-12-20]', $html);
		self::assertStringContainsString('+€400.00 after booked savings transfers (€600.00 paid in)', $html);
		// Rows render date · invested · progress, newest first.
		self::assertMatchesRegularExpression('/\[2026-12-24\] · €26,000\.00 · 26%/', $html);
		self::assertMatchesRegularExpression('/\[2026-12-20\] · €25,000\.00 · 25%/', $html);
		// With history present the empty-hint must not render.
		self::assertStringNotContainsString('bc-fire-empty-history', $html);
		self::assertStringNotContainsString('History starts with your next saved invested amount.', $html);
	}

	public function testSingleSnapshotListsRowButHidesStats(): void
	{
		$html = $this->renderPage($this->firePayload([
			'history' => [
				['recordedAt' => '2026-12-20', 'invested' => $this->envelope(25_000_00), 'fireNumber' => $this->envelope(100_000_00), 'progressRatio' => 0.25],
			],
			'changeSinceFirst' => [
				'from' => '2026-12-20',
				'to' => '2026-12-20',
				'change' => $this->envelope(0),
				'contributions' => $this->envelope(0),
				'growth' => $this->envelope(0),
				'months' => 0,
			],
		]));

		self::assertStringContainsString('[2026-12-20] · €25,000.00 · 25%', $html);
		self::assertStringNotContainsString('bc-fire-change-since-first', $html);
		self::assertStringNotContainsString('bc-fire-empty-history', $html);
	}

	public function testEmptyHistoryWithInvestedSetShowsHonestHint(): void
	{
		$html = $this->renderPage($this->firePayload(['history' => [], 'investedSet' => true]));

		self::assertStringContainsString('id="bc-fire-empty-history"', $html);
		self::assertStringContainsString('History starts with your next saved invested amount.', $html);
		self::assertStringNotContainsString('bc-fire-tracker-row', $html);
	}

	public function testTrackerBlockHiddenWhenNothingRecorded(): void
	{
		$html = $this->renderPage($this->firePayload(['history' => [], 'investedSet' => false]));

		self::assertStringNotContainsString('bc-fire-tracker-title', $html);
		self::assertStringNotContainsString('History starts with your next saved invested amount.', $html);
	}

	public function testOwnNumberShowsCalculatedComparisonAndNewSectionsInterpolate(): void
	{
		// FM-01/FM-02/FM-03/FM-04 (fire-area-redesign-2026-12-26): an own
		// number must not hide the calculated figure, the FI date, the path
		// chart + its data table, and the lever cards all interpolate.
		$html = $this->renderPage($this->firePayload([
			'fireNumberSource' => 'yours',
			'fireNumber' => $this->envelope(20_000_00),
			'calculatedFireNumber' => $this->envelope(100_000_00),
			'yearsToFi' => 14.49,
			'fiYearMonth' => '2041-06',
			'monthlySavings' => $this->envelope(500_00),
			'savingsRateRatio' => 0.2,
			'annualSpending' => $this->envelope(40_000_00),
			'annualSpendingSource' => 'override',
			'projection' => [
				'points' => [
					['years' => 0, 'valueMinor' => 26_000_00],
					['years' => 15, 'valueMinor' => 20_500_00],
				],
				'reachedYearIndex' => 1,
			],
			'levers' => [
				'saveMore' => ['extraMonthlyMinor' => 125_00, 'yearsToFi' => 13.0, 'status' => 'projected'],
				'spendLess' => [
					'factorBp' => 9000,
					'retirementSpendingMinor' => 36_000_00,
					'fireNumberMinor' => 20_000_00,
					'calculatedFireNumberMinor' => 90_000_00,
					'yearsToFi' => 14.2,
					'status' => 'projected',
				],
			],
			'retirementPlan' => ['lines' => [], 'inflationBp' => 200, 'realReturnBp' => 490],
		]));

		self::assertStringContainsString('Your own target', $html);
		self::assertStringContainsString('Your plan would calculate €100,000.00 — shown for comparison below.', $html);
		self::assertStringContainsString('14.5 years', $html);
		self::assertStringContainsString('2041-06', $html);
		// Path chart: SVG with desc + the accessible data table (NN-10).
		self::assertStringContainsString('bc-fire-path__svg', $html);
		self::assertStringContainsString('bc-fire-path__table', $html);
		self::assertStringContainsString('€20,500.00', $html);
		self::assertStringContainsString('Goal €20,000.00', $html);
		// Levers interpolate; own-number spend-less copy keeps the own number.
		self::assertStringContainsString('Save €125.00 more each month', $html);
		self::assertStringContainsString('about 1.5 years earlier', $html);
		self::assertStringContainsString('drop to €90,000.00', $html);
		self::assertStringContainsString('own number €20,000.00 stands', $html);
		// No named placeholder ever reaches the page (NN-09).
		foreach (['{amount}', '{calc}', '{own}', '{start}', '{target}', '{years}', '{date}', '{return}'] as $ph) {
			self::assertStringNotContainsString($ph, $html);
		}
	}

	public function testNeverStateChartAndLeverCopyStaysHonest(): void
	{
		$html = $this->renderPage($this->firePayload([
			'status' => 'never',
			'yearsToFi' => null,
			'invested' => $this->envelope(0),
			'progressRatio' => 0.0,
			'projection' => [
				'points' => [
					['years' => 0, 'valueMinor' => 0],
					['years' => 40, 'valueMinor' => 0],
				],
				'reachedYearIndex' => null,
			],
			'levers' => [
				'saveMore' => ['extraMonthlyMinor' => 100_00, 'yearsToFi' => 78.0, 'status' => 'projected'],
				'spendLess' => [
					'factorBp' => 9000,
					'retirementSpendingMinor' => 36_000_00,
					'fireNumberMinor' => 90_000_00,
					'calculatedFireNumberMinor' => 90_000_00,
					'yearsToFi' => null,
					'status' => 'never',
				],
			],
			'retirementPlan' => ['lines' => [], 'inflationBp' => 200, 'realReturnBp' => 490],
		]));

		self::assertStringContainsString('stays below the goal of €100,000.00 for the next 40 years', $html);
		self::assertStringContainsString('turns “never” into about 78 years', $html);
		self::assertStringContainsString('still has to grow to it', $html);
		foreach (['{amount}', '{start}', '{target}', '{years}'] as $ph) {
			self::assertStringNotContainsString($ph, $html);
		}
	}

	public function testMilestonesAndRecordedDotsRenderInterpolated(): void
	{
		// fire-milestones-2026-12-26 (FM-08…FM-10): the strip, the today
		// rule + recorded dots, and the tabulated rows all come from the
		// same payload — and every label/ETA is interpolated server-side.
		$html = $this->renderPage($this->firePayload([
			'projection' => [
				'points' => [
					['years' => 0, 'valueMinor' => 26_000_00],
					['years' => 10, 'valueMinor' => 50_000_00],
					['years' => 20, 'valueMinor' => 110_000_00],
				],
				'reachedYearIndex' => 2,
				'history' => [
					['years' => -1.0, 'valueMinor' => 24_000_00, 'recordedAt' => '2025-12-20'],
					['years' => -0.02, 'valueMinor' => 25_500_00, 'recordedAt' => '2026-12-20'],
				],
			],
			'milestones' => [
				['key' => 'quarter', 'targetMinor' => 25_000_00, 'reachedYear' => 0, 'reachedYearMonth' => null],
				['key' => 'half', 'targetMinor' => 50_000_00, 'reachedYear' => 3, 'reachedYearMonth' => '2029-12'],
				['key' => 'goal', 'targetMinor' => 100_000_00, 'reachedYear' => null, 'reachedYearMonth' => null],
			],
		]));

		// Strip: title, per-rung state chips, next-milestone ETA sentence.
		self::assertStringContainsString('bc-fire-milestones', $html);
		self::assertStringContainsString('A quarter of the way', $html);
		self::assertStringContainsString('Halfway there', $html);
		self::assertStringContainsString('FIRE number', $html);
		self::assertStringContainsString('bc-fire-milestone--passed', $html);
		self::assertStringContainsString('bc-fire-milestone--next', $html);
		self::assertStringContainsString('bc-fire-milestone--future', $html);
		self::assertStringContainsString('passed', $html);
		self::assertStringContainsString('Next milestone: Halfway there — around 2029-12.', $html);
		// SVG: today rule + one circle per recorded snapshot.
		self::assertStringContainsString('bc-fire-path__today', $html);
		self::assertSame(2, substr_count($html, 'bc-fire-path__recorded"'));
		self::assertStringContainsString('>today</text>', $html);
		self::assertStringContainsString('Dots mark amounts you recorded yourself.', $html);
		// Whatever is drawn is tabulated (FM-08 honesty).
		self::assertStringContainsString('bc-fire-path__table--recorded', $html);
		self::assertStringContainsString('Recorded progress', $html);
		self::assertMatchesRegularExpression('/\[2025-12-20\].*€24,000\.00/s', $html);
		self::assertMatchesRegularExpression('/\[2026-12-20\].*€25,500\.00/s', $html);
		foreach (['{milestone}', '{date}'] as $ph) {
			self::assertStringNotContainsString($ph, $html);
		}
	}

	public function testMilestoneNextLineShowsNeverTailWithoutDate(): void
	{
		// AC-10.2: an unreached rung inside the horizon gets the honest
		// "not reached" tail, not a clamped far-future date (NN-10).
		$html = $this->renderPage($this->firePayload([
			'status' => 'never',
			'yearsToFi' => null,
			'invested' => $this->envelope(0),
			'progressRatio' => 0.0,
			'projection' => [
				'points' => [
					['years' => 0, 'valueMinor' => 0],
					['years' => 40, 'valueMinor' => 0],
				],
				'reachedYearIndex' => null,
			],
			'milestones' => [
				['key' => 'quarter', 'targetMinor' => 25_000_00, 'reachedYear' => null, 'reachedYearMonth' => null],
				['key' => 'goal', 'targetMinor' => 100_000_00, 'reachedYear' => null, 'reachedYearMonth' => null],
			],
		]));

		self::assertStringContainsString('Next milestone: A quarter of the way — not reached at this pace.', $html);
		// No history shipped → no dots, no today rule, no recorded table.
		self::assertStringNotContainsString('bc-fire-path__recorded', $html);
		self::assertStringNotContainsString('bc-fire-path__today', $html);
		self::assertStringNotContainsString('table--recorded', $html);
	}

	public function testMilestonesHiddenWithoutLadderAndStripNeedsNoProjection(): void
	{
		// No milestones key at all → no strip, and the page still renders.
		$html = $this->renderPage($this->firePayload());
		self::assertStringNotContainsString('bc-fire-milestones', $html);
	}

	public function testBridgeSentenceInterpolatesPlaceholders(): void
	{
		$html = $this->renderPage($this->firePayload([
			'retirementPlan' => [
				'lines' => [],
				'inflationBp' => 200,
				'secureIncomeMonthly' => $this->envelope(2_000_00),
				'secureIncomeStartsYears' => 5,
				'secureIncomeDiscounted' => $this->envelope(100_000_00),
				'fireNumberWithoutSecureIncome' => $this->envelope(120_000_00),
				'bridgeYears' => 5,
				'bridgeCapital' => $this->envelope(120_000_00),
			],
		]));

		self::assertStringNotContainsString('{years}', $html);
		self::assertStringNotContainsString('{bridge}', $html);
		self::assertStringContainsString('Secure income starts in 5 years. Until then €120,000.00 covers the gap.', $html);
	}
}
