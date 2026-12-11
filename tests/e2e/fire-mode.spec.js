// @ts-check
const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;
const fs = require('fs');
const path = require('path');
const { login, credsFromEnv } = require('./helpers/auth.js');

/**
 * FIRE mode journey (spec fire-mode-2026-12-10): opt-in via the workspace
 * write API, server-derived numbers (incl. Lean/Fat/Coast + earning-cost
 * exclusion), dashboard card render + axe, settings fieldset render, and
 * the off-switch hiding the card again. Fixtures are created through the
 * real API and the workspace is deleted afterwards.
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

			// Dashboard card renders the hero number and an accessible progressbar.
			await page.goto(`/apps/budgetcheck/dashboard?workspaceId=${workspaceId}`, { waitUntil: 'domcontentloaded' });
			const card = page.locator('[data-bc-insight="fire"]');
			await expect(card).toBeVisible({ timeout: 30_000 });
			const hero = page.locator('.bc-fire__number');
			await expect(hero).toBeVisible({ timeout: 30_000 });
			expect(await hero.textContent()).toMatch(/1[.,\s]000[.,\s]000/);
			const bar = page.locator('[data-bc-insight-fire] [role="progressbar"]');
			await expect(bar).toHaveAttribute('aria-valuenow', '26');
			await expect(page.locator('[data-bc-insight-fire]')).toContainText(/70/);
			await expect(page.locator('[data-bc-insight-fire]')).toContainText(/130/);
			await expect(page.locator('[data-bc-insight-fire]')).toContainText(/after booked savings transfers/);

			// axe over the dashboard main column (FIRE card included).
			await page.locator('#bc-toasts .bc-toast').evaluateAll((nodes) => nodes.forEach((n) => n.remove())).catch(() => {});
			const dashAxe = await new AxeBuilder({ page })
				.include('#bc-main-content')
				.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
				.exclude('#bc-toasts')
				.analyze();
			expect(dashAxe.violations, JSON.stringify(dashAxe.violations, null, 2)).toEqual([]);

			// Settings fieldset: toggle on, exclusion pre-ticked.
			await page.goto(`/apps/budgetcheck/settings/workspace?workspaceId=${workspaceId}`, { waitUntil: 'domcontentloaded' });
			await page.waitForSelector('[data-bc-fire-fieldset]', { timeout: 30_000 });
			await expect(page.locator('input[name="fireModeEnabled"]')).toBeChecked();
			await expect(page.locator(`input[name="fireExcludedCategoryId"][value="${categoryId}"]`)).toBeChecked({ timeout: 15_000 });
			const settingsAxe = await new AxeBuilder({ page })
				.include('#bc-main-content')
				.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
				.exclude('#bc-toasts')
				.analyze();
			expect(settingsAxe.violations, JSON.stringify(settingsAxe.violations, null, 2)).toEqual([]);

			// Inline field error (US-FIRE-4 AC-1 / AC-UI-2): an out-of-range
			// withdrawal rate pins aria-invalid + .bc-field-error on the named
			// input and never submits.
			await page.fill('input[name="fireWithdrawalRatePercent"]', '20');
			await page.click('[data-bc-workspace-form] button[type="submit"]');
			const withdrawalInput = page.locator('input[name="fireWithdrawalRatePercent"]');
			await expect(withdrawalInput).toHaveAttribute('aria-invalid', 'true', { timeout: 10_000 });
			await expect(page.locator('.bc-field-error')).toContainText(/1% and 10%|1 % and 10 %/);
			// Nothing was written: reload shows the stored 4% again.
			await page.reload({ waitUntil: 'domcontentloaded' });
			await page.waitForSelector('[data-bc-fire-fieldset]', { timeout: 30_000 });
			const afterReload = await api(page, 'GET', `/apps/budgetcheck/api/fire-summary?workspaceId=${workspaceId}`);
			expect(afterReload.json.fire.withdrawalRateBp).toBe(400);

			// Off-switch: summary short-circuits and the card disappears.
			const disabled = await api(page, 'PUT', `/apps/budgetcheck/api/workspaces/${workspaceId}`, {
				fireModeEnabled: false,
			});
			expect(disabled.ok, 'disable FIRE: ' + disabled.text).toBeTruthy();
			// Stored assumptions survive a hide/show cycle (toggle-only write).
			expect(disabled.json.workspace.fireWithdrawalRateBp).toBe(400);
			expect(disabled.json.workspace.fireExcludedCategoryIds).toEqual([categoryId]);

			const off = await api(page, 'GET', `/apps/budgetcheck/api/fire-summary?workspaceId=${workspaceId}`);
			expect(off.json.fire).toEqual({ enabled: false });

			await page.goto(`/apps/budgetcheck/dashboard?workspaceId=${workspaceId}`, { waitUntil: 'domcontentloaded' });
			await expect(page.locator('[data-bc-insights-grid]')).toBeVisible({ timeout: 30_000 });
			await expect(card).toBeHidden({ timeout: 30_000 });

			expect(pageErrors.filter((m) => /reading ['"]workspace['"]|fire/i.test(m)), pageErrors.join('\n')).toEqual([]);
		} finally {
			// deleteWorkspace requires an exact confirmName — without it the
			// fixture workspace leaked on the shared instance (400 swallowed).
			await api(page, 'DELETE', `/apps/budgetcheck/api/workspaces/${workspaceId}`, {
				confirmName: workspaceName,
			}).catch(() => {});
		}
	});
});
