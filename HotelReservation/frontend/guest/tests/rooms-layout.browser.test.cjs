const { test } = require('node:test');
const assert = require('node:assert/strict');
const http = require('node:http');
const fs = require('node:fs/promises');
const path = require('node:path');
const { chromium, expect } = require('../../../backend/tests/Api/node_modules/@playwright/test');

const rooms = [
  { id: 1, room_number: '101', price_per_night: '800000.00' },
  { id: 2, room_number: '102', price_per_night: '500000.00' },
  { id: 3, room_number: '103', price_per_night: '600000.00' },
  { id: 4, room_number: '201', price_per_night: '850000.00' },
].map((room, index) => ({
  ...room, room_type: 'Deluxe Double', floor: 1, is_active: true,
  room_type_detail: {
    name: 'Deluxe Double', max_guests: 2, area_sqm: '35.00',
    description: 'Phòng nghỉ rộng rãi có ban công, bàn làm việc, tiện nghi và khu vực nghỉ ngơi. '.repeat(index + 1),
    images: index === 2 ? [] : [{ url: '/guest/assets/images/khach-san-da-lat.jpg', is_primary: true, alt_text: 'Ảnh phòng thử' }],
  },
}));

async function fixture(run) {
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
    const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    await context.addInitScript(() => { window.GUEST_API_BASE_URL = location.origin + '/api'; });
    const requests = [], errors = [];
    await context.route('**/*', async route => {
      const request = route.request(), url = new URL(request.url());
      if (url.origin !== origin) return route.abort();
      if (url.pathname.startsWith('/api/')) {
        requests.push({ method: request.method(), url });
        if (url.pathname === '/api/rooms/available') return route.fulfill({ json: { data: { rooms } } });
        if (url.pathname === '/api/rooms') return route.fulfill({ json: { data: [...rooms, { ...rooms[0], id: 99, is_active: false }] } });
        return route.fulfill({ status: 404, json: { message: 'Unexpected fixture API' } });
      }
      if (url.pathname === '/guest/pages/booking.html') return route.fulfill({ contentType: 'text/html', body: '<main>Booking destination</main>' });
      return route.continue();
    });
    const page = await context.newPage(); page.on('pageerror', error => errors.push(error.message));
    await run(page, origin, requests);
    assert.deepEqual(errors, []);
    assert.ok(requests.every(request => request.method === 'GET'), 'Layout interactions must not mutate backend data');
  } finally {
    if (browser) await browser.close();
    await new Promise(resolve => server.close(resolve));
  }
}

async function screenshot(page, name) {
  if (!process.env.ROOMS_QA_DIR) return;
  await fs.mkdir(process.env.ROOMS_QA_DIR, { recursive: true });
  await page.locator('.guest-room-photo').evaluateAll(async images => {
    await Promise.all(images.map(image => { image.loading = 'eager'; return image.decode().catch(() => {}); }));
  });
  await page.evaluate(() => window.scrollTo(0, 0));
  await page.screenshot({ path: path.join(process.env.ROOMS_QA_DIR, name + '.png'), fullPage: true });
}

test('Room search keeps submit in the desktop filter row, separates sorting, and preserves selection and booking criteria', async () => fixture(async (page, origin, requests) => {
  await page.goto(origin + '/guest/pages/rooms.html');
  const cards = page.locator('.guest-room-card');
  await expect(cards).toHaveCount(4);
  await expect(page.locator('.guest-selection')).toHaveCSS('position', 'static');
  await expect(page.locator('form [name="sort"]')).toHaveCount(0);
  await expect(page.locator('.guest-room-results-toolbar [name="sort"]')).toBeVisible();
  const search = page.getByRole('button', { name: 'Tìm phòng', exact: true });
  const dateBox = await page.locator('#guest-checkIn').boundingBox(), buttonBox = await search.boundingBox();
  assert.ok(Math.abs(dateBox.y + dateBox.height - buttonBox.y - buttonBox.height) < 2, 'Submit aligns with the desktop fields');
  for (const card of await cards.all()) {
    assert.ok((await card.boundingBox()).height < 580, 'Room cards remain compact despite long descriptions');
    assert.ok(Number(await card.locator('.guest-room-price strong').evaluate(node => getComputedStyle(node).fontWeight)) >= 700);
  }
  await expect(cards.nth(2).locator('.guest-room-placeholder')).toHaveText('Ảnh đang cập nhật');
  const photoHeight = (await cards.first().locator('.guest-room-media').boundingBox()).height;
  assert.ok(Math.abs(photoHeight - (await cards.nth(2).locator('.guest-room-media').boundingBox()).height) < 1);
  await screenshot(page, 'rooms-desktop-catalog');
  await page.getByLabel('Sắp xếp giá').selectOption('asc');
  await expect(cards.first().getByRole('heading')).toHaveText('Phòng 102');
  await page.getByLabel('Ngày nhận phòng').fill('2099-12-01');
  await page.getByLabel('Ngày trả phòng').fill('2099-12-03');
  await page.getByLabel('Số khách').fill('4');
  await page.getByLabel('Loại phòng', { exact: true }).selectOption('Deluxe Double');
  await search.click();
  await expect(cards).toHaveCount(4);
  assert.equal(requests.at(-1).url.searchParams.get('check_in_date'), '2099-12-01');
  assert.equal(requests.at(-1).url.searchParams.get('check_out_date'), '2099-12-03');
  await page.getByRole('checkbox', { name: 'Chọn phòng 101', exact: true }).check();
  await expect(page.locator('.guest-selection')).toHaveCSS('position', 'sticky');
  const proceed = page.getByRole('button', { name: 'Tiếp tục đặt phòng' });
  await expect(proceed).toBeDisabled();
  await page.getByRole('checkbox', { name: 'Chọn phòng 102', exact: true }).check();
  await expect(proceed).toBeEnabled();
  await page.getByLabel('Sắp xếp giá').selectOption('desc');
  await expect(cards.first().getByRole('heading')).toHaveText('Phòng 201');
  await expect(page.getByRole('checkbox', { name: 'Chọn phòng 101', exact: true })).toBeChecked();
  await expect(page.getByRole('checkbox', { name: 'Chọn phòng 102', exact: true })).toBeChecked();
  const detail = new URL(await cards.first().getByRole('link', { name: 'Xem chi tiết' }).getAttribute('href'));
  assert.equal(detail.searchParams.get('guests'), '4');
  assert.equal(detail.searchParams.get('roomType'), 'Deluxe Double');
  await screenshot(page, 'rooms-desktop-selected');
  await proceed.click();
  await page.waitForURL('**/guest/pages/booking.html?**');
  const destination = new URL(page.url());
  assert.equal(destination.searchParams.get('roomIds'), '1,2');
  assert.equal(destination.searchParams.get('guests'), '4');
  assert.equal(destination.searchParams.get('roomType'), 'Deluxe Double');
}));

test('Room cards and independent price sorting fit tablet/mobile without horizontal overflow', async () => fixture(async (page, origin) => {
  for (const width of [1024, 768, 390, 320]) {
    await page.setViewportSize({ width, height: 900 });
    await page.goto(origin + '/guest/pages/rooms.html?checkIn=2099-12-01&checkOut=2099-12-03&guests=4');
    await expect(page.locator('.guest-room-card')).toHaveCount(4);
    for (const selector of ['.guest-room-search', '.guest-room-results-toolbar', '.guest-room-card', '.guest-selection']) {
      for (const node of await page.locator(selector).all()) {
        const box = await node.boundingBox();
        assert.ok(box.x >= 0 && box.x + box.width <= width + 1, selector + ' fits viewport ' + width);
        assert.ok(await node.evaluate(node => node.scrollWidth <= node.clientWidth + 1), selector + ' does not overflow internally at ' + width);
      }
    }
    await expect(page.getByRole('button', { name: 'Tìm phòng', exact: true })).toBeVisible();
    await page.getByLabel('Sắp xếp giá').selectOption('asc');
    await expect(page.locator('.guest-room-card').first().getByRole('heading')).toHaveText('Phòng 102');
    if (width === 390) await screenshot(page, 'rooms-mobile');
    if (width === 1024) await screenshot(page, 'rooms-tablet');
  }
}));
