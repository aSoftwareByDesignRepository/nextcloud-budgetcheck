#!/usr/bin/env node
/**
 * Source-pin contract for the FIRE area page (/fire).
 *
 * The page is server-rendered; js/fire.js owns only the plan editor. Pins the
 * things a refactor could silently break:
 *  - the page is reachable only through its own route + nav item and always
 *    has a recovery redirect for non-household / FIRE-off states;
 *  - the plan form writes through the workspace PUT (one writer) and sends
 *    every plan key;
 *  - the client never re-implements the FIRE formula (server is source of
 *    truth, NN-05);
 *  - the breakdown is rendered from the server payload, not computed in JS;
 *  - every editor control carries the server field alias for inline errors.
 */
'use strict';

const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..', '..');
const PAGE_JS = fs.readFileSync(path.join(ROOT, 'js', 'fire.js'), 'utf8');
const PAGE_TPL = fs.readFileSync(path.join(ROOT, 'templates', 'fire.php'), 'utf8');
const ROUTES = fs.readFileSync(path.join(ROOT, 'appinfo', 'routes.php'), 'utf8');
const CONTROLLER = fs.readFileSync(path.join(ROOT, 'lib', 'Controller', 'PageController.php'), 'utf8');
const FIRE_SERVICE = fs.readFileSync(path.join(ROOT, 'lib', 'Service', 'FireService.php'), 'utf8');

let failures = 0;
function assert(cond, msg) {
	if (!cond) {
		failures += 1;
		process.stderr.write('FAIL: ' + msg + '\n');
	}
}

// ── route, nav and recovery redirects ───────────────────────────────────
assert(/page#fire[^\n]*'\/fire'/.test(ROUTES), 'route page#fire at /fire');
assert(/public function fire\(\)/.test(CONTROLLER), 'PageController::fire exists');
assert(/budgetcheck\.page\.fire/.test(CONTROLLER), 'nav links to the FIRE page');
assert(/\$workspaceType === WorkspaceService::TYPE_HOUSEHOLD && !empty\(\$workspace\['fireModeEnabled'\]\)/.test(CONTROLLER),
	'nav item only for household workspaces with FIRE enabled');
assert(/empty\(\$workspace\['fireModeEnabled'\]\)/.test(CONTROLLER) && /settingsSection/.test(CONTROLLER),
	'FIRE-off redirects to the settings section instead of a dead end');
assert(/\$this->fire->summary\(/.test(CONTROLLER), 'page data comes from FireService::summary');

// ── server-rendered breakdown, no client formula fork ──────────────────
assert(/retirementPlan/.test(PAGE_TPL) && /fireNumberWithoutSecureIncome/.test(PAGE_TPL),
	'template renders the plan breakdown from the payload');
assert(!/annualSpendingMinor \*|withdrawalRateBp \/ 10000|Math\.pow|\(1 \+ \w+\) \*\*/.test(PAGE_JS),
	'no FIRE formula in the page JS (server is the only math implementation)');

// ── one writer, every plan key ──────────────────────────────────────────
assert(PAGE_JS.includes("Api.put('/apps/budgetcheck/api/workspaces/' + Ws.workspace.id"),
	'plan saves through the workspace PUT');
['fireRetirementLines', 'fireSecureIncomeMonthlyMinor', 'fireSecureIncomeStartsYears', 'fireInflationBp'].forEach((key) => {
	assert(PAGE_JS.includes(key), 'page sends ' + key);
	assert(PAGE_TPL.includes('data-field="' + key + '"'), 'template aliases server field ' + key);
});
assert(PAGE_JS.includes('Money.parsePercentBp') && PAGE_JS.includes('Money.parseHuman'),
	'forgiving parsers shared with the rest of the app');
assert(/raw\.startsWith\('-'\)/.test(PAGE_JS),
	'negative plan lines peel the sign before the positive-only parser');

// ── progressive disclosure: closed unless there is something to edit ──
assert(/\$editorOpen = !\$hasPlan \|\| \$planNegative/.test(PAGE_TPL),
	'editor opens only for no plan / an invalid plan');
assert(PAGE_TPL.includes('<details id="bc-fire-plan-editor"'), 'editor is a disclosure');
assert(PAGE_TPL.includes('data-bc-fire-line-template'), 'add-line rows keep their translated template in the template');
assert(PAGE_TPL.includes('data-bc-fire-edit') && /editor\.open = true/.test(PAGE_JS),
	'the Edit plan shortcut really opens the editor (not a hash-only scroll)');
assert(/prefers-reduced-motion: reduce/.test(PAGE_JS), 'the smooth scroll respects reduced motion');

// ── a11y: progressbar and one labelled action per control ──────────────
assert(PAGE_TPL.includes('role="progressbar"') && PAGE_TPL.includes('aria-valuetext'), 'progressbar carries text value');
assert(/aria-label="<\?php p\(\$l->t\('Remove line'\)\); \?>"/.test(PAGE_TPL), 'icon-only remove button has a name');

// ── FM-06: presets, row-scoped errors, inert start year ─────────────────
['Health insurance', 'Commute', 'Housing', 'Children'].forEach((preset) => {
	assert(PAGE_TPL.includes('data-bc-fire-preset="<?php p($l->t(\'' + preset + '\')); ?>"'),
		'preset button added for ' + preset);
});
assert(PAGE_JS.includes('data-bc-fire-preset') && PAGE_JS.includes('addRow('),
	'presets add a prefilled row through the same capped add path');
assert(PAGE_TPL.includes('data-bc-line-error') && PAGE_JS.includes('data-bc-line-error')
	&& PAGE_JS.includes('setAttribute(\'aria-invalid\''),
	'invalid line marks only its own row (aria-invalid + inline error)');
assert(PAGE_TPL.includes('data-bc-fire-starts-hint') && PAGE_JS.includes('data-bc-fire-starts-hint'),
	'start year without secure income is disclosed as ignored');

// ── fire-milestones-2026-12-26: ladder + recorded dots server-rendered ──
assert(/\$fire\['milestones'\]/.test(PAGE_TPL), 'milestone strip renders from the server payload');
assert(PAGE_TPL.includes('bc-fire-path__today') && PAGE_TPL.includes('bc-fire-path__recorded'),
	'path chart draws the today rule and the recorded dots');
assert(/projection\['history'\]/.test(PAGE_TPL), 'recorded dots come from projection.history');
['quarter', 'half', 'threequarters', 'coast', 'goal'].forEach((key) => {
	assert(PAGE_TPL.includes("'" + key + "'"), 'milestone key ' + key + ' maps to a translated label');
});
assert(PAGE_TPL.includes('reachedYearMonth'),
	'milestone ETA prints the server month, never a client recomputation');
assert(!/reachedYearMonth|milestones|projectionHistory/.test(PAGE_JS),
	'page JS never recomputes milestones or history positions');
assert(PAGE_TPL.includes('bc-fire-path__table--recorded'),
	'recorded dots are tabulated inside the Chart data disclosure');
assert(PAGE_TPL.includes('not reached at this pace'),
	'unreached rungs get the honest tail instead of a fake date');
assert(/function projectionHistory\(/.test(FIRE_SERVICE) && /function milestones\(/.test(FIRE_SERVICE),
	'FireService owns the history projection and the milestone ladder');
assert(/'milestones' => \$milestones/.test(FIRE_SERVICE),
	'summary() ships the milestone ladder in the payload');
assert(/min\(0, \(\$ts - \$nowTs\)/.test(FIRE_SERVICE),
	'future-dated snapshots clamp to today, never to a positive x');

if (failures > 0) {
	process.stderr.write(failures + ' assertion(s) failed\n');
	process.exit(1);
}
process.stdout.write('OK fire-page contract: all pins hold\n');
