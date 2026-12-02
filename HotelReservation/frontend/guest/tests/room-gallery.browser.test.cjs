const { test } = require('node:test');
const assert = require('node:assert/strict');
const http = require('node:http');
const fs = require('node:fs/promises');
const path = require('node:path');
const { chromium, expect } = require('../../../backend/tests/Api/node_modules/@playwright/test');

test('Room gallery preserves image proportions, opens a full-screen accessible viewer and keeps search navigation', async () => {
  const root = path.resolve(__dirname, '../..');
  const server = http.createServer(async (req, res) => {
    const pathname = new URL(req.url, 'http://localhost').pathname;
    if (pathname === '/portrait.svg') { res.setHeader('Content-Type', 'image/svg+xml'); return res.end('<svg xmlns="http://www.w3.org/2000/svg" width="600" height="900"><rect width="600" height="900" fill="#3D6353"/><circle cx="300" cy="450" r="180" fill="#F1EDE6"/></svg>'); }
    if (pathname === '/wide.svg') { res.setHeader('Content-Type', 'image/svg+xml'); return res.end('<svg xmlns="http://www.w3.org/2000/svg" width="1200" height="600"><rect width="1200" height="600" fill="#B46927"/></svg>'); }
    const file = path.resolve(root, '.' + pathname);
    if (!file.startsWith(root + path.sep)) return res.writeHead(403).end();
    try {
      const body = await fs.readFile(file);
      res.setHeader('Content-Type', { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.jpg': 'image/jpeg', '.svg': 'image/svg+xml' }[path.extname(file)] || 'application/octet-stream');
      res.end(body);
    } catch { res.writeHead(404).end(); }
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  let browser;
  try {
    browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH });
    const origin = 'http://127.0.0.1:' + server.address().port;
    const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    await context.addInitScript(() => { window.GUEST_API_BASE_URL = location.origin + '/api'; });
    const images = [
      { url: '/guest/assets/images/khach-san-da-lat.jpg', alt_text: 'Ảnh phòng ngang', is_primary: true },
      { url: '/portrait.svg', alt_text: 'Ảnh dọc' },
      { url: '/wide.svg', alt_text: 'Ảnh rộng' },
    ];
    const detail = { id: 2, name: 'Deluxe Double', max_guests: 2, area_sqm: 35, bed_count: 1, bed_type: 'King', base_price: 800000, rooms_count: 2, description: 'Phòng nghỉ rộng rãi, có ban công và không gian thư giãn.', amenities: ['wifi', 'ac', 'bathtub'], images };
    const errors = [], writes = [];
    await context.route('**/*', async route => {
      const request = route.request(), url = new URL(request.url());
      if (url.origin !== origin) return route.abort();
      if (url.pathname.startsWith('/api/')) {
        if (request.method() !== 'GET') writes.push(url.pathname);
        if (url.pathname === '/api/rooms/1') return route.fulfill({ json: { data: { id: 1, room_number: '101', room_type: 'Deluxe Double', floor: 1, price_per_night: 800000, room_type_detail: detail } } });
        if (url.pathname === '/api/room-types/2') return route.fulfill({ json: { data: detail } });
        return route.fulfill({ status: 404, json: { message: 'Unexpected API' } });
      }
      return route.continue();
    });
    const page = await context.newPage(); page.on('pageerror', error => errors.push(error.message));
    await page.goto(origin + '/guest/pages/room-detail.html?id=1&checkIn=2099-12-01&checkOut=2099-12-03&guests=2&roomType=Deluxe+Double');
    const open = page.getByRole('button', { name: 'Xem ảnh phóng lớn — Deluxe Double', exact: true });
    const photo = page.locator('.guest-gallery-main'), thumbs = page.locator('.guest-gallery-thumb');
    await expect(open).toBeVisible(); await expect(thumbs).toHaveCount(3);
    await expect(photo).toHaveCSS('object-fit', 'contain');
    await expect(thumbs.locator('[aria-pressed=true]')).toHaveCount(0);
    await expect(page.locator('.guest-gallery-thumb[aria-pressed=true]')).toHaveCount(1);
    const galleryBox = await page.locator('.guest-room-detail-layout > .guest-card').boundingBox();
    const infoBox = await page.locator('.guest-room-detail-info').boundingBox();
    assert.ok(infoBox.x > galleryBox.x + galleryBox.width, 'Desktop gallery and information are side by side');
    assert.ok(Math.abs(infoBox.y - galleryBox.y) < 1);
    if (process.env.GALLERY_QA_DIR) {
      await fs.mkdir(process.env.GALLERY_QA_DIR, { recursive: true });
      await photo.evaluate(image => image.decode());
      await page.locator('.guest-room-detail-layout').screenshot({ path: path.join(process.env.GALLERY_QA_DIR, 'detail-desktop.png') });
    }
    await thumbs.nth(1).click(); await expect(photo).toHaveAttribute('src', '/portrait.svg');
    await open.focus(); await page.keyboard.press('Enter');
    const viewer = page.getByRole('dialog', { name: 'Ảnh — Deluxe Double', exact: true });
    await expect(viewer).toBeVisible(); await expect(viewer.locator('[role=status]')).toHaveText('Ảnh 2 / 3');
    await expect(viewer.locator('img')).toHaveCSS('object-fit', 'contain');
    assert.equal(await page.evaluate(() => document.body.style.overflow), 'hidden');
    await page.keyboard.press('ArrowRight'); await expect(viewer.locator('[role=status]')).toHaveText('Ảnh 3 / 3');
    await page.getByRole('button', { name: 'Ảnh tiếp theo', exact: true }).click(); await expect(viewer.locator('[role=status]')).toHaveText('Ảnh 1 / 3');
    await page.getByRole('button', { name: 'Ảnh trước', exact: true }).click(); await expect(viewer.locator('[role=status]')).toHaveText('Ảnh 3 / 3');
    for (let i = 0; i < 6; i++) { await page.keyboard.press('Tab'); assert.ok(await viewer.evaluate(dialog => dialog.contains(document.activeElement))); }
    await page.keyboard.press('Escape'); await expect(viewer).not.toBeVisible(); await expect(open).toBeFocused();
    await expect.poll(() => page.evaluate(() => document.body.style.overflow)).toBe('');
    for (const width of [390, 320]) {
      await page.setViewportSize({ width, height: 844 });
      const gallery = await page.locator('.guest-room-detail-layout > .guest-card').boundingBox(), info = await page.locator('.guest-room-detail-info').boundingBox();
      assert.ok(info.y >= gallery.y + gallery.height);
      await open.click();
      const modalBox = await viewer.boundingBox();
      assert.ok(Math.abs(modalBox.width - width) <= 1 && Math.abs(modalBox.height - 844) <= 1);
      assert.ok(await viewer.evaluate(node => node.scrollWidth <= node.clientWidth + 1 && node.scrollHeight <= node.clientHeight + 1));
      await page.getByRole('button', { name: 'Đóng trình xem ảnh', exact: true }).click(); await expect(open).toBeFocused();
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
      if (width === 390 && process.env.GALLERY_QA_DIR) await page.locator('.guest-room-detail-layout').screenshot({ path: path.join(process.env.GALLERY_QA_DIR, 'detail-mobile.png') });
    }
    for (const text of ['Tìm ngày trống để đặt', 'Quay lại danh sách phòng']) {
      const target = new URL(await page.getByRole('link', { name: text, exact: true }).getAttribute('href'));
      assert.equal(target.searchParams.get('checkIn'), '2099-12-01'); assert.equal(target.searchParams.get('guests'), '2'); assert.equal(target.searchParams.get('roomType'), 'Deluxe Double');
    }
    detail.images = images.slice(0, 1);
    await page.goto(origin + '/guest/pages/room-detail.html?roomTypeId=2');
    await expect(page.getByRole('heading', { name: 'Thông tin hạng phòng', exact: true })).toBeVisible();
    await open.click(); await expect(viewer).toBeVisible();
    await expect(viewer.getByRole('button', { name: 'Ảnh trước', exact: true })).toBeHidden();
    await expect(viewer.getByRole('button', { name: 'Ảnh tiếp theo', exact: true })).toBeHidden();
    await page.keyboard.press('Escape');
    detail.images = []; await page.reload();
    await expect(page.getByRole('heading', { name: 'Thông tin hạng phòng', exact: true })).toBeVisible();
    await expect(open).toHaveCount(0); await expect(page.locator('dialog')).toHaveCount(0);
    assert.deepEqual(writes, []); assert.deepEqual(errors, []);
  } finally {
    if (browser) await browser.close();
    await new Promise(resolve => server.close(resolve));
  }
});
