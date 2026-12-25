<?php
/**
 * FIRE area (spec: planning/features/budgetcheck/fire-planning-model-2026-12-21).
 *
 * The household's freedom plan: the glance (number, progress, years), the
 * retirement-plan breakdown that produced it, a plain-language walkthrough,
 * and the manager-only plan editor. Shown only for household workspaces with
 * FIRE enabled (PageController::fire redirects every other state).
 *
 * Server-rendered from FireService::summary() so the page is complete on
 * first paint; js/fire.js owns only the dynamic line editor and the save.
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

$progress = $fire['progressRatio'] ?? null;
$pctNum = $progress === null ? null : (int)round(((float)$progress) * 100);
$capped = $pctNum === null ? null : min(100, $pctNum);
$years = $fire['yearsToFi'] ?? null;
$status = (string)($fire['status'] ?? '');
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
<section class="bc-card bc-section bc-fire-page" aria-labelledby="bc-fire-page-title">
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
			<?php if (($fire['status'] ?? '') === 'no_data'): ?>
				<p class="bc-fire__source"><?php p($l->t('Not enough spending recorded yet. Log expenses for a few months — or set your own FIRE number in the FIRE settings.')); ?></p>
			<?php else: ?>
				<p class="bc-insight__hero-label"><?php p($l->t('Your FIRE number')); ?></p>
				<p class="bc-fire__number" data-bc-fire-page-number><?php p($money($fire['fireNumber'] ?? null)); ?></p>
				<p class="bc-fire__source">
					<?php p(($fire['fireNumberSource'] ?? '') === 'yours'
						? $l->t('Your own target')
						: $l->t('From your spending')); ?>
				</p>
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
				<p class="bc-fire__years"><?php p(str_replace('{years}', $number((float)$years), $l->t('About {years} years to go at your current saving pace.'))); ?></p>
			<?php endif; ?>
		</div>
	</div>

	<h3 class="bc-fire-page__heading"><?php p($l->t('Where your number comes from')); ?></h3>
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

	<?php if ($history !== [] || !empty($fire['investedSet'])): ?>
	<details class="bc-fire-page__how" aria-labelledby="bc-fire-tracker-title">
		<summary id="bc-fire-tracker-title"><?php p($l->t('Tracker history and change stats')); ?></summary>
		<div class="bc-fire-page__how-body">
			<?php if ($history === []): ?>
				<p class="bc-fire__hint" id="bc-fire-empty-history">
					<?php p($l->t('History starts with your next saved invested amount.')); ?>
				</p>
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
							<button type="button" class="bc-btn bc-btn--ghost bc-fire-line__remove" data-bc-line-remove aria-label="<?php p($l->t('Remove line')); ?>">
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
</section>
<?php endif; ?>

<?php include __DIR__ . '/common/page-end.php'; ?>
