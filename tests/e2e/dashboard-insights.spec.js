// @ts-check
const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;
const fs = require('fs');
const path = require('path');
const { login, credsFromEnv } = require('./helpers/auth.js');
const { readRequestToken } = require('./helpers/csrf-token.js');

/**
 * Dashboard Insights journey (analytics-insights + the 2026-12-20 redesign):
 * forecast hero, top payees, category trend. The trend assertions are the
 * honesty contract: a month holding a special booking must show its FULL
 * total (actual + specials) in the accessible name and the summary, because
 * the bar has always been drawn from that sum.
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

test.describe('BudgetCheck dashboard insights', () => {
	test.skip(!hasAuthMaterial(), 'Requires storage-state or NC_ADMIN_* / E2E_* credentials');

	test('cards render live numbers, trend totals stay honest, compare works, axe clean', async ({ page }) => {
		test.setTimeout(180_000);
		const pageErrors = [];
		page.on('pageerror', (err) => pageErrors.push(String(err && err.message ? err.message : err)));

		await page.goto('/apps/budgetcheck/dashboard', { waitUntil: 'domcontentloaded' });
		await ensureAuth(page);

		const name = 'Insights E2E ' + Date.now();
		const created = await api(page, 'POST', '/apps/budgetcheck/api/workspaces', {
			name, type: 'household', currencyCode: 'EUR',
		});
		expect(created.ok, 'create workspace: ' + created.text).toBeTruthy();
		const workspaceId = Number(created.json.workspace.id);

		try {
			const mkCat = async (catName) => {
				const res = await api(page, 'POST', '/apps/budgetcheck/api/categories', { workspaceId, name: catName, type: 'expense' });
				expect(res.ok, 'create category: ' + res.text).toBeTruthy();
				return Number(res.json.category.id);
			};
			const foodId = await mkCat('Lebensmittel');
			const rentId = await mkCat('Wohnen');
			const payee = await api(page, 'POST', '/apps/budgetcheck/api/payees', { workspaceId, name: 'Bäckerei' });
			expect(payee.ok, 'create payee: ' + payee.text).toBeTruthy();
			const payeeId = Number(payee.json.payee.id);

			const today = new Date().toISOString().slice(0, 10);
			const book = async (data) => {
				const res = await api(page, 'POST', '/apps/budgetcheck/api/transactions', Object.assign({ workspaceId, bookingDate: today }, data));
				expect(res.ok, 'book transaction: ' + res.text).toBeTruthy();
			};
			// Food: 100 normal + 50 special with payee, 30 without payee.
			// The special is the regression witness: an actual-only label
			// would show 130 instead of the bar's 180 total.
			await book({ direction: 'expense', amount: '100.00', categoryId: foodId, title: 'Groceries', payeeId });
			await book({ direction: 'expense', amount: '50.00', categoryId: foodId, title: 'Party tray', payeeId, isSpecial: true });
			await book({ direction: 'expense', amount: '30.00', categoryId: foodId, title: 'Market' });
			await book({ direction: 'expense', amount: '900.00', categoryId: rentId, title: 'Rent' });

			await page.goto(`/apps/budgetcheck/dashboard?workspaceId=${workspaceId}`, { waitUntil: 'domcontentloaded' });
			const grid = page.locator('[data-bc-insights-grid]');
			await expect(grid).toBeVisible({ timeout: 30_000 });
			await expect(grid).toHaveAttribute('aria-busy', 'false', { timeout: 30_000 });

			// Forecast: hero figure when the month has enough data, otherwise
			// the honest insufficient-data hint. Never a blank card.
			const forecast = page.locator('[data-bc-insight="forecast"]');
			await expect(forecast).toBeVisible();
			await expect(forecast).toContainText(/So far|Not enough entries yet/);

			// Top payees: ranked rows with amount and share text. Order is
			// server data (highest spend first) - assert per row, not position.
			const payees = page.locator('[data-bc-insight="payees"] .bc-payee');
			await expect(payees).toHaveCount(2);
			const bakery = payees.filter({ hasText: 'Bäckerei' });
			await expect(bakery).toHaveCount(1);
			await expect(bakery).toContainText(/150[.,]00/);
			await expect(bakery).toContainText('%');
			// The API's NULL bucket sentinel is translated at render.
			await expect(page.locator('[data-bc-insight="payees"]')).not.toContainText('(No payee)');

			// Trend: 12 month slots, special included in the accessible name.
			const trend = page.locator('[data-bc-insight="trend"]');
			const items = trend.locator('.bc-trend-bars__item');
			await expect(items).toHaveCount(12);
			await trend.locator('[data-bc-insight-cat-select]').selectOption(String(foodId));
			await expect(trend.locator('.bc-trend-summary')).toContainText(/180[.,]00/, { timeout: 15_000 });
			const ariaNow = await items.last().getAttribute('aria-label');
			expect(ariaNow, 'last month slot is the current month').toContain(String(new Date().getFullYear()));
			expect(ariaNow, 'trend label carries the full total (actual + specials)').toMatch(/180[.,]00/);

			// Compare mode: second series doubles the bars in each slot.
			await trend.locator('[data-bc-insight-compare-select]').selectOption(String(rentId));
			await expect(items.last().locator('.bc-trend-bars__bar')).toHaveCount(2, { timeout: 15_000 });
			await expect(trend.locator('.bc-trend-summary')).toContainText(/900[.,]00/);

			// Keyboard reaches both filters and the chart updates from the
			// second select without a pointer.
			const catSelect = trend.locator('[data-bc-insight-cat-select]');
			await catSelect.focus();
			await expect(catSelect).toBeFocused();
			await catSelect.selectOption(String(rentId));

			// axe over the insights section (light theme).
			const axe = await new AxeBuilder({ page })
				.include('[data-bc-insights]')
				.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
				.exclude('#bc-toasts')
				.analyze();
			expect(axe.violations, JSON.stringify(axe.violations, null, 2)).toEqual([]);

			expect(pageErrors.filter((m) => /insight|trend|payee/i.test(m)), pageErrors.join('\n')).toEqual([]);
		} finally {
			// The shell may have no request token by now (dashboard at
			// domcontentloaded); borrowing one from a token-bearing page keeps
			// the CSRF-protected cleanup from 412-ing and leaking the fixture.
			const cleanupToken = await readRequestToken(page).catch(() => '');
			const cleanup = await api(page, 'DELETE', `/apps/budgetcheck/api/workspaces/${workspaceId}`, {
				confirmName: name,
			}, cleanupToken).catch((err) => ({ status: 0, ok: false, json: null, text: String(err) }));
			expect(cleanup.ok, `Insights fixture workspace cleanup failed: HTTP ${cleanup.status} ${cleanup.text}`).toBeTruthy();
		}
	});
});
