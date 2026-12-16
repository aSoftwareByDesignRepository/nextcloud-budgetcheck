async function login(page, { username, password }) {
  await page.goto('/login', { waitUntil: 'domcontentloaded' })
  // Already authenticated (e.g. Playwright storageState from global-setup).
  if (!page.url().includes('/login')) {
    return
  }
  // API login via the page's request jar (shares cookies with the page).
  // The NC35 Vue login form wedges its submit button (`loading` stuck true
  // after a CSP-blocked implicit submit) when filled in runner contexts —
  // see e2e/global-setup.js. The form POST yields the identical session and
  // MUST send a trusted Origin header (NC35 tryLogin rejects Origin-less
  // POSTs). Clear cookies first: a stale storage-state session (config
  // resolves the storage path before global-setup refreshes the file)
  // otherwise poisons the login POST. Verify on /cloud/user (capabilities
  // is public), retry once on a clean jar.
  for (let attempt = 0; attempt < 2; attempt++) {
    await page.context().clearCookies()
    await page.goto('/login', { waitUntil: 'domcontentloaded' })
    const requestToken = await page.evaluate(() => (
      document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken')
      || (window.OC && window.OC.requestToken)
      || ''
    ))
    const res = await page.request.post('/index.php/login', {
      form: { user: username, password, requesttoken: requestToken },
      headers: { Origin: new URL(page.url()).origin },
      maxRedirects: 0,
    })
    if (res.status() !== 302 && res.status() !== 303) {
      throw new Error(`Login failed (HTTP ${res.status()}) — check NC_ADMIN/E2E credentials`)
    }
    const verify = await page.request.get('/ocs/v2.php/cloud/user', {
      headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' },
    })
    if (verify.ok()) {
      await page.goto('/login', { waitUntil: 'domcontentloaded' })
      if (page.url().includes('/login')) {
        throw new Error('Login failed: still on the login page after API login')
      }
      await page.waitForLoadState('domcontentloaded')
      return
    }
  }
  throw new Error('Login failed: session not established after API login (check NC_ADMIN/E2E credentials)')
}

function credsFromEnv(role) {
  const u = process.env[`NC_${role}_USER`]
    || (role === 'E2E' ? process.env.E2E_USER : '')
  const p = process.env[`NC_${role}_PASS`] || process.env[`NC_${role}_PASSWORD`]
    || (role === 'E2E' ? (process.env.E2E_PASS || process.env.E2E_PASSWORD) : '')
  if (!u || !p) throw new Error(`Missing env vars NC_${role}_USER / NC_${role}_PASS`)
  return { username: u, password: p }
}

module.exports = { login, credsFromEnv }
