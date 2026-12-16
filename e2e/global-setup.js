'use strict';

/**
 * Optional: log in once and write Playwright storage state when credentials are set.
 * E2E_USER + E2E_PASSWORD (or E2E_PASS) → .auth/storage-state.json
 *
 * Login goes through the context request jar (form POST), not the Vue login
 * form: on NC35 a stray implicit submit right after the password fill gets
 * CSP-blocked in runner contexts and wedges the form's `loading` state with
 * the button disabled forever (values retained, no error shown). The API
 * login yields the identical session cookies storageState needs — and it
 * MUST send a trusted `Origin` header: NC35 LoginController::tryLogin
 * rejects Origin-less POSTs (LOGIN_MSG_INVALID_ORIGIN, 303 back to /login).
 */
const fs = require('fs');
const path = require('path');
const { chromium } = require('@playwright/test');
const { spawnSync } = require('child_process');

module.exports = async function globalSetup() {
	const { acquireSharedInstanceLock } = await import('./shared-instance-lock.mjs')
	await acquireSharedInstanceLock('budgetcheck')
	const { resetE2eUserState } = await import('../../_shared/e2e/reset-e2e-user-state.mjs')
	resetE2eUserState()
	const agentUser = process.env.E2E_USER;
	if (agentUser) {
		// Workspace hard-delete is deliberately capped at 5/hour in product.
		// The suite exercises that destructive path through throwaway fixtures;
		// reset only this test user's bucket at suite start so a rerun inside
		// the same hour is deterministic instead of failing cleanup with 429.
		spawnSync('docker', ['compose', 'exec', '-u', 'www-data', '-T', 'nextcloud', 'php', 'occ',
			'user:setting', agentUser, 'budgetcheck', 'rate_limit:workspace_delete', '--delete'], {
			cwd: path.resolve(__dirname, '../../..'), stdio: 'ignore', timeout: 60_000,
		});
	}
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
	try {
		const loginPage = await context.request.get(loginUrl);
		const requestToken = /data-requesttoken="([^"]+)"/.exec(await loginPage.text())?.[1] ?? '';
		if (!requestToken) {
			throw new Error('no requesttoken on login page');
		}
		const res = await context.request.post(loginUrl, {
			form: { user: agentUser, password: agentPass, requesttoken: requestToken },
			headers: { Origin: base },
			maxRedirects: 0,
		});
		if (res.status() !== 302 && res.status() !== 303) {
			throw new Error(`login POST returned HTTP ${res.status()}`);
		}
		// Capabilities is public (200 unauthenticated) — verify on /cloud/user.
		const verify = await context.request.get(`${base}/ocs/v2.php/cloud/user`, {
			headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' },
		});
		if (!verify.ok()) {
			throw new Error(`session verify returned HTTP ${verify.status()}`);
		}
	} catch (err) {
		await browser.close();
		// Credentials were provided — fail hard so CI cannot false-green.
		throw new Error(`[budgetcheck:e2e] global-setup: login failed with E2E_USER set (${err.message})`);
	}
	await context.storageState({ path: outputPath });
	await browser.close();
	console.log(`[budgetcheck:e2e] storage state written: ${outputPath}`);
	process.env.E2E_STORAGE_STATE = outputPath;
};
