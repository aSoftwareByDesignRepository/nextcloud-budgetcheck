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
assert(DASHBOARD.includes('not financial advice'), 'estimate/not-advice label rendered verbatim');
assert(DASHBOARD.includes('annualSpendingSource'), 'spending source string drives label');
assert(DASHBOARD.includes("annualSpendingSource === 'override'") && DASHBOARD.includes('last 12 months'),
	'both method labels handled (override vs trailing-12m)');

// ── AC-F1-1: env.formatted must be gone at the three F-1 sites ─────────
assert(!/fc\.mtd.*formatted|\.total\.formatted|s\.actual\.formatted/.test(DASHBOARD),
	'no leftover .formatted reads on forecast/payees/trend (F-1)');
assert(count(DASHBOARD, 'Money.formatEnvelope') >= 4,
	'Money.formatEnvelope used at F-1 sites + FIRE card (found ' + count(DASHBOARD, 'Money.formatEnvelope') + ')');

// ── own FIRE number (fire-settings-block) ──────────────────────────────
assert(DASHBOARD.includes("fire.fireNumberSource === 'yours'"), 'own-number hero label switches on fireNumberSource');
assert(DASHBOARD.includes('fire.calculatedFireNumber') && DASHBOARD.includes('Calculated from spending'),
	'calculated comparison row rendered when own number is set');
assert(DASHBOARD.includes('settingsSections?.fire'), 'dashboard deep-links to the FIRE settings page');
assert(DASHBOARD.includes('fire.yearsToFi') && DASHBOARD.includes('bc-fire__years') && DASHBOARD.includes('years to go at your current saving pace'),
	'years-to-FIRE rendered as a prominent verdict line (mobile fire.years parity)');
assert(DASHBOARD.includes('the FIRE settings'), 'settings hints point at the FIRE page');

// ── variants + exclusions disclosure ───────────────────────────────────
assert(DASHBOARD.includes('variants.lean') && DASHBOARD.includes('variants.fat'), 'lean/fat rows rendered');
assert(DASHBOARD.includes('variants.coast'), 'coast row handled');
assert(DASHBOARD.includes('excludedCategoryCount'), 'exclusion disclosed on card');
assert(DASHBOARD.includes('non-living-cost'), 'exclusion uses honest wording');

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
assert(DASHBOARD.includes('fire.history') && DASHBOARD.includes('changeSinceFirst'),
	'tracker history + change stats rendered');
assert(DASHBOARD.includes('after booked savings transfers'),
	'growth labelled after booked savings transfers (NN-FT-04)');
assert(DASHBOARD.includes('History starts with your next saved invested amount'),
	'honest empty-history hint (no synthetic first point)');
assert(TEMPLATE.includes('records a dated snapshot'), 'settings copy explains snapshot-on-save');

if (failures > 0) {
	process.stderr.write(failures + ' assertion(s) failed\n');
	process.exit(1);
}
process.stdout.write('OK fire-insight contract: all pins hold\n');
