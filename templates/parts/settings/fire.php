<?php
/**
 * Workspace settings sub-page: Financial independence (FIRE).
 *
 * Own settings block (spec: planning/features/budgetcheck/fire-settings-block-2026-12-11):
 * one toggle, then grouped progressive fields — Your goal / Your money /
 * Assumptions / Leave out. Household only (catalog visibility); writes are
 * manager-gated server-side, this page renders disabled for non-managers.
 *
 * @var array $_
 * @var \OCP\IL10N $l
 */

$canManage = !empty($_['canManageWorkspace']);
?>
<section class="bc-card bc-section" aria-labelledby="bc-fire-title">
	<h2 id="bc-fire-title" class="bc-sr-only"><?php p($l->t('Financial independence (FIRE)')); ?></h2>
	<form class="bc-form-grid" data-bc-fire-form>
		<p class="bc-field__hint bc-field__hint--block"><?php p($l->t('A rough freedom meter for the dashboard: your FI number is annual spending divided by the withdrawal rate. An estimate for motivation, not financial advice. Off by default.')); ?></p>
		<?php if (!empty($workspace['fireModeEnabled']) && !empty($urls['fire'])): ?>
			<p class="bc-field__hint bc-field__hint--block">
				<a class="bc-inline-link" href="<?php p((string)$urls['fire']); ?>"><?php p($l->t('Open your FIRE plan')); ?></a>
				<?php p($l->t('See your number, your progress and the plan behind them.')); ?>
			</p>
		<?php endif; ?>
		<label class="bc-field bc-field--boolean bc-field--full-width">
			<span class="bc-boolean-control">
				<input type="checkbox" name="fireModeEnabled" value="1" <?php p($canManage ? '' : 'disabled'); ?>>
				<span class="bc-boolean-control__text"><?php p($l->t('Show my FIRE number on the dashboard')); ?></span>
			</span>
		</label>
		<div class="bc-form-grid bc-field--full-width" data-bc-fire-fields hidden>
			<fieldset class="bc-fieldset bc-fieldset--mode-group bc-field--full-width">
				<legend class="bc-fieldset__legend"><?php p($l->t('Your goal')); ?></legend>
				<div class="bc-form-grid">
					<label class="bc-field">
						<span class="bc-field__label"><?php p($l->t('My own FIRE number (optional)')); ?></span>
						<input type="text" inputmode="decimal" name="fireFireNumberAmount" data-field="fireNumberOverrideMinor" class="bc-input" <?php p($canManage ? '' : 'disabled'); ?> aria-describedby="bc-fire-own-number-hint">
						<span id="bc-fire-own-number-hint" class="bc-field__hint"><?php p($l->t('Already know your target? Enter it here — it replaces the calculated number everywhere. Leave empty to calculate it from your spending.')); ?></span>
					</label>
					<label class="bc-field">
						<span class="bc-field__label"><?php p($l->t('Annual spending (optional)')); ?></span>
						<input type="text" inputmode="decimal" name="fireAnnualSpendingOverrideAmount" data-field="fireAnnualSpendingOverrideMinor" class="bc-input" <?php p($canManage ? '' : 'disabled'); ?> aria-describedby="bc-fire-spending-hint">
						<span id="bc-fire-spending-hint" class="bc-field__hint"><?php p($l->t('Leave empty to use your actual spending of the last 12 months.')); ?></span>
					</label>
				</div>
			</fieldset>
			<fieldset class="bc-fieldset bc-fieldset--mode-group bc-field--full-width">
				<legend class="bc-fieldset__legend"><?php p($l->t('Your money')); ?></legend>
				<div class="bc-form-grid">
					<label class="bc-field">
						<span class="bc-field__label"><?php p($l->t('Already invested (optional)')); ?></span>
						<input type="text" inputmode="decimal" name="fireInvestedAmount" data-field="fireInvestedMinor" class="bc-input" <?php p($canManage ? '' : 'disabled'); ?> aria-describedby="bc-fire-invested-hint">
						<span id="bc-fire-invested-hint" class="bc-field__hint"><?php p($l->t('What you have saved/invested towards independence. Leave empty to skip progress.')); ?></span>
					</label>
				</div>
			</fieldset>
			<fieldset class="bc-fieldset bc-fieldset--mode-group bc-field--full-width">
				<legend class="bc-fieldset__legend"><?php p($l->t('Assumptions')); ?></legend>
				<p class="bc-field__hint bc-field__hint--block"><?php p($l->t('Only needed for the calculated number and the years-to-go estimate.')); ?></p>
				<div class="bc-form-grid">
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
						<span class="bc-field__label"><?php p($l->t('Coast horizon in years (optional)')); ?></span>
						<input type="number" min="1" max="60" step="1" inputmode="numeric" name="fireCoastHorizonYears" class="bc-input" <?php p($canManage ? '' : 'disabled'); ?> aria-describedby="bc-fire-coast-hint">
						<span id="bc-fire-coast-hint" class="bc-field__hint"><?php p($l->t('Years until you stop adding money. Leave empty to hide Coast FIRE.')); ?></span>
					</label>
				</div>
			</fieldset>
			<div class="bc-field bc-field--full-width">
				<span class="bc-field__label" id="bc-fire-excluded-label"><?php p($l->t('Categories to leave out of FIRE')); ?></span>
				<div data-bc-fire-excluded data-field="fireExcludedCategoryIds" role="group" tabindex="-1" aria-labelledby="bc-fire-excluded-label">
					<p class="bc-field__hint"><?php p($l->t('Loading categories…')); ?></p>
				</div>
				<span class="bc-field__hint" id="bc-fire-excluded-hint"><?php p($l->t('Costs of earning — like a side-business tax — are not living costs. Tick them here and they stop inflating your FI number.')); ?></span>
			</div>
		</div>
		<p class="bc-field__hint bc-field__hint--block"><?php p($l->t('Saving a new invested amount while FIRE is on records a dated snapshot for your progress history.')); ?></p>
		<?php if ($canManage): ?>
			<div class="bc-form-actions">
				<button type="submit" class="bc-btn bc-btn--primary"><?php p($l->t('Save FIRE settings')); ?></button>
			</div>
		<?php endif; ?>
	</form>
</section>
