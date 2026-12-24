// @ts-check
const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;
const fs = require('fs');
const path = require('path');
const { login, credsFromEnv } = require('./helpers/auth.js');
const { readRequestToken } = require('./helpers/csrf-token.js');

/**
 * FIRE area journey (spec fire-planning-model-2026-12-21): own nav entry,
 * server-rendered glance + breakdown, the plan editor writing the retirement
 * lines / secure income / inflation through the workspace API, and the
 * explainer walkthrough. Fixtures are created through the real API and the
 * workspace is deleted afterwards.
 *
 * The trend/own-number honesty is covered by fire-mode.spec.js; this spec owns
 * the plan inputs and the dedicated /fire page.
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
async function api(page, method, urlPath, body, tokenOverride) {
	const token = tokenOverride || await page.evaluate(() => (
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
	try { json = JSON.parse(text); } catch (_err) { /* recorded below */ }
	return { status: res.status(), ok: res.ok(), json, text };
}

const ALL_THEME_IDS = ['light', 'dark', 'light-highcontrast', 'dark-highcontrast'];

/** Persist the NC user theme via the theming OCS API (same recipe as fire-mode.spec.js). */
async function applyTheme(page, themeId) {
	const failures = await page.evaluate(async ({ target, all }) => {
		const token = (window.OC && window.OC.requestToken)
			|| document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken')
			|| '';
		if (!token) return ['no requesttoken on page'];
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

async function axePage(page) {
	return new AxeBuilder({ page })
		.include('.bc-fire-page')
		.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
		.analyze();
}

test.describe('BudgetCheck FIRE area', () => {
	test.skip(!hasAuthMaterial(), 'Requires storage-state or NC_ADMIN_* / E2E_* credentials');

	test('nav → glance → breakdown → plan editor save → walkthrough → axe', async ({ page }) => {
		test.setTimeout(180_000);
		const pageErrors = [];
		page.on('pageerror', (err) => pageErrors.push(String(err && err.message ? err.message : err)));

		await page.goto('/apps/budgetcheck/dashboard', { waitUntil: 'domcontentloaded' });
		await ensureAuth(page);

		const name = 'FIRE Plan E2E ' + Date.now();
		const created = await api(page, 'POST', '/apps/budgetcheck/api/workspaces', {
			name, type: 'household', currencyCode: 'EUR',
		});
		expect(created.ok, 'create workspace: ' + created.text).toBeTruthy();
		const workspaceId = Number(created.json.workspace.id);

		try {
			const cats = await api(page, 'GET', `/apps/budgetcheck/api/categories?workspaceId=${workspaceId}`);
			const expenseCat = (cats.json.categories || []).find((c) => c.type === 'expense') || cats.json.categories[0];
			const today = new Date().toISOString().slice(0, 10);
			const booked = await api(page, 'POST', '/apps/budgetcheck/api/transactions', {
				workspaceId, direction: 'expense', amount: '1500.00', bookingDate: today,
				categoryId: expenseCat.id, title: 'Living',
			});
			expect(booked.ok, 'seed spending: ' + booked.text).toBeTruthy();
			const enabled = await api(page, 'PUT', `/apps/budgetcheck/api/workspaces/${workspaceId}`, {
				fireModeEnabled: true,
				fireWithdrawalRateBp: 400,
				fireExpectedReturnBp: 700,
				fireInvestedMinor: 10_000_000,
			});
			expect(enabled.ok, 'enable FIRE: ' + enabled.text).toBeTruthy();

			// Nav entry + server-rendered page.
			await page.goto(`/apps/budgetcheck/fire?workspaceId=${workspaceId}`, { waitUntil: 'domcontentloaded' });
			await expect(page.locator('#bc-fire-page-title')).toBeVisible({ timeout: 30_000 });
			const fireNav = page.locator('#app-navigation a', { hasText: 'FIRE' }).first();
			await expect(fireNav).toBeVisible();
			const heroBefore = (await page.locator('[data-bc-fire-page-number]').textContent() || '').trim();
			expect(heroBefore.length).toBeGreaterThan(0);
			await expect(page.locator('.bc-fire-page__breakdown')).toContainText('Withdrawal rate');
			await expect(page.locator('.bc-fire-page__breakdown')).toContainText('Inflation assumption');

			// Plan editor: open deterministically (getAttribute('open') is ''),
			// add a line via the preset, reject an invalid amount on that row,
			// then save the valid plan.
			const editor = page.locator('[data-bc-fire-plan]');
			await editor.evaluate((el) => { el.open = true; });
			const presetLabel = ((await page.locator('[data-bc-fire-preset]').first().textContent()) || '').trim();
			await page.locator('[data-bc-fire-preset]').first().click();
			const labelInput = page.locator('[data-bc-line-label]').last();
			const amountInput = page.locator('[data-bc-line-amount]').last();
			await expect(labelInput).toHaveValue(presetLabel);
			await amountInput.fill('not-a-number');
			await page.click('[data-bc-fire-plan-form] button[type="submit"]');
			await expect(amountInput).toHaveAttribute('aria-invalid', 'true');
			await expect(page.locator('[data-bc-line-error]').last()).toBeVisible();
			expect(page.url()).toContain('/fire');
			await amountInput.fill('2400');
			await page.fill('input[name="fireSecureIncomeMonthly"]', '1000');
			await page.fill('input[name="fireSecureIncomeStartsYears"]', '10');
			await page.fill('input[name="fireInflationPercent"]', '2');
			await Promise.all([
				page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 20_000 }),
				page.click('[data-bc-fire-plan-form] button[type="submit"]'),
			]);
			await page.waitForSelector('#bc-fire-page-title', { timeout: 30_000 });

			const breakdown = await page.locator('.bc-fire-page__breakdown').textContent() || '';
			expect(breakdown).toContain(presetLabel);
			expect(breakdown).toMatch(/2[.,]400/);
			expect(breakdown).toContain('Secure income per month');
			expect(breakdown).toContain('Without the secure income');
			expect(breakdown).toContain('With the secure income');
			const heroAfter = (await page.locator('[data-bc-fire-page-number]').textContent() || '').trim();
			expect(heroAfter, 'the FIRE number reflects the saved plan').not.toBe(heroBefore);
			await expect(page.locator('[data-bc-fire-plan]')).not.toHaveAttribute('open', '');

			// AC-06.2: reopening shows the stored plan prefilled.
			await page.click('[data-bc-fire-edit]');
			await expect(page.locator('[data-bc-fire-plan]')).toHaveAttribute('open', '');
			await expect(page.locator('[data-bc-line-label]').first()).toHaveValue(presetLabel);

			// Walkthrough is a disclosure and explains the assumptions
			// (the first .bc-fire-page__how is the walkthrough, the second
			// is tracker history).
			const walkthrough = page.locator('.bc-fire-page__how').first();
			await walkthrough.locator('summary').click();
			const how = await walkthrough.locator('.bc-fire-page__how-body').textContent() || '';
			expect(how).toMatch(/withdrawal rate/i);
			expect(how).toContain('Inflation only changes');

			// Light and dark axe on the FIRE area.
			const light = await axePage(page);
			expect(light.violations, JSON.stringify(light.violations, null, 2)).toEqual([]);
			await applyTheme(page, 'dark');
			try {
				await page.reload({ waitUntil: 'domcontentloaded' });
				await page.waitForSelector('#bc-fire-page-title', { timeout: 30_000 });
				const dark = await axePage(page);
				expect(dark.violations, JSON.stringify(dark.violations, null, 2)).toEqual([]);
			} finally {
				await applyTheme(page, 'light');
			}

			expect(pageErrors.filter((m) => /fire|plan/i.test(m)), pageErrors.join('\n')).toEqual([]);
		} finally {
			// Same CSRF token-borrow as dashboard-insights: the page the test
			// ends on may carry no request token, and an empty header 412s the
			// cleanup (documentation/budgetcheck/bugs/20261222-fire-mode-e2e-cleanup-csrf.md).
			const cleanupToken = await readRequestToken(page).catch(() => '');
			const cleanup = await api(page, 'DELETE', `/apps/budgetcheck/api/workspaces/${workspaceId}`, {
				confirmName: name,
			}, cleanupToken).catch((err) => ({ status: 0, ok: false, json: null, text: String(err) }));
			expect(cleanup.ok, `FIRE plan fixture cleanup failed: HTTP ${cleanup.status} ${cleanup.text}`).toBeTruthy();
		}
	});
});
