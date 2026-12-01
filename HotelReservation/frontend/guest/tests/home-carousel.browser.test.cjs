const { test } = require('node:test');
const assert = require('node:assert/strict');
const http = require('node:http');
const fs = require('node:fs/promises');
const path = require('node:path');
const { chromium, expect } = require('../../../backend/tests/Api/node_modules/@playwright/test');

test('Home room types stay in one row with arrows, keyboard/native scrolling and correct endpoints', async () => {
  const root = path.resolve(__dirname, '../..');
  const server = http.createServer(async (req, res) => {
    const file = path.resolve(root, '.' + new URL(req.url, 'http://localhost').pathname);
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
    const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, hasTouch: true });
    await context.addInitScript(() => { window.GUEST_API_BASE_URL = location.origin + '/api'; });
    const allRooms = ['Deluxe Double', 'Standard Single', 'Standard Double', 'Suite Ocean View', 'Family Suite'].map((name, index) => ({
      id: index + 1, room_type: name, room_type_id: index + 1, price_per_night: (index + 1) * 500000, is_active: true,
      room_type_detail: { id: index + 1, name, max_guests: 2, area_sqm: 35, description: 'Phòng nghỉ với đầy đủ tiện nghi và không gian thư giãn.', images: [{ is_primary: true, url: '/guest/assets/images/khach-san-da-lat.jpg' }] },
    }));
    let inventory = allRooms, failed = false;
    const errors = [], writes = [];
    await context.route('**/*', async route => {
      const request = route.request(), url = new URL(request.url());
      if (url.origin !== origin) return route.abort();
      if (url.pathname.startsWith('/api/')) {
        if (request.method() !== 'GET') writes.push(url.pathname);
        if (url.pathname === '/api/rooms') return route.fulfill({ status: failed ? 500 : 200, json: failed ? { message: 'Catalog unavailable' } : { data: inventory } });
        if (url.pathname === '/api/settings/hero-image') return route.fulfill({ json: { data: { image_url: null } } });
        return route.fulfill({ status: 404, json: { message: 'Unexpected API' } });
      }
      return route.continue();
    });
    const page = await context.newPage(); page.on('pageerror', error => errors.push(error.message));
    const track = page.locator('[data-home-rooms]'), cards = track.locator('.room-card');
    const previous = page.getByRole('button', { name: 'Hạng phòng trước', exact: true });
    const next = page.getByRole('button', { name: 'Hạng phòng tiếp theo', exact: true });
    await page.goto(origin + '/guest/index.html');
    await expect(cards).toHaveCount(5); await expect(previous).toBeDisabled(); await expect(next).toBeEnabled();
    const boxes = await cards.evaluateAll(nodes => nodes.map(node => ({ top: node.offsetTop, width: node.getBoundingClientRect().width })));
    assert.ok(boxes.every(box => box.top === boxes[0].top), 'Fifth room type stays on the same row');
    assert.ok((await track.evaluate(node => node.scrollWidth > node.clientWidth)));
    await next.click(); await expect(next).toBeDisabled(); await expect(previous).toBeEnabled();
    await expect.poll(() => track.evaluate(node => node.scrollLeft)).toBeGreaterThan(boxes[0].width - 2);
    const last = await cards.last().boundingBox(), frame = await track.boundingBox();
    assert.ok(last.x >= frame.x - 1 && last.x + last.width <= frame.x + frame.width + 1, 'Last type is fully revealed');
    await previous.click(); await expect(previous).toBeDisabled();
    await track.focus(); await page.keyboard.press('ArrowRight'); await expect(next).toBeDisabled();
    assert.ok((await cards.last().getByRole('link', { name: 'Xem chi tiết', exact: true }).getAttribute('href')).endsWith('roomTypeId=5'));
    assert.equal(new URL(await cards.last().getByRole('link', { name: 'Tìm phòng trống', exact: true }).getAttribute('href')).searchParams.get('roomType'), 'Family Suite');
    if (process.env.HOME_QA_DIR) {
      await fs.mkdir(process.env.HOME_QA_DIR, { recursive: true });
      await cards.locator('img').evaluateAll(async images => { await Promise.all(images.map(image => { image.loading = 'eager'; return image.decode().catch(() => {}); })); });
      await page.locator('#loai-phong').screenshot({ path: path.join(process.env.HOME_QA_DIR, 'home-types-desktop.png') });
    }
    for (const width of [1024, 390, 320]) {
      await page.setViewportSize({ width, height: 900 });
      await track.evaluate(node => { node.scrollLeft = 0; });
      await expect(previous).toBeDisabled(); await expect(next).toBeEnabled();
      await next.click(); await expect(previous).toBeEnabled();
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
      const current = await cards.evaluateAll(nodes => nodes.map(node => node.offsetTop));
      assert.ok(current.every(top => top === current[0]));
      await track.evaluate(node => { node.scrollLeft = node.scrollWidth; });
      await expect(next).toBeDisabled();
      if (width === 390 && process.env.HOME_QA_DIR) await page.locator('#loai-phong').screenshot({ path: path.join(process.env.HOME_QA_DIR, 'home-types-mobile.png') });
    }
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await previous.click(); await expect(next).toBeEnabled();
    inventory = allRooms.slice(0, 1);
    await page.setViewportSize({ width: 1440, height: 1000 }); await page.reload();
    await expect(cards).toHaveCount(1); await expect(previous).toBeHidden(); await expect(next).toBeHidden();
    inventory = []; await page.reload(); await expect(track).toHaveText('Chưa có phòng trong danh mục.'); await expect(next).toBeHidden();
    failed = true; await page.reload(); await expect(track).toHaveText('Catalog unavailable'); await expect(next).toBeHidden();
    assert.deepEqual(writes, []); assert.deepEqual(errors, []);
  } finally {
    if (browser) await browser.close();
    await new Promise(resolve => server.close(resolve));
  }
});
