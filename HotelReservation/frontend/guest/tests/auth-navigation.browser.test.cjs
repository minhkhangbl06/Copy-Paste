const { test } = require('node:test');
const assert = require('node:assert/strict');
const http = require('node:http');
const fs = require('node:fs/promises');
const path = require('node:path');
const { chromium, expect } = require('../../../backend/tests/Api/node_modules/@playwright/test');

async function fixture(run) {
  const root = path.resolve(__dirname, '../..');
  const server = http.createServer(async (req, res) => {
    const file = path.resolve(root, '.' + new URL(req.url, 'http://localhost').pathname);
    if (!file.startsWith(root + path.sep)) return res.writeHead(403).end();
    try {
      const body = await fs.readFile(file);
      res.setHeader('Content-Type', { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml' }[path.extname(file)] || 'application/octet-stream');
      res.end(body);
    } catch { res.writeHead(404).end(); }
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH });
  try { await run(browser, 'http://127.0.0.1:' + server.address().port, root); }
  finally { await browser.close(); await new Promise(resolve => server.close(resolve)); }
}

async function checkLinks(page, origin, root) {
  await expect(page.locator('a[href*="forgot"], a[href*="reset"], [data-recovery], [data-forgot-link]')).toHaveCount(0);
  for (const href of await page.locator('a[href]').evaluateAll(links => links.map(link => link.href))) {
    const url = new URL(href);
    assert.equal(url.origin, origin);
    assert.ok((await fs.stat(path.join(root, url.pathname))).isFile(), href);
  }
}

test('Guest login/register keep validation, password toggle, safe navigation, errors and session with recovery removed', async () => fixture(async (browser, origin, root) => {
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  await context.addInitScript(() => { window.GUEST_API_BASE_URL = location.origin + '/api'; });
  const writes = [], errors = [];
  let status = 401, role = 'guest';
  await context.route('**/*', async route => {
    const req = route.request(), url = new URL(req.url());
    if (url.origin !== origin) return route.abort();
    if (url.pathname.startsWith('/api/')) {
      assert.equal(req.method(), 'POST');
      assert.ok(['/api/auth/login', '/api/auth/register'].includes(url.pathname));
      writes.push({ path: url.pathname, body: req.postDataJSON() });
      return route.fulfill({ status, json: status === 200 ? { data: { user: { id: 42, name: 'Test Guest', email: 'guest@example.test', role }, access_token: 'fixture-token', expires_in: 28800 } } : { message: 'Fixture invalid credentials' } });
    }
    if (url.pathname === '/guest/pages/booking.html' || url.pathname === '/guest/index.html') return route.fulfill({ contentType: 'text/html', body: '<main>Fixture destination</main>' });
    return route.continue();
  });
  const page = await context.newPage(); page.on('pageerror', error => errors.push(error.message));
  const target = 'pages/booking.html?roomIds=1%2C2&password=discard#details';
  await page.goto(origin + '/guest/auth/login.html?returnTo=' + encodeURIComponent(target));
  await checkLinks(page, origin, root);
  await expect(page.locator('.auth-back')).toHaveAttribute('href', origin + '/guest/pages/booking.html?roomIds=1%2C2#details');
  const registerLink = await page.locator('.auth-text-link').getAttribute('href');
  assert.equal(new URL(registerLink).searchParams.get('returnTo'), 'pages/booking.html?roomIds=1%2C2#details');
  await page.locator('.auth-submit').click(); assert.equal(writes.length, 0);
  await page.locator('[name="identifier"]').fill('guest@example.test');
  await page.locator('[name="password"]').fill('test-password');
  await page.locator('.password-toggle').click(); await expect(page.locator('[name="password"]')).toHaveAttribute('type', 'text');
  await page.locator('.password-toggle').click(); await expect(page.locator('[name="password"]')).toHaveAttribute('type', 'password');
  if (process.env.AUTH_QA_DIR) {
    await fs.mkdir(process.env.AUTH_QA_DIR, { recursive: true });
    await page.screenshot({ path: path.join(process.env.AUTH_QA_DIR, 'guest-login-desktop.png'), fullPage: true });
    await page.setViewportSize({ width: 390, height: 844 });
    await page.screenshot({ path: path.join(process.env.AUTH_QA_DIR, 'guest-login-mobile.png'), fullPage: true });
  }
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
  await page.locator('.auth-submit').click(); await expect(page.locator('#auth-error')).toHaveText('Fixture invalid credentials');
  assert.deepEqual(writes.at(-1), { path: '/api/auth/login', body: { email: 'guest@example.test', password: 'test-password' } });
  status = 200; role = 'admin';
  await page.locator('.auth-submit').click(); await expect(page.locator('#auth-error')).toBeVisible();
  assert.equal(await page.evaluate(() => GuestSession.token()), null);
  role = 'guest';
  await page.locator('.auth-submit').click(); await page.waitForURL(origin + '/guest/pages/booking.html?roomIds=1%2C2#details');
  const saved = await page.evaluate(() => sessionStorage.getItem('copyPasteHotel.guestSession'));
  assert.equal(JSON.parse(saved).token, 'fixture-token'); assert.ok(!saved.includes('test-password'));
  await page.goto(registerLink); await checkLinks(page, origin, root);
  for (const [name, value] of Object.entries({ fullName: 'Test Guest', email: 'guest@example.test', phone: '0912345678', password: 'test-password', confirmPassword: 'mismatch' })) await page.locator('[name="' + name + '"]').fill(value);
  const before = writes.length;
  await page.locator('.auth-submit').click(); assert.equal(writes.length, before);
  await expect(page.locator('[name="confirmPassword"]')).toHaveAttribute('aria-invalid', 'true');
  await page.locator('[name="confirmPassword"]').fill('test-password');
  await page.locator('.auth-submit').click(); await page.waitForURL(origin + '/guest/pages/booking.html?roomIds=1%2C2#details');
  assert.deepEqual(writes.at(-1), { path: '/api/auth/register', body: { name: 'Test Guest', email: 'guest@example.test', phone: '0912345678', password: 'test-password' } });
  await page.goto(origin + '/guest/auth/login.html?returnTo=' + encodeURIComponent('https://evil.example/'));
  await expect(page.locator('.auth-back')).toHaveAttribute('href', origin + '/guest/index.html');
  assert.deepEqual(errors, []); await context.close();
}));

test('Staff login has no recovery UI and keeps error handling, payload and all role destinations', async () => fixture(async (browser, origin, root) => {
  for (const [role, destination] of Object.entries({ admin: 'index.html', manager: 'index.html', receptionist: 'index.html', housekeeping: 'housekeeping.html', service_staff: 'services.html', billing: 'billing.html' })) {
    const context = await browser.newContext();
    await context.addInitScript(() => { window.STAFF_API_BASE_URL = location.origin + '/api'; });
    const writes = [], errors = [];
    let status = 401, responseRole = 'guest';
    await context.route('**/*', async route => {
      const req = route.request(), url = new URL(req.url());
      if (url.origin !== origin) return route.abort();
      if (url.pathname.startsWith('/api/')) {
        assert.equal(url.pathname, '/api/auth/login'); assert.equal(req.method(), 'POST'); writes.push(req.postDataJSON());
        return route.fulfill({ status, json: status === 200 ? { data: { user: { role: responseRole }, access_token: 'fixture-staff' } } : { message: 'Fixture invalid credentials' } });
      }
      if (url.pathname === '/staff/' + destination) return route.fulfill({ contentType: 'text/html', body: '<main>Fixture staff destination</main>' });
      return route.continue();
    });
    const page = await context.newPage(); page.on('pageerror', error => errors.push(error.message));
    await page.goto(origin + '/staff/login.html'); await checkLinks(page, origin, root);
    assert.equal(await page.locator('form').count(), 1);
    await page.locator('button[type="submit"]').click(); assert.equal(writes.length, 0);
    await page.locator('#email').fill('staff@example.test'); await page.locator('#password').fill('test-password');
    await page.locator('button[type="submit"]').click(); await expect(page.locator('#login-error')).toHaveText('Fixture invalid credentials');
    assert.deepEqual(writes.at(-1), { email: 'staff@example.test', password: 'test-password' });
    status = 200;
    await page.locator('button[type="submit"]').click(); await expect(page.locator('#login-error')).not.toHaveText('');
    assert.equal(await page.evaluate(() => sessionStorage.getItem('hotel_staff_token')), null);
    responseRole = role;
    await page.locator('button[type="submit"]').click(); await page.waitForURL(origin + '/staff/' + destination);
    assert.equal(await page.evaluate(() => sessionStorage.getItem('hotel_staff_token')), 'fixture-staff');
    assert.deepEqual(errors, []); await context.close();
  }
}));
