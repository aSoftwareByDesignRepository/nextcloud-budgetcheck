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
	 * Pure pension-bridge math (spec FM-03): with S = retirement spending,
	 * P = annual secure income (today's money), N = years until it starts and
	 * w = withdrawal rate, v = 1/(1+w)^N:
	 *  - bridge       = S·(1−v)/w          capital needed before the pension starts
	 *  - discounted   = P·v                the pension's value in today's money
	 *  - closed form  = max(0, S−P·v)/w     target once the pension pays
	 *  - target       = max(bridge, closed form)  (pension never pays during the bridge)
	 *
	 * Legacy-exact when P = 0 (target 0, callers keep their own S/w). Unit-pinned
	 * against the identity bridge + discounted gap·v^N = closed form.
	 *
	 * @return array{bridgeMinor:int,targetMinor:int,discountedIncomeMinor:int}
	 */
	public static function pensionTarget(int $annualSpendingMinor, int $secureIncomeAnnualMinor, int $withdrawalRateBp, int $pensionYears): array
	{
		$spending = max(0, $annualSpendingMinor);
		$income = max(0, $secureIncomeAnnualMinor);
		$years = max(0, min(60, $pensionYears));
		if ($spending <= 0 || $income <= 0 || $withdrawalRateBp <= 0) {
			return ['bridgeMinor' => 0, 'targetMinor' => 0, 'discountedIncomeMinor' => 0];
		}
		$w = $withdrawalRateBp / 10000;
		$v = 1 / ((1 + $w) ** $years);
		$bridge = (int)round($spending * (1 - $v) / $w);
		$discounted = (int)round($income * $v);
		$closedForm = (int)round(max(0, $spending - $income * $v) / $w);
		return [
			'bridgeMinor' => $bridge,
			'targetMinor' => max($closedForm, $bridge),
			'discountedIncomeMinor' => $discounted,
		];
	}

	/**
	 * Pure FIRE calculator. All money in minor units; floats only in the
	 * display-grade outputs (progressRatio, savingsRateRatio, yearsToFi).
	 *
	 * @return array{fireNumberMinor:int, calculatedFireNumberMinor:int,
	 *   fireNumberOverrideMinor:?int, investedMinor:int, investedSet:bool,
	 *   progressRatio:?float, monthlySavingsMinor:int, savingsRateRatio:?float,
	 *   yearsToFi:?float, status:string, leanFireNumberMinor:?int,
	 *   fatFireNumberMinor:?int, coastFireNumberMinor:?int,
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
		?int $secureIncomeMonthlyMinor = null,
		int $secureIncomeStartsYears = 0,
		int $inflationBp = 0,
	): array {
		$investedSet = $investedMinor !== null;
		$principal = max(0, $investedMinor ?? 0);
		$calculatedFireNumber = 0;
		if ($annualSpendingMinor > 0 && $withdrawalRateBp > 0) {
			$calculatedFireNumber = (int)round($annualSpendingMinor * 10000 / $withdrawalRateBp);
		}
		// Secure income (pension, rental…) is a floor: today's value of the
		// income that starts N years after retiring is subtracted from the
		// target. target = (S − P·v^N)/w with v = 1/(1+w) is exactly
		// "bridge the gap years + fund the rest after the pension"
		// (identity unit-pinned). Zero income keeps the legacy math exact.
		$secureIncomeAnnual = max(0, (int)($secureIncomeMonthlyMinor ?? 0)) * 12;
		$pensionYears = max(0, min(60, $secureIncomeStartsYears));
		$w = $withdrawalRateBp / 10000;
		$calculatedWithoutSecureIncome = $calculatedFireNumber;
		$pension = self::pensionTarget($annualSpendingMinor, $secureIncomeAnnual, $withdrawalRateBp, $pensionYears);
		$bridgeCapital = $pension['bridgeMinor'];
		$secureIncomeDiscounted = $pension['discountedIncomeMinor'];
		if ($secureIncomeAnnual > 0 && $w > 0) {
			// The pension cannot pay during the bridge years before it starts:
			// bridge capital is a floor, so P>S can never fake `reached`.
			$calculatedFireNumber = $pension['targetMinor'];
		}
		// Own FIRE number (fire-settings-block spec): a positive user-entered
		// target replaces the calculated hero number everywhere derived;
		// unset/zero keeps the calculation.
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

		// Real return for the projection: the target and the savings are in
		// today's money, so a nominal return would credit inflation as growth.
		$realReturnBp = $expectedReturnBp;
		if ($inflationBp > 0) {
			$real = ((1 + $expectedReturnBp / 10000) / (1 + $inflationBp / 10000)) - 1;
			$realReturnBp = (int)round($real * 10000);
		}

		$status = 'projected';
		$yearsToFi = null;
		if ($fireNumber <= 0) {
			// A pension that fully covers a real spending plan is achieved,
			// not "no data"; no spending at all still means no data.
			if ($annualSpendingMinor > 0 && $secureIncomeAnnual > 0) {
				$status = 'reached';
				$yearsToFi = 0.0;
			} else {
				$status = 'no_data';
			}
		} elseif ($principal >= $fireNumber) {
			$status = 'reached';
			$yearsToFi = 0.0;
		} else {
			$contributions = max(0, $trailingNet); // per year
			$r = max(0, $realReturnBp) / 10000;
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
		// With an own number or a secure-income floor the variants derive from
		// the effective target; otherwise the legacy spending formula is
		// preserved exactly. No target → no variants (nothing to derive from).
		$variant = static function (int $factorBp) use ($fireNumber, $ownNumber, $secureIncomeAnnual, $annualSpendingMinor, $withdrawalRateBp): ?int {
			if ($fireNumber <= 0) {
				return null;
			}
			if ($ownNumber !== null || $secureIncomeAnnual > 0) {
				return (int)round($fireNumber * $factorBp / 10000);
			}
			return ($annualSpendingMinor > 0 && $withdrawalRateBp > 0)
				? (int)round($annualSpendingMinor * $factorBp / $withdrawalRateBp)
				: 0;
		};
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
			'calculatedWithoutSecureIncomeMinor' => $calculatedWithoutSecureIncome,
			'secureIncomeAnnualMinor' => $secureIncomeAnnual,
			'secureIncomeDiscountedMinor' => $secureIncomeDiscounted,
			'bridgeYears' => $secureIncomeAnnual > 0 ? $pensionYears : 0,
			'bridgeCapitalMinor' => $bridgeCapital,
			'realReturnBp' => $realReturnBp,
		];
	}

	/**
	 * Yearly projection of the invested pile (fire-area-redesign-2026-12-26).
	 * Same convention as the years-to-FI closed form: v₀ = principal,
	 * vₙ = vₙ₋₁·(1+r) + c (annual contribution at year end), so the curve and
	 * the headline number agree by construction. Negative/zero growth and
	 * contributions clamp like compute() (r = max(0, real), c = max(0, net)).
	 * Stops at the first year the pile reaches the target, or at the horizon.
	 * When the target is already reached, a short margin window is emitted so
	 * the chart still shows something meaningful instead of one dot.
	 *
	 * @return array{points:list<array{years:int,valueMinor:int}>,reachedYearIndex:?int}
	 */
	public static function projectionSeries(int $principalMinor, int $annualContribMinor, int $realReturnBp, int $targetMinor, int $horizonYears = 40): array
	{
		$horizon = max(1, min(60, $horizonYears));
		$r = max(0, $realReturnBp) / 10000;
		$contrib = max(0, $annualContribMinor);
		$value = max(0, $principalMinor);
		$reachedIdx = ($targetMinor > 0 && $value >= $targetMinor) ? 0 : null;
		$end = $reachedIdx === 0 ? min(5, $horizon) : $horizon;
		$points = [['years' => 0, 'valueMinor' => $value]];
		for ($y = 1; $y <= $end; $y++) {
			$value = (int)round($value * (1 + $r)) + $contrib;
			$points[] = ['years' => $y, 'valueMinor' => $value];
			if ($reachedIdx === null && $targetMinor > 0 && $value >= $targetMinor) {
				$reachedIdx = $y;
				break;
			}
		}
		return ['points' => $points, 'reachedYearIndex' => $reachedIdx];
	}

	/**
	 * Recorded-history dots for the path chart (fire-milestones-2026-12-26):
	 * each real snapshot becomes a point at fractional years ≤ 0 relative to
	 * today, so the model curve and the truth meet on one axis. Window is
	 * clamped at −10 years — older snapshots stay in the tracker block
	 * instead of squishing the axis.
	 *
	 * @param list<array{recordedAt:string,investedMinor:int,fireNumberMinor:int}> $snapshots
	 * @return list<array{years:float,valueMinor:int,recordedAt:string}> ascending by date
	 */
	public static function projectionHistory(array $snapshots, \DateTimeImmutable $now): array
	{
		$nowTs = $now->getTimestamp();
		$points = [];
		foreach ($snapshots as $snap) {
			$recordedAt = (string)($snap['recordedAt'] ?? '');
			$ts = strtotime($recordedAt);
			if ($ts === false || !isset($snap['investedMinor'])) {
				continue;
			}
			$years = min(0, ($ts - $nowTs) / 31557600);
			if ($years < -10) {
				continue;
			}
			$points[] = [
				'years' => round($years, 2),
				'valueMinor' => (int)$snap['investedMinor'],
				'recordedAt' => $recordedAt,
			];
		}
		return $points;
	}

	/**
	 * Milestone ladder for the /fire strip (fire-milestones-2026-12-26):
	 * quarter / half / three quarters of the effective target plus the
	 * coast number where configured — near goals before the distant one
	 * (goal-gradient motivation). `reachedYear` is the first projection
	 * index whose pile crosses the target: 0 when today's pile already
	 * covers it, null when the emitted series never reaches it.
	 * `reachedYearMonth` is the same month-precision convention as
	 * fiYearMonth (web and mobile must never recompute it themselves).
	 * Sorted ascending by amount; a coast number landing exactly on a
	 * fraction collapses onto the coast key.
	 *
	 * @param array{points:list<array{years:int,valueMinor:int}>} $projection
	 * @return list<array{key:string,targetMinor:int,reachedYear:?int,reachedYearMonth:?string}>
	 */
	public static function milestones(array $projection, int $fireNumberMinor, ?int $coastFireNumberMinor, \DateTimeImmutable $now): array
	{
		$defs = [
			['quarter', (int)round($fireNumberMinor * 0.25)],
			['half', (int)round($fireNumberMinor * 0.5)],
			['threequarters', (int)round($fireNumberMinor * 0.75)],
			['goal', $fireNumberMinor],
		];
		if ($coastFireNumberMinor !== null && $coastFireNumberMinor > 0) {
			$defs[] = ['coast', $coastFireNumberMinor];
		}
		usort($defs, static fn (array $a, array $b): int => $a[1] <=> $b[1]);

		$out = [];
		foreach ($defs as [$key, $target]) {
			if ($target <= 0) {
				continue;
			}
			// A coast number landing on a fraction collapses onto the coast
			// key — but the goal keeps its own name: when coast ≡ goal
			// (0 % real return) the top rung stays "FIRE number".
			if (!in_array($key, ['coast', 'goal'], true) && $coastFireNumberMinor !== null && $target === $coastFireNumberMinor) {
				continue;
			}
			foreach ($out as $existing) {
				if ($existing['targetMinor'] === $target) {
					continue 2;
				}
			}
			$reached = null;
			foreach ($projection['points'] as $pt) {
				if ((int)$pt['valueMinor'] >= $target) {
					$reached = (int)$pt['years'];
					break;
				}
			}
			$out[] = [
				'key' => $key,
				'targetMinor' => $target,
				'reachedYear' => $reached,
				'reachedYearMonth' => $reached !== null && $reached > 0
					? $now->modify('first day of this month')->modify('+' . ($reached * 12) . ' months')->format('Y-m')
					: null,
			];
		}
		return $out;
	}

	/**
	 * What-if levers for the /fire page (fire-area-redesign-2026-12-26):
	 * "save more each month" and "plan on less retirement spending", each
	 * recomputed through {@see compute()} so the numbers can never fork the
	 * real formula (NN-05). Returns null for states where levers do not
	 * teach anything (no target yet, already reached).
	 *
	 * @param array<string,mixed> $model resolved workspace model
	 * @param array<string,mixed> $calc compute() result for the real inputs
	 * @return ?array{saveMore:array{extraMonthlyMinor:int,yearsToFi:?float,status:string},
	 *   spendLess:array{factorBp:int,retirementSpendingMinor:int,fireNumberMinor:int,
	 *   calculatedFireNumberMinor:int,yearsToFi:?float,status:string}}
	 */
	private static function levers(array $model, array $calc, int $trailingIncomeMinor, int $trailingExpenseMinor, int $decimals): ?array
	{
		$status = (string)$calc['status'];
		if (($calc['fireNumberMinor'] ?? 0) <= 0 || ($status !== 'projected' && $status !== 'never')) {
			return null;
		}
		$invested = $model['investedMinor'] !== null ? (int)$model['investedMinor'] : null;
		$override = $model['fireNumberOverrideMinor'] !== null ? (int)$model['fireNumberOverrideMinor'] : null;
		$secureMonthly = $model['secureIncomeMonthlyMinor'] !== null ? (int)$model['secureIncomeMonthlyMinor'] : null;
		$coast = $model['coastHorizonYears'] !== null ? (int)$model['coastHorizonYears'] : null;
		$secureYears = (int)($model['secureIncomeStartsYears'] ?? 0);
		$inflation = (int)$model['inflationBp'];
		$w = (int)$model['withdrawalRateBp'];
		$r = (int)$model['expectedReturnBp'];

		// Save more: 25 % on top of the current pace, floored at 100 major
		// units so a zero-savings household still gets an actionable lever.
		$extraMonthly = max(
			(int)round(max(0, $calc['monthlySavingsMinor']) * 0.25),
			100 * (10 ** $decimals)
		);
		$saveMoreCalc = self::compute(
			(int)$model['retirementSpendingMinor'],
			$w,
			$r,
			$invested,
			$trailingIncomeMinor + $extraMonthly * 12,
			$trailingExpenseMinor,
			$coast,
			$override,
			$secureMonthly,
			$secureYears,
			$inflation
		);

		// Spend less later: retirement spending at 90 %; with an own number the
		// hero target stands but the calculated comparison still moves.
		$spendLessSpending = (int)round(max(0, (int)$model['retirementSpendingMinor']) * 0.9);
		$spendLessCalc = self::compute(
			$spendLessSpending,
			$w,
			$r,
			$invested,
			$trailingIncomeMinor,
			$trailingExpenseMinor,
			$coast,
			$override,
			$secureMonthly,
			$secureYears,
			$inflation
		);

		return [
			'saveMore' => [
				'extraMonthlyMinor' => $extraMonthly,
				'yearsToFi' => $saveMoreCalc['yearsToFi'],
				'status' => $saveMoreCalc['status'],
			],
			'spendLess' => [
				'factorBp' => 9000,
				'retirementSpendingMinor' => $spendLessSpending,
				'fireNumberMinor' => $spendLessCalc['fireNumberMinor'],
				'calculatedFireNumberMinor' => $spendLessCalc['calculatedFireNumberMinor'],
				'yearsToFi' => $spendLessCalc['yearsToFi'],
				'status' => $spendLessCalc['status'],
			],
		];
	}

	/**
	 * Resolve the FIRE model inputs from a hydrated workspace plus the
	 * trailing-window totals. Single source of truth for the live hero
	 * (`summary()`) and the tracker snapshot basis
	 * (`WorkspaceService::fireNumberMinorAtSnapshot()`), so recorded history
	 * can never drift from what the card shows: retirement-plan lines raise
	 * the spending basis, secure income lowers the target and inflation only
	 * feeds the projection. Pure.
	 *
	 * @param array<string,mixed> $workspace post-save FIRE settings (hydrated camelCase)
	 * @return array{annualSpendingMinor:int, annualSpendingOverrideMinor:?int,
	 *   rawRetirementSpendingMinor:int, retirementSpendingMinor:int,
	 *   retirementLines:list<array<string,mixed>>, withdrawalRateBp:int,
	 *   expectedReturnBp:int, investedMinor:?int, coastHorizonYears:?int,
	 *   fireNumberOverrideMinor:?int, secureIncomeMonthlyMinor:?int,
	 *   secureIncomeStartsYears:int, inflationBp:int}
	 */
	public static function modelForWorkspace(array $workspace, int $trailingIncomeMinor, int $trailingExpenseMinor): array
	{
		$override = isset($workspace['fireAnnualSpendingOverrideMinor']) && $workspace['fireAnnualSpendingOverrideMinor'] !== null
			? (int)$workspace['fireAnnualSpendingOverrideMinor']
			: null;
		$annualSpending = $override ?? $trailingExpenseMinor;
		$planLines = is_array($workspace['fireRetirementLines'] ?? null) ? $workspace['fireRetirementLines'] : [];
		$rawRetirementSpending = $annualSpending;
		foreach ($planLines as $line) {
			if (is_array($line) && isset($line['amountMinor'])) {
				$rawRetirementSpending += (int)$line['amountMinor'];
			}
		}
		return [
			'annualSpendingMinor' => $annualSpending,
			'annualSpendingOverrideMinor' => $override,
			'rawRetirementSpendingMinor' => $rawRetirementSpending,
			'retirementSpendingMinor' => max(0, $rawRetirementSpending),
			'retirementLines' => $planLines,
			'withdrawalRateBp' => (int)($workspace['fireWithdrawalRateBp'] ?? WorkspaceService::FIRE_DEFAULT_WITHDRAWAL_BP),
			'expectedReturnBp' => (int)($workspace['fireExpectedReturnBp'] ?? WorkspaceService::FIRE_DEFAULT_RETURN_BP),
			'investedMinor' => isset($workspace['fireInvestedMinor']) && $workspace['fireInvestedMinor'] !== null
				? (int)$workspace['fireInvestedMinor']
				: null,
			'coastHorizonYears' => isset($workspace['fireCoastHorizonYears']) && $workspace['fireCoastHorizonYears'] !== null
				? (int)$workspace['fireCoastHorizonYears']
				: null,
			'fireNumberOverrideMinor' => isset($workspace['fireNumberOverrideMinor']) && $workspace['fireNumberOverrideMinor'] !== null
				? (int)$workspace['fireNumberOverrideMinor']
				: null,
			'secureIncomeMonthlyMinor' => isset($workspace['fireSecureIncomeMonthlyMinor']) && $workspace['fireSecureIncomeMonthlyMinor'] !== null
				? (int)$workspace['fireSecureIncomeMonthlyMinor']
				: null,
			'secureIncomeStartsYears' => isset($workspace['fireSecureIncomeStartsYears']) && $workspace['fireSecureIncomeStartsYears'] !== null
				? (int)$workspace['fireSecureIncomeStartsYears']
				: null,
			'inflationBp' => isset($workspace['fireInflationBp']) && $workspace['fireInflationBp'] !== null
				? (int)$workspace['fireInflationBp']
				: WorkspaceService::FIRE_INFLATION_DEFAULT_BP,
		];
	}

	/**
	 * Compute from an already-resolved model ({@see modelForWorkspace}).
	 *
	 * @param array<string,mixed> $model
	 * @return array<string,mixed> {@see compute()} result
	 */
	public static function computeFromModel(array $model, int $trailingIncomeMinor, int $trailingExpenseMinor): array
	{
		return self::compute(
			(int)$model['retirementSpendingMinor'],
			(int)$model['withdrawalRateBp'],
			(int)$model['expectedReturnBp'],
			$model['investedMinor'] !== null ? (int)$model['investedMinor'] : null,
			$trailingIncomeMinor,
			$trailingExpenseMinor,
			$model['coastHorizonYears'] !== null ? (int)$model['coastHorizonYears'] : null,
			$model['fireNumberOverrideMinor'] !== null ? (int)$model['fireNumberOverrideMinor'] : null,
			$model['secureIncomeMonthlyMinor'] !== null ? (int)$model['secureIncomeMonthlyMinor'] : null,
			(int)($model['secureIncomeStartsYears'] ?? 0),
			(int)$model['inflationBp'],
		);
	}

	/**
	 * FI target (minor) for a workspace: exactly the hero's fire number,
	 * used by the tracker snapshot basis so history agrees with the card.
	 *
	 * @param array<string,mixed> $workspace post-save FIRE settings (hydrated camelCase)
	 */
	public static function targetMinorForWorkspace(array $workspace, int $trailingIncomeMinor, int $trailingExpenseMinor): int
	{
		$model = self::modelForWorkspace($workspace, $trailingIncomeMinor, $trailingExpenseMinor);
		return (int)self::computeFromModel($model, $trailingIncomeMinor, $trailingExpenseMinor)['fireNumberMinor'];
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

		// One model for the hero and the tracker snapshot basis: the same
		// resolved inputs feed both, so a recorded fire_number_minor can
		// never disagree with what the card shows for the same settings.
		$model = self::modelForWorkspace($workspace, $income, $expense);
		$calc = self::computeFromModel($model, $income, $expense);
		$override = $model['annualSpendingOverrideMinor'];
		$annualSpending = $model['annualSpendingMinor'];
		$source = $override !== null ? 'override' : 'trailing12';
		$invested = $model['investedMinor'];
		$withdrawalBp = $model['withdrawalRateBp'];
		$returnBp = $model['expectedReturnBp'];
		$planLines = $model['retirementLines'];
		$rawRetirementSpending = $model['rawRetirementSpendingMinor'];
		$retirementSpending = $model['retirementSpendingMinor'];
		$secureIncomeMonthly = $model['secureIncomeMonthlyMinor'];
		$secureIncomeStarts = $model['secureIncomeStartsYears'];
		$inflationBp = $model['inflationBp'];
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

		// FI date (fire-area-redesign-2026-12-26 FM-02): month precision only —
		// the estimate does not deserve day granularity. Projected status only.
		$fiYearMonth = null;
		if ($calc['status'] === 'projected' && $calc['yearsToFi'] !== null) {
			$months = (int)ceil((float)$calc['yearsToFi'] * 12);
			$fiYearMonth = $now->modify('first day of this month')
				->modify('+' . $months . ' months')
				->format('Y-m');
		}

		// Path chart (FM-03): yearly pile projection vs the target line. Same
		// contributions + real return as the years-to-FI math so curve and
		// headline can never disagree.
		$decimals = (int)($workspace['currencyDecimals'] ?? 2);
		$projection = null;
		if ($calc['investedSet'] && $calc['fireNumberMinor'] > 0) {
			$projection = self::projectionSeries(
				$calc['investedMinor'],
				max(0, $income - $expense),
				$calc['realReturnBp'],
				$calc['fireNumberMinor']
			);
			$projection['history'] = self::projectionHistory($snapshots, $now);
		}

		// Milestone ladder (fire-milestones-2026-12-26): quarter/half/three
		// quarters of the *effective* number plus the coast target — the
		// hero and the ladder can never disagree on the target (AC-10.1).
		$milestones = $projection !== null
			? self::milestones($projection, $calc['fireNumberMinor'], $calc['coastFireNumberMinor'], $now)
			: null;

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
					'fireNumber' => $calc['leanFireNumberMinor'] !== null
						? $this->money->envelope($calc['leanFireNumberMinor'], $currency)
						: null,
					'spendingFactorBp' => self::LEAN_FACTOR_BP,
				],
				'fat' => [
					'fireNumber' => $calc['fatFireNumberMinor'] !== null
						? $this->money->envelope($calc['fatFireNumberMinor'], $currency)
						: null,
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
			'retirementPlan' => [
				'baseAnnualSpending' => $this->money->envelope($annualSpending, $currency),
				// Not `static`: the closure uses $this->money.
				'lines' => array_values(array_map(fn (array $line): array => [
					'label' => (string)$line['label'],
					'amount' => $this->money->envelope((int)$line['amountMinor'], $currency),
				], array_filter($planLines, static fn ($line): bool => is_array($line) && isset($line['label'], $line['amountMinor'])))),
				'rawRetirementSpending' => $this->money->envelope($rawRetirementSpending, $currency),
				'retirementSpending' => $this->money->envelope($retirementSpending, $currency),
				'secureIncomeMonthly' => $secureIncomeMonthly !== null
					? $this->money->envelope($secureIncomeMonthly, $currency)
					: null,
				'secureIncomeStartsYears' => $secureIncomeStarts,
				'secureIncomeDiscounted' => $secureIncomeMonthly !== null && $secureIncomeMonthly > 0
					? $this->money->envelope($calc['secureIncomeDiscountedMinor'], $currency)
					: null,
				'inflationBp' => $inflationBp,
				'realReturnBp' => $calc['realReturnBp'],
				'fireNumberWithoutSecureIncome' => $this->money->envelope($calc['calculatedWithoutSecureIncomeMinor'], $currency),
				'bridgeYears' => $calc['bridgeYears'],
				'bridgeCapital' => $this->money->envelope($calc['bridgeCapitalMinor'], $currency),
			],
			'history' => $history,
			'changeSinceFirst' => $changeSinceFirst,
			'fiYearMonth' => $fiYearMonth,
			'projection' => $projection,
			'milestones' => $milestones,
			'levers' => self::levers($model, $calc, $income, $expense, $decimals),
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
