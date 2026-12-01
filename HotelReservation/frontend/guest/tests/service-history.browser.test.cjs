const { test } = require('node:test');
const assert = require('node:assert/strict');
const http = require('node:http');
const fs = require('node:fs/promises');
const path = require('node:path');
const { chromium, expect } = require('../../../backend/tests/Api/node_modules/@playwright/test');

test('Guest reads full service history after checkout and switching bookings never shows stale orders', async () => {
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
  let browser;
  try {
    browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH });
    const origin = 'http://127.0.0.1:' + server.address().port;
    const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    await context.addInitScript(() => {
      window.GUEST_API_BASE_URL = location.origin + '/api';
      sessionStorage.setItem('copyPasteHotel.guestSession', JSON.stringify({
        version: 2, token: 'history-fixture', guest: { id: '42', fullName: 'History Guest' }, expiresAt: Date.now() + 3600000,
      }));
    });
    const bookings = [8, 9].map(id => ({ id, user_id: 42, booking_code: 'BK-HISTORY-' + id, status: id === 8 ? 'checked_out' : 'checked_in', booking_rooms: [{ id: id * 10, room_id: 1, room: { id: 1, room_number: '101' } }] }));
    const orders = [
      { id: 1, order_code: 'SO-ROOM-PAID', status: 'delivered', charge_to_room: true, is_paid: true },
      { id: 2, order_code: 'SO-SEPARATE-PAID', status: 'delivered', charge_to_room: false, is_paid: true },
      { id: 3, order_code: 'SO-CANCELLED', status: 'cancelled', charge_to_room: true, is_paid: false },
    ].map(order => ({ ...order, booking_id: 8, room_id: 1, total_amount: '60000.00', room: { room_number: '101' }, items: [{ quantity: 2, amount: 60000, service: { name: 'Coffee history' } }] }));
    const requests = [], errors = [];
    let historyFails = false;
    await context.route('**/*', async route => {
      const req = route.request(), url = new URL(req.url());
      if (url.origin !== origin) return route.abort();
      if (url.pathname.startsWith('/api/')) {
        requests.push({ path: url.pathname, method: req.method() });
        if (url.pathname === '/api/auth/me') return route.fulfill({ json: { data: { id: 42, role: 'guest', name: 'History Guest' } } });
        if (url.pathname === '/api/bookings') return route.fulfill({ json: { data: bookings } });
        if (url.pathname === '/api/bookings/8/service-orders') return route.fulfill({ status: historyFails ? 500 : 200, json: historyFails ? { message: 'History unavailable' } : { data: orders } });
        if (url.pathname === '/api/bookings/9/service-orders') return route.fulfill({ json: { data: [] } });
        return route.fulfill({ status: 404, json: { message: 'Unexpected API' } });
      }
      return route.continue();
    });
    const page = await context.newPage(); page.on('pageerror', error => errors.push(error.message));
    await page.goto(origin + '/guest/pages/service-history.html?ids=8');
    await expect(page.getByRole('heading', { name: 'SO-ROOM-PAID', exact: true })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'SO-SEPARATE-PAID', exact: true })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'SO-CANCELLED', exact: true })).toBeVisible();
    const paid = page.locator('section').filter({ has: page.getByRole('heading', { name: 'SO-SEPARATE-PAID', exact: true }) }).last();
    await expect(paid.getByText('Thanh toán riêng', { exact: true })).toBeVisible();
    await expect(paid.getByText('Đã thanh toán', { exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Gửi yêu cầu dịch vụ' })).toHaveCount(0);
    await page.getByLabel('Booking', { exact: true }).selectOption('9');
    await expect(page.getByText('Booking này chưa có đơn dịch vụ.', { exact: true })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'SO-ROOM-PAID', exact: true })).toHaveCount(0);
    historyFails = true;
    await page.getByLabel('Booking', { exact: true }).selectOption('8');
    await expect(page.locator('.guest-feedback')).toHaveText('History unavailable');
    await expect(page.getByText('Booking này chưa có đơn dịch vụ.', { exact: true })).toHaveCount(0);
    historyFails = false;
    await page.reload();
    await expect(page.getByRole('heading', { name: 'SO-SEPARATE-PAID', exact: true })).toBeVisible();
    await page.setViewportSize({ width: 390, height: 844 });
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    assert.ok(requests.every(request => request.method === 'GET'));
    assert.ok(!requests.some(request => request.path.includes('/invoice/preview') || request.path === '/api/service-orders'));
    assert.deepEqual(errors, []);
  } finally {
    if (browser) await browser.close();
    await new Promise(resolve => server.close(resolve));
  }
});
