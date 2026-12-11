<?php
/**
 * Workspace settings sub-page: Workspace details (household + project branches).
 *
 * @var array $_
 * @var \OCP\IL10N $l
 * @var string $bcHtmlLang
 */

$workspace = $_['workspace'] ?? null;
$canManage = !empty($_['canManageWorkspace']);
$canManagePrivacy = array_key_exists('canManagePrivacy', $_)
	? (bool) $_['canManagePrivacy']
	: $canManage;
$currencyChangeAllowed = array_key_exists('currencyChangeAllowed', $_)
	? (bool) $_['currencyChangeAllowed']
	: true;
if ($workspace === null) {
	return;
}
$bcHtmlLang = $bcHtmlLang ?? (string)(($_['clientHints']['htmlLang'] ?? null) ?: 'en');
?>
<section class="bc-card bc-section" aria-labelledby="bc-ws-meta-title">
	<header class="bc-section__header">
		<div>
			<h2 id="bc-ws-meta-title" class="bc-sr-only"><?php p($l->t('Workspace details')); ?></h2>
			<p class="bc-section__sub"><?php p($l->t('Each workspace has its own currency and timezone. They apply to all months and transactions in this workspace.')); ?></p>
		</div>
	</header>
	<form class="bc-form-grid" data-bc-workspace-form>
		<label class="bc-field">
			<span class="bc-field__label"><?php p($l->t('Name')); ?></span>
			<input type="text" name="name" class="bc-input" maxlength="120" required <?php p($canManage ? '' : 'disabled'); ?>>
		</label>
		<div class="bc-field bc-field--catalog">
			<span class="bc-field__label" id="bc-ws-currency-label"><?php p($l->t('Currency')); ?></span>
			<?php
			$pickerId = 'bc-ws-currency';
			$pickerName = 'currencyCode';
			$pickerDefault = (string) ($workspace['currencyCode'] ?? 'EUR');
			$pickerDisabled = !$canManage || !$currencyChangeAllowed;
			$pickerDescribedBy = 'bc-ws-currency-hint';
			include __DIR__ . '/../../common/bc-currency-picker.php';
			?>
			<p id="bc-ws-currency-hint" class="bc-field__hint"><?php
				if ($currencyChangeAllowed) {
					p($l->t('ISO 4217 code for this workspace. Choose before the first transaction — it cannot be changed later.'));
				} else {
					p($l->t('Locked because this workspace already has transactions. Currency was set when the first entry was recorded.'));
				}
			?></p>
		</div>
		<div class="bc-field bc-field--catalog">
			<span class="bc-field__label" id="bc-ws-timezone-label"><?php p($l->t('Timezone')); ?></span>
			<?php
			$pickerId = 'bc-ws-timezone';
			$pickerName = 'timezone';
			$pickerDefault = (string) ($workspace['timezone'] ?? 'Europe/Berlin');
			$pickerDisabled = !$canManage;
			$pickerDescribedBy = 'bc-ws-timezone-hint';
			include __DIR__ . '/../../common/bc-timezone-picker.php';
			?>
			<p id="bc-ws-timezone-hint" class="bc-field__hint"><?php p($l->t('IANA timezone for calendar months and due dates in this workspace.')); ?></p>
		</div>
		<label class="bc-field">
			<span class="bc-field__label"><?php p($l->t('Large-expense threshold (minor units)')); ?></span>
			<input type="number" min="0" step="1" name="overspendThresholdMinor" class="bc-input" <?php p($canManage ? '' : 'disabled'); ?>>
		</label>
		<?php if ($workspace['type'] === 'household'): ?>
			<label class="bc-field">
				<span class="bc-field__label"><?php p($l->t('Primary planning year')); ?></span>
				<input type="number" name="primaryPlanningYear" class="bc-input" min="1900" max="9999" step="1" required <?php p($canManage ? '' : 'disabled'); ?> aria-describedby="bc-primary-year-hint">
				<span id="bc-primary-year-hint" class="bc-field__hint"><?php p($l->t('Calendar year this household treats as its main planning anchor (budgets and yearly overview).')); ?></span>
			</label>
			<label class="bc-field bc-field--full-width bc-field--boolean">
				<span class="bc-field__label"><?php p($l->t('Monthly planning')); ?></span>
				<span class="bc-boolean-control">
					<input type="checkbox" name="autoCopyBudgetsFromPreviousMonth" value="1" <?php p($canManage ? '' : 'disabled'); ?>>
					<span class="bc-boolean-control__text"><?php p($l->t('Copy last month\'s budget when opening a new month')); ?></span>
				</span>
			</label>
			<label class="bc-field bc-field--full-width bc-field--boolean">
				<span class="bc-boolean-control">
					<input type="checkbox" name="generatePlannedFromBudgetsDefault" value="1" <?php p($canManage ? '' : 'disabled'); ?>>
					<span class="bc-boolean-control__text"><?php p($l->t('Generate planned entries when budgets are saved')); ?></span>
				</span>
			</label>
			<fieldset class="bc-fieldset bc-fieldset--mode-group bc-field--full-width">
				<legend class="bc-fieldset__legend"><?php p($l->t('Planning summaries')); ?></legend>
				<?php
				$bcPlanningViewUrl = (string) (($_['urls']['settingsSections'] ?? [])['planning-view'] ?? '');
				?>
				<p class="bc-field__hint bc-field__hint--block" id="bc-summary-default-hint">
					<?php p($l->t('Members who have not set a personal preference inherit this default. Each member can change their own choice on')); ?>
					<?php if ($bcPlanningViewUrl !== '' && $bcPlanningViewUrl !== '#'): ?>
						<a class="bc-inline-link" href="<?php p($bcPlanningViewUrl); ?>"><?php p($l->t('Your planning view')); ?></a>.
					<?php else: ?>
						<?php p($l->t('Your planning view')); ?>.
					<?php endif; ?>
				</p>
				<label class="bc-field bc-field--boolean">
					<span class="bc-boolean-control">
						<input type="checkbox" name="includeSpecialsInTotalsDefault" value="1" <?php p($canManage ? '' : 'disabled'); ?> aria-describedby="bc-summary-default-hint">
						<span class="bc-boolean-control__text"><?php p($l->t('Include one-off transactions in totals by default')); ?></span>
					</span>
				</label>
			</fieldset>
			<fieldset class="bc-fieldset bc-fieldset--mode-group bc-field--full-width">
				<legend class="bc-fieldset__legend"><?php p($l->t('Default savings target for new months')); ?></legend>
				<p class="bc-field__hint bc-field__hint--block"><?php p($l->t('If set, months without an explicit savings target inherit this default automatically.')); ?></p>
				<label class="bc-field bc-field--radio">
					<input type="radio" name="defaultSavingsTargetMode" value="" <?php p($canManage ? '' : 'disabled'); ?>>
					<span><?php p($l->t('No target set')); ?></span>
				</label>
				<label class="bc-field bc-field--radio">
					<input type="radio" name="defaultSavingsTargetMode" value="percentage" <?php p($canManage ? '' : 'disabled'); ?>>
					<span><?php p($l->t('Percentage of income')); ?></span>
				</label>
				<label class="bc-field bc-field--radio">
					<input type="radio" name="defaultSavingsTargetMode" value="absolute" <?php p($canManage ? '' : 'disabled'); ?>>
					<span><?php p($l->t('Absolute amount')); ?></span>
				</label>
				<label class="bc-field bc-field--radio">
					<input type="radio" name="defaultSavingsTargetMode" value="hybrid" <?php p($canManage ? '' : 'disabled'); ?>>
					<span><?php p($l->t('Hybrid (max of both)')); ?></span>
				</label>
				<div class="bc-form-grid">
					<label class="bc-field" data-bc-default-savings-percent-wrap hidden>
						<span class="bc-field__label"><?php p($l->t('Percentage (0–100)')); ?></span>
						<input type="number" min="0" max="100" step="1" name="defaultSavingsTargetPercent" class="bc-input" <?php p($canManage ? '' : 'disabled'); ?>>
					</label>
					<label class="bc-field" data-bc-default-savings-amount-wrap hidden>
						<span class="bc-field__label"><?php p($l->t('Amount (per month)')); ?></span>
						<input type="text" inputmode="decimal" name="defaultSavingsTargetAmount" class="bc-input" <?php p($canManage ? '' : 'disabled'); ?>>
					</label>
				</div>
			</fieldset>
			<fieldset class="bc-fieldset bc-fieldset--mode-group bc-field--full-width" data-bc-fire-fieldset>
				<legend class="bc-fieldset__legend"><?php p($l->t('Financial independence (FIRE) — optional')); ?></legend>
				<p class="bc-field__hint bc-field__hint--block"><?php p($l->t('A rough freedom meter for the dashboard: your FI number is annual spending divided by the withdrawal rate. An estimate for motivation, not financial advice. Off by default.')); ?></p>
				<label class="bc-field bc-field--boolean">
					<span class="bc-boolean-control">
						<input type="checkbox" name="fireModeEnabled" value="1" <?php p($canManage ? '' : 'disabled'); ?>>
						<span class="bc-boolean-control__text"><?php p($l->t('Show my FIRE number on the dashboard')); ?></span>
					</span>
				</label>
				<div class="bc-form-grid" data-bc-fire-fields hidden>
					<label class="bc-field">
						<span class="bc-field__label"><?php p($l->t('Withdrawal rate (%%)')); ?></span>
						<input type="text" inputmode="decimal" name="fireWithdrawalRatePercent" data-field="fireWithdrawalRateBp" class="bc-input" <?php p($canManage ? '' : 'disabled'); ?> aria-describedby="bc-fire-withdrawal-hint">
						<span id="bc-fire-withdrawal-hint" class="bc-field__hint"><?php p($l->t('Often 4%%. FI number = annual spending ÷ this rate.')); ?></span>
					</label>
					<label class="bc-field">
						<span class="bc-field__label"><?php p($l->t('Expected return (%%)')); ?></span>
						<input type="text" inputmode="decimal" name="fireExpectedReturnPercent" data-field="fireExpectedReturnBp" class="bc-input" <?php p($canManage ? '' : 'disabled'); ?> aria-describedby="bc-fire-return-hint">
						<span id="bc-fire-return-hint" class="bc-field__hint"><?php p($l->t('Your assumption for invested money, before inflation. Often 7%%.')); ?></span>
					</label>
					<label class="bc-field">
						<span class="bc-field__label"><?php p($l->t('Already invested (optional)')); ?></span>
						<input type="text" inputmode="decimal" name="fireInvestedAmount" data-field="fireInvestedMinor" class="bc-input" <?php p($canManage ? '' : 'disabled'); ?> aria-describedby="bc-fire-invested-hint">
						<span id="bc-fire-invested-hint" class="bc-field__hint"><?php p($l->t('What you have saved/invested towards independence. Leave empty to skip progress.')); ?></span>
					</label>
					<label class="bc-field">
						<span class="bc-field__label"><?php p($l->t('Annual spending (optional)')); ?></span>
						<input type="text" inputmode="decimal" name="fireAnnualSpendingOverrideAmount" data-field="fireAnnualSpendingOverrideMinor" class="bc-input" <?php p($canManage ? '' : 'disabled'); ?> aria-describedby="bc-fire-spending-hint">
						<span id="bc-fire-spending-hint" class="bc-field__hint"><?php p($l->t('Leave empty to use your actual spending of the last 12 months.')); ?></span>
					</label>
					<label class="bc-field">
						<span class="bc-field__label"><?php p($l->t('Coast horizon in years (optional)')); ?></span>
						<input type="number" min="1" max="60" step="1" inputmode="numeric" name="fireCoastHorizonYears" class="bc-input" <?php p($canManage ? '' : 'disabled'); ?> aria-describedby="bc-fire-coast-hint">
						<span id="bc-fire-coast-hint" class="bc-field__hint"><?php p($l->t('Years until you stop adding money. Leave empty to hide Coast FIRE.')); ?></span>
					</label>
					<div class="bc-field bc-field--full-width">
						<span class="bc-field__label" id="bc-fire-excluded-label"><?php p($l->t('Categories to leave out of FIRE')); ?></span>
						<div data-bc-fire-excluded data-field="fireExcludedCategoryIds" role="group" aria-labelledby="bc-fire-excluded-label">
							<p class="bc-field__hint"><?php p($l->t('Loading categories…')); ?></p>
						</div>
						<span class="bc-field__hint" id="bc-fire-excluded-hint"><?php p($l->t('Costs of earning — like a side-business tax — are not living costs. Tick them here and they stop inflating your FI number.')); ?></span>
					</div>
				</div>
				<p class="bc-field__hint bc-field__hint--block"><?php p($l->t('Saving a new invested amount while FIRE is on records a dated snapshot for your progress history.')); ?></p>
			</fieldset>
		<?php else: ?>
			<fieldset class="bc-fieldset bc-fieldset--mode-group bc-field--full-width">
				<legend class="bc-fieldset__legend"><?php p($l->t('Project period')); ?></legend>
				<div class="bc-form-grid">
					<label class="bc-field">
						<span class="bc-field__label"><?php p($l->t('Start date')); ?></span>
						<input type="date" name="projectStartDate" class="bc-input" lang="<?php p($bcHtmlLang); ?>" autocomplete="off" <?php p($canManage ? '' : 'disabled'); ?>>
					</label>
					<label class="bc-field">
						<span class="bc-field__label"><?php p($l->t('End date')); ?></span>
						<input type="date" name="projectEndDate" class="bc-input" lang="<?php p($bcHtmlLang); ?>" autocomplete="off" <?php p($canManage ? '' : 'disabled'); ?>>
					</label>
				</div>
			</fieldset>
			<fieldset class="bc-fieldset bc-fieldset--mode-group bc-field--full-width">
				<legend class="bc-fieldset__legend"><?php p($l->t('Billing period (optional)')); ?></legend>
				<div class="bc-form-grid bc-form-grid--shared-hint">
					<label class="bc-field">
						<span class="bc-field__label"><?php p($l->t('Start date')); ?></span>
						<input type="date" name="billingStartDate" class="bc-input" lang="<?php p($bcHtmlLang); ?>" autocomplete="off" <?php p($canManage ? '' : 'disabled'); ?> aria-describedby="bc-billing-period-hint">
					</label>
					<label class="bc-field">
						<span class="bc-field__label"><?php p($l->t('End date')); ?></span>
						<input type="date" name="billingEndDate" class="bc-input" lang="<?php p($bcHtmlLang); ?>" autocomplete="off" <?php p($canManage ? '' : 'disabled'); ?> aria-describedby="bc-billing-period-hint">
					</label>
					<p class="bc-field__hint bc-field__hint--block" id="bc-billing-period-hint"><?php p($l->t('Bookings must be dated inside the billing period. Leave it empty to use the project period.')); ?></p>
				</div>
			</fieldset>
			<label class="bc-field">
				<span class="bc-field__label"><?php p($l->t('Project cap (optional)')); ?></span>
				<input type="text" inputmode="decimal" name="projectTotalCapMinor" class="bc-input" <?php p($canManage ? '' : 'disabled'); ?>>
			</label>
		<?php endif; ?>
		<fieldset class="bc-fieldset bc-fieldset--mode-group bc-field--full-width bc-privacy-fieldset" data-bc-privacy-fieldset>
			<legend class="bc-fieldset__legend"><?php p($l->t('Who can see this workspace')); ?></legend>
			<div class="bc-callout bc-callout--info bc-privacy-disclosure" role="note" id="bc-privacy-disclosure">
				<p><?php p($l->t('Private means only people you add as members can open this workspace in BudgetCheck. Nextcloud and BudgetCheck administrators who are not members cannot see it in the app.')); ?></p>
				<p class="bc-callout__hint"><?php p($l->t('People with direct database or server access may still read stored data. This is not end-to-end encryption.')); ?></p>
			</div>
			<label class="bc-field bc-field--radio">
				<input type="radio" name="privacyMode" value="standard" data-bc-privacy-mode <?php p($canManagePrivacy ? '' : 'disabled'); ?> aria-describedby="bc-privacy-disclosure bc-privacy-standard-hint">
				<span>
					<strong><?php p($l->t('Standard')); ?></strong>
					<span class="bc-field__hint bc-field__hint--block" id="bc-privacy-standard-hint"><?php p($l->t('App administrators can see and manage this workspace for recovery.')); ?></span>
				</span>
			</label>
			<label class="bc-field bc-field--radio">
				<input type="radio" name="privacyMode" value="private" data-bc-privacy-mode <?php p($canManagePrivacy ? '' : 'disabled'); ?> aria-describedby="bc-privacy-disclosure bc-privacy-private-hint">
				<span>
					<strong><?php p($l->t('Private')); ?></strong>
					<span class="bc-field__hint bc-field__hint--block" id="bc-privacy-private-hint"><?php p($l->t('Only members you add. Remove any groups before switching. One manager is enough; if that sole manager account is removed, recovery needs database access.')); ?></span>
				</span>
			</label>
			<?php if ($canManage && !$canManagePrivacy): ?>
				<p class="bc-field__hint bc-field__hint--block" id="bc-privacy-manager-only" role="status">
					<?php p($l->t('Only people added as individual managers can change privacy. App-admin access alone is not enough.')); ?>
				</p>
			<?php endif; ?>
		</fieldset>
		<?php if ($canManage): ?>
			<div class="bc-form-actions">
				<button type="submit" class="button primary"><?php p($l->t('Save workspace')); ?></button>
			</div>
		<?php endif; ?>
	</form>
</section>
<?php if ($canManage): ?>
<section class="bc-card bc-section bc-danger-zone" aria-labelledby="bc-ws-delete-title" data-bc-workspace-delete-zone>
	<header class="bc-section__header">
		<div>
			<h2 id="bc-ws-delete-title"><?php p($l->t('Delete workspace')); ?></h2>
			<p class="bc-section__sub"><?php p($l->t('Permanently remove this workspace and everything in it. This cannot be undone.')); ?></p>
		</div>
	</header>
	<div class="bc-callout bc-callout--warning" role="note">
		<p><?php p($l->t('All bookings, attachments, budgets, categories, members, and closed-month snapshots for this workspace will be deleted.')); ?></p>
		<?php if (($workspace['type'] ?? '') === 'project'): ?>
			<p><?php p($l->t('The invoicing app invoices that used expenses from this project stay in the invoicing app, but settlement links in BudgetCheck will break.')); ?></p>
		<?php endif; ?>
	</div>
	<div class="bc-form-actions">
		<button type="button" class="button danger" data-bc-workspace-delete>
			<?php p($l->t('Delete workspace…')); ?>
		</button>
	</div>
</section>
<?php endif; ?>
