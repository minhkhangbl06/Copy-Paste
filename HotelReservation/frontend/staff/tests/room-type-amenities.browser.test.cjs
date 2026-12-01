const { test } = require('node:test');
const assert = require('node:assert/strict');
const http = require('node:http');
const fs = require('node:fs/promises');
const path = require('node:path');
const { chromium, expect } = require('../../../backend/tests/Api/node_modules/@playwright/test');

test('Admin selects Vietnamese amenities, preserves custom values and sends unchanged API codes', async () => {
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
      window.STAFF_API_BASE_URL = location.origin + '/api'; window.GUEST_API_BASE_URL = location.origin + '/api';
      sessionStorage.setItem('hotel_staff_token', 'amenities-fixture');
    });
    const types = [
      { id: 3, name: 'Deluxe Double', base_price: 800000, max_guests: 2, bed_count: 1, bed_type: 'King', area_sqm: 35, amenities: ['wifi', 'ac', 'Máy lọc không khí'], description: 'Phòng thử', images: [] },
      { id: 4, name: 'Standard', base_price: 500000, max_guests: 1, bed_count: 1, bed_type: 'King', amenities: ['tv'], images: [] },
    ];
    const writes = [], errors = [];
    let fail = true;
    await context.route('**/*', async route => {
      const req = route.request(), url = new URL(req.url());
      if (url.origin !== origin) return route.abort();
      const p = url.pathname;
      if (!p.startsWith('/api/')) return route.continue();
      if (req.method() === 'GET') {
        if (p === '/api/auth/me') return route.fulfill({ json: { data: { id: 42, role: 'admin', name: 'Test Admin' } } });
        if (p === '/api/rooms' || p === '/api/bookings') return route.fulfill({ json: { data: [] } });
        if (p === '/api/settings/hero-image') return route.fulfill({ json: { data: { image_url: null, is_custom: false } } });
        if (p === '/api/room-types') return route.fulfill({ json: { data: types } });
        if (p === '/api/room-types/3') return route.fulfill({ json: { data: types[0] } });
      }
      if (['PATCH', 'POST'].includes(req.method()) && p.startsWith('/api/room-types')) {
        const body = req.postDataJSON(); writes.push({ path: p, method: req.method(), body });
        if (fail) return route.fulfill({ status: 422, json: { message: 'Vui lòng thử lại.' } });
        const updated = req.method() === 'PATCH' ? types[0] : { id: 5, images: [] };
        Object.assign(updated, body); if (req.method() === 'POST') types.push(updated);
        return route.fulfill({ json: { data: updated } });
      }
      errors.push(req.method() + ' ' + p); return route.fulfill({ status: 500, json: {} });
    });
    const page = await context.newPage(); page.on('pageerror', error => errors.push(error.message));
    await page.goto(origin + '/staff/index.html');
    const group = page.getByRole('group', { name: 'Tiện nghi', exact: true });
    await expect(group).toBeVisible();
    const wifi = group.getByRole('checkbox', { name: 'Wi-Fi', exact: true });
    await expect(wifi).toBeChecked(); await expect(group.getByRole('checkbox', { name: 'Điều hòa', exact: true })).toBeChecked();
    await expect(group.getByRole('checkbox', { name: 'Máy lọc không khí', exact: true })).toBeChecked();
    await group.getByRole('checkbox', { name: 'Điều hòa', exact: true }).uncheck();
    await group.getByRole('checkbox', { name: 'Bồn sục Jacuzzi', exact: true }).check();
    const extra = page.getByLabel('Tiện nghi khác (tùy chọn)', { exact: true });
    await extra.fill('Máy sấy tóc');
    const save = page.locator('#rt-save-btn'); await save.click();
    await expect(page.locator('#rt-status')).toHaveText('Vui lòng thử lại.');
    await expect(extra).toHaveValue('Máy sấy tóc'); await expect(group.getByRole('checkbox', { name: 'Bồn sục Jacuzzi', exact: true })).toBeChecked();
    const expected = ['wifi', 'jacuzzi', 'Máy lọc không khí', 'Máy sấy tóc'];
    assert.deepEqual(writes[0].body.amenities, expected);
    fail = false; await save.click(); await expect(page.locator('#rt-status')).toContainText('Đã lưu');
    assert.deepEqual(writes[1].body.amenities, expected);
    await expect(extra).toHaveValue(''); await expect(group.getByRole('checkbox', { name: 'Máy sấy tóc', exact: true })).toBeChecked();
    if (process.env.AMENITIES_QA_DIR) {
      await fs.mkdir(process.env.AMENITIES_QA_DIR, { recursive: true });
      await group.screenshot({ path: path.join(process.env.AMENITIES_QA_DIR, 'amenities-desktop.png') });
    }
    await page.reload(); await expect(group.getByRole('checkbox', { name: 'Máy sấy tóc', exact: true })).toBeChecked();
    await page.locator('#room-type-select').selectOption('4'); await expect(wifi).not.toBeChecked();
    await expect(group.getByRole('checkbox', { name: 'TV', exact: true })).toBeChecked();
    await expect(group.getByRole('checkbox', { name: 'Máy sấy tóc', exact: true })).toHaveCount(0);
    await page.locator('#room-type-new-btn').click(); await expect(group.locator('input:checked')).toHaveCount(0);
    await page.locator('#rt-name').fill('Hạng mới'); await page.locator('#rt-base-price').fill('600000');
    await wifi.focus(); await page.keyboard.press('Space'); await expect(wifi).toBeChecked();
    await save.click(); await expect(page.locator('#rt-status')).toContainText('Đã lưu');
    assert.equal(writes.at(-1).method, 'POST'); assert.deepEqual(writes.at(-1).body.amenities, ['wifi']);
    for (const width of [390, 320]) {
      await page.setViewportSize({ width, height: 900 });
      for (const element of await group.locator('.rt-amenity-choice').all()) {
        const box = await element.boundingBox(); assert.ok(box.x >= 0 && box.x + box.width <= width + 1);
      }
      if (width === 390 && process.env.AMENITIES_QA_DIR) await group.screenshot({ path: path.join(process.env.AMENITIES_QA_DIR, 'amenities-mobile.png') });
    }
    const guest = await context.newPage(); await guest.goto(origin + '/guest/pages/room-detail.html?roomTypeId=3');
    await expect(guest.locator('.guest-amenities')).toContainText('Wi-Fi');
    await expect(guest.locator('.guest-amenities')).toContainText('Bồn sục Jacuzzi');
    await expect(guest.locator('.guest-amenities')).toContainText('Máy sấy tóc');
    assert.deepEqual(errors, []);
  } finally {
    if (browser) await browser.close();
    await new Promise(resolve => server.close(resolve));
  }
});
