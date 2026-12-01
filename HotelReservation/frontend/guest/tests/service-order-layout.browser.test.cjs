const { test } = require('node:test');
const assert = require('node:assert/strict');
const http = require('node:http');
const fs = require('node:fs/promises');
const path = require('node:path');
const { chromium, expect } = require('../../../backend/tests/Api/node_modules/@playwright/test');

test('Guest service grid stays compact, separates notes/submit and preserves multi-item order behavior', async () => {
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
    const context = await browser.newContext({ viewport: { width: 1440, height: 1100 } });
    await context.addInitScript(() => {
      window.GUEST_API_BASE_URL = location.origin + '/api';
      sessionStorage.setItem('copyPasteHotel.guestSession', JSON.stringify({ version: 2, token: 'service-layout', guest: { id: '42', fullName: 'Test Guest' }, expiresAt: Date.now() + 3600000 }));
    });
    const booking = { id: 8, user_id: 42, booking_code: 'BK-SERVICE-LAYOUT', status: 'checked_in', booking_rooms: [{ id: 80, room_id: 1, room: { id: 1, room_number: '101' } }] };
    let catalog = ['Bò Bít Tết Úc Sốt Tiêu', 'Cơm Gà Hải Nam', 'Phở Bò Đặc Biệt', 'Giặt Sấy Lấy Liền', 'Bia Heineken (Lon)', 'Coca Cola (Lon)', 'Nước Suối Lavie 500ml', 'Massage Body Tinh Dầu 60p', 'Đưa Đón Sân Bay'].map((name, index) => ({ id: index + 1, name, price: (index + 1) * 10000, unit: index === 3 ? 'kg' : 'phần' }));
    let fail = true, saved = [];
    const writes = [], errors = [];
    await context.route('**/*', async route => {
      const req = route.request(), url = new URL(req.url());
      if (url.origin !== origin) return route.abort();
      if (url.pathname === '/api/auth/me') return route.fulfill({ json: { data: { id: 42, role: 'guest', name: 'Test Guest' } } });
      if (url.pathname === '/api/bookings') return route.fulfill({ json: { data: [booking] } });
      if (url.pathname === '/api/services') return route.fulfill({ json: { data: catalog } });
      if (url.pathname === '/api/bookings/8/service-orders') return route.fulfill({ json: { data: saved } });
      if (url.pathname === '/api/service-orders' && req.method() === 'POST') {
        writes.push(req.postDataJSON());
        if (fail) return route.fulfill({ status: 422, json: { message: 'Service unavailable, please retry' } });
        saved = [{ id: 1, booking_id: 8, order_code: 'SO-LAYOUT', room_id: 1, status: 'pending', total_amount: 40000, charge_to_room: true, is_paid: false, items: [{ service: catalog[0], quantity: 2, amount: 20000 }, { service: catalog[1], quantity: 1, amount: 20000 }] }];
        return route.fulfill({ status: 201, json: { data: saved[0] } });
      }
      return route.continue();
    });
    const page = await context.newPage(); page.on('pageerror', error => errors.push(error.message));
    await page.goto(origin + '/guest/pages/services.html?ids=8');
    const tiles = page.locator('.guest-service-item'); await expect(tiles).toHaveCount(9);
    const positions = await tiles.evaluateAll(nodes => nodes.map(node => node.getBoundingClientRect().top));
    assert.equal(new Set(positions).size, 3, 'Nine services occupy three rows on desktop');
    const notes = page.getByLabel('Ghi chú', { exact: true }), submit = page.getByRole('button', { name: 'Gửi yêu cầu dịch vụ' });
    const noteBox = await notes.boundingBox(), submitBox = await submit.boundingBox();
    assert.ok(submitBox.y >= noteBox.y + noteBox.height + 16, 'Submit is clearly separated from notes');
    await page.getByLabel('Phòng sử dụng dịch vụ').selectOption('8:80');
    await submit.click(); assert.equal(writes.length, 0);
    await expect(page.locator('.guest-feedback')).toContainText('Chọn ít nhất một dịch vụ');
    await page.locator('#guest-service-1').fill('2'); await page.locator('#guest-service-2').fill('1');
    await notes.fill('Không cay');
    await expect(page.locator('.guest-service-summary')).toContainText('Đã chọn 2 dịch vụ');
    await expect(page.locator('.guest-service-summary strong')).toContainText('40.000');
    if (process.env.SERVICE_QA_DIR) {
      await fs.mkdir(process.env.SERVICE_QA_DIR, { recursive: true });
      await page.locator('.guest-service-form').screenshot({ path: path.join(process.env.SERVICE_QA_DIR, 'services-desktop.png') });
    }
    for (const width of [768, 390, 320]) {
      await page.setViewportSize({ width, height: 900 });
      for (const selector of ['.guest-service-item', '.guest-service-footer', '.guest-service-notes']) {
        for (const node of await page.locator(selector).all()) {
          const box = await node.boundingBox(); assert.ok(box.x >= 0 && box.x + box.width <= width + 1, selector + ' fits width ' + width);
          assert.ok(await node.evaluate(node => node.scrollWidth <= node.clientWidth + 1));
        }
      }
      if (width === 390 && process.env.SERVICE_QA_DIR) await page.locator('.guest-service-form').screenshot({ path: path.join(process.env.SERVICE_QA_DIR, 'services-mobile.png') });
    }
    await submit.click(); await expect(page.locator('.guest-feedback')).toHaveText('Service unavailable, please retry');
    await expect(submit).toBeEnabled(); await expect(notes).toHaveValue('Không cay'); await expect(page.locator('#guest-service-1')).toHaveValue('2');
    assert.deepEqual(writes[0], { booking_id: 8, room_id: 1, booking_room_id: 80, items: [{ service_id: 1, quantity: 2 }, { service_id: 2, quantity: 1 }], charge_to_room: true, notes: 'Không cay' });
    fail = false; await submit.click(); await expect(page.getByRole('heading', { name: 'SO-LAYOUT', exact: true })).toBeVisible();
    assert.equal(writes.length, 2); assert.deepEqual(writes[1], writes[0]);
    await expect(notes).toHaveValue(''); await expect(page.locator('#guest-service-1')).toHaveValue('0');
    await expect(page.locator('.guest-service-summary')).toContainText('Chưa chọn dịch vụ'); await expect(page.locator('.guest-service-summary strong')).toContainText('0');
    catalog = []; await page.reload(); await expect(tiles).toHaveCount(0); await expect(submit).toBeDisabled();
    assert.deepEqual(errors, []);
  } finally {
    if (browser) await browser.close();
    await new Promise(resolve => server.close(resolve));
  }
});
