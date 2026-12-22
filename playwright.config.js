const fs = require('fs');
const path = require('path');
const { defineConfig } = require('@playwright/test');

function resolveStorageState() {
	if (process.env.E2E_STORAGE_STATE) {
		const resolved = path.resolve(process.env.E2E_STORAGE_STATE);
		return fs.existsSync(resolved) ? resolved : undefined;
	}
	const autoPath = path.join(__dirname, '.auth', 'storage-state.json');
	if ((process.env.E2E_USER && (process.env.E2E_PASSWORD || process.env.E2E_PASS)) && fs.existsSync(autoPath)) {
		return autoPath;
	}
	return undefined;
}

// Specs that mutate shared instance state — the same Nextcloud instance and
// the same test users as every other parallel spec, so a mutation mid-run
// bleeds into unrelated tests (here: the user's theme flipped via OCS while
// siblings assert theme-scoped rendering). These run serialized via project
// deps below (same recipe as arbeitszeitcheck).
const STATEFUL_SPECS = [
	// Flips the fixture user's theme through theming OCS DELETE + PUT — any
	// parallel spec rendering theme-scoped CSS would observe the flip.
	/select-chevron-contract\.spec\.js/,
	// FIRE dark-theme axe persists the shared fixture user's theme through
	// theming OCS before restoring it; it must not race theme-sensitive siblings.
	/fire-mode\.spec\.js/,
	// The FIRE plan editor spec does the same persisted theme flip.
	/fire-plan\.spec\.js/,
	// The manifest capture deliberately flips light → desktop-dark → light via
	// the same shared theming endpoint while it writes craft evidence.
	/capture-screenshot-matrix\.spec\.js/,
	// The atlas craft sweep performs the same persisted light/dark/high-contrast
	// theme mutations; it must not race theme-sensitive siblings either.
	/capture-atlas-craft\.spec\.js/,
	// The nav-footer capture temporarily switches the shared fixture user to
	// de_DE; parallel specs asserting English copy otherwise observe German.
	/capture-nav-footer-craft\.spec\.js/,
]

module.exports = defineConfig({
	globalSetup: require.resolve('./e2e/global-setup.js'),
	testDir: '.',
	globalTeardown: './e2e/global-teardown.mjs',

	testMatch: ['e2e/**/*.spec.js', 'tests/e2e/**/*.spec.js'],
	timeout: 60_000,
	expect: { timeout: 10_000 },
	use: {
		headless: true,
		baseURL: (process.env.E2E_BASE || process.env.BASE_URL || 'http://localhost:8081').replace(/\/$/, ''),
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
		storageState: resolveStorageState(),
	},
	reporter: [['list'], ['html', { outputFolder: 'playwright-report', open: 'never' }]],
	projects: [
		{
			name: 'chromium',
			testIgnore: STATEFUL_SPECS,
		},
		...STATEFUL_SPECS.map((match, i) => ({
			name: `stateful-${i}`,
			testMatch: match,
			dependencies: [i === 0 ? 'chromium' : `stateful-${i - 1}`],
		})),
	],
});
