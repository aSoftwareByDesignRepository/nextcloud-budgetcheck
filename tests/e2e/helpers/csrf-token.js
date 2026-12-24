'use strict';

/**
 * Read the Nextcloud request token from the current page, falling back to a
 * token-bearing page when the current shell has none.
 *
 * Why: the Nextcloud page shell can be served without a request token
 * (observed on the dashboard at domcontentloaded). Sending an empty
 * `requesttoken` header turns a CSRF-protected fixture cleanup into an
 * HTTP 412, which leaks the fixture and pollutes later specs on the shared
 * instance. See documentation/budgetcheck/bugs/
 * 20261222-fire-mode-e2e-cleanup-csrf.md.
 *
 * @param {import('@playwright/test').Page} page
 * @returns {Promise<string>} a non-empty token, or throws
 */
async function readRequestToken(page) {
	const read = () => page.evaluate(() => (
		(window.OC && window.OC.requestToken)
		|| document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken')
		|| ''
	));
	let token = await read();
	if (token) {
		return token;
	}
	await page.goto('/apps/budgetcheck/settings/workspace', { waitUntil: 'domcontentloaded' });
	token = await read();
	if (!token) {
		throw new Error('No Nextcloud request token available for CSRF-protected fixture cleanup');
	}
	return token;
}

module.exports = { readRequestToken };
