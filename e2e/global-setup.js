'use strict';

/**
 * Optional: log in once and write Playwright storage state when credentials are set.
 * E2E_USER + E2E_PASSWORD (or E2E_PASS) → .auth/storage-state.json
 */
const fs = require('fs');
const path = require('path');
const { chromium } = require('@playwright/test');

module.exports = async function globalSetup() {
	const { acquireSharedInstanceLock } = await import('./shared-instance-lock.mjs')
	await acquireSharedInstanceLock('budgetcheck')
	const { resetE2eUserState } = await import('../../_shared/e2e/reset-e2e-user-state.mjs')
	resetE2eUserState()
	const agentUser = process.env.E2E_USER;
	const agentPass = process.env.E2E_PASSWORD || process.env.E2E_PASS;
	if (!agentUser || !agentPass) {
		return;
	}

	const base = (process.env.E2E_BASE || process.env.BASE_URL || 'http://localhost:8081').replace(/\/$/, '');
	const loginUrl = process.env.E2E_LOGIN_URL || `${base}/index.php/login`;
	const outputPath = process.env.E2E_STORAGE_STATE
		? path.resolve(process.env.E2E_STORAGE_STATE)
		: path.join(__dirname, '..', '.auth', 'storage-state.json');

	fs.mkdirSync(path.dirname(outputPath), { recursive: true });

	const browser = await chromium.launch({ headless: true });
	const context = await browser.newContext();
	const page = await context.newPage();
	page.on('pageerror', (err) => console.warn(`[budgetcheck:e2e] login pageerror: ${String(err).slice(0, 300)}`));
	page.on('console', (msg) => {
		if (msg.type() === 'error') console.warn(`[budgetcheck:e2e] login console: ${msg.text().slice(0, 300)}`);
	});
	page.on('requestfailed', (req) => console.warn(`[budgetcheck:e2e] login reqfail: ${req.method()} ${req.url().slice(0, 120)} ${req.failure()?.errorText}`));
	try {
		const cdp = await context.newCDPSession(page);
		await cdp.send('Network.enable');
		cdp.on('Network.requestWillBeSent', (e) => {
			if (e.request.method === 'POST') {
				console.warn(`[budgetcheck:e2e] CDP POST ${e.request.url} wall=${new Date(e.wallTime * 1000).toISOString()} initiator=${JSON.stringify(e.initiator?.stack?.callFrames?.slice(0, 8) ?? e.initiator)}`);
			}
		});
	} catch (err) {
		console.warn(`[budgetcheck:e2e] CDP attach failed: ${err.message}`);
	}
	page.on('response', (res) => {
		if (res.status() >= 400) console.warn(`[budgetcheck:e2e] login http${res.status()}: ${res.url().slice(0, 120)}`);
	});
	const dbgT0 = Date.now();
	const dbg = (m) => console.log(`[budgetcheck:e2e] +${Date.now() - dbgT0}ms ${new Date().toISOString()} ${m}`);
	await page.goto(loginUrl, { waitUntil: 'domcontentloaded' });
	dbg('goto done');
	console.log(`[budgetcheck:e2e] login target: ${page.url()} ua=${await page.evaluate(() => navigator.userAgent)}`);
	console.log(`[budgetcheck:e2e] env: ${JSON.stringify(Object.fromEntries(Object.entries(process.env).filter(([k]) => /PLAYWRIGHT|PWTEST|HEADLESS|^CI$|CHROM/i.test(k))))} version=${browser.version()}`);

	const accountField = page.locator('input#user, input[name="user"]').first();
	const passwordField = page.locator('input#password, input[name="password"]').first();
	try {
		await accountField.waitFor({ state: 'visible', timeout: 30_000 });
		dbg('account visible');
	} catch (err) {
		await browser.close();
		// Credentials were provided — fail hard so CI cannot false-green.
		throw new Error('[budgetcheck:e2e] global-setup: login form not ready with E2E_USER set');
	}
	const submitButton = page.locator('button[type="submit"], input[type="submit"]').first();
	const loginHeading = page.getByRole('heading', { name: /log in to nextcloud|bei nextcloud anmelden/i });
	// Older NC renders the submit disabled until Vue hydrates; on NC35 it is
	// always enabled, so wait only when it actually reports disabled.
	let loggedIn = false;
	for (let attempt = 0; attempt < 2 && !loggedIn; attempt++) {
		if (attempt > 0) {
			// NC bruteforce throttling can delay a correct login by seconds;
			// re-submit only if the form is still up.
			await page.waitForTimeout(5000);
			if (!(await loginHeading.isVisible({ timeout: 2000 }).catch(() => false))) {
				loggedIn = true;
				break;
			}
		}
		await submitButton.waitFor({ state: 'visible', timeout: 15000 });
		// NC35 Vue mounts the login form after domcontentloaded with an empty
		// model: a pre-hydration fill is clobbered on mount and the submit
		// stays disabled forever. Fill, wait for the enabled submit, refill
		// if clobbered (same race + fix as tests/e2e/helpers/auth.js).
		for (let fillAttempt = 0; fillAttempt < 3; fillAttempt++) {
			await accountField.fill(agentUser);
			dbg(`fillAttempt ${fillAttempt} user filled`);
			await passwordField.fill(agentPass);
			dbg(`fillAttempt ${fillAttempt} password filled`);
			try {
				await page.waitForFunction(
					(el) => !!el && !el.disabled,
					await submitButton.elementHandle(),
					{ timeout: 10000 },
				);
				break;
			} catch {
				// Not enabled yet (hydration pending or fields clobbered) — refill.
				const probe = await page.evaluate(() => ({
					passLen: document.querySelector('input#password, input[name="password"]')?.value.length,
					origin: location.origin,
					href: location.href,
					formAction: document.querySelector('form')?.action,
					forms: document.querySelectorAll('form').length,
					alerts: [...document.querySelectorAll('[role="alert"], .text-error, .error')].slice(0, 3).map((el) => el.textContent?.trim().slice(0, 120)),
				})).catch(() => ({}));
				console.warn(`[budgetcheck:e2e] login fill attempt ${fillAttempt}: userVal=${JSON.stringify(await accountField.inputValue().catch(() => '?'))} disabled=${await submitButton.isDisabled().catch(() => '?')} probe=${JSON.stringify(probe)}`);
			}
		}
		if (await submitButton.isDisabled().catch(() => false)) {
			// NC35 login Vue keeps the submit disabled in some runner contexts
			// despite retained values; submit the form element directly.
			console.warn('[budgetcheck:e2e] login submit still disabled — requestSubmit() fallback');
			await page.locator('form').first().evaluate((f) => f.requestSubmit());
		} else {
			await submitButton.click();
		}
		try {
			await page.waitForURL((url) => !url.pathname.includes('/login'), { timeout: 30_000 });
			loggedIn = true;
		} catch {
			loggedIn = await loginHeading.isVisible({ timeout: 1000 }).then((v) => !v).catch(() => false);
		}
	}
	if (!loggedIn) {
		await browser.close();
		throw new Error('[budgetcheck:e2e] global-setup: login failed with E2E_USER set');
	}
	await context.storageState({ path: outputPath });
	await browser.close();
	console.log(`[budgetcheck:e2e] storage state written: ${outputPath}`);
	process.env.E2E_STORAGE_STATE = outputPath;
};
