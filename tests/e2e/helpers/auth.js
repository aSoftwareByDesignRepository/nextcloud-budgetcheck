async function login(page, { username, password }) {
  await page.goto('/login', { waitUntil: 'domcontentloaded' })
  // Already authenticated (e.g. Playwright storageState from global-setup).
  if (!page.url().includes('/login')) {
    return
  }
  const userInput = page.locator('input#user, input[name="user"]').first()
  const passInput = page.locator('input#password, input[name="password"]').first()
  try {
    await userInput.waitFor({ state: 'visible', timeout: 30_000 })
  } catch {
    if (!page.url().includes('/login')) {
      return
    }
    throw new Error('Login form not ready (Vue #login)')
  }
  const submit = page.locator('button[type="submit"], input[type="submit"]').first()
  // NC35 Vue mounts the login form after domcontentloaded with an empty model:
  // filling before hydration gets clobbered on mount and the submit stays
  // disabled forever. Fill, wait for the enabled submit, refill if clobbered.
  for (let attempt = 0; attempt < 3; attempt++) {
    await userInput.fill(username)
    await passInput.fill(password)
    try {
      await page.waitForFunction(
        (el) => !!el && !el.disabled,
        await submit.elementHandle(),
        { timeout: 10_000 },
      )
      break
    } catch {
      // Not enabled yet (hydration pending or fields clobbered) — refill.
    }
  }
  await submit.click()
  await page.waitForURL((url) => !url.pathname.includes('/login'), { timeout: 30000 })
  await page.waitForLoadState('domcontentloaded')
}

function credsFromEnv(role) {
  const u = process.env[`NC_${role}_USER`]
  const p = process.env[`NC_${role}_PASS`] || process.env[`NC_${role}_PASSWORD`]
  if (!u || !p) throw new Error(`Missing env vars NC_${role}_USER / NC_${role}_PASS`)
  return { username: u, password: p }
}

module.exports = { login, credsFromEnv }
