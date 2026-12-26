#!/usr/bin/env node
/**
 * Source-pin contract test for FIRE mode (spec: fire-mode-2026-12-10 §10).
 *
 * Pins the client-side contract that a renderer rewrite could silently break:
 *  - endpoint URL + disabled-mode hide path (NN-03 / AC-API-3)
 *  - method/estimate label rendered verbatim (NN-01)
 *  - Money.formatEnvelope at all three F-1 fix sites + FIRE card (AC-F1-1)
 *  - settings payload key names (contract registry: fire-workspace-settings)
 *  - progressbar accessibility attrs (AC-A11Y-1)
 *  - failed category fetch never wipes saved exclusions
 */
'use strict';

const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..', '..');
const DASHBOARD = fs.readFileSync(path.join(ROOT, 'js', 'dashboard.js'), 'utf8');
const SETTINGS = fs.readFileSync(path.join(ROOT, 'js', 'settings.js'), 'utf8');
const TEMPLATE = fs.readFileSync(path.join(ROOT, 'templates', 'parts', 'settings', 'fire.php'), 'utf8');
const DASH_TEMPLATE = fs.readFileSync(path.join(ROOT, 'templates', 'dashboard.php'), 'utf8');
const EXPLAINER = fs.readFileSync(path.join(ROOT, 'templates', 'parts', 'dashboard-fire-explainer.php'), 'utf8');
const FIRE_PAGE = fs.readFileSync(path.join(ROOT, 'templates', 'fire.php'), 'utf8');

let failures = 0;
function assert(cond, msg) {
	if (!cond) {
		failures += 1;
		process.stderr.write('FAIL: ' + msg + '\n');
	}
}
function count(haystack, needle) {
	return haystack.split(needle).length - 1;
}

// ── endpoint + hide path ────────────────────────────────────────────────
assert(DASHBOARD.includes("'/apps/budgetcheck/api/fire-summary'"), 'dashboard fetches /api/fire-summary');
assert(/renderFire/.test(DASHBOARD), 'renderFire exists');
assert(/!fire \|\| !fire\.enabled/.test(DASHBOARD) && /article\.hidden = true/.test(DASHBOARD),
	'disabled mode hides the FIRE article (NN-03)');

// ── NN-01: method/estimate label rendered, never bare number ───────────
assert(EXPLAINER.includes('not financial advice'), 'estimate/not-advice label rendered verbatim (in explainer dialog, rendered on dashboard page)');
assert(DASHBOARD.includes('annualSpendingSource'), 'spending source string drives label');
assert(DASHBOARD.includes("annualSpendingSource === 'override'") && EXPLAINER.includes('last 12 months'),
	'both method labels handled (override vs trailing-12m)');

// ── AC-F1-1: env.formatted must be gone at the three F-1 sites ─────────
assert(!/fc\.mtd.*formatted|\.total\.formatted|s\.actual\.formatted/.test(DASHBOARD),
	'no leftover .formatted reads on forecast/payees/trend (F-1)');
assert(count(DASHBOARD, 'Money.formatEnvelope') >= 4,
	'Money.formatEnvelope used at F-1 sites + FIRE card (found ' + count(DASHBOARD, 'Money.formatEnvelope') + ')');

// ── own FIRE number (fire-settings-block) ──────────────────────────────
assert(DASHBOARD.includes("fire.fireNumberSource === 'yours'"), 'own-number hero label switches on fireNumberSource');
assert(DASHBOARD.includes('fire.calculatedFireNumber') && EXPLAINER.includes('Calculated from spending'),
	'calculated comparison row rendered when own number is set');
assert(DASHBOARD.includes('settingsSections?.fire'), 'dashboard deep-links to the FIRE settings page');
assert(DASHBOARD.includes('fire.yearsToFi') && DASHBOARD.includes('bc-fire__years') && DASHBOARD.includes('years to go at your current saving pace'),
	'years-to-FIRE rendered as a prominent verdict line (mobile fire.years parity)');
assert(DASHBOARD.includes('the FIRE settings'), 'settings hints point at the FIRE page');

// ── variants + exclusions disclosure ───────────────────────────────────
assert(DASHBOARD.includes('variants.lean') && DASHBOARD.includes('variants.fat'), 'lean/fat rows rendered');
assert(DASHBOARD.includes('variants.coast'), 'coast row handled');
assert(DASHBOARD.includes('excludedCategoryCount'), 'exclusion disclosed on card');
assert(EXPLAINER.includes('non-living-cost'), 'exclusion uses honest wording (in explainer dialog)');

// ── A11y: progressbar carries value in text too ─────────────────────────
assert(DASHBOARD.includes("role: 'progressbar'"), 'progressbar role present');
assert(DASHBOARD.includes('aria-valuenow'), 'aria-valuenow present');
assert(/pct \+ '%'/.test(DASHBOARD), 'percent rendered as text next to bar (1.1.1)');
assert(DASHBOARD.includes('Math.min(100, pct)'), 'huge invested caps bar width, true % in text');

// ── settings payload contract ───────────────────────────────────────────
['fireModeEnabled', 'fireWithdrawalRateBp', 'fireExpectedReturnBp', 'fireInvestedMinor',
	'fireAnnualSpendingOverrideMinor', 'fireNumberOverrideMinor', 'fireCoastHorizonYears', 'fireExcludedCategoryIds',
].forEach((key) => {
	assert(SETTINGS.includes('payload.' + key), 'settings payload sends ' + key);
});
assert(/fields\.hidden = !toggle\.checked/.test(SETTINGS), 'untick hides fields (progressive disclosure)');
assert(SETTINGS.includes('parsePercentBp'), 'forgiving percent parser present');
// US-FIRE-4 AC-1 / AC-UI-2: invalid FIRE input pins an inline field error
// (aria-invalid + .bc-field-error via Msg.fieldError), never a banner alone.
['fireWithdrawalRatePercent', 'fireExpectedReturnPercent', 'fireInvestedAmount',
	'fireAnnualSpendingOverrideAmount', 'fireFireNumberAmount', 'fireCoastHorizonYears',
].forEach((name) => {
	assert(SETTINGS.includes("Msg.fieldError('" + name + "'"), 'client validation pins inline error on ' + name);
});
// Server 400 `fields` keys are payload names (fireWithdrawalRateBp …); the
// template inputs carry data-field aliases so the shared field-errors
// renderer resolves them (name alone would miss 5 of 6 FIRE controls).
['fireWithdrawalRateBp', 'fireExpectedReturnBp', 'fireInvestedMinor',
	'fireAnnualSpendingOverrideMinor', 'fireNumberOverrideMinor', 'fireExcludedCategoryIds',
].forEach((key) => {
	assert(TEMPLATE.includes('data-field="' + key + '"'), 'template aliases server field key ' + key);
});
assert(SETTINGS.includes("dataset.loaded === '1'"), 'failed category fetch never wipes exclusions');

// ── template needles (webMustContain per contract registry) ────────────
['name="fireModeEnabled"', 'name="fireWithdrawalRatePercent"', 'name="fireExpectedReturnPercent"',
	'name="fireInvestedAmount"', 'name="fireAnnualSpendingOverrideAmount"', 'name="fireFireNumberAmount"',
	'name="fireCoastHorizonYears"', 'data-bc-fire-excluded', 'data-bc-fire-form',
].forEach((needle) => {
	assert(TEMPLATE.includes(needle), 'settings template contains ' + needle);
});

// ── tracker history (spec: fire-tracker-mobile-2026-12-10) ─────────────
// ── tracker history (spec: fire-tracker-mobile-2026-12-10) ─────────────
assert(FIRE_PAGE.includes("$fire['history']") && FIRE_PAGE.includes('changeSinceFirst'),
	'tracker history + change stats rendered on /fire page');
assert(FIRE_PAGE.includes('after booked savings transfers'),
	'growth labelled after booked savings transfers (NN-FT-04)');
assert(FIRE_PAGE.includes('History starts with your next saved invested amount'),
	'honest empty-history hint (no synthetic first point)');
// PHP t() routes params through vsprintf only: a {name} msgid with an args
// array renders the placeholder literally (2026-12-25 {amount} bug). Every
// {name} msgid must be interpolated via str_replace after t().
assert(!/\$l->t\('[^'\n]*\{[a-zA-Z]+\}[^'\n]*'\s*,\s*\[/.test(FIRE_PAGE),
	'no {placeholder} msgid takes a t() args array — PHP vsprintf cannot substitute it');
assert(FIRE_PAGE.includes('{amount} since {date}'),
	'change line uses the {amount} since {date} msgid');
assert(FIRE_PAGE.includes("$changeSince['change']") && FIRE_PAGE.includes("$changeSince['growth']"),
	'since line uses change, growth line uses growth = Δ − contributions');
assert(FIRE_PAGE.includes("$snapshot['invested']") && FIRE_PAGE.includes('progressRatio'),
	'history rows render date · invested · progress %');
assert(FIRE_PAGE.includes('array_slice($history, -3)'),
	'history block caps at the latest 3 rows');
assert(/id="bc-fire-tracker-title"/.test(FIRE_PAGE),
	'aria-labelledby="bc-fire-tracker-title" has a real target');
assert(FIRE_PAGE.includes('$history === []'),
	'empty-history hint is gated on missing history, not on fireNumber');
assert(TEMPLATE.includes('records a dated snapshot'), 'settings copy explains snapshot-on-save');

// ── explainer dialog (owner request 2026-12-20) ────────────────────────
// One popup answers "what does this mean, where do the numbers come from".
// Every value is filled from the SAME fire-summary payload (no extra
// request); sentences with embedded values keep their translated template
// so each language keeps its own word order.
assert(DASH_TEMPLATE.includes('dashboard-fire-explainer.php'), 'dashboard renders the explainer partial');
assert(/<dialog[^>]*id="bc-fire-explainer"/.test(EXPLAINER) && EXPLAINER.includes('aria-labelledby="bc-fire-explainer-title"'),
	'explainer is a native labelled <dialog>');
assert(DASH_TEMPLATE.includes('data-bc-fire-info') && DASH_TEMPLATE.includes('aria-haspopup="dialog"'),
	'card exposes one Explain trigger with dialog semantics');
assert(DASHBOARD.includes('wireFireExplainer') && DASHBOARD.includes('showModal()'),
	'explainer opens through showModal (focus trap + Escape for free)');
assert(DASHBOARD.includes("dataset.bcWired === '1'"), 'explainer wiring is idempotent across dashboard reloads');
assert(/addEventListener\('keydown'[\s\S]{0,400}dialog\.close\(\)/.test(DASHBOARD),
	'Escape is closed by the app itself (NC notification handlers can preventDefault the native cancel)');
assert(DASHBOARD.includes('data-bc-fire-explain-close') && EXPLAINER.includes('data-bc-fire-explain-close'),
	'explainer has an explicit close action');
assert(DASHBOARD.includes('fillFireExplainer'), 'renderFire fills the explainer from the payload');
['hero', 'rate', 'spending', 'invested', 'progress', 'savings', 'savings-rate',
	'calculated', 'lean', 'fat', 'coast', 'window-from', 'window-to',
	'retirement-spending', 'secure-income', 'secure-starts', 'without-secure', 'inflation', 'real-return',
].forEach((slot) => {
	assert(EXPLAINER.includes('data-bc-fire-explain="' + slot + '"'),
		'explainer slot rendered: ' + slot);
	assert(DASHBOARD.includes("'" + slot + "'"), 'dashboard fills explainer slot: ' + slot);
});
assert(EXPLAINER.includes('data-bc-fire-explain-formula="calculated"')
	&& EXPLAINER.includes('data-bc-fire-explain-formula="yours"')
	&& DASHBOARD.includes("fire.fireNumberSource !== 'yours'"),
	'own-number vs calculated formula variants both rendered and toggled');
assert(EXPLAINER.includes('data-bc-fire-explain-years="projected"')
	&& EXPLAINER.includes('data-bc-fire-explain-years="reached"')
	&& EXPLAINER.includes('data-bc-fire-explain-years="never"'),
	'all years-to-go states have honest copy');
assert(EXPLAINER.includes('data-bc-fire-explain-nodata') && DASHBOARD.includes("fire.status === 'no_data'"),
	'no-data state hides the detail blocks instead of showing empty math');
assert(DASHBOARD.includes('fireExplainTemplate') && EXPLAINER.includes('{years}') && EXPLAINER.includes('{savings}') && EXPLAINER.includes('{return}'),
	'sentences with embedded values keep {placeholder} templates (translatable word order)');
assert(EXPLAINER.includes('data-bc-fire-explain-settings') && DASHBOARD.includes("settingsSections.fire"),
	'explainer deep-links to the FIRE settings page');
assert(EXPLAINER.includes('not financial advice') && EXPLAINER.includes('taxes or bad years'),
	'explainer keeps the estimate disclaimer (NN-01/NN-08)');
assert(EXPLAINER.includes('%%'), 'percent-carrying msgids keep the vsprintf escape in templates');
assert(/fireExplainSet\(root, 'spending', plan \? fmt\(plan\.retirementSpending\) : fmt\(fire\.annualSpending\)\)/.test(DASHBOARD),
	'the explainer formula uses the spending the target was built from');
assert(DASHBOARD.includes("'[data-bc-fire-explain-plan]'") && EXPLAINER.includes('data-bc-fire-explain-plan hidden'),
	'plan block is hidden unless a plan exists (no empty section)');

// ── FM-05/FM-07: neutral variant labels + the full retirement plan ──────
assert(EXPLAINER.includes('Lean FIRE (70%%)') && EXPLAINER.includes('Fat FIRE (130%%)'),
	'variant labels name the factor, never a share of spending');
assert(!/of spending/.test(EXPLAINER), 'no explainer string claims a variant is a share of spending');
['plan-base', 'secure-discounted', 'with-secure'].forEach((slot) => {
	assert(EXPLAINER.includes('data-bc-fire-explain="' + slot + '"'), 'plan detail slot rendered: ' + slot);
	assert(DASHBOARD.includes("'" + slot + "'"), 'dashboard fills plan detail slot: ' + slot);
});
assert(EXPLAINER.includes('data-bc-fire-explain-lines') && DASHBOARD.includes("'[data-bc-fire-explain-lines]'"),
	'every plan line is rendered from the payload');
assert(EXPLAINER.includes('data-bc-fire-explain-bridge') && DASHBOARD.includes('data-bc-fire-explain-bridge')
	&& DASHBOARD.includes('bridgeYears') && DASHBOARD.includes('bridgeCapital'),
	'the bridge is explained in one sentence with its years and capital');
assert(DASHBOARD.includes('data-bc-fire-explain-row="lean"') || DASHBOARD.includes("'[data-bc-fire-explain-row=\"lean\"]'"),
	'lean row is toggled from the payload instead of showing a fake zero');

if (failures > 0) {
	process.stderr.write(failures + ' assertion(s) failed\n');
	process.exit(1);
}
process.stdout.write('OK fire-insight contract: all pins hold\n');
