const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
const { chromium, expect } = require('../../../backend/tests/Api/node_modules/@playwright/test');

const frontend = path.resolve(__dirname, '../..');
const origin = 'http://staff-multi-service.test';
const money = amount => new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND' }).format(amount);

test('real Chromium multi-item staff order and services queue (all API/network mocked)', async () => {
  const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH });
  try {
    const context = await browser.newContext({ serviceWorkers: 'block' });
    const rooms = [7, 8, 9].map(id => ({ id, room_number: 'TEST-' + id, status: 'occupied' }));
    const bookings = [
      { id: 41, booking_code: 'MULTI-41', guest_name: 'Guest A', status: 'checked_in', booking_rooms: rooms.slice(0, 2).map(room => ({ id: room.id + 100, status: 'occupied', room })) },
      { id: 42, booking_code: 'MULTI-42', guest_name: 'Guest B', status: 'checked_in', room: rooms[2] },
    ];
    const catalog = [{ id: 11, name: 'Laundry', price: 50000 }, { id: 12, name: 'Coffee', price: 30000 }];
    const posts = [], errors = [], orders = [];
    let releasePost, releaseCatalog;
    let deferCatalog = false;
    await context.addInitScript(() => {
      window.STAFF_API_BASE_URL = location.origin + '/api';
      sessionStorage.setItem('hotel_staff_token', 'isolated-staff-token');
    });
    await context.route('**/*', async route => {
      const request = route.request(), url = new URL(request.url());
      if (url.origin !== origin) return route.abort();
      if (url.pathname.startsWith('/api/')) {
        let data;
        if (url.pathname === '/api/auth/me') data = { id: 43, role: 'receptionist', name: 'Test Staff' };
        else if (url.pathname === '/api/rooms') data = rooms;
        else if (url.pathname === '/api/bookings') data = bookings;
        else if (url.pathname === '/api/services') {
          if (deferCatalog) {
            deferCatalog = false;
            await new Promise(resolve => { releaseCatalog = resolve; });
            data = [{ id: 99, name: 'Stale catalog', price: 1 }];
          } else data = catalog;
        } else if (url.pathname === '/api/staff/service-orders' && request.method() === 'POST') {
          posts.push(request.postDataJSON());
          await new Promise(resolve => { releasePost = resolve; });
          if (posts.length === 1) return route.fulfill({ status: 422, json: { message: 'Coffee hiện ngừng phục vụ.' } });
          const payload = posts.at(-1);
          data = {
            id: 501, order_code: 'SO-ISOLATED-501', status: 'pending', ...payload,
            booking: bookings.find(booking => booking.id === payload.booking_id),
            room: rooms.find(room => room.id === payload.room_id),
            items: payload.items.map(item => ({ ...item, service: catalog.find(service => service.id === item.service_id), subtotal: catalog.find(service => service.id === item.service_id).price * item.quantity })),
          };
          data.total_amount = data.items.reduce((sum, item) => sum + item.subtotal, 0);
          orders.push(data);
        } else if (url.pathname === '/api/service-orders') data = orders;
        else {
          errors.push(request.method() + ' ' + url.pathname);
          return route.fulfill({ status: 500, json: { message: 'Unexpected request' } });
        }
        return route.fulfill({ json: { status: 'success', data } });
      }
      const filename = path.resolve(frontend, '.' + url.pathname);
      if (!filename.startsWith(frontend + path.sep)) return route.abort();
      try {
        return route.fulfill({ contentType: { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css' }[path.extname(filename)] || 'application/octet-stream', body: await fs.readFile(filename) });
      } catch { return route.fulfill({ status: 404, body: 'Not found' }); }
    });
    const page = await context.newPage();
    page.on('pageerror', error => errors.push(error.message));
    await page.goto(origin + '/staff/checkin.html');
    const open = id => page.locator('.action-trigger-service[data-id="' + id + '"]').click();
    const dialog = page.locator('#staff-room-service-dialog');
    const submit = dialog.locator('[type="submit"]');
    const add = page.locator('#staff-service-add');
    const items = page.locator('#staff-service-items');
    const total = page.locator('#staff-service-total');
    const error = page.locator('#staff-room-service-error');
    const submitEvent = () => page.locator('#staff-room-service-form').evaluate(form => form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
    const choose = async id => { await page.selectOption('#staff-service-item', String(id)); await add.click(); };

    await open(41);
    await expect(dialog).toBeVisible();
    await expect(page.locator('#staff-service-booking')).toContainText('MULTI-41');
    await expect(add).toBeEnabled();
    await expect(submit).toBeDisabled();
    await submitEvent();
    await expect(error).toContainText('Chọn ít nhất một');
    assert.equal(posts.length, 0);
    await choose(11);
    await expect(total).toHaveText(money(50000));
    assert.equal(await page.locator('#staff-service-item option[value="11"]').evaluate(option => option.disabled), true);
    await page.locator('#staff-service-item').evaluate(select => { select.value = '11'; });
    await add.click();
    await expect(items.locator('input')).toHaveCount(1);
    await choose(12);
    await expect(items.locator('input')).toHaveCount(2);
    await expect(add).toBeDisabled();
    await expect(total).toHaveText(money(80000));
    const qty = page.locator('#staff-service-qty-11');
    await qty.fill('3');
    await expect(total).toHaveText(money(180000));
    await page.click('[data-service-remove="12"]');
    await expect(total).toHaveText(money(150000));
    await expect(items.locator('input')).toHaveCount(1);
    await page.click('[data-service-remove="11"]');
    await expect(total).toHaveText(money(0));
    await expect(submit).toBeDisabled();
    await submitEvent();
    assert.equal(posts.length, 0);
    await choose(11);
    await choose(12);

    for (const invalid of ['', '0', '-1', '1.5', '9007199254740992', '1e100']) {
      await qty.fill(invalid);
      await expect(submit).toBeDisabled();
      await expect(total).toContainText('không hợp lệ');
      await submitEvent();
      assert.equal(posts.length, 0, 'Invalid quantity must not POST: ' + invalid);
    }
    await qty.fill('3');
    await page.locator('#staff-service-qty-12').fill('2');
    await expect(total).toHaveText(money(210000));
    await page.selectOption('#staff-service-room', '8');
    // Reject a tampered room that belongs to the other booking.
    await page.locator('#staff-service-room').evaluate(select => { select.add(new Option('Foreign room', '9')); select.value = '9'; });
    await submitEvent();
    await expect(error).toContainText('thuộc đơn đặt phòng');
    assert.equal(posts.length, 0);
    await page.selectOption('#staff-service-room', '8');
    await submit.click();
    await expect.poll(() => posts.length).toBe(1);
    const expected = { booking_id: 41, room_id: 8, items: [{ service_id: 11, quantity: 3 }, { service_id: 12, quantity: 2 }], charge_to_room: true };
    assert.deepEqual(posts[0], expected);
    await expect(submit).toBeDisabled();
    await expect(qty).toBeDisabled();
    await expect(page.locator('#staff-service-room')).toBeDisabled();
    await expect(page.locator('#staff-service-cancel')).toBeDisabled();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeVisible();
    await submitEvent();
    assert.equal(posts.length, 1, 'Programmatic double submit is guarded while in flight');
    releasePost();
    await expect(error).toContainText('Coffee hiện ngừng phục vụ.');
    await expect(error).toContainText('giữ nguyên');
    await expect(dialog).toBeVisible();
    await expect(qty).toHaveValue('3');
    await expect(page.locator('#staff-service-qty-12')).toHaveValue('2');
    await expect(page.locator('#staff-service-room')).toHaveValue('8');
    await expect(page.locator('#staff-service-booking')).toContainText('MULTI-41');
    await expect(total).toHaveText(money(210000));
    await expect(submit).toBeEnabled();
    await submit.click();
    await expect.poll(() => posts.length).toBe(2);
    assert.deepEqual(posts[1], expected, 'Retry must preserve the entire payload');
    releasePost();
    await expect(dialog).not.toBeVisible();
    assert.equal(orders.length, 1);

    // Fresh openings do not carry the previous cart or room to another booking.
    await open(42);
    await expect(add).toBeEnabled();
    await expect(page.locator('#staff-service-booking')).toContainText('MULTI-42');
    await expect(page.locator('#staff-service-room')).toHaveValue('9');
    await expect(items.locator('input')).toHaveCount(0);
    await expect(total).toHaveText(money(0));
    await choose(12);
    await page.click('#staff-service-cancel');
    deferCatalog = true;
    await open(41);
    await expect.poll(() => typeof releaseCatalog).toBe('function');
    await page.keyboard.press('Escape');
    await open(42);
    await expect(add).toBeEnabled();
    const staleResponse = page.waitForResponse(async response => response.url() === origin + '/api/services' && (await response.json()).data[0]?.id === 99);
    releaseCatalog();
    await (await staleResponse).finished();
    await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
    await expect(page.locator('#staff-service-item option')).toHaveCount(2);
    await expect(page.locator('#staff-service-item')).not.toContainText('Stale catalog');
    await expect(items.locator('input')).toHaveCount(0);
    await page.click('#staff-service-cancel');
    await page.goto(origin + '/staff/services.html');
    const card = page.locator('.svc-order-card');
    await expect(card).toHaveCount(1);
    await expect(card.locator('.svc-order-code')).toHaveText('SO-ISOLATED-501');
    await expect(card.locator('.svc-meta')).toContainText('TEST-8');
    await expect(card.locator('.svc-meta')).toContainText('MULTI-41');
    await expect(card.locator('.svc-items-list li')).toHaveCount(2);
    await expect(card).toContainText('Laundry x3');
    await expect(card).toContainText('Coffee x2');
    await expect(card.locator('.svc-total-row')).toContainText(money(210000));
    assert.deepEqual(errors, []);
    console.log('Chromium ' + browser.version() + ': cart add/remove/edit/total, validation, one payload, in-flight guard, error retry, booking/room, reopen race, one SO queue verified; API mocked.');
  } finally { await browser.close(); }
});
