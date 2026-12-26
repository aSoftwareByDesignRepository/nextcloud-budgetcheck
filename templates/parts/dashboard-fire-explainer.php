<?php
/**
 * FIRE explainer dialog (dashboard insight card).
 *
 * Opened from the card's "Explain" button (native <dialog>, design-system
 * §3.9 recipe). Static copy is translated here; live values are filled by
 * dashboard.js fillFireExplainer() from the already-fetched fire-summary
 * payload (no extra request). Sentences that embed values carry the
 * translated template in their text and are re-rendered with {placeholder}
 * replacement, so translators keep control of word order.
 *
 * Spec: fire-mode-2026-12-10 (NN-01 method labels, NN-03 honest states);
 * owner request 2026-12-20: plain-language explainer in every language.
 *
 * @var \OCP\IL10N $l
 * @var bool $canManage
 */
?>
<dialog id="bc-fire-explainer" class="bc-dialog bc-fire-explainer" aria-labelledby="bc-fire-explainer-title">
	<div class="bc-fire-explainer__body" tabindex="0">
		<h3 id="bc-fire-explainer-title"><?php p($l->t('FIRE in plain words')); ?></h3>
		<p class="bc-fire-explainer__lead"><?php p($l->t('FIRE means “Financial Independence, Retire Early”: your money grows big enough to pay for your life on its own. Here is what every number on your card means.')); ?></p>

		<p class="bc-fire-explainer__nodata bc-field__hint" data-bc-fire-explain-nodata hidden><?php p($l->t('Not enough spending recorded yet. Log expenses for a few months — or set your own FIRE number in the FIRE settings.')); ?></p>

		<div class="bc-fire-explainer__formula" data-bc-fire-explain-block data-bc-fire-explain-formula="calculated">
			<p class="bc-fire-explainer__formula-line">
				<span class="bc-fire-explainer__formula-part">
					<span class="bc-fire-explainer__formula-label"><?php p($l->t('Spending per year')); ?></span>
					<strong data-bc-fire-explain="spending">…</strong>
				</span>
				<span class="bc-fire-explainer__formula-op" aria-hidden="true">÷</span>
				<span class="bc-fire-explainer__formula-part">
					<span class="bc-fire-explainer__formula-label"><?php p($l->t('Withdrawal rate')); ?></span>
					<strong data-bc-fire-explain="rate">…</strong>
				</span>
				<span class="bc-fire-explainer__formula-op" aria-hidden="true">=</span>
				<span class="bc-fire-explainer__formula-part">
					<span class="bc-fire-explainer__formula-label"><?php p($l->t('Your goal')); ?></span>
					<strong data-bc-fire-explain="hero">…</strong>
				</span>
			</p>
			<p class="bc-field__hint"><?php p($l->t('The withdrawal rate is the share you take out each year. At 4%%, you assume that 4%% of your money per year is enough to live on.')); ?></p>
		</div>
		<div class="bc-fire-explainer__formula" data-bc-fire-explain-block data-bc-fire-explain-formula="yours" hidden>
			<p class="bc-fire-explainer__formula-line">
				<span class="bc-fire-explainer__formula-part">
					<span class="bc-fire-explainer__formula-label"><?php p($l->t('Your own target')); ?></span>
					<strong data-bc-fire-explain="hero">…</strong>
				</span>
			</p>
			<p class="bc-field__hint"><?php p($l->t('You set this number yourself in the FIRE settings.')); ?></p>
			<p class="bc-insight__row">
				<span class="bc-insight__k"><?php p($l->t('Calculated from spending')); ?></span>
				<strong class="bc-insight__v" data-bc-fire-explain="calculated">…</strong>
			</p>
		</div>

		<div class="bc-fire-explainer__formula" data-bc-fire-explain-block data-bc-fire-explain-plan hidden>
			<h4 class="bc-fire-explainer__heading"><?php p($l->t('Retirement plan')); ?></h4>
			<p class="bc-insight__row">
				<span class="bc-insight__k"><?php p($l->t('Spending per year')); ?></span>
				<strong class="bc-insight__v" data-bc-fire-explain="plan-base">…</strong>
			</p>
			<div data-bc-fire-explain-lines></div>
			<p class="bc-insight__row">
				<span class="bc-insight__k"><?php p($l->t('Retirement spending')); ?></span>
				<strong class="bc-insight__v" data-bc-fire-explain="retirement-spending">…</strong>
			</p>
			<p class="bc-insight__row" data-bc-fire-explain-plan-row="secure">
				<span class="bc-insight__k"><?php p($l->t('Secure income per month')); ?></span>
				<strong class="bc-insight__v" data-bc-fire-explain="secure-income">…</strong>
			</p>
			<p class="bc-insight__row" data-bc-fire-explain-plan-row="secure">
				<span class="bc-insight__k"><?php p($l->t('Starts in years')); ?></span>
				<strong class="bc-insight__v" data-bc-fire-explain="secure-starts">…</strong>
			</p>
			<p class="bc-insight__row" data-bc-fire-explain-plan-row="secure">
				<span class="bc-insight__k"><?php p($l->t('Secure income counts as')); ?></span>
				<strong class="bc-insight__v" data-bc-fire-explain="secure-discounted">…</strong>
			</p>
			<p class="bc-insight__row" data-bc-fire-explain-plan-row="secure">
				<span class="bc-insight__k"><?php p($l->t('Without the secure income')); ?></span>
				<strong class="bc-insight__v" data-bc-fire-explain="without-secure">…</strong>
			</p>
			<p class="bc-insight__row" data-bc-fire-explain-plan-row="secure">
				<span class="bc-insight__k"><?php p($l->t('With the secure income')); ?></span>
				<strong class="bc-insight__v" data-bc-fire-explain="with-secure">…</strong>
			</p>
			<p class="bc-field__hint" data-bc-fire-explain-bridge hidden><?php p($l->t('Secure income starts in {years} years. Until then {bridge} covers the gap.')); ?></p>
			<p class="bc-insight__row">
				<span class="bc-insight__k"><?php p($l->t('Inflation assumption')); ?></span>
				<strong class="bc-insight__v" data-bc-fire-explain="inflation">…</strong>
			</p>
			<p class="bc-insight__row">
				<span class="bc-insight__k"><?php p($l->t('Real return after inflation')); ?></span>
				<strong class="bc-insight__v" data-bc-fire-explain="real-return">…</strong>
			</p>
			<p class="bc-field__hint" data-bc-fire-explain-real-negative hidden><?php p($l->t('Inflation is at or above your return, so the years-to-go estimate assumes no growth.')); ?></p>
		</div>

		<h4 class="bc-fire-explainer__heading" data-bc-fire-explain-block><?php p($l->t('What the numbers mean')); ?></h4>
		<dl class="bc-fire-explainer__list" data-bc-fire-explain-block>
			<div class="bc-fire-explainer__row">
				<dt><?php p($l->t('FIRE number')); ?></dt>
				<dd class="bc-fire-explainer__meaning"><?php p($l->t('The money pile you need. When it is full, it can pay for your life.')); ?></dd>
				<dd class="bc-fire-explainer__value" data-bc-fire-explain="hero"></dd>
			</div>
			<div class="bc-fire-explainer__row" data-bc-fire-explain-row="invested">
				<dt><?php p($l->t('Invested money')); ?></dt>
				<dd class="bc-fire-explainer__meaning"><?php p($l->t('What you already have towards it. You enter it yourself in the settings.')); ?></dd>
				<dd class="bc-fire-explainer__value" data-bc-fire-explain="invested"></dd>
			</div>
			<div class="bc-fire-explainer__row" data-bc-fire-explain-row="progress">
				<dt><?php p($l->t('Progress')); ?></dt>
				<dd class="bc-fire-explainer__meaning"><?php p($l->t('How full your pile is compared to your goal.')); ?></dd>
				<dd class="bc-fire-explainer__value" data-bc-fire-explain="progress"></dd>
			</div>
			<div class="bc-fire-explainer__row">
				<dt><?php p($l->t('Spending per year')); ?></dt>
				<dd class="bc-fire-explainer__meaning"><?php p($l->t('What your life costs in a year.')); ?></dd>
				<dd class="bc-fire-explainer__value" data-bc-fire-explain="spending"></dd>
			</div>
			<div class="bc-fire-explainer__row">
				<dt><?php p($l->t('Saving per month')); ?></dt>
				<dd class="bc-fire-explainer__meaning"><?php p($l->t('What is left over each month, on average.')); ?></dd>
				<dd class="bc-fire-explainer__value" data-bc-fire-explain="savings"></dd>
			</div>
			<div class="bc-fire-explainer__row" data-bc-fire-explain-row="savings-rate">
				<dt><?php p($l->t('Savings rate')); ?></dt>
				<dd class="bc-fire-explainer__meaning"><?php p($l->t('Out of every 100 € you earn, this much stays with you.')); ?></dd>
				<dd class="bc-fire-explainer__value" data-bc-fire-explain="savings-rate"></dd>
			</div>
			<div class="bc-fire-explainer__row" data-bc-fire-explain-row="lean">
				<dt><?php p($l->t('Lean FIRE (70%%)')); ?></dt>
				<dd class="bc-fire-explainer__meaning"><?php p($l->t('Your goal at 70%%: enough for a frugal life.')); ?></dd>
				<dd class="bc-fire-explainer__value" data-bc-fire-explain="lean"></dd>
			</div>
			<div class="bc-fire-explainer__row" data-bc-fire-explain-row="fat">
				<dt><?php p($l->t('Fat FIRE (130%%)')); ?></dt>
				<dd class="bc-fire-explainer__meaning"><?php p($l->t('Your goal at 130%%: with room for extras.')); ?></dd>
				<dd class="bc-fire-explainer__value" data-bc-fire-explain="fat"></dd>
			</div>
			<div class="bc-fire-explainer__row" data-bc-fire-explain-row="coast">
				<dt><?php p($l->t('Coast FIRE')); ?></dt>
				<dd class="bc-fire-explainer__meaning"><?php p($l->t('What you need today so your money grows to your goal on its own.')); ?></dd>
				<dd class="bc-fire-explainer__value" data-bc-fire-explain="coast"></dd>
			</div>
		</dl>

		<h4 class="bc-fire-explainer__heading" data-bc-fire-explain-block><?php p($l->t('When could you stop?')); ?></h4>
		<p data-bc-fire-explain-block data-bc-fire-explain-years="projected"><?php p($l->t('At your current pace you reach your goal in about {years} years. This assumes you save {savings} per month and your money grows {return} %% per year.')); ?></p>
		<p data-bc-fire-explain-block data-bc-fire-explain-years="reached" hidden><?php p($l->t('You are already there: your invested money is at least as big as your goal.')); ?></p>
		<p data-bc-fire-explain-block data-bc-fire-explain-years="never" hidden><?php p($l->t('At your current pace you spend what you earn, so your pile does not grow. Saving a little each month turns this into a finish line.')); ?></p>

		<h4 class="bc-fire-explainer__heading" data-bc-fire-explain-block><?php p($l->t('Where the numbers come from')); ?></h4>
		<ul class="bc-fire-explainer__sources" data-bc-fire-explain-block>
			<li data-bc-fire-explain-spending="window"><?php p($l->t('Spending: every booked expense in this workspace in the last 12 months. Planned entries, future entries and one-off bookings are left out.')); ?></li>
			<li data-bc-fire-explain-spending="override" hidden><?php p($l->t('Spending: your own annual spending setting from the FIRE settings.')); ?></li>
			<li data-bc-fire-explain-period>
				<?php p($l->t('Counting period')); ?>:
				<span data-bc-fire-explain="window-from">…</span>
				<span aria-hidden="true">–</span>
				<span data-bc-fire-explain="window-to">…</span>
			</li>
			<li><?php p($l->t('Invested money: typed in by you in the FIRE settings. The app has no link to your bank or broker.')); ?></li>
			<li data-bc-fire-explain-assumptions><?php p($l->t('Assumptions: {rate} withdrawal and {return} growth are common rules of thumb, not the truth. You can change both.')); ?></li>
			<li data-bc-fire-explain-excluded="one" hidden><?php p($l->t('Excludes {amount} in one non-living-cost category.')); ?></li>
			<li data-bc-fire-explain-excluded="many" hidden><?php p($l->t('Excludes {amount} in {count} non-living-cost categories.')); ?></li>
		</ul>

		<h4 class="bc-fire-explainer__heading" data-bc-fire-explain-block><?php p($l->t('Good to know')); ?></h4>
		<p data-bc-fire-explain-block><?php p($l->t('This is a motivation meter, not financial advice. It does not know about taxes or bad years on the market.')); ?></p>
	</div>
	<footer class="bc-fire-explainer__footer">
		<div class="bc-fire-explainer__actions">
			<?php if ($canManage): ?>
				<a class="bc-btn bc-btn--secondary" data-bc-fire-explain-settings href="#"><?php p($l->t('Adjust FIRE settings')); ?></a>
			<?php endif; ?>
			<button type="button" class="bc-btn bc-btn--primary" data-bc-fire-explain-close autofocus><?php p($l->t('Got it')); ?></button>
		</div>
	</footer>
</dialog>
