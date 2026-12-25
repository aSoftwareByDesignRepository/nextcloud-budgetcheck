// @ts-check
const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;
const fs = require('fs');
const path = require('path');
const { login, credsFromEnv } = require('./helpers/auth.js');

/**
 * FIRE mode journey (specs fire-mode-2026-12-10 + fire-settings-block-2026-12-11):
 * opt-in via the workspace write API, server-derived numbers (incl.
 * Lean/Fat/Coast + earning-cost exclusion), dashboard card render + axe,
 * own-number override (€850k replaces the calculated hero), the own FIRE
 * settings page (toggle/exclusion/own number prefilled, inline errors),
 * and the off-switch hiding the card again. Fixtures are created through
 * the real API and the workspace is deleted afterwards.
 */
const storageStatePath = path.join(__dirname, '..', '..', '.auth', 'storage-state.json');

function hasAuthMaterial() {
	return !!(
		process.env.NC_ADMIN_USER
		|| (process.env.E2E_USER && (process.env.E2E_PASSWORD || process.env.E2E_PASS))
		|| process.env.E2E_STORAGE_STATE
		|| fs.existsSync(storageStatePath)
	);
}

async function ensureAuth(page) {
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
	test.skip(true, 'On login wall without credentials (storage state may be stale)');
}

/** @param {import('@playwright/test').Page} page */
async function api(page, method, urlPath, body) {
	const token = await page.evaluate(() => (
		(window.OC && window.OC.requestToken)
		|| document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken')
		|| ''
	));
	const res = await page.request.fetch(urlPath, {
		method,
		headers: {
			requesttoken: token,
			'Content-Type': 'application/json',
		},
		data: body === undefined ? undefined : JSON.stringify(body),
	});
	const text = await res.text();
	let json = null;
	try { json = JSON.parse(text); } catch (_err) { /* recorded below */ }
	return { status: res.status(), ok: res.ok(), json, text };
}

const ALL_THEME_IDS = ['light', 'dark', 'light-highcontrast', 'dark-highcontrast'];

/**
 * Persist a Nextcloud user theme via the theming OCS API (survives
 * navigation; in-page class toggles do not). Same recipe as
 * e2e/capture-atlas-craft.spec.js — DS-FIRE-06 dark axe (2026-12-11).
 */
async function applyTheme(page, themeId) {
	const failures = await page.evaluate(async ({ target, all }) => {
		const token = (window.OC && window.OC.requestToken)
			|| document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken')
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
	}, { target: themeId, all: ALL_THEME_IDS });
	expect(failures, `applyTheme(${themeId})`).toEqual([]);
}

async function assertThemeRendered(page, themeId) {
	const dataThemes = await page.evaluate(() => document.body.getAttribute('data-themes') || '');
	const applied = dataThemes.split(',').map((s) => s.trim()).filter(Boolean);
	expect(applied, `body[data-themes] must contain "${themeId}" (got "${dataThemes}")`).toContain(themeId);
}

async function axeMain(page) {
	return new AxeBuilder({ page })
		.include('#bc-main-content')
		.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
		.exclude('#bc-toasts')
		.analyze();
}

test.describe('BudgetCheck FIRE mode (opt-in)', () => {
	test.skip(!hasAuthMaterial(), 'Requires storage-state or NC_ADMIN_* / E2E_* credentials');

	test('enable → server numbers → dashboard card + axe → disable hides card', async ({ page }) => {
		test.setTimeout(180_000);
		const pageErrors = [];
		page.on('pageerror', (err) => pageErrors.push(String(err && err.message ? err.message : err)));

		await page.goto('/apps/budgetcheck/dashboard', { waitUntil: 'domcontentloaded' });
		await ensureAuth(page);
		await page.waitForSelector('[data-bc-insights-grid]', { timeout: 30_000 }).catch(() => {});

		// Fixture: household workspace + one earning-cost category.
		const workspaceName = 'FIRE E2E ' + Date.now();
		const created = await api(page, 'POST', '/apps/budgetcheck/api/workspaces', {
			name: workspaceName,
			type: 'household',
			currencyCode: 'EUR',
		});
		expect(created.ok, 'create workspace: ' + created.text).toBeTruthy();
		const workspaceId = Number(created.json.workspace.id);
		expect(workspaceId).toBeGreaterThan(0);

		try {
			const cat = await api(page, 'POST', '/apps/budgetcheck/api/categories', {
				workspaceId,
				name: 'Side-business tax',
				type: 'expense',
			});
			expect(cat.ok, 'create category: ' + cat.text).toBeTruthy();
			const categoryId = Number(cat.json.category.id);
			expect(categoryId).toBeGreaterThan(0);

			// Enable FIRE with the spec's canonical vectors (€40k/yr, 4%, 7%, €250k invested, 10y coast).
			const enabled = await api(page, 'PUT', `/apps/budgetcheck/api/workspaces/${workspaceId}`, {
				fireModeEnabled: true,
				fireWithdrawalRateBp: 400,
				fireExpectedReturnBp: 700,
				fireInvestedMinor: 25_000_000,
				fireAnnualSpendingOverrideMinor: 4_000_000,
				fireCoastHorizonYears: 10,
				fireExcludedCategoryIds: [categoryId],
			});
			expect(enabled.ok, 'enable FIRE: ' + enabled.text).toBeTruthy();
			expect(enabled.json.workspace.fireModeEnabled).toBe(true);
			expect(enabled.json.workspace.fireExcludedCategoryIds).toEqual([categoryId]);

			// Server is source of truth for every derived number.
			const summary = await api(page, 'GET', `/apps/budgetcheck/api/fire-summary?workspaceId=${workspaceId}`);
			expect(summary.ok, 'fire-summary: ' + summary.text).toBeTruthy();
			const fire = summary.json.fire;
			expect(fire.enabled).toBe(true);
			expect(fire.annualSpendingSource).toBe('override');
			expect(fire.fireNumber.minor).toBe(100_000_000);
			expect(fire.progressRatio).toBe(0.25);
			expect(fire.variants.lean.fireNumber.minor).toBe(70_000_000);
			expect(fire.variants.fat.fireNumber.minor).toBe(130_000_000);
			expect(fire.variants.coast.fireNumber.minor).toBe(50_834_929);
			expect(fire.variants.coast.horizonYears).toBe(10);
			expect(fire.excludedCategoryCount).toBe(1);

			// Tracker (fire-tracker-mobile): enabling with an invested amount
			// recorded exactly one baseline snapshot; change stats are exact zeros.
			expect(fire.history).toHaveLength(1);
			expect(fire.history[0].invested.minor).toBe(25_000_000);
			expect(fire.changeSinceFirst.change.minor).toBe(0);

			// A no-op invested save records nothing new (AC-SNAP-2).
			const noop = await api(page, 'PUT', `/apps/budgetcheck/api/workspaces/${workspaceId}`, {
				fireInvestedMinor: 25_000_000,
			});
			expect(noop.ok, 'no-op invested save: ' + noop.text).toBeTruthy();
			const afterNoop = await api(page, 'GET', `/apps/budgetcheck/api/fire-summary?workspaceId=${workspaceId}`);
			expect(afterNoop.json.fire.history).toHaveLength(1);

			// Changing the invested amount records a second snapshot; with no
			// booked savings transfers the whole change is growth (AC-NUM-12 shape).
			const bumped = await api(page, 'PUT', `/apps/budgetcheck/api/workspaces/${workspaceId}`, {
				fireInvestedMinor: 26_000_000,
			});
			expect(bumped.ok, 'invested change: ' + bumped.text).toBeTruthy();
			const tracked = await api(page, 'GET', `/apps/budgetcheck/api/fire-summary?workspaceId=${workspaceId}`);
			const tf = tracked.json.fire;
			expect(tf.history).toHaveLength(2);
			expect(tf.history[1].invested.minor).toBe(26_000_000);
			expect(tf.changeSinceFirst.change.minor).toBe(1_000_000);
			expect(tf.changeSinceFirst.contributions.minor).toBe(0);
			expect(tf.changeSinceFirst.growth.minor).toBe(1_000_000);

			// The /fire tracker block renders server-side: dated rows (date ·
			// invested · progress), then change and growth lines. Placeholders
			// must be interpolated — PHP t() is vsprintf-only, so a {name}
			// msgid handed an args array is echoed literally (2026-12-25 bug).
			await page.goto(`/apps/budgetcheck/fire?workspaceId=${workspaceId}`, { waitUntil: 'domcontentloaded' });
			const trackerRows = page.locator('[data-bc-fire-tracker-row]');
			await expect(trackerRows).toHaveCount(2);
			await expect(trackerRows.first()).toContainText(/260[.,\s]000/);
			await expect(trackerRows.first()).toContainText('26%');
			const sinceLine = page.locator('#bc-fire-change-since-first');
			await expect(sinceLine).toContainText(/\+.*10[.,\s]000/);
			await expect(sinceLine).toContainText('since');
			const growthLine = page.locator('#bc-fire-growth-label');
			await expect(growthLine).toContainText(/\+.*10[.,\s]000/);
			await expect(growthLine).toContainText('after booked savings transfers');
			await expect(page.locator('.bc-fire-page')).not.toContainText('{amount}');
			await expect(page.locator('.bc-fire-page')).not.toContainText('{contributions}');
			await expect(page.locator('.bc-fire-page')).not.toContainText('{date}');
			await expect(page.locator('#bc-fire-empty-history')).toHaveCount(0);

			// Dashboard card renders the hero number and an accessible progressbar.
			await page.goto(`/apps/budgetcheck/dashboard?workspaceId=${workspaceId}`, { waitUntil: 'domcontentloaded' });
			const card = page.locator('[data-bc-insight="fire"]');
			await expect(card).toBeVisible({ timeout: 30_000 });
			const hero = page.locator('.bc-fire__number');
			await expect(hero).toBeVisible({ timeout: 30_000 });
			expect(await hero.textContent()).toMatch(/1[.,\s]000[.,\s]000/);
			const bar = page.locator('[data-bc-insight-fire] [role="progressbar"]');
			await expect(bar).toHaveAttribute('aria-valuenow', '26');
			// Glance only (addendum 2026-12-21): remaining money + one action
			// into the FIRE area; variants/history live on /fire and in the
			// explainer, never on the card.
			await expect(page.locator('[data-bc-insight-fire] .bc-fire__remaining')).toContainText(/740[.,\s]000/);
			await expect(page.locator('[data-bc-insight-fire] a.bc-fire__open')).toHaveAttribute('href', /\/fire/);
			await expect(page.locator('[data-bc-insight-fire]')).not.toContainText(/Lean FIRE|Fat FIRE/);

			// axe over the dashboard main column (FIRE card included).
			await page.locator('#bc-toasts .bc-toast').evaluateAll((nodes) => nodes.forEach((n) => n.remove())).catch(() => {});
			const dashAxe = await new AxeBuilder({ page })
				.include('#bc-main-content')
				.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
				.exclude('#bc-toasts')
				.analyze();
			expect(dashAxe.violations, JSON.stringify(dashAxe.violations, null, 2)).toEqual([]);

			// Explainer dialog (owner request 2026-12-20): one Explain action
			// opens the native dialog with the live derivation filled from the
			// same payload, is axe-clean, and returns focus on close.
			const explainTrigger = page.locator('[data-bc-fire-info]');
			const explainer = page.locator('#bc-fire-explainer');
			await explainTrigger.click();
			await expect(explainer).toBeVisible();
			await expect(explainer).toContainText('FIRE in plain words');
			await expect(explainer.locator('.bc-fire-explainer__value[data-bc-fire-explain="hero"]').first())
				.toContainText(/1[.,\s]000[.,\s]000/);
			await expect(explainer).toContainText(/Withdrawal rate/);
			const explainerAxe = await new AxeBuilder({ page })
				.include('#bc-fire-explainer')
				.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
				.analyze();
			expect(explainerAxe.violations, JSON.stringify(explainerAxe.violations, null, 2)).toEqual([]);
			await explainer.locator('[data-bc-fire-explain-close]').click();
			await expect(explainer).toBeHidden();
			await expect(explainTrigger).toBeFocused();

			// Own FIRE number (fire-settings-block): €850k replaces the
			// calculated €1M hero; variants/coast derive from the own target
			// and the calculated number stays visible for honesty.
			const ownNumber = await api(page, 'PUT', `/apps/budgetcheck/api/workspaces/${workspaceId}`, {
				fireNumberOverrideMinor: 85_000_000,
			});
			expect(ownNumber.ok, 'set own FIRE number: ' + ownNumber.text).toBeTruthy();
			expect(ownNumber.json.workspace.fireNumberOverrideMinor).toBe(85_000_000);
			const ownSummary = await api(page, 'GET', `/apps/budgetcheck/api/fire-summary?workspaceId=${workspaceId}`);
			const of = ownSummary.json.fire;
			expect(of.fireNumber.minor).toBe(85_000_000);
			expect(of.fireNumberSource).toBe('yours');
			expect(of.fireNumberOverride.minor).toBe(85_000_000);
			expect(of.calculatedFireNumber.minor).toBe(100_000_000);
			expect(of.method).toBe('fire_number_yours');
			// Server rounds display ratios to 4dp (FireService::compute).
			expect(of.progressRatio).toBeCloseTo(26_000_000 / 85_000_000, 4);
			expect(of.variants.lean.fireNumber.minor).toBe(59_500_000);
			expect(of.variants.fat.fireNumber.minor).toBe(110_500_000);
			expect(of.variants.coast.fireNumber.minor).toBe(43_209_690);

			await page.goto(`/apps/budgetcheck/dashboard?workspaceId=${workspaceId}`, { waitUntil: 'domcontentloaded' });
			await expect(page.locator('[data-bc-insight="fire"]')).toBeVisible({ timeout: 30_000 });
			await expect(page.locator('.bc-fire__number')).toContainText(/850[.,\s]000/);
			// Years-to-FIRE stays visible with an own number (effective target),
			// as the prominent verdict line (mobile fire.years parity).
			await expect(page.locator('[data-bc-insight-fire] .bc-fire__years')).toContainText(/years to go/, { timeout: 15_000 });
			await expect(page.locator('[data-bc-insight-fire] [role="progressbar"]')).toHaveAttribute('aria-valuenow', '31');
			// The card has one action: the FIRE plan area (addendum 2026-12-21).
			await expect(page.locator('[data-bc-insight-fire] a.bc-fire__open'))
				.toHaveAttribute('href', /\/fire/);
			// Explainer in own-number mode: the own formula replaces the
			// spending derivation, and the calculated number stays visible.
			await page.locator('[data-bc-fire-info]').click();
			await expect(page.locator('#bc-fire-explainer')).toBeVisible();
			await expect(page.locator('[data-bc-fire-explain-formula="yours"]')).toBeVisible();
			await expect(page.locator('[data-bc-fire-explain-formula="calculated"]')).toBeHidden();
			await expect(page.locator('#bc-fire-explainer')).toContainText(/850[.,\s]000/);
			await expect(page.locator('#bc-fire-explainer')).toContainText(/Calculated from spending/);
			await page.keyboard.press('Escape');
			await expect(page.locator('#bc-fire-explainer')).toBeHidden();
			const ownDashAxe = await axeMain(page);
			expect(ownDashAxe.violations, JSON.stringify(ownDashAxe.violations, null, 2)).toEqual([]);

			// Workspace details no longer hosts the FIRE form — only a pointer.
			await page.goto(`/apps/budgetcheck/settings/workspace?workspaceId=${workspaceId}`, { waitUntil: 'domcontentloaded' });
			await expect(page.locator('input[name="fireModeEnabled"]')).toHaveCount(0);
			await expect(page.locator('a.bc-inline-link[href*="/settings/fire"]')).toBeVisible({ timeout: 30_000 });

			// Own FIRE settings page: toggle on, exclusion + own number prefilled.
			await page.goto(`/apps/budgetcheck/settings/fire?workspaceId=${workspaceId}`, { waitUntil: 'domcontentloaded' });
			await page.waitForSelector('[data-bc-fire-form]', { timeout: 30_000 });
			await expect(page.locator('input[name="fireModeEnabled"]')).toBeChecked();
			await expect(page.locator(`input[name="fireExcludedCategoryId"][value="${categoryId}"]`)).toBeChecked({ timeout: 15_000 });
			await expect(page.locator('input[name="fireFireNumberAmount"]')).toHaveValue(/850[.,\s]?000/);
			const settingsAxe = await new AxeBuilder({ page })
				.include('#bc-main-content')
				.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
				.exclude('#bc-toasts')
				.analyze();
			expect(settingsAxe.violations, JSON.stringify(settingsAxe.violations, null, 2)).toEqual([]);

			// DS-FIRE-06 dark-theme axe (2026-12-11): same FIRE surfaces under
			// the persisted dark theme — dashboard card + settings fieldset.
			await applyTheme(page, 'dark');
			try {
				await page.goto(`/apps/budgetcheck/dashboard?workspaceId=${workspaceId}`, { waitUntil: 'domcontentloaded' });
				await expect(page.locator('[data-bc-insight="fire"]')).toBeVisible({ timeout: 30_000 });
				await assertThemeRendered(page, 'dark');
				const darkDashAxe = await axeMain(page);
				expect(darkDashAxe.violations, JSON.stringify(darkDashAxe.violations, null, 2)).toEqual([]);
				// The explainer is top-layer: axe it separately under the dark theme.
				await page.locator('[data-bc-fire-info]').click();
				await expect(page.locator('#bc-fire-explainer')).toBeVisible();
				const darkExplainerAxe = await new AxeBuilder({ page })
					.include('#bc-fire-explainer')
					.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
					.analyze();
				expect(darkExplainerAxe.violations, JSON.stringify(darkExplainerAxe.violations, null, 2)).toEqual([]);
				await page.keyboard.press('Escape');
				await expect(page.locator('#bc-fire-explainer')).toBeHidden();

				await page.goto(`/apps/budgetcheck/settings/fire?workspaceId=${workspaceId}`, { waitUntil: 'domcontentloaded' });
				await page.waitForSelector('[data-bc-fire-form]', { timeout: 30_000 });
				await assertThemeRendered(page, 'dark');
				const darkSettingsAxe = await axeMain(page);
				expect(darkSettingsAxe.violations, JSON.stringify(darkSettingsAxe.violations, null, 2)).toEqual([]);
			} finally {
				await applyTheme(page, 'light');
			}

			// Inline field error (US-FIRE-4 AC-1 / AC-UI-2): an out-of-range
			// withdrawal rate pins aria-invalid + .bc-field-error on the named
			// input and never submits.
			await page.goto(`/apps/budgetcheck/settings/fire?workspaceId=${workspaceId}`, { waitUntil: 'domcontentloaded' });
			await page.waitForSelector('[data-bc-fire-form]', { timeout: 30_000 });
			await page.fill('input[name="fireWithdrawalRatePercent"]', '20');
			await page.click('[data-bc-fire-form] button[type="submit"]');
			const withdrawalInput = page.locator('input[name="fireWithdrawalRatePercent"]');
			await expect(withdrawalInput).toHaveAttribute('aria-invalid', 'true', { timeout: 10_000 });
			await expect(page.locator('.bc-field-error')).toContainText(/1% and 10%|1 % and 10 %/);
			// Nothing was written: reload shows the stored 4% again.
			await page.reload({ waitUntil: 'domcontentloaded' });
			await page.waitForSelector('[data-bc-fire-form]', { timeout: 30_000 });
			const afterReload = await api(page, 'GET', `/apps/budgetcheck/api/fire-summary?workspaceId=${workspaceId}`);
			expect(afterReload.json.fire.withdrawalRateBp).toBe(400);

			// Same inline pinning for the own FIRE number: 0 is rejected
			// client-side with the leave-empty remedy, nothing is written.
			await page.fill('input[name="fireFireNumberAmount"]', '0');
			await page.click('[data-bc-fire-form] button[type="submit"]');
			const ownNumberInput = page.locator('input[name="fireFireNumberAmount"]');
			await expect(ownNumberInput).toHaveAttribute('aria-invalid', 'true', { timeout: 10_000 });
			await expect(page.locator('.bc-field-error')).toContainText(/more than zero/);
			const afterBadOwn = await api(page, 'GET', `/apps/budgetcheck/api/fire-summary?workspaceId=${workspaceId}`);
			expect(afterBadOwn.json.fire.fireNumber.minor).toBe(85_000_000);

			// Off-switch: summary short-circuits and the card disappears.
			const disabled = await api(page, 'PUT', `/apps/budgetcheck/api/workspaces/${workspaceId}`, {
				fireModeEnabled: false,
			});
			expect(disabled.ok, 'disable FIRE: ' + disabled.text).toBeTruthy();
			// Stored assumptions survive a hide/show cycle (toggle-only write).
			expect(disabled.json.workspace.fireWithdrawalRateBp).toBe(400);
			expect(disabled.json.workspace.fireNumberOverrideMinor).toBe(85_000_000);
			expect(disabled.json.workspace.fireExcludedCategoryIds).toEqual([categoryId]);

			const off = await api(page, 'GET', `/apps/budgetcheck/api/fire-summary?workspaceId=${workspaceId}`);
			expect(off.json.fire).toEqual({ enabled: false });

			await page.goto(`/apps/budgetcheck/dashboard?workspaceId=${workspaceId}`, { waitUntil: 'domcontentloaded' });
			await expect(page.locator('[data-bc-insights-grid]')).toBeVisible({ timeout: 30_000 });
			await expect(card).toBeHidden({ timeout: 30_000 });

			expect(pageErrors.filter((m) => /reading ['"]workspace['"]|fire/i.test(m)), pageErrors.join('\n')).toEqual([]);
		} finally {
			// deleteWorkspace requires an exact confirmName. Cleanup failure must
			// fail loudly: a leaked FIRE workspace mutates later dashboard/settings
			// assertions on the shared instance.
			// The dashboard shell can carry no NC request token, so the
			// CSRF-protected DELETE would 412. The settings page always has one:
			// borrow it there first (documentation/budgetcheck/bugs/
			// 20261222-fire-mode-e2e-cleanup-csrf.md).
			const hasToken = await page.evaluate(() => !!(
				(window.OC && window.OC.requestToken)
				|| document.querySelector('head[data-requesttoken]')
			));
			if (!hasToken) {
				await page.goto('/apps/budgetcheck/settings/workspace', { waitUntil: 'domcontentloaded' }).catch(() => {});
			}
			const cleanup = await api(page, 'DELETE', `/apps/budgetcheck/api/workspaces/${workspaceId}`, {
				confirmName: workspaceName,
			}).catch((err) => ({ status: 0, ok: false, json: null, text: String(err) }));
			expect(cleanup.ok, `FIRE fixture workspace cleanup failed: HTTP ${cleanup.status} ${cleanup.text}`).toBeTruthy();
		}
	});
});
