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
      res.setHeader('Content-Type', { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css' }[path.extname(file)] || 'application/octet-stream');
      res.end(body);
    } catch { res.writeHead(404).end(); }
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const origin = 'http://127.0.0.1:' + server.address().port;
  const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH });
  try { await run(browser, origin); }
  finally { await browser.close(); await new Promise(resolve => server.close(resolve)); }
}

const caps = () => ({ can_change_identity: true, can_change_floor: true, can_change_price: true, can_deactivate: true, can_reactivate: true, can_delete: true, reasons: { identity: [], floor: [], price: [], deactivate: [], delete: [] } });
const types = [{ id: 1, name: 'Standard', base_price: '500000.00', max_guests: 2, images: [{ url: '/guest/assets/images/khach-san-da-lat.jpg', alt_text: 'Ảnh hạng Standard' }] }, { id: 2, name: 'Suite', base_price: '900000.00', images: [] }];
function inventory() {
  return [
    { id: 1, room_number: '101', room_type_id: 1, room_type: 'Standard', floor: 1, price_per_night: '600000.00', status: 'available', is_active: true, capabilities: caps() },
    { id: 2, room_number: 'OFF-202', room_type_id: 2, room_type: 'Suite', floor: 2, price_per_night: '900000.00', status: 'dirty', is_active: false, capabilities: { ...caps(), can_change_identity: false, can_delete: false, reasons: { ...caps().reasons, identity: ['Phòng đã có đơn đặt phòng.'], delete: ['Phòng đã có đơn đặt phòng.'] } } },
    { id: 3, room_number: '303', room_type_id: 1, room_type: 'Standard', floor: 3, price_per_night: '500000.00', status: 'occupied', is_active: true,
      capabilities: { ...caps(), can_change_identity: false, can_change_floor: false, can_change_price: false, can_deactivate: false, can_delete: false,
        reasons: { identity: ['Phòng đã có đơn đặt phòng.'], floor: ['Đơn BK-overdue chưa hoàn tất.'], price: ['Cần đối soát thông tin giá của đơn BK-overdue.'], deactivate: ['Đơn BK-overdue chưa hoàn tất.'], delete: ['Phòng đã có đơn đặt phòng.'] } } },
  ].map(r => ({ ...r, room_type_detail: types.find(t => t.id === r.room_type_id) }));
}
async function session(context, role) {
  await context.addInitScript(role => {
    window.STAFF_API_BASE_URL = location.origin + '/api'; window.GUEST_API_BASE_URL = location.origin + '/api';
    sessionStorage.setItem('hotel_staff_token', 'staff-test');
    sessionStorage.setItem('copyPasteHotel.guestSession', JSON.stringify({ version: 2, token: 'guest-test', expiresAt: Date.now() + 3600000, guest: { id: '42', fullName: 'Guest' } }));
  }, role);
}

test('Admin and Manager manage rooms: filters, preserved inputs, explicit price reset, reasons, 422/409 and in-flight', async () => fixture(async (browser, origin) => {
  for (const role of ['admin', 'manager']) {
    const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    await session(context, role);
    let rooms = inventory(), nextError = 0, hold = null, release;
    const writes = [], errors = [], filters = [];
    await context.route('**/*', async route => {
      const req = route.request(), url = new URL(req.url());
      if (url.origin !== origin) return route.abort();
      if (!url.pathname.startsWith('/api/')) return route.continue();
      const p = url.pathname;
      if (req.method() !== 'GET') {
        writes.push({ path: p, method: req.method(), data: req.postDataJSON() });
        if (hold) await hold;
        if (nextError) { const status = nextError; nextError = 0; return route.fulfill({ status, json: status === 422 ? { message: 'Dữ liệu chưa hợp lệ.', errors: { room_number: ['Số phòng đã tồn tại.'] } } : { message: 'Phòng 101: Booking BK-race chưa xử lý.' } }); }
        const data = req.postDataJSON();
        if (req.method() === 'POST') rooms.push({ ...inventory()[0], ...data, id: 4, room_type_id: Number(data.room_type_id), room_type: types.find(t => t.id === Number(data.room_type_id)).name });
        else rooms = rooms.map(r => r.id === Number(p.split('/').pop()) ? { ...r, ...data, room_type_id: data.room_type_id ? Number(data.room_type_id) : r.room_type_id } : r);
        return route.fulfill({ json: { status: 'success', message: 'Saved (mock)' } });
      }
      let data;
      if (p === '/api/auth/me') data = { id: 42, name: 'Test ' + role, role };
      else if (p === '/api/room-types') data = types;
      else if (p === '/api/staff/rooms') {
        filters.push(Object.fromEntries(url.searchParams));
        data = rooms.filter(r => (!url.searchParams.has('search') || r.room_number.includes(url.searchParams.get('search'))) && (!url.searchParams.has('room_type_id') || r.room_type_id === Number(url.searchParams.get('room_type_id'))) && (!url.searchParams.has('is_active') || r.is_active === (url.searchParams.get('is_active') === '1')));
      } else { errors.push('Unexpected GET ' + p); return route.fulfill({ status: 500, json: {} }); }
      return route.fulfill({ json: { status: 'success', data } });
    });
    const page = await context.newPage(); page.on('pageerror', e => errors.push(e.message));
    await page.goto(origin + '/staff/rooms.html');
    await expect(page.locator('h1')).toHaveText('Quản lý phòng');
    await expect(page.getByPlaceholder('Tìm số phòng')).toBeVisible();
    await expect(page.locator('#room-add')).toHaveText('Thêm phòng');
    await expect(page.locator('#room-rows tr')).toHaveCount(3);
    assert.equal(await page.locator('.room-row-actions').evaluateAll(groups => groups.every(group => {
      const cell = group.closest('td'), box = group.getBoundingClientRect();
      const start = cell.getBoundingClientRect().left + parseFloat(getComputedStyle(cell).paddingLeft);
      const buttons = Array.from(group.querySelectorAll('button')).map(button => button.getBoundingClientRect());
      return Math.abs(box.left - start) < 1 && buttons.every((button, i) => !i ||
        (Math.abs(button.top - buttons[i - 1].top) < 1 ? button.left - buttons[i - 1].right >= 7 : button.top - buttons[i - 1].bottom >= 7));
    })), true, 'Row actions align left and remain separated with or without reasons');

    await expect(page.locator('.side-nav a[href="rooms.html"]')).toBeVisible();
    await page.locator('#room-filter-active').selectOption('0'); await page.locator('#room-filters button').click();
    await expect(page.locator('#room-rows tr')).toHaveCount(1); await expect(page.locator('#room-rows')).toContainText('OFF-202');
    await page.locator('#room-filter-active').selectOption(''); await page.locator('#room-filter-type').selectOption('1'); await page.locator('#room-search').fill('101'); await page.locator('#room-filters button').click();
    await expect(page.locator('#room-rows tr')).toHaveCount(1); assert.deepEqual(filters.at(-1), { search: '101', room_type_id: '1' });
    await page.locator('#room-filter-type').selectOption(''); await page.locator('#room-search').fill(''); await page.locator('#room-filters button').click(); await expect(page.locator('#room-rows tr')).toHaveCount(3);
    await page.locator('[data-edit="3"]').click();
    for (const id of ['room-number', 'room-type', 'room-floor', 'room-price']) await expect(page.locator('#' + id)).toBeDisabled();
    await expect(page.locator('#room-floor-reasons')).toContainText('BK-overdue'); await expect(page.locator('#room-price-reasons')).toContainText('đối soát');
    await page.locator('#room-close').click(); await expect(page.locator('[data-toggle="3"]')).toBeDisabled();
    await page.locator('[data-edit="1"]').click(); await page.locator('#room-type').selectOption('2'); await expect(page.locator('#room-price')).toHaveValue('600000.00');
    await page.locator('#room-use-type-price').click(); await expect(page.locator('#room-price')).toHaveValue('900000.00'); await page.locator('#room-close').click();
    await page.locator('#room-add').click(); await page.locator('#room-number').fill('TEST-NEW'); await page.locator('#room-type').selectOption('1');
    await expect(page.locator('#room-use-type-price')).toHaveText('Dùng giá hạng');
    await expect(page.locator('#room-price')).toHaveValue('500000.00'); await expect(page.locator('#room-type-images img')).toHaveAttribute('alt', 'Ảnh hạng Standard');
    await page.locator('#room-price').fill('777777.25'); await page.locator('#room-type').selectOption('2'); await expect(page.locator('#room-price')).toHaveValue('777777.25');
    await page.locator('#room-floor').fill('-1'); await page.locator('#room-save').click(); assert.equal(writes.length, 0, 'HTML validation prevents invalid floor submission');
    await page.locator('#room-floor').fill('0'); nextError = 422; await page.locator('#room-save').click();
    await expect(page.locator('#room-form-error')).toContainText('Số phòng đã tồn tại'); await expect(page.locator('#room-number')).toHaveValue('TEST-NEW'); await expect(page.locator('#room-price')).toHaveValue('777777.25');
    nextError = 409; await page.locator('#room-save').click(); await expect(page.locator('#room-form-error')).toContainText('BK-race'); await expect(page.locator('#room-dialog')).toBeVisible();
    hold = new Promise(resolve => { release = resolve; }); await page.locator('#room-save').click();
    await expect(page.locator('#room-save')).toBeDisabled(); await expect(page.locator('#room-close')).toBeDisabled();
    await page.keyboard.press('Escape'); await expect(page.locator('#room-dialog')).toBeVisible();
    release(); hold = null; await expect(page.locator('#room-dialog')).not.toBeVisible(); await expect(page.locator('#room-rows tr')).toHaveCount(4);
    assert.equal(writes.at(-1).data.price_per_night, '777777.25');
    await page.locator('[data-toggle="2"]').click(); await expect(page.locator('[data-toggle="2"]')).toHaveText('Ngừng hoạt động');
    await expect(page.locator('#room-rows tr').filter({ hasText: 'OFF-202' })).toContainText('Cần dọn');
    nextError = 409; await page.locator('[data-toggle="1"]').click(); await expect(page.locator('#room-feedback')).toContainText('BK-race'); await expect(page.locator('[data-toggle="1"]')).toHaveText('Ngừng hoạt động');
    if (role === 'admin') {
      const dir = path.join(process.env.TEMP, 'room-delete-task_e531547726bb'); await fs.mkdir(dir, { recursive: true });
      await page.screenshot({ path: path.join(dir, 'rooms-desktop.png'), fullPage: true });
      await page.setViewportSize({ width: 390, height: 844 }); await page.locator('#room-add').click();
      await page.screenshot({ path: path.join(dir, 'rooms-mobile-dialog.png'), fullPage: true });
      assert.ok(await page.locator('#room-dialog').evaluate(el => el.getBoundingClientRect().right <= innerWidth));
    }
    assert.deepEqual(errors, []); await context.close();
  }
}));

test('inactive excluded from Guest catalog and Staff new booking while history remains visible; other Staff roles denied room page', async () => fixture(async (browser, origin) => {
  const context = await browser.newContext(); await session(context, 'admin');
  const rooms = inventory(), errors = [], writes = [], managedReads = [];
  let role = 'admin';
  const history = { id: 7, user_id: 42, booking_code: 'BK-history', guest_name: 'Guest', status: 'cancelled', check_in_date: '2026-11-01', check_out_date: '2026-11-03', total_room_amount: 1800000, deposit_amount: 900000, room: rooms[1], room_id: 2, booking_rooms: [{ id: 77, room_id: 2, room: rooms[1], total_room_amount: 1800000, status: 'cancelled' }] };
  await context.route('**/*', async route => {
    const req = route.request(), url = new URL(req.url());
    if (url.origin !== origin) return route.abort();
    if (!url.pathname.startsWith('/api/')) return route.continue();
    if (req.method() !== 'GET') { writes.push(url.pathname); return route.fulfill({ status: 422, json: { message: 'Test blocks writes' } }); }
    let data; const p = url.pathname;
    if (p === '/api/auth/me') data = { id: 42, name: 'Test User', role: req.headers().authorization === 'Bearer guest-test' ? 'guest' : role };
    else if (p === '/api/rooms') data = rooms;
    else if (p === '/api/rooms/available') data = { rooms: rooms.filter(r => r.is_active) };
    else if (p === '/api/bookings' || p === '/api/staff/bookings') data = [history];
    else if (p === '/api/bookings/7' || p === '/api/staff/bookings/7') data = history;
    else if (p === '/api/bookings/7/invoice/preview') data = { charges: { room_charges: 1800000, total_amount: 1944000, deposit_deducted: 0 } };
    else if (p === '/api/settings/hero-image') data = {};
    else if (p === '/api/room-types') data = types;
    else if (p === '/api/staff/rooms') { managedReads.push(p); data = rooms; }
    else if (p === '/api/staff/housekeeping/tasks' || p === '/api/services' || p === '/api/service-orders' || p === '/api/invoices') data = [];
    else { errors.push('Unexpected GET ' + p); return route.fulfill({ status: 500, json: {} }); }
    return route.fulfill({ json: { status: 'success', data } });
  });
  const page = await context.newPage(); page.on('pageerror', e => errors.push(e.message));
  await page.goto(origin + '/staff/bookings.html'); await page.locator('#open-create-modal').click();
  await expect(page.locator('#booking-room-select option')).toHaveCount(2); assert.doesNotMatch(await page.locator('#booking-room-select').innerText(), /OFF-202/);
  await page.locator('#close-create-dialog').click(); await expect(page.locator('#bookings-table-body')).toContainText('OFF-202');
  await page.goto(origin + '/guest/index.html'); await expect(page.locator('[data-home-rooms] .room-card')).toHaveCount(1); assert.doesNotMatch(await page.locator('[data-home-rooms]').innerText(), /Suite/);
  await page.goto(origin + '/guest/pages/rooms.html'); await expect(page.locator('[data-guest-page]')).toContainText('101'); assert.doesNotMatch(await page.locator('[data-guest-page]').innerText(), /OFF-202/);
  await page.goto(origin + '/guest/pages/booking-detail.html?id=7'); await expect(page.locator('[data-guest-page]')).toContainText('OFF-202'); await expect(page.locator('[data-guest-page]')).toContainText('Đã hủy');
  for (const denied of ['receptionist', 'housekeeping', 'service_staff', 'billing']) {
    role = denied; await page.goto(origin + '/staff/rooms.html'); await page.waitForURL(url => !url.pathname.endsWith('/rooms.html'));
    await expect(page.locator('.side-nav a[href="rooms.html"]')).not.toBeVisible();
  }
  assert.deepEqual(managedReads, []); assert.deepEqual(writes, []); assert.deepEqual(errors, []);
  await context.close();
}));


test('delete confirmation, stale conflict, in-flight and grouped reasons with keyboard/mobile use mocked API only', async () => fixture(async (browser, origin) => {
  for (const role of ['admin', 'manager']) {
  const context = await browser.newContext({ viewport: { width: 390, height: 844 } }); await session(context, role);
  let rooms = inventory(), nextError = false, hold = null, release;
  const writes = [], errors = [];
  await context.route('**/*', async route => {
    const req = route.request(), url = new URL(req.url());
    if (url.origin !== origin) return route.abort();
    if (!url.pathname.startsWith('/api/')) return route.continue();
    if (req.method() !== 'GET') {
      writes.push({ path: url.pathname, method: req.method() });
      if (req.method() !== 'DELETE' || url.pathname !== '/api/staff/rooms/1') return route.fulfill({ status: 500, json: { message: 'Unexpected write blocked' } });
      if (hold) await hold;
      if (nextError) { nextError = false; return route.fulfill({ status: 409, json: { message: 'Phòng 101 — Xóa: phòng vừa có công việc buồng phòng.' } }); }
      rooms = rooms.filter(r => r.id !== 1); return route.fulfill({ json: { status: 'success' } });
    }
    let data;
    if (url.pathname === '/api/auth/me') data = { id: 42, name: 'Test ' + role, role };
    else if (url.pathname === '/api/room-types') data = types;
    else if (url.pathname === '/api/staff/rooms') data = rooms;
    else return route.fulfill({ status: 500, json: {} });
    return route.fulfill({ json: { status: 'success', data } });
  });
  const page = await context.newPage(); page.on('pageerror', e => errors.push(e.message));
  await page.goto(origin + '/staff/rooms.html'); await expect(page.locator('#room-rows tr')).toHaveCount(3);
  await expect(page.locator('[data-delete="2"]')).toBeDisabled(); await expect(page.locator('[data-delete="3"]')).toBeDisabled();
  await page.locator('[data-delete="2"]').evaluate(el => el.click());
  await page.locator('[data-delete="3"]').evaluate(el => el.click()); assert.equal(writes.length, 0);
  const cancelled = page.locator('#room-rows tr').filter({ hasText: 'OFF-202' });
  await expect(cancelled).toContainText('Xóa: đã có dữ liệu sử dụng');
  assert.doesNotMatch(await cancelled.innerText(), /Ngừng hoạt động:/);
  await page.locator('[data-reasons="2"]').focus(); await page.keyboard.press('Enter');
  await expect(page.locator('#room-reasons-dialog')).toBeVisible();
  assert.deepEqual(await page.locator('#room-reasons-groups h3').allTextContents(), ['Đổi số phòng/hạng', 'Sửa tầng', 'Đổi giá', 'Ngừng hoạt động', 'Xóa']);
  const deactivate = page.locator('#room-reasons-groups section').filter({ has: page.getByRole('heading', { name: 'Ngừng hoạt động', exact: true }) });
  await expect(deactivate).toContainText('Được phép');
  assert.doesNotMatch(await page.locator('#room-reasons-groups').innerText(), /legacy|snapshot|calculator|booking_rooms|pending|checked_in/i);
  assert.ok(await page.locator('#room-reasons-dialog').evaluate(el => el.getBoundingClientRect().right <= innerWidth));
  await page.screenshot({ path: path.join(process.env.TEMP, 'room-delete-task_e531547726bb', 'reasons-mobile.png'), fullPage: true });
  await page.keyboard.press('Escape'); await expect(page.locator('#room-reasons-dialog')).not.toBeVisible();
  await page.locator('[data-delete="1"]').click(); await expect(page.locator('#room-delete-title')).toHaveText('Xóa phòng 101?');
  await page.screenshot({ path: path.join(process.env.TEMP, 'room-delete-task_e531547726bb', 'delete-mobile.png'), fullPage: true });
  await page.locator('#room-delete-cancel').click(); assert.equal(writes.length, 0);
  await page.locator('[data-delete="1"]').click(); await page.keyboard.press('Escape'); assert.equal(writes.length, 0);
  await page.locator('[data-delete="1"]').click(); nextError = true; await page.locator('#room-delete-confirm').click();
  await expect(page.locator('#room-delete-error')).toContainText('công việc buồng phòng');
  await expect(page.locator('#room-rows tr')).toHaveCount(3); await expect(page.locator('#room-delete-dialog')).toBeVisible();
  assert.equal(writes.length, 1);
  hold = new Promise(resolve => { release = resolve; }); await page.locator('#room-delete-confirm').click();
  await expect(page.locator('#room-delete-confirm')).toBeDisabled(); await expect(page.locator('#room-delete-cancel')).toBeDisabled();
  await page.keyboard.press('Escape'); await expect(page.locator('#room-delete-dialog')).toBeVisible();
  await page.locator('#room-delete-confirm').evaluate(el => el.click()); assert.equal(writes.length, 2);
  assert.ok(await page.locator('#room-delete-dialog').evaluate(el => el.getBoundingClientRect().right <= innerWidth));
  release(); hold = null; await expect(page.locator('#room-delete-dialog')).not.toBeVisible();
  await expect(page.locator('#room-rows tr')).toHaveCount(2); await expect(page.locator('#room-feedback')).toContainText('Đã xóa phòng 101');
  assert.deepEqual(writes, Array(2).fill({ path: '/api/staff/rooms/1', method: 'DELETE' }));
  assert.deepEqual(errors, []); await context.close();
  }
}));
