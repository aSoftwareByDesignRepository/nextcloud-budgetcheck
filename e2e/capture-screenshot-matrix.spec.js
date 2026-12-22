// @ts-check
/**
 * BudgetCheck screenshot-matrix capture (farm gate
 * `.cursor/atlas-farm-v3/scripts/check-screenshot-matrix.py budgetcheck`).
 *
 * Manifest-driven sibling of e2e/capture-atlas-craft.spec.js: every cell
 * declared in e2e/screenshot-matrix.json is captured at 320/768/1280 in
 * light, plus the desktop-dark cell per surface (theme applied through
 * the Nextcloud theming OCS API and verified on <body data-themes>, so a
 * "dark" cell can never silently be a light render). The `fire` and
 * `settings-fire` surfaces need a FIRE-enabled workspace: one
 * throwaway fixture workspace is created through the real API, captured,
 * and deleted again (same recipe as tests/e2e/fire-mode.spec.js).
 *
 * Run (from nextcloud/apps/budgetcheck, dev instance up):
 *   set -a; source tests/e2e/.env 2>/dev/null; set +a
 *   E2E_BASE=http://192.168.178.66:8081 npx playwright test e2e/capture-screenshot-matrix.spec.js
 * Env: BC_CAPTURE_WS (populated workspace, default 100),
 *      BC_SHOT_OUT (output dir override).
 */
const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');
const { login, credsFromEnv } = require('../tests/e2e/helpers/auth.js');
const { forgetLastUsedWorkspace } = require('./helpers/theming.js');

const BASE = (process.env.E2E_BASE || process.env.BASE_URL || process.env.NC_BASE_URL || 'http://localhost:8081').replace(/\/$/, '');
const OUT = process.env.BC_SHOT_OUT
	|| path.resolve(__dirname, '../../../../.cursor/atlas-farm-v3/artifacts/budgetcheck/craft/web');
// BC_CAPTURE_WS overrides; otherwise resolved from the workspaces API at
// runtime (auto-increment ids differ per instance — a hard-coded 100
// silently captured the picker, 2026-12-11).
let WS = process.env.BC_CAPTURE_WS || null;
const MANIFEST = JSON.parse(fs.readFileSync(path.join(__dirname, 'screenshot-matrix.json'), 'utf8'));
const ALL_THEMES = ['light', 'dark', 'light-highcontrast', 'dark-highcontrast'];
const storageStatePath = path.join(__dirname, '..', '.auth', 'storage-state.json');

function hasAuthMaterial() {
	return !!(
		process.env.NC_ADMIN_USER
		|| (process.env.E2E_USER && (process.env.E2E_PASSWORD || process.env.E2E_PASS))
		|| process.env.E2E_STORAGE_STATE
		|| fs.existsSync(storageStatePath)
	);
}

async function ensureAuthed(page) {
	await page.goto(`${BASE}/apps/budgetcheck/dashboard`, { waitUntil: 'domcontentloaded' });
	if (!page.url().includes('/login')) return;
	if (process.env.NC_ADMIN_USER) {
		await login(page, credsFromEnv('ADMIN'));
		return;
	}
	if (process.env.E2E_USER && (process.env.E2E_PASSWORD || process.env.E2E_PASS)) {
		await login(page, {
			username: process.env.E2E_USER,
			password: process.env.E2E_PASSWORD || process.env.E2E_PASS || '',
		});
		return;
	}
	throw new Error('On the login wall without credentials — storage state is stale or missing');
}

/** Persist theme via theming OCS (survives navigation); same recipe as capture-atlas-craft. */
async function applyTheme(page, themeId) {
	const failures = await page.evaluate(async ({ target, all }) => {
		const token = (window.OC && window.OC.requestToken)
			|| (document.querySelector('head[data-requesttoken]')
				&& document.querySelector('head[data-requesttoken]').getAttribute('data-requesttoken'))
			|| '';
		if (!token) return ['no requesttoken on page (not an authenticated Nextcloud page?)'];
		const headers = { requesttoken: token, 'OCS-APIRequest': 'true', Accept: 'application/json' };
		const problems = [];
		for (const id of all.filter((t) => t !== target)) {
			const res = await fetch(`/ocs/v2.php/apps/theming/api/v1/theme/${id}`, { method: 'DELETE', credentials: 'same-origin', headers });
			if (!res.ok && res.status !== 400) problems.push(`disable ${id}: HTTP ${res.status}`);
		}
		const res = await fetch(`/ocs/v2.php/apps/theming/api/v1/theme/${target}/enable`, { method: 'PUT', credentials: 'same-origin', headers });
		if (!res.ok && res.status !== 400) problems.push(`enable ${target}: HTTP ${res.status}`);
		return problems;
	}, { target: themeId, all: ALL_THEMES });
	if (failures.length) throw new Error(`applyTheme(${themeId}): ${failures.join('; ')}`);
}

async function assertThemeRendered(page, themeId) {
	const dataThemes = await page.evaluate(() => document.body.getAttribute('data-themes') || '');
	const applied = dataThemes.split(',').map((s) => s.trim()).filter(Boolean);
	expect(applied, `body[data-themes] must contain "${themeId}" (got "${dataThemes}")`).toContain(themeId);
}

async function api(page, method, urlPath, body) {
	const token = await page.evaluate(() => (
		(window.OC && window.OC.requestToken)
		|| document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken')
		|| ''
	));
	const res = await page.request.fetch(urlPath, {
		method,
		headers: { requesttoken: token, 'Content-Type': 'application/json' },
		data: body === undefined ? undefined : JSON.stringify(body),
	});
	const text = await res.text();
	let json = null;
	try { json = JSON.parse(text); } catch (_err) { /* recorded by caller */ }
	return { status: res.status(), ok: res.ok(), json, text };
}

/** Create + FIRE-enable a throwaway workspace; returns {id, name} for cleanup. */
async function createFireFixture(page) {
	const workspaceName = 'FIRE Matrix ' + Date.now();
	const created = await api(page, 'POST', '/apps/budgetcheck/api/workspaces', {
		name: workspaceName,
		type: 'household',
		currencyCode: 'EUR',
	});
	expect(created.ok, 'create FIRE fixture workspace: ' + created.text).toBeTruthy();
	const workspaceId = Number(created.json.workspace.id);
	const cat = await api(page, 'POST', '/apps/budgetcheck/api/categories', {
		workspaceId,
		name: 'Side-business tax',
		type: 'expense',
	});
	expect(cat.ok, 'create FIRE fixture category: ' + cat.text).toBeTruthy();
	const enabled = await api(page, 'PUT', `/apps/budgetcheck/api/workspaces/${workspaceId}`, {
		fireModeEnabled: true,
		fireWithdrawalRateBp: 400,
		fireExpectedReturnBp: 700,
		fireInvestedMinor: 25_000_000,
		fireAnnualSpendingOverrideMinor: 4_000_000,
		fireCoastHorizonYears: 10,
		fireExcludedCategoryIds: [Number(cat.json.category.id)],
	});
	expect(enabled.ok, 'enable FIRE on fixture: ' + enabled.text).toBeTruthy();
	return { id: workspaceId, name: workspaceName };
}

async function shot(page, routePath, file, themeId, mustSeeSelector = null) {
	await page.goto(`${BASE}/index.php/apps/budgetcheck${routePath}`, { waitUntil: 'domcontentloaded' });
	await page.waitForSelector('#bc-main-content, #bc-denied-main', { timeout: 30_000 });
	await page.waitForTimeout(900);
	if (themeId) await assertThemeRendered(page, themeId);
	if (mustSeeSelector) await expect(page.locator(mustSeeSelector)).toBeVisible({ timeout: 10_000 });
	await page.evaluate(() => {
		document.querySelectorAll('#bc-toasts .bc-toast, #bc-toasts [role="status"]').forEach((n) => n.remove());
	}).catch(() => {});
	fs.mkdirSync(OUT, { recursive: true });
	await page.screenshot({ path: path.join(OUT, file), fullPage: true });
	console.log('shot', file);
}

function fillPath(template, fireWsId) {
	return template.replaceAll('{FIRE_WS}', String(fireWsId)).replaceAll('{WS}', String(WS));
}

/** First household workspace visible to the capture user = populated surface. */
async function resolvePopulatedWs(page) {
	if (WS) return;
	const res = await api(page, 'GET', '/apps/budgetcheck/api/workspaces');
	expect(res.ok, 'list workspaces: ' + res.text).toBeTruthy();
	const rows = Array.isArray(res.json.workspaces) ? res.json.workspaces : [];
	const household = rows.find((w) => w.type === 'household' && w.isActive !== false);
	const pick = household || rows[0];
	expect(pick, 'capture user needs at least one workspace').toBeTruthy();
	WS = String(pick.id);
	console.log('populated workspace resolved:', WS, pick.name);
}

test.describe('BudgetCheck screenshot matrix', () => {
	test.skip(!hasAuthMaterial(), 'Requires NC_ADMIN_* / E2E_* credentials or .auth/storage-state.json');

	test('capture every manifest cell (light x3 viewports + desktop-dark)', async ({ page }) => {
		test.setTimeout(900_000);
		await ensureAuthed(page);
		await resolvePopulatedWs(page);
		await applyTheme(page, 'light');

		const fire = await createFireFixture(page);
		try {
			// Sanity: the FIRE card really renders on the fixture dashboard,
			// so the `fire` cells are evidence, not empty pages.
			await page.goto(`${BASE}/index.php/apps/budgetcheck/dashboard?workspaceId=${fire.id}`, { waitUntil: 'domcontentloaded' });
			await expect(page.locator('[data-bc-insight="fire"]')).toBeVisible({ timeout: 30_000 });
			await expect(page.locator('.bc-fire__number')).toBeVisible({ timeout: 30_000 });
			// The years verdict line is title evidence for the fire cells.
			await expect(page.locator('[data-bc-insight-fire] .bc-fire__years')).toBeVisible({ timeout: 30_000 });

			for (const surface of MANIFEST.surfaces) {
				const routePath = fillPath(surface.path, fire.id);
				for (const state of surface.states || ['current']) {
					for (const vp of MANIFEST.viewports) {
						await page.setViewportSize({ width: vp.width, height: vp.height });
						const file = `${MANIFEST.prefix}-${surface.id}-${state}-${vp.name}.png`;
						if (surface.id === 'dashboard' && state === 'empty') {
							// Picker/empty state: forget the last-used workspace pref
							// or `/` silently re-renders the populated dashboard.
							forgetLastUsedWorkspace();
							await shot(page, '/', file, 'light', '#bc-empty-title');
						} else if (surface.id === 'dashboard' && state === 'populated') {
							// A "populated" dashboard that fell back to the picker
							// has no insights grid — fail instead of capturing it.
							await shot(page, routePath, file, 'light', '[data-bc-insights-grid]');
						} else if (surface.id === 'fire-plan') {
							// The FIRE area must really render its plan page.
							await shot(page, routePath, file, 'light', '#bc-fire-page-title');
						} else if (surface.id === 'settings-fire') {
							// Own FIRE settings page (1.8.0): fail unless the
							// own-number field really rendered — a stale route
							// here once captured the workspace page unnoticed.
							await shot(page, routePath, file, 'light', 'input[name="fireFireNumberAmount"]');
						} else {
							await shot(page, routePath, file, 'light');
						}
					}
				}
			}

			// Desktop-dark cells (one per surface, first state) — theme applied
			// server-side via OCS and asserted on <body data-themes>.
			await applyTheme(page, 'dark');
			await page.setViewportSize({ width: 1280, height: 800 });
			for (const surface of MANIFEST.surfaces) {
				if (!surface.dark) continue;
				const state = (surface.states || ['current'])[0];
				const file = `${MANIFEST.prefix}-${surface.id}-${state}-desktop-dark.png`;
				await shot(page, fillPath(surface.path, fire.id), file, 'dark');
			}
		} finally {
			await applyTheme(page, 'light');
			const cleanup = await api(page, 'DELETE', `/apps/budgetcheck/api/workspaces/${fire.id}`, {
				confirmName: fire.name,
			}).catch((err) => ({ status: 0, ok: false, json: null, text: String(err) }));
			expect(cleanup.ok, `screenshot-matrix FIRE fixture cleanup failed: HTTP ${cleanup.status} ${cleanup.text}`).toBeTruthy();
		}
	});
});
