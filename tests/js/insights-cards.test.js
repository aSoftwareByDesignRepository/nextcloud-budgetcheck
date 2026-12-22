#!/usr/bin/env node
/**
 * Source-pin contract for the dashboard Insights cards (analytics-insights):
 * forecast hero + budget meter, top payees, category trend.
 *
 * Pins the honesty rules a renderer rewrite could silently break:
 *  - the trend bar height and every shown number use the SAME total
 *    (actual + specials) — the historical bug drew a bar from the sum
 *    while labelling only `actual`, so a specials-only month looked
 *    "0,00 €" tall;
 *  - per-month exact amounts stay in the accessible name even though the
 *    visual value labels are gone (NN-03: numbers are the semantic carrier);
 *  - the null-payee sentinel is translated at render;
 *  - the insights grid stops announcing aria-busy once loading finished;
 *  - both trend selects are template-rendered with visible labels.
 */
'use strict';

const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..', '..');
const DASHBOARD = fs.readFileSync(path.join(ROOT, 'js', 'dashboard.js'), 'utf8');
const TEMPLATE = fs.readFileSync(path.join(ROOT, 'templates', 'dashboard.php'), 'utf8');

let failures = 0;
function assert(cond, msg) {
	if (!cond) {
		failures += 1;
		process.stderr.write('FAIL: ' + msg + '\n');
	}
}

// ── trend honesty: one total for bar and label ─────────────────────────
assert(/const sumOf = \(s\) =>/.test(DASHBOARD), 'trend total helper exists');
assert(/bar\.style\.height = Math\.max\(total === 0 \? 2 : 6, pct\) \+ '%'/.test(DASHBOARD),
	'bar height derives from the summed total');
assert(/const fmtTotal = \(s\) => \{/.test(DASHBOARD) && DASHBOARD.includes('minor: sumOf(s)'),
	'shown amount is the same summed total (never actual-only)');
assert(!/Money\.formatEnvelope\(s\.actual/.test(DASHBOARD),
	'no actual-only label left in the trend renderer');

// ── trend semantics: per-month numbers stay in the accessible name ────
assert(DASHBOARD.includes("'aria-label': itemLabel"), 'each trend listitem carries its amount as accessible name');
assert(DASHBOARD.includes('monthLong.format(d)') && DASHBOARD.includes('monthNarrow.format(d)'),
	'month names are localized (long for AT, narrow for the axis)');
assert(/bc-trend-bars__barwrap/.test(DASHBOARD) && /'aria-hidden': 'true'/.test(DASHBOARD),
	'bars are decoration, hidden from AT');
assert(DASHBOARD.includes("t('budgetcheck', 'Average per month')"), 'summary shows the monthly average');
assert(DASHBOARD.includes('selectedName(catSelect)'), 'summary names the selected category');

// ── payees ─────────────────────────────────────────────────────────────
assert(DASHBOARD.includes("p.name === '(No payee)' ? t('budgetcheck', 'No payee') : p.name"),
	'null-payee sentinel translated at render');
assert(DASHBOARD.includes('bc-payee__share-fill') && DASHBOARD.includes("attrs: { 'aria-hidden': 'true' }"),
	'share meter is decoration; percentage stays in the text');
assert(DASHBOARD.includes('bc-payee__rank'), 'rank rendered');

// ── forecast ───────────────────────────────────────────────────────────
assert(DASHBOARD.includes('bc-insight__hero-label') && DASHBOARD.includes('bc-insight__hero'),
	'forecast leads with one hero figure');
assert(DASHBOARD.includes("role: 'progressbar'") && DASHBOARD.includes("'aria-valuetext': pct + '%'"),
	'budget meter announces the true percentage');
assert(DASHBOARD.includes('Math.min(100, pct)'), 'budget meter caps the bar, not the number');

// ── loading state is honest ────────────────────────────────────────────
assert(/grid\.setAttribute\('aria-busy', 'false'\)/.test(DASHBOARD),
	'insights grid leaves aria-busy=true behind after loading');

// ── filters are template-owned, labelled, and keyboard-usable ─────────
assert(TEMPLATE.includes('data-bc-insight-cat-select') && TEMPLATE.includes('data-bc-insight-compare-select'),
	'both trend selects are rendered by the template');
assert(TEMPLATE.includes('for="bc-insight-compare"') && TEMPLATE.includes('Compare with'),
	'compare select has a visible label');
assert(!/insertAdjacentElement\('afterend', cmp\)/.test(DASHBOARD),
	'compare select is not created ad hoc by JS anymore');

if (failures > 0) {
	process.stderr.write(failures + ' assertion(s) failed\n');
	process.exit(1);
}
process.stdout.write('OK insights-cards contract: all pins hold\n');
