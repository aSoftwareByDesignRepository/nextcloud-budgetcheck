<?php
/**
 * FIRE area (spec: planning/features/budgetcheck/fire-planning-model-2026-12-21,
 * redesign: planning/features/budgetcheck/fire-area-redesign-2026-12-26).
 *
 * The household's freedom plan: the glance (number, progress, years + FI date),
 * the pace stats, the projected path chart, the levers that move the answer,
 * the honest breakdown (own number vs calculated), the walkthrough, and the
 * manager-only plan editor. Shown only for household workspaces with FIRE
 * enabled (PageController::fire redirects every other state).
 *
 * Server-rendered from FireService::summary() so the page is complete on
 * first paint; js/fire.js owns only the dynamic line editor and the save.
 * No FIRE math lives in the client (NN-05): chart points, levers and the FI
 * date all ship in the payload.
 *
 * @var array $_
 * @var \OCP\IL10N $l
 */

use OCA\BudgetCheck\Service\WorkspaceService;

$workspace = $_['workspace'];
$fire = is_array($_['fire'] ?? null) ? $_['fire'] : [];
$enabled = !empty($fire['enabled']);
$canManage = !empty($_['canManageWorkspace']);
$plan = is_array($fire['retirementPlan'] ?? null) ? $fire['retirementPlan'] : [];
$lines = is_array($plan['lines'] ?? null) ? $plan['lines'] : [];
$secureMonthly = $plan['secureIncomeMonthly'] ?? null;
$secureStarts = $plan['secureIncomeStartsYears'] ?? null;
$inflationBp = (int)($plan['inflationBp'] ?? WorkspaceService::FIRE_INFLATION_DEFAULT_BP);
$bridgeYears = (int)($plan['bridgeYears'] ?? 0);
$withdrawalBp = (int)($fire['withdrawalRateBp'] ?? WorkspaceService::FIRE_DEFAULT_WITHDRAWAL_BP);
$returnBp = (int)($fire['expectedReturnBp'] ?? WorkspaceService::FIRE_DEFAULT_RETURN_BP);
$fiYearMonth = $fire['fiYearMonth'] ?? null;


?>

<?php include __DIR__ . '/common/page-start.php'; ?>

<?php
// Formatting/derived helpers run after page-start defined $localeFormat.
$money = static function ($env) use ($localeFormat): string {
	if (!is_array($env) || !isset($env['minor'])) {
		return '–';
	}
	return $localeFormat->formatMoney((int)$env['minor'], (string)($env['currency'] ?? 'EUR'), (int)($env['decimals'] ?? 2));
};
$currency = (string)($fire['fireNumber']['currency'] ?? $workspace['currencyCode'] ?? 'EUR');
$decimals = (int)($fire['fireNumber']['decimals'] ?? 2);
$moneyMinor = static fn (int $minor): string => $localeFormat->formatMoney($minor, $currency, $decimals);
$number = static function (float $value, int $digits = 1) use ($localeFormat): string {
	if (class_exists(\NumberFormatter::class)) {
		$fmt = new \NumberFormatter($localeFormat->locale(), \NumberFormatter::DECIMAL);
		$fmt->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, $digits);
		$fmt->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, 0);
		$out = $fmt->format($value);
		if (is_string($out) && $out !== '') {
			return $out;
		}
	}
	return rtrim(rtrim(number_format($value, $digits, '.', ''), '0'), '.');
};
$percent = static fn (int $bp): string => $number($bp / 100, 2) . '%';
$pct = static fn ($ratio): string => ($ratio === null) ? '–' : ((int)round(((float)$ratio) * 100)) . '%';
$decimal = static fn ($env): string => is_array($env) && isset($env['decimal']) ? (string)$env['decimal'] : '';
// Signed money for the change/growth lines: negative formats carry their own
// minus, positive/zero get an explicit '+' (mirrors the card renderer).
$signed = static function ($env) use ($money): string {
	if (!is_array($env) || !isset($env['minor'])) {
		return '–';
	}
	return ((int)$env['minor'] < 0 ? '' : '+') . $money($env);
};
$fmtDate = static function ($iso) use ($localeFormat): string {
	$iso = trim((string)$iso);
	return $iso === '' ? '' : $localeFormat->formatDate($iso, 'medium');
};
$fmtYearMonth = static function ($ym) use ($localeFormat): string {
	$ym = trim((string)$ym);
	return $ym === '' ? '' : $localeFormat->formatYearMonth($ym);
};

$progress = $fire['progressRatio'] ?? null;
$pctNum = $progress === null ? null : (int)round(((float)$progress) * 100);
$capped = $pctNum === null ? null : min(100, $pctNum);
$years = $fire['yearsToFi'] ?? null;
$status = (string)($fire['status'] ?? '');
$ownNumber = ($fire['fireNumberSource'] ?? '') === 'yours';
$calculated = is_array($fire['calculatedFireNumber'] ?? null) ? $fire['calculatedFireNumber'] : null;
$hasCalculated = is_array($calculated) && (int)($calculated['minor'] ?? 0) > 0;
$monthlySavings = $fire['monthlySavings'] ?? null;
$savingsRate = $fire['savingsRateRatio'] ?? null;
$annualSpending = $fire['annualSpending'] ?? null;
$invested = $fire['invested'] ?? null;
$rawSpending = $plan['rawRetirementSpending'] ?? null;
$planNegative = is_array($rawSpending) && (int)($rawSpending['minor'] ?? 0) < 0;
$hasPlan = $lines !== []
	|| $secureMonthly !== null
	|| $secureStarts !== null
	|| $inflationBp !== WorkspaceService::FIRE_INFLATION_DEFAULT_BP;
$editorOpen = !$hasPlan || $planNegative;
$loadFailed = !empty($fire['loadFailed']);
$history = is_array($fire['history'] ?? null) ? $fire['history'] : [];
$changeSince = is_array($fire['changeSinceFirst'] ?? null) ? $fire['changeSinceFirst'] : null;
$variants = is_array($fire['variants'] ?? null) ? $fire['variants'] : [];
$levers = is_array($fire['levers'] ?? null) ? $fire['levers'] : null;
$projection = is_array($fire['projection'] ?? null) ? $fire['projection'] : null;
$projPoints = is_array($projection['points'] ?? null) ? $projection['points'] : [];
$projReachedIdx = $projection['reachedYearIndex'] ?? null;
$histPoints = is_array($projection['history'] ?? null) ? $projection['history'] : [];
$milestones = is_array($fire['milestones'] ?? null) ? $fire['milestones'] : [];
$targetMinor = is_array($fire['fireNumber'] ?? null) ? (int)$fire['fireNumber']['minor'] : 0;

// Chart geometry (SVG, server-rendered — NN-10: a real data table sits below).
$chart = null;
if ($projPoints !== [] && $targetMinor > 0) {
	$chartW = 720;
	$chartH = 300;
	$padL = 12;
	$padR = 16;
	$padT = 28;
	$padB = 44;
	$plotW = $chartW - $padL - $padR;
	$plotH = $chartH - $padT - $padB;
	$lastYear = max(1, (int)($projPoints[count($projPoints) - 1]['years'] ?? 1));
	// Recorded snapshots extend the domain into the past (years ≤ 0);
	// x = 0 is always "today" so dots left of it are honest history.
	$xMin = 0.0;
	foreach ($histPoints as $hp) {
		$xMin = min($xMin, (float)($hp['years'] ?? 0));
	}
	$maxVal = $targetMinor;
	foreach ($projPoints as $pt) {
		$maxVal = max($maxVal, (int)$pt['valueMinor']);
	}
	foreach ($histPoints as $hp) {
		$maxVal = max($maxVal, (int)$hp['valueMinor']);
	}
	$maxVal = (int)round($maxVal * 1.06);
	$span = max(1.0, $lastYear - $xMin);
	$cx = static fn (float $yr): float => $padL + (($yr - $xMin) / $span) * $plotW;
	$cy = static fn (int $v): float => $padT + $plotH - min(1, max(0, $v / $maxVal)) * $plotH;
	$polyline = [];
	foreach ($projPoints as $pt) {
		$polyline[] = round($cx((int)$pt['years']), 1) . ',' . round($cy((int)$pt['valueMinor']), 1);
	}
	$tickEvery = max(1, (int)ceil($lastYear / 6));
	$chart = [
		'w' => $chartW, 'h' => $chartH, 'padL' => $padL, 'padT' => $padT,
		'plotW' => $plotW, 'plotH' => $plotH, 'padB' => $padB,
		'lastYear' => $lastYear, 'xMin' => $xMin, 'maxVal' => $maxVal,
		'cx' => $cx, 'cy' => $cy, 'polyline' => implode(' ', $polyline),
		'tickEvery' => $tickEvery,
		'targetY' => $cy($targetMinor),
	];
}
?>

<?php if (!$enabled): ?>
	<section class="bc-card bc-empty" aria-labelledby="bc-fire-unavailable-title">
		<h2 id="bc-fire-unavailable-title"><?php p($loadFailed ? $l->t('Could not load your FIRE numbers right now.') : $l->t('FIRE is not set up yet')); ?></h2>
		<p><?php p($loadFailed
			? $l->t('Your settings are safe. Open the FIRE settings to check them, or try again later.')
			: $l->t('Turn FIRE on in the workspace settings to see your freedom plan.')); ?></p>
		<a class="button primary" href="<?php p((string)($_['urls']['settingsSections']['fire'] ?? '#')); ?>"><?php p($l->t('Open FIRE settings')); ?></a>
	</section>
<?php else: ?>
<div class="bc-fire-page">
	<section class="bc-card bc-section bc-fire-hero" aria-labelledby="bc-fire-page-title">
		<header class="bc-section__header">
			<div>
				<h2 id="bc-fire-page-title"><?php p($l->t('Your freedom plan')); ?></h2>
				<p class="bc-section__sub"><?php p($l->t('What you need, when you get there, and what it is based on.')); ?></p>
			</div>
			<?php if ($canManage): ?>
				<div class="bc-section__controls">
					<a class="button" href="#bc-fire-plan-editor" data-bc-fire-edit><?php p($l->t('Edit plan')); ?></a>
				</div>
			<?php endif; ?>
		</header>

		<div class="bc-fire-page__glance">
			<div class="bc-fire-page__hero">
				<?php if ($status === 'no_data'): ?>
					<p class="bc-fire__source"><?php p($l->t('Not enough spending recorded yet. Log expenses for a few months — or set your own FIRE number in the FIRE settings.')); ?></p>
					<p><a class="button" href="<?php p((string)($_['urls']['settingsSections']['fire'] ?? '#')); ?>"><?php p($l->t('Open FIRE settings')); ?></a></p>
				<?php else: ?>
					<p class="bc-insight__hero-label"><?php p($l->t('Your FIRE number')); ?></p>
					<p class="bc-fire__number" data-bc-fire-page-number><?php p($money($fire['fireNumber'] ?? null)); ?></p>
					<p class="bc-fire__source">
						<?php p($ownNumber ? $l->t('Your own target') : $l->t('Calculated from your plan')); ?>
					</p>
					<?php if ($ownNumber && $hasCalculated): ?>
						<p class="bc-fire__compare" data-bc-fire-calc-compare>
							<?php p(str_replace('{amount}', $money($calculated), $l->t('Your plan would calculate {amount} — shown for comparison below.'))); ?>
						</p>
					<?php endif; ?>
				<?php endif; ?>
			</div>
			<div class="bc-fire-page__meter">
				<?php if ($capped !== null): ?>
					<div class="bc-fire__track"
						role="progressbar"
						aria-label="<?php p($l->t('Progress towards your FIRE number')); ?>"
						aria-valuemin="0" aria-valuemax="100"
						aria-valuenow="<?php p((string)$capped); ?>"
						aria-valuetext="<?php p($pctNum . '%'); ?>">
						<span class="bc-fire__fill" aria-hidden="true" style="width: <?php p((string)$capped); ?>%;"></span>
					</div>
					<p class="bc-fire__meta">
						<strong><?php p($pctNum . '%'); ?></strong>
						<span><?php p($money($fire['invested'] ?? null) . ' / ' . $money($fire['fireNumber'] ?? null)); ?></span>
					</p>
				<?php else: ?>
					<p class="bc-field__hint"><?php p($l->t('Add what you have already invested in the FIRE settings to see your progress.')); ?></p>
				<?php endif; ?>

				<?php if ($status === 'reached'): ?>
					<p class="bc-fire__years"><?php p($l->t('You reached your goal. Your invested money covers it.')); ?></p>
				<?php elseif ($status === 'never'): ?>
					<p class="bc-field__hint"><?php p($l->t('At your current pace you spend what you earn. Save a little each month and this turns into years.')); ?></p>
				<?php elseif ($years !== null): ?>
					<p class="bc-fire__years" data-bc-fire-years><?php p($fiYearMonth !== null
						? str_replace(
							['{years}', '{date}'],
							[$number((float)$years), $fmtYearMonth($fiYearMonth)],
							$l->t('About {years} years to go at your current pace — around {date}.'))
						: str_replace('{years}', $number((float)$years), $l->t('About {years} years to go at your current saving pace.'))); ?></p>
				<?php endif; ?>
			</div>
		</div>

		<?php if ($status !== 'no_data'): ?>
		<dl class="bc-fire-stats" aria-label="<?php p($l->t('Your pace right now')); ?>">
			<div class="bc-fire-stat">
				<dt><?php p($l->t('You save per month')); ?></dt>
				<dd><?php p($money($monthlySavings)); ?></dd>
				<dd class="bc-fire-stat__hint"><?php p($l->t('What is left over each month, on average.')); ?></dd>
			</div>
			<div class="bc-fire-stat">
				<dt><?php p($l->t('Savings rate')); ?></dt>
				<dd><?php p($pct($savingsRate)); ?></dd>
				<dd class="bc-fire-stat__hint"><?php p($l->t('Out of every 100 you earn, this much stays with you.')); ?></dd>
			</div>
			<div class="bc-fire-stat">
				<dt><?php p($l->t('Spending per year')); ?></dt>
				<dd><?php p($money($annualSpending)); ?></dd>
				<dd class="bc-fire-stat__hint"><?php p(($fire['annualSpendingSource'] ?? '') === 'override'
					? $l->t('Your own setting from the FIRE settings.')
					: $l->t('Your real expenses of the last 12 months.')); ?></dd>
			</div>
			<div class="bc-fire-stat">
				<dt><?php p($l->t('Already invested')); ?></dt>
				<dd><?php p($invested !== null ? $money($invested) : '–'); ?></dd>
				<dd class="bc-fire-stat__hint"><?php p($l->t('Typed in by you — the app has no bank link.')); ?></dd>
			</div>
		</dl>
		<?php endif; ?>
	</section>

	<?php if ($chart !== null): ?>
	<section class="bc-card bc-section bc-fire-path" aria-labelledby="bc-fire-path-title">
		<h3 id="bc-fire-path-title" class="bc-fire-page__heading"><?php p($l->t('Your path there')); ?></h3>
		<p class="bc-field__hint bc-fire-page__subline"><?php p(str_replace(
			'{return}',
			$percent((int)($plan['realReturnBp'] ?? $returnBp)),
			$l->t('How your invested money grows if you keep saving at today\'s pace and it earns {return} per year after inflation.'))); ?></p>
		<?php if ($milestones !== []):
			$milestoneLabel = static function (string $key) use ($l): string {
				return match ($key) {
					'quarter' => $l->t('A quarter of the way'),
					'half' => $l->t('Halfway there'),
					'threequarters' => $l->t('Three quarters of the way'),
					'coast' => $l->t('Coast FIRE'),
					'goal' => $l->t('FIRE number'),
					default => $l->t('Milestone'),
				};
			};
			$nextMs = null;
			foreach ($milestones as $ms) {
				if (($ms['reachedYear'] ?? null) === null || (int)$ms['reachedYear'] > 0) {
					$nextMs = $ms;
					break;
				}
			}
		?>
		<div class="bc-fire-milestones" aria-labelledby="bc-fire-milestones-title">
			<h4 id="bc-fire-milestones-title" class="bc-fire-milestones__title"><?php p($l->t('Milestones')); ?></h4>
			<?php if ($nextMs !== null): ?>
				<p class="bc-fire-milestones__next"><?php
					$nextName = $milestoneLabel((string)$nextMs['key']);
					$nextYm = $nextMs['reachedYearMonth'] ?? null;
					if ($nextYm !== null) {
						p(str_replace(
							['{milestone}', '{date}'],
							[$nextName, $fmtYearMonth((string)$nextYm)],
							$l->t('Next milestone: {milestone} — around {date}.')));
					} else {
						p(str_replace(
							'{milestone}',
							$nextName,
							$l->t('Next milestone: {milestone} — not reached at this pace.')));
					}
				?></p>
			<?php endif; ?>
			<ol class="bc-fire-milestones__list">
				<?php foreach ($milestones as $ms):
					$ry = $ms['reachedYear'] ?? null;
					$msState = $ry === 0 ? 'passed'
						: ($nextMs !== null && $ms['key'] === $nextMs['key'] ? 'next' : 'future');
				?>
				<li class="bc-fire-milestone bc-fire-milestone--<?php p($msState); ?>"<?php if ($msState === 'next'): ?> aria-current="true"<?php endif; ?>>
					<span class="bc-fire-milestone__dot" aria-hidden="true"></span>
					<span class="bc-fire-milestone__name"><?php p($milestoneLabel((string)$ms['key'])); ?></span>
					<?php if ($msState === 'passed'): ?><span class="bc-fire-milestone__meta"><?php p($l->t('passed')); ?></span><?php endif; ?>
				</li>
				<?php endforeach; ?>
			</ol>
		</div>
		<?php endif; ?>
		<?php
			$chartTitle = $l->t('Projected growth of your invested money');
			$startEnv = $projPoints[0]['valueMinor'] ?? 0;
			$endEnv = $projPoints[count($projPoints) - 1]['valueMinor'] ?? 0;
			if ($status === 'reached') {
				$chartDesc = str_replace(
					['{start}', '{target}'],
					[$moneyMinor((int)$startEnv), $moneyMinor($targetMinor)],
					$l->t('Your pile of {start} is already above the goal of {target}.'));
			} elseif ($projReachedIdx !== null) {
				$chartDesc = str_replace(
					['{start}', '{target}', '{years}'],
					[$moneyMinor((int)$startEnv), $moneyMinor($targetMinor), $number((float)$years)],
					$l->t('Your pile starts at {start} and reaches the goal of {target} in about {years} years.'));
			} else {
				$chartDesc = str_replace(
					['{start}', '{target}', '{years}'],
					[$moneyMinor((int)$startEnv), $moneyMinor($targetMinor), (string)$chart['lastYear']],
					$l->t('Your pile starts at {start} and stays below the goal of {target} for the next {years} years.'));
			}
			if ($histPoints !== []) {
				$chartDesc .= ' ' . $l->t('Dots mark amounts you recorded yourself.');
			}
		?>
		<figure class="bc-fire-path__figure">
			<svg class="bc-fire-path__svg" viewBox="0 0 <?php p((string)$chart['w']); ?> <?php p((string)$chart['h']); ?>"
				role="img" aria-labelledby="bc-fire-path-svg-title bc-fire-path-svg-desc" preserveAspectRatio="xMidYMid meet">
				<title id="bc-fire-path-svg-title"><?php p($chartTitle); ?></title>
				<desc id="bc-fire-path-svg-desc"><?php p($chartDesc); ?></desc>
				<rect class="bc-fire-path__area" aria-hidden="true"
					x="<?php p((string)$chart['padL']); ?>" y="<?php p((string)$chart['padT']); ?>"
					width="<?php p((string)$chart['plotW']); ?>" height="<?php p((string)$chart['plotH']); ?>"></rect>
				<line class="bc-fire-path__target" aria-hidden="true"
					x1="<?php p((string)$chart['padL']); ?>" x2="<?php p((string)($chart['padL'] + $chart['plotW'])); ?>"
					y1="<?php p((string)round($chart['targetY'], 1)); ?>" y2="<?php p((string)round($chart['targetY'], 1)); ?>"></line>
				<polygon class="bc-fire-path__fill" aria-hidden="true"
					points="<?php p((string)$chart['padL']); ?>,<?php p((string)round($chart['cy'](0), 1)); ?> <?php p($chart['polyline']); ?> <?php p((string)round($chart['cx']($chart['lastYear']), 1)); ?>,<?php p((string)round($chart['cy'](0), 1)); ?>"></polygon>
				<polyline class="bc-fire-path__line" aria-hidden="true" points="<?php p($chart['polyline']); ?>"></polyline>
				<?php if ($chart['xMin'] < 0): ?>
					<line class="bc-fire-path__today" aria-hidden="true"
						x1="<?php p((string)round($chart['cx'](0.0), 1)); ?>" x2="<?php p((string)round($chart['cx'](0.0), 1)); ?>"
						y1="<?php p((string)$chart['padT']); ?>" y2="<?php p((string)($chart['padT'] + $chart['plotH'])); ?>"></line>
				<?php endif; ?>
				<?php foreach ($histPoints as $hp): ?>
					<circle class="bc-fire-path__recorded" aria-hidden="true"
						cx="<?php p((string)round($chart['cx']((float)$hp['years']), 1)); ?>"
						cy="<?php p((string)round($chart['cy']((int)$hp['valueMinor']), 1)); ?>" r="3.5"></circle>
				<?php endforeach; ?>
				<circle class="bc-fire-path__dot" aria-hidden="true"
					cx="<?php p((string)round($chart['cx'](0), 1)); ?>" cy="<?php p((string)round($chart['cy']((int)$startEnv), 1)); ?>" r="4"></circle>
				<?php if ($projReachedIdx !== null): ?>
					<circle class="bc-fire-path__flag" aria-hidden="true"
						cx="<?php p((string)round($chart['cx']((int)$projReachedIdx), 1)); ?>"
						cy="<?php p((string)round($chart['cy']((int)$projPoints[$projReachedIdx]['valueMinor']), 1)); ?>" r="5"></circle>
				<?php endif; ?>
				<text class="bc-fire-path__label bc-fire-path__label--target" x="<?php p((string)($chart['padL'] + 4)); ?>" y="<?php p((string)round($chart['targetY'] - 8, 1)); ?>"><?php p(str_replace('{amount}', $moneyMinor($targetMinor), $l->t('Goal {amount}'))); ?></text>
				<?php
					$axisY = $chart['padT'] + $chart['plotH'] + 24;
					for ($ty = 0; $ty <= $chart['lastYear']; $ty += $chart['tickEvery']):
				?>
					<text class="bc-fire-path__label" text-anchor="middle"
						x="<?php p((string)round($chart['cx']($ty), 1)); ?>" y="<?php p((string)$axisY); ?>"><?php p($chart['xMin'] < 0 && $ty === 0 ? $l->t('today') : (string)$ty); ?></text>
				<?php endfor; ?>
				<text class="bc-fire-path__label" text-anchor="middle"
					x="<?php p((string)round($chart['cx']($chart['lastYear']), 1)); ?>" y="<?php p((string)$axisY); ?>"><?php p((string)$chart['lastYear']); ?></text>
				<text class="bc-fire-path__label bc-fire-path__label--axis" text-anchor="middle"
					x="<?php p((string)round($chart['cx']($chart['lastYear'] / 2), 1)); ?>"
					y="<?php p((string)($chart['h'] - 6)); ?>"><?php p($l->t('years from now')); ?></text>
			</svg>
		</figure>
		<details class="bc-fire-path__data">
			<summary><?php p($l->t('Chart data')); ?></summary>
			<div class="bc-fire-page__how-body">
				<table class="bc-fire-path__table">
					<caption class="bc-sr-only"><?php p($chartTitle); ?></caption>
					<thead>
						<tr>
							<th scope="col"><?php p($l->t('Years from now')); ?></th>
							<th scope="col"><?php p($l->t('Your pile')); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ($projPoints as $pt): ?>
							<tr>
								<td><?php p((string)(int)$pt['years']); ?></td>
								<td><?php p($moneyMinor((int)$pt['valueMinor'])); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<?php if ($histPoints !== []): ?>
					<table class="bc-fire-path__table bc-fire-path__table--recorded">
						<caption class="bc-fire-path__recorded-caption"><?php p($l->t('Recorded progress')); ?></caption>
						<thead>
							<tr>
								<th scope="col"><?php p($l->t('Date')); ?></th>
								<th scope="col"><?php p($l->t('Your pile')); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ($histPoints as $hp): ?>
								<tr>
									<td><?php p($fmtDate((string)$hp['recordedAt'])); ?></td>
									<td><?php p($moneyMinor((int)$hp['valueMinor'])); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>
		</details>
	</section>
	<?php endif; ?>

	<?php if ($levers !== null || $variants !== []): ?>
	<section class="bc-card bc-section" aria-labelledby="bc-fire-levers-title">
		<h3 id="bc-fire-levers-title" class="bc-fire-page__heading"><?php p($l->t('How to get there sooner')); ?></h3>
		<p class="bc-field__hint bc-fire-page__subline"><?php p($l->t('Estimates on today\'s numbers — try the one you could actually change.')); ?></p>
		<div class="bc-fire-levers">
			<?php if ($levers !== null && is_array($levers['saveMore'] ?? null)): ?>
				<div class="bc-fire-lever">
					<p class="bc-fire-lever__title"><?php p(str_replace(
						'{amount}',
						$moneyMinor((int)$levers['saveMore']['extraMonthlyMinor']),
						$l->t('Save {amount} more each month'))); ?></p>
					<p class="bc-fire-lever__text"><?php
						$smYears = $levers['saveMore']['yearsToFi'] ?? null;
						if ($smYears !== null && $years !== null) {
							$delta = max(0, (float)$years - (float)$smYears);
							p(str_replace(
								'{years}',
								$number($delta),
								$l->t('You would be there about {years} years earlier.')));
						} elseif ($smYears !== null) {
							p(str_replace(
								'{years}',
								$number((float)$smYears),
								$l->t('That turns “never” into about {years} years.')));
						} else {
							p($l->t('Even that does not close the gap — the next lever matters more.'));
						}
					?></p>
				</div>
			<?php endif; ?>
			<?php if ($levers !== null && is_array($levers['spendLess'] ?? null)): ?>
				<div class="bc-fire-lever">
					<p class="bc-fire-lever__title"><?php p(str_replace(
						'{amount}',
						$moneyMinor((int)$levers['spendLess']['retirementSpendingMinor']),
						$l->t('Plan on {amount} retirement spending (−10%%)'))); ?></p>
					<p class="bc-fire-lever__text"><?php
						$slNumber = (int)$levers['spendLess']['fireNumberMinor'];
						$slCalc = (int)$levers['spendLess']['calculatedFireNumberMinor'];
						$slYears = $levers['spendLess']['yearsToFi'] ?? null;
						if ($ownNumber) {
							p(str_replace(
								['{calc}', '{own}'],
								[$moneyMinor($slCalc), $money($fire['fireNumber'] ?? null)],
								$l->t('The calculation would drop to {calc} — your own number {own} stands.')));
						} elseif ($slYears !== null && $years !== null) {
							p(str_replace(
								['{amount}', '{years}'],
								[$moneyMinor($slNumber), $number(max(0, (float)$years - (float)$slYears))],
								$l->t('You would need {amount} and be there about {years} years earlier.')));
						} elseif ($slYears !== null) {
							p(str_replace(
								'{amount}',
								$moneyMinor($slNumber),
								$l->t('You would need {amount} — and a savings pace to match.')));
						} else {
							p(str_replace(
								'{amount}',
								$moneyMinor($slNumber),
								$l->t('You would need {amount} — the pile still has to grow to it.')));
						}
					?></p>
				</div>
			<?php endif; ?>
			<?php
				$coast = is_array($variants['coast'] ?? null) ? $variants['coast'] : null;
				if ($coast !== null && is_array($coast['fireNumber'] ?? null) && (int)($coast['fireNumber']['minor'] ?? 0) > 0):
					$coastHorizon = $coast['horizonYears'] ?? null;
			?>
				<div class="bc-fire-lever">
					<p class="bc-fire-lever__title"><?php p($l->t('Coast FIRE')); ?></p>
					<p class="bc-fire-lever__text"><?php p(str_replace(
						['{amount}', '{years}'],
						[$money($coast['fireNumber']), (string)(int)$coastHorizon],
						$l->t('Have {amount} today and your money grows to the goal on its own — you could stop adding in {years} years.'))); ?></p>
				</div>
			<?php endif; ?>
		</div>
		<?php
			$lean = is_array($variants['lean'] ?? null) ? ($variants['lean']['fireNumber'] ?? null) : null;
			$fat = is_array($variants['fat'] ?? null) ? ($variants['fat']['fireNumber'] ?? null) : null;
			if ($lean !== null || $fat !== null):
		?>
		<div class="bc-fire-variants">
			<?php if ($lean !== null): ?>
				<div class="bc-fire-variant">
					<span class="bc-fire-variant__label"><?php p($l->t('Lean FIRE (70%%)')); ?></span>
					<strong class="bc-fire-variant__value"><?php p($money($lean)); ?></strong>
					<span class="bc-fire-variant__hint"><?php p($l->t('Enough for a frugal life.')); ?></span>
				</div>
			<?php endif; ?>
			<div class="bc-fire-variant bc-fire-variant--main">
				<span class="bc-fire-variant__label"><?php p($l->t('Your goal')); ?></span>
				<strong class="bc-fire-variant__value"><?php p($money($fire['fireNumber'] ?? null)); ?></strong>
				<span class="bc-fire-variant__hint"><?php p($ownNumber ? $l->t('Your own target.') : $l->t('From your plan.')); ?></span>
			</div>
			<?php if ($fat !== null): ?>
				<div class="bc-fire-variant">
					<span class="bc-fire-variant__label"><?php p($l->t('Fat FIRE (130%%)')); ?></span>
					<strong class="bc-fire-variant__value"><?php p($money($fat)); ?></strong>
					<span class="bc-fire-variant__hint"><?php p($l->t('With room for extras.')); ?></span>
				</div>
			<?php endif; ?>
		</div>
		<?php endif; ?>
	</section>
	<?php endif; ?>

	<section class="bc-card bc-section" aria-labelledby="bc-fire-built-title">
		<h3 id="bc-fire-built-title" class="bc-fire-page__heading"><?php p($l->t('How your number is built')); ?></h3>
		<p class="bc-field__hint bc-fire-page__subline"><?php p($l->t('Every figure below is something you can change — in the plan editor or the FIRE settings.')); ?></p>

		<?php if ($hasCalculated): ?>
		<div class="bc-fire-explainer__formula bc-fire-page__equation">
			<p class="bc-fire-explainer__formula-line">
				<span class="bc-fire-explainer__formula-part">
					<span class="bc-fire-explainer__formula-label"><?php p($l->t('Retirement spending')); ?></span>
					<strong><?php p($money($plan['retirementSpending'] ?? null)); ?></strong>
				</span>
				<span class="bc-fire-explainer__formula-op" aria-hidden="true">÷</span>
				<span class="bc-fire-explainer__formula-part">
					<span class="bc-fire-explainer__formula-label"><?php p($l->t('Withdrawal rate')); ?></span>
					<strong><?php p($percent($withdrawalBp)); ?></strong>
				</span>
				<span class="bc-fire-explainer__formula-op" aria-hidden="true">=</span>
				<span class="bc-fire-explainer__formula-part">
					<span class="bc-fire-explainer__formula-label"><?php p($l->t('Calculated target')); ?></span>
					<strong><?php p($money($calculated)); ?></strong>
				</span>
				<?php if ($ownNumber): ?>
					<span class="bc-fire-explainer__formula-op" aria-hidden="true">→</span>
					<span class="bc-fire-explainer__formula-part">
						<span class="bc-fire-explainer__formula-label"><?php p($l->t('Your number (in effect)')); ?></span>
						<strong><?php p($money($fire['fireNumber'] ?? null)); ?></strong>
					</span>
				<?php endif; ?>
			</p>
		</div>
		<?php endif; ?>

		<?php if ($ownNumber): ?>
			<div class="bc-callout bc-callout--info" role="status">
				<p><?php p($hasCalculated
					? $l->t('You set your own FIRE number. The calculation below shows what your plan produces — for comparison.')
					: $l->t('You set your own FIRE number. With no spending recorded yet there is nothing to compare it to.')); ?></p>
			</div>
		<?php endif; ?>

		<dl class="bc-fire-page__breakdown">
			<div class="bc-fire-page__term">
				<dt><?php p($l->t('Spending per year')); ?></dt>
				<dd><?php p($money($plan['baseAnnualSpending'] ?? null)); ?></dd>
			</div>
			<?php foreach ($lines as $line): ?>
				<div class="bc-fire-page__term bc-fire-page__term--line">
					<dt><?php p((string)($line['label'] ?? '')); ?></dt>
					<dd><?php p($money($line['amount'] ?? null)); ?></dd>
				</div>
			<?php endforeach; ?>
			<div class="bc-fire-page__term bc-fire-page__term--total">
				<dt><?php p($l->t('Retirement spending')); ?></dt>
				<dd><?php p($money($plan['retirementSpending'] ?? null)); ?></dd>
			</div>
			<?php if ($secureMonthly !== null): ?>
				<div class="bc-fire-page__term">
					<dt><?php p($l->t('Secure income per month')); ?></dt>
					<dd><?php p($money($secureMonthly)); ?></dd>
				</div>
				<div class="bc-fire-page__term">
					<dt><?php p($l->t('Starts in years')); ?></dt>
					<dd><?php p((string)(int)($secureStarts ?? 0)); ?></dd>
				</div>
				<div class="bc-fire-page__term">
					<dt><?php p($l->t('Secure income counts as')); ?></dt>
					<dd><?php p($money($plan['secureIncomeDiscounted'] ?? null)); ?></dd>
				</div>
				<div class="bc-fire-page__term bc-fire-page__term--line">
					<dt><?php p($l->t('Without the secure income')); ?></dt>
					<dd><?php p($money($plan['fireNumberWithoutSecureIncome'] ?? null)); ?></dd>
				</div>
				<div class="bc-fire-page__term">
					<dt><?php p($l->t('With the secure income')); ?></dt>
					<dd><?php p($money($fire['calculatedFireNumber'] ?? null)); ?></dd>
				</div>
			<?php elseif ($secureStarts !== null): ?>
				<div class="bc-fire-page__term">
					<dt><?php p($l->t('Starts in years')); ?></dt>
					<dd><?php p((string)(int)$secureStarts); ?></dd>
				</div>
			<?php endif; ?>
			<div class="bc-fire-page__term">
				<dt><?php p($l->t('Withdrawal rate')); ?></dt>
				<dd><?php p($percent($withdrawalBp)); ?></dd>
			</div>
			<div class="bc-fire-page__term">
				<dt><?php p($l->t('Inflation assumption')); ?></dt>
				<dd><?php p($percent($inflationBp)); ?></dd>
			</div>
			<?php if ($ownNumber): ?>
				<div class="bc-fire-page__term bc-fire-page__term--compare">
					<dt><?php p($l->t('Calculated from your plan')); ?></dt>
					<dd><?php p($hasCalculated ? $money($calculated) : '–'); ?></dd>
				</div>
				<div class="bc-fire-page__term bc-fire-page__term--total">
					<dt><?php p($l->t('Your FIRE number (in effect)')); ?></dt>
					<dd><?php p($money($fire['fireNumber'] ?? null)); ?></dd>
				</div>
			<?php endif; ?>
		</dl>

		<?php if ($secureMonthly !== null && $bridgeYears > 0): ?>
			<p class="bc-field__hint bc-fire-page__bridge"><?php p(str_replace(
				['{years}', '{bridge}'],
				[(string)$bridgeYears, $money($plan['bridgeCapital'] ?? null)],
				$l->t('Secure income starts in {years} years. Until then {bridge} covers the gap.'),
			)); ?></p>
		<?php endif; ?>
		<?php if ($secureMonthly === null && $secureStarts !== null): ?>
			<p class="bc-field__hint"><?php p($l->t('The start year is ignored until you add secure income.')); ?></p>
		<?php endif; ?>

		<?php if ($planNegative): ?>
			<div class="bc-callout bc-callout--warning" role="status">
				<p><?php p($l->t('Your plan adds up to less than zero - check the lines.')); ?></p>
			</div>
		<?php endif; ?>

		<details class="bc-fire-page__how">
			<summary><?php p($l->t('How this is calculated')); ?></summary>
			<div class="bc-fire-page__how-body">
				<p><?php p($l->t('The money pile you need. When it is full, it can pay for your life.')); ?></p>
				<p><?php p(str_replace(
					['{rate}', '{return}'],
					[$percent($withdrawalBp), $percent($returnBp)],
					$l->t('Assumptions: {rate} withdrawal and {return} growth are common rules of thumb, not the truth. You can change both.'),
				)); ?></p>
				<p><?php p($l->t('The withdrawal rate is the share you take out each year. At 4%%, you assume that 4%% of your money per year is enough to live on.')); ?></p>
				<p><?php p($l->t('Spending: every booked expense in this workspace in the last 12 months. Planned entries, future entries and one-off bookings are left out.')); ?></p>
				<p><?php p($l->t('Invested money: typed in by you in the FIRE settings. The app has no link to your bank or broker.')); ?></p>
				<p><?php p($l->t('Before your secure income starts, your money has to cover the gap. That is why the years until it starts matter.')); ?></p>
				<p><?php p($l->t('Inflation only changes the years-to-go estimate. Your FIRE number stays in today\'s money, because the withdrawal rate already includes inflation.')); ?></p>
				<p><?php p($l->t('This is a motivation meter, not financial advice. It does not know about taxes or bad years on the market.')); ?></p>
			</div>
		</details>

		<?php if ($canManage): ?>
		<details id="bc-fire-plan-editor" class="bc-fire-plan" data-bc-fire-plan <?php if ($editorOpen): ?>open<?php endif; ?>>
			<summary><?php p($l->t('Edit your plan')); ?></summary>
			<form class="bc-form-grid bc-fire-plan__form" data-bc-fire-plan-form novalidate>
				<fieldset class="bc-fieldset bc-field--full-width">
					<legend class="bc-fieldset__legend"><?php p($l->t('Costs that change in retirement (per year)')); ?></legend>
					<p class="bc-field__hint bc-field__hint--block"><?php p($l->t('Add what will be different from today: health insurance you pay yourself (+), a commute you no longer have (−), a paid-off home (−).')); ?></p>
					<div class="bc-fire-plan__lines" data-bc-fire-lines>
						<?php foreach ($lines as $line): ?>
							<div class="bc-fire-line" data-bc-fire-line>
								<label class="bc-field">
									<span class="bc-field__label"><?php p($l->t('Name')); ?></span>
									<input type="text" class="bc-input" maxlength="<?php p((string)WorkspaceService::FIRE_PLAN_LABEL_MAX); ?>" data-bc-line-label value="<?php p((string)($line['label'] ?? '')); ?>">
								</label>
								<label class="bc-field">
									<span class="bc-field__label"><?php p($l->t('Amount per year')); ?></span>
									<input type="text" inputmode="decimal" class="bc-input" data-bc-line-amount data-field="fireRetirementLines" value="<?php p($decimal($line['amount'] ?? null)); ?>">
									<span class="bc-field-error bc-fire-line__error" data-bc-line-error hidden></span>
								</label>
								<button type="button" class="bc-btn bc-btn--ghost bc-fire-line__remove" data-bc-line-remove aria-label="<?php
									p(trim((string)($line['label'] ?? '')) !== ''
										? str_replace('{name}', (string)$line['label'], $l->t('Remove line {name}'))
										: $l->t('Remove line')); ?>">
									<span aria-hidden="true">✕</span>
								</button>
							</div>
						<?php endforeach; ?>
					</div>
					<button type="button" class="bc-btn bc-btn--secondary bc-fire-plan__add" data-bc-fire-add-line>
						<?php p($l->t('Add line')); ?>
					</button>
					<div class="bc-fire-plan__presets">
						<span class="bc-field__hint"><?php p($l->t('Quick add')); ?></span>
						<button type="button" class="bc-btn bc-btn--ghost" data-bc-fire-preset="<?php p($l->t('Health insurance')); ?>"><?php p($l->t('Health insurance')); ?></button>
						<button type="button" class="bc-btn bc-btn--ghost" data-bc-fire-preset="<?php p($l->t('Commute')); ?>"><?php p($l->t('Commute')); ?></button>
						<button type="button" class="bc-btn bc-btn--ghost" data-bc-fire-preset="<?php p($l->t('Housing')); ?>"><?php p($l->t('Housing')); ?></button>
						<button type="button" class="bc-btn bc-btn--ghost" data-bc-fire-preset="<?php p($l->t('Children')); ?>"><?php p($l->t('Children')); ?></button>
					</div>
				</fieldset>

				<div class="bc-form-grid bc-field--full-width">
					<label class="bc-field">
						<span class="bc-field__label"><?php p($l->t('Secure income per month')); ?></span>
						<input type="text" inputmode="decimal" class="bc-input" name="fireSecureIncomeMonthly" data-field="fireSecureIncomeMonthlyMinor"
							value="<?php p($decimal($secureMonthly)); ?>" aria-describedby="bc-fire-secure-hint">
						<span class="bc-field__hint" id="bc-fire-secure-hint"><?php p($l->t('Pension, rent or other income you expect. This is your assumption, not a guarantee. Leave empty if you have none.')); ?></span>
					</label>
					<label class="bc-field">
						<span class="bc-field__label"><?php p($l->t('Starts in years')); ?></span>
						<input type="number" min="0" max="<?php p((string)WorkspaceService::FIRE_PENSION_START_MAX_YEARS); ?>" step="1" inputmode="numeric" class="bc-input"
							name="fireSecureIncomeStartsYears" data-field="fireSecureIncomeStartsYears"
							value="<?php p($secureStarts !== null ? (string)(int)$secureStarts : ''); ?>">
						<span class="bc-field__hint" data-bc-fire-starts-hint<?php if ($secureMonthly !== null || $secureStarts === null): ?> hidden<?php endif; ?>><?php p($l->t('The start year is ignored until you add secure income.')); ?></span>
					</label>
					<label class="bc-field">
						<span class="bc-field__label"><?php p($l->t('Inflation assumption (%%)')); ?></span>
						<input type="text" inputmode="decimal" class="bc-input" name="fireInflationPercent" data-field="fireInflationBp"
							value="<?php p($number($inflationBp / 100, 2)); ?>">
					</label>
				</div>

				<div class="bc-form-actions bc-field--full-width">
					<button type="submit" class="bc-btn bc-btn--primary"><?php p($l->t('Save plan')); ?></button>
				</div>
			</form>
			<template data-bc-fire-line-template>
				<div class="bc-fire-line" data-bc-fire-line>
					<label class="bc-field">
						<span class="bc-field__label"><?php p($l->t('Name')); ?></span>
						<input type="text" class="bc-input" maxlength="<?php p((string)WorkspaceService::FIRE_PLAN_LABEL_MAX); ?>" data-bc-line-label>
					</label>
					<label class="bc-field">
						<span class="bc-field__label"><?php p($l->t('Amount per year')); ?></span>
						<input type="text" inputmode="decimal" class="bc-input" data-bc-line-amount data-field="fireRetirementLines">
						<span class="bc-field-error bc-fire-line__error" data-bc-line-error hidden></span>
					</label>
					<button type="button" class="bc-btn bc-btn--ghost bc-fire-line__remove" data-bc-line-remove aria-label="<?php p($l->t('Remove line')); ?>">
						<span aria-hidden="true">✕</span>
					</button>
				</div>
			</template>
		</details>
		<?php endif; ?>

		<?php if ($history !== [] || !empty($fire['investedSet'])): ?>
		<details class="bc-fire-page__how" aria-labelledby="bc-fire-tracker-title">
			<summary id="bc-fire-tracker-title"><?php p($l->t('Tracker history and change stats')); ?></summary>
			<div class="bc-fire-page__how-body">
				<?php if ($history === []): ?>
					<p class="bc-fire__hint" id="bc-fire-empty-history">
						<?php p($l->t('History starts with your next saved invested amount.')); ?>
					</p>
					<p><a class="button" href="<?php p((string)($_['urls']['settingsSections']['fire'] ?? '#')); ?>"><?php p($l->t('Open FIRE settings')); ?></a></p>
				<?php else: ?>
					<p class="bc-fire__hint" id="bc-fire-tracker-history">
						<?php p($l->t('Track your savings history. The app records dated snapshots of your FIRE progress.')); ?>
					</p>
					<ol class="bc-fire-tracker-list" data-bc-fire-tracker>
						<?php foreach (array_reverse(array_slice($history, -3)) as $snapshot): ?>
							<li class="bc-fire-tracker-row" data-bc-fire-tracker-row>
								<?php p($fmtDate($snapshot['recordedAt'] ?? '')
									. ' · ' . $money($snapshot['invested'] ?? null)
									. (($snapshot['progressRatio'] ?? null) === null
										? ''
										: ' · ' . (int)round((float)$snapshot['progressRatio'] * 100) . '%')); ?>
							</li>
						<?php endforeach; ?>
					</ol>

					<?php if ($changeSince !== null && count($history) >= 2): ?>
						<p class="bc-fire__hint" id="bc-fire-change-since-first">
							<?php p(str_replace(
								['{amount}', '{date}'],
								[$signed($changeSince['change'] ?? null), $fmtDate($changeSince['from'] ?? '')],
								$l->t('{amount} since {date}'),
							)); ?>
						</p>
						<p class="bc-fire__hint" id="bc-fire-growth-label">
							<?php p(str_replace(
								['{amount}', '{contributions}'],
								[$signed($changeSince['growth'] ?? null), $money($changeSince['contributions'] ?? null)],
								$l->t('{amount} after booked savings transfers ({contributions} paid in)'),
							)); ?>
						</p>
					<?php endif; ?>
				<?php endif; ?>
			</div>
		</details>
		<?php endif; ?>
	</section>
</div>
<?php endif; ?>

<?php include __DIR__ . '/common/page-end.php'; ?>
