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
      res.setHeader('Content-Type', { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css' }[path.extname(file)] || 'application/octet-stream'); res.end(body);
    } catch { res.writeHead(404).end(); }
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const origin = 'http://127.0.0.1:' + server.address().port;
  const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH });
  try { await run(browser, origin); } finally { await browser.close(); await new Promise(resolve => server.close(resolve)); }
}
const caps = used => ({ can_change_identity: !used, can_delete: !used, identity_reason: used ? 'Tên và đơn vị đã được sử dụng. Muốn đổi, hãy ngừng dịch vụ cũ và tạo mới.' : '', delete_reason: used ? 'Không thể xóa dịch vụ đã được sử dụng.' : '' });
const catalog = () => [
  { id: 11, name: 'Cà phê', category: 'food', price: '25000.00', unit: 'ly', description: 'Nóng', is_available: true, capabilities: caps(false) },
  { id: 22, name: 'Giặt là', category: 'laundry', price: '70000.00', unit: 'bộ', description: '', is_available: false, capabilities: caps(true) },
  { id: 33, name: 'Xe đưa đón', category: 'transport', price: '150000.00', unit: 'lượt', description: '', is_available: true, capabilities: caps(false) }
];
async function session(context) {
  await context.addInitScript(() => { window.STAFF_API_BASE_URL = location.origin + '/api'; sessionStorage.setItem('hotel_staff_token', 'test-only'); });
}

test('Admin and Manager catalog forms, filters, identity locks, errors, confirmations, keyboard and mobile', async () => fixture(async (browser, origin) => {
  for (const role of ['admin', 'manager']) {
    const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } }); await session(context);
    let services = catalog(), nextError = 0, failList = false, hold = null, release;
    const writes = [], errors = [], reads = [];
    await context.route('**/*', async route => {
      const req = route.request(), url = new URL(req.url());
      if (url.origin !== origin) return route.abort();
      if (!url.pathname.startsWith('/api/')) return route.continue();
      const p = url.pathname;
      if (p === '/api/auth/me') return route.fulfill({ json: { data: { id: 1, name: 'Test User', role, status: 'active' } } });
      if (req.method() === 'GET' && p === '/api/staff/services') {
        reads.push(Object.fromEntries(url.searchParams));
        if (failList) { failList = false; return route.fulfill({ status: 500, json: { message: 'Chưa tải được danh sách.' } }); }
        const data = services.filter(s => (!url.searchParams.get('search') || s.name.includes(url.searchParams.get('search'))) && (!url.searchParams.get('category') || s.category === url.searchParams.get('category')) && (!url.searchParams.has('is_available') || String(Number(s.is_available)) === url.searchParams.get('is_available')));
        return route.fulfill({ json: { data, categories: ['food', 'laundry', 'transport'] } });
      }
      if (['POST', 'PATCH', 'DELETE'].includes(req.method()) && /^\/api\/services(?:\/\d+)?$/.test(p)) {
        const data = req.postDataJSON(); writes.push({ method: req.method(), path: p, data });
        if (hold) await hold;
        if (nextError) { const status = nextError; nextError = 0; return route.fulfill({ status, json: { message: 'Dịch vụ đã thay đổi. Vui lòng tải lại.', ...(status === 422 ? { errors: { name: ['Tên không hợp lệ.'] } } : {}) } }); }
        const id = Number(p.split('/').pop());
        if (req.method() === 'POST') services.push({ ...data, id: 44, capabilities: caps(false) });
        else if (req.method() === 'DELETE') services = services.filter(s => s.id !== id);
        else Object.assign(services.find(s => s.id === id), data);
        return route.fulfill({ json: { status: 'success', data: services.find(s => s.id === id) } });
      }
      errors.push(req.method() + ' ' + p); return route.fulfill({ status: 403, json: { message: 'Blocked by isolated browser test.' } });
    });
    const page = await context.newPage(); page.on('pageerror', e => errors.push(e.message));
    await page.goto(origin + '/staff/service-catalog.html');
    await expect(page.locator('#catalog-rows tr')).toHaveCount(3);
    assert.equal(await page.locator('.catalog-table-wrap .catalog-actions').evaluateAll(groups => groups.every(group => {
      const cell = group.closest('td'), box = group.getBoundingClientRect();
      const start = cell.getBoundingClientRect().left + parseFloat(getComputedStyle(cell).paddingLeft);
      const buttons = Array.from(group.querySelectorAll('button')).map(button => button.getBoundingClientRect());
      return Math.abs(box.left - start) < 1 && buttons.every((button, i) => !i ||
        (Math.abs(button.top - buttons[i - 1].top) < 1 ? button.left - buttons[i - 1].right >= 7 : button.top - buttons[i - 1].bottom >= 7));
    })), true, 'Row actions align left and remain separated with or without reasons');

    await expect(page.locator('.side-nav a[href="service-catalog.html"]')).toBeVisible();
    await expect(page.locator('.side-nav a[href="service-catalog.html"]')).toHaveCount(1);
    await expect(page.locator('.side-nav a[href="rooms.html"]')).toHaveText('▦Quản lý phòng');
    await page.locator('[name=search]').fill('Giặt'); await page.locator('#catalog-category-filter').selectOption('laundry'); await page.locator('#catalog-filters [name=is_available]').selectOption('0');
    await page.locator('#catalog-filters button').click(); await expect(page.locator('#catalog-rows tr')).toHaveCount(1);
    assert.deepEqual(reads.at(-1), { search: 'Giặt', category: 'laundry', is_available: '0' });
    await page.locator('[data-edit="22"]').click(); await expect(page.locator('#catalog-name')).toBeDisabled(); await expect(page.locator('#catalog-unit')).toBeDisabled();
    await expect(page.locator('#catalog-identity-reason')).toContainText('ngừng dịch vụ cũ');
    await page.locator('#catalog-form [name=price]').fill('88000.25'); await page.locator('#catalog-form button[type=submit]').click();
    await expect(page.locator('#catalog-dialog')).not.toBeVisible(); assert.deepEqual(writes.at(-1), { method: 'PATCH', path: '/api/services/22', data: { category: 'laundry', price: '88000.25', description: null, is_available: false } });
    await expect(page.locator('[data-delete="22"]')).toBeDisabled();
    await page.locator('[name=search]').fill(''); await page.locator('#catalog-category-filter').selectOption(''); await page.locator('#catalog-filters [name=is_available]').selectOption('');
    await page.locator('#catalog-filters button').click(); await expect(page.locator('#catalog-rows tr')).toHaveCount(3);
    failList = true; await page.locator('#catalog-filters button').click(); await expect(page.locator('#catalog-feedback')).toContainText('Chưa tải'); await expect(page.locator('#catalog-rows tr')).toHaveCount(3);
    await page.locator('#catalog-add').click(); await expect(page.locator('#catalog-unit')).toHaveValue('lần'); await page.locator('#catalog-name').fill('Dịch vụ mới'); await page.locator('#catalog-form [name=price]').fill('12345.67');
    for (const status of [422, 409, 404]) {
      nextError = status; await page.locator('#catalog-form button[type=submit]').click(); await expect(page.locator('#catalog-form-error')).toContainText(status === 422 ? 'Tên không hợp lệ' : 'Dịch vụ đã thay đổi');
      await expect(page.locator('#catalog-name')).toHaveValue('Dịch vụ mới'); await expect(page.locator('#catalog-form [name=price]')).toHaveValue('12345.67'); await expect(page.locator('#catalog-rows tr')).toHaveCount(3);
    }
    const count = writes.length; await page.keyboard.press('Escape'); await expect(page.locator('#catalog-dialog')).not.toBeVisible(); assert.equal(writes.length, count);
    await page.locator('#catalog-add').click(); await page.locator('#catalog-name').fill('Dịch vụ mới'); await page.locator('#catalog-form [name=price]').fill('12345.67');
    hold = new Promise(resolve => { release = resolve; }); await page.locator('#catalog-form button[type=submit]').click();
    await expect(page.locator('#catalog-form button[type=submit]')).toBeDisabled(); await expect(page.locator('#catalog-close')).toBeDisabled(); await expect(page.locator('#catalog-name')).toBeDisabled();
    await expect.poll(() => writes.length).toBe(count + 1);
    await page.locator('#catalog-form').evaluate(el => { el.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true })); });
    await page.keyboard.press('Escape'); await expect(page.locator('#catalog-dialog')).toBeVisible(); assert.equal(writes.length, count + 1);
    release(); hold = null; await expect(page.locator('#catalog-dialog')).not.toBeVisible(); await expect(page.locator('#catalog-rows tr')).toHaveCount(4);
    for (const id of ['11', '22']) {
      await page.locator('[data-toggle="' + id + '"]').click(); await expect(page.locator('#catalog-confirm-description')).toContainText(id === '11' ? 'Cà phê' : 'Giặt là');
      await page.locator('#catalog-cancel').click(); const before = writes.length;
      await page.locator('[data-toggle="' + id + '"]').click(); await page.keyboard.press('Escape'); assert.equal(writes.length, before);
      await page.locator('[data-toggle="' + id + '"]').click(); await page.locator('#catalog-confirm').click(); await expect(page.locator('#catalog-confirm-dialog')).not.toBeVisible();
      assert.deepEqual(writes.at(-1), { method: 'PATCH', path: '/api/services/' + id, data: { is_available: id === '22' } });
    }
    await page.locator('[data-delete="33"]').focus(); await page.keyboard.press('Enter'); await expect(page.locator('#catalog-confirm-description')).toContainText('Xe đưa đón'); await page.keyboard.press('Escape');
    for (const status of [422, 409, 404]) {
      nextError = status; await page.locator('[data-delete="33"]').click(); await page.locator('#catalog-confirm').click();
      await expect(page.locator('#catalog-confirm-error')).toContainText(status === 422 ? 'Tên không hợp lệ' : 'Dịch vụ đã thay đổi'); await expect(page.locator('#catalog-rows tr')).toHaveCount(4); await page.locator('#catalog-cancel').click();
    }
    await page.locator('[data-delete="33"]').click(); hold = new Promise(resolve => { release = resolve; }); await page.locator('#catalog-confirm').click();
    await expect(page.locator('#catalog-confirm')).toBeDisabled(); await page.keyboard.press('Escape'); await expect(page.locator('#catalog-confirm-dialog')).toBeVisible();
    release(); hold = null; await expect(page.locator('#catalog-confirm-dialog')).not.toBeVisible(); await expect(page.locator('[data-delete="33"]')).toHaveCount(0);
    assert.equal(writes.at(-1).method, 'DELETE'); assert.equal(writes.at(-1).path, '/api/services/33');
    const shots = path.join(process.env.TEMP, 'service-catalog-reasons-20261201', 'screenshots'); await fs.mkdir(shots, { recursive: true });
    if (role === 'admin') {
      await page.screenshot({ path: path.join(shots, 'catalog-desktop.png'), fullPage: true });
      await page.locator('[data-edit="22"]').click(); await page.screenshot({ path: path.join(shots, 'catalog-locked-dialog.png'), fullPage: true }); await page.locator('#catalog-close').click();
      await page.setViewportSize({ width: 390, height: 844 });
      await expect.poll(() => page.locator('#sidebar').evaluate(el => Math.round(el.getBoundingClientRect().right))).toBeLessThanOrEqual(0);
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
      await page.screenshot({ path: path.join(shots, 'catalog-mobile.png'), fullPage: true });
      await page.locator('#catalog-add').click(); await page.screenshot({ path: path.join(shots, 'catalog-mobile-dialog.png'), fullPage: false });
      assert.ok(await page.locator('#catalog-dialog').evaluate(el => el.getBoundingClientRect().right <= innerWidth));
      await expect(page.locator('#catalog-name')).toBeFocused(); await page.keyboard.press('Shift+Tab'); assert.ok(await page.locator('#catalog-dialog').evaluate(el => el.contains(document.activeElement)));
    }
    if (role === 'admin') {
      await page.locator('#catalog-close').click(); await page.locator('[data-delete="11"]').click();
      await page.screenshot({ path: path.join(shots, 'catalog-mobile-delete-dialog.png'), fullPage: false });
    }
    assert.doesNotMatch(await page.locator('#main-content').innerText(), /snapshot|legacy|service_order_items|API/); assert.deepEqual(errors, []); await context.close();
  }
}));

test('lock explanations follow capability flags despite old or empty reasons, reset between forms, and remain accessible at 390px', async () => fixture(async (browser, origin) => {
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } }); await session(context);
  const services = [
    { ...catalog()[0], capabilities: { ...caps(false), delete_reason: 'Lý do cũ không được hiện', identity_reason: 'Lý do cũ không được hiện' } },
    { ...catalog()[1], capabilities: { ...caps(true), identity_reason: '', delete_reason: '' } },
    { ...catalog()[2], capabilities: caps(true) }
  ];
  const writes = [], errors = [];
  await context.route('**/*', async route => {
    const req = route.request(), url = new URL(req.url());
    if (url.origin !== origin) return route.abort();
    if (!url.pathname.startsWith('/api/')) return route.continue();
    if (req.method() !== 'GET') { writes.push(req.method() + ' ' + url.pathname); return route.fulfill({ status: 403, json: { message: 'No writes in explanation test.' } }); }
    if (url.pathname === '/api/auth/me') return route.fulfill({ json: { data: { id: 1, name: 'Test', role: 'admin', status: 'active' } } });
    if (url.pathname === '/api/staff/services') return route.fulfill({ json: { data: services, categories: [] } });
    errors.push(url.pathname); return route.fulfill({ status: 403, json: {} });
  });
  const page = await context.newPage(); page.on('pageerror', e => errors.push(e.message));
  await page.goto(origin + '/staff/service-catalog.html'); await expect(page.locator('#catalog-rows tr')).toHaveCount(3);
  await expect(page.locator('#catalog-add')).toBeEnabled();
  const deleteReason = 'Dịch vụ đã có lịch sử đặt. Bạn có thể ngừng cung cấp.';
  const identityReason = 'Tên và đơn vị: Không thể thay đổi vì dịch vụ đã có lịch sử đặt. Muốn đổi, hãy ngừng dịch vụ cũ và tạo mới.';
  const shots = path.join(process.env.TEMP, 'service-catalog-reasons-20261201', 'screenshots'); await fs.mkdir(shots, { recursive: true });
  for (const width of [1440, 390]) {
    await page.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
    if (width === 390) await expect.poll(() => page.locator('#sidebar').evaluate(el => Math.round(el.getBoundingClientRect().right))).toBeLessThanOrEqual(0);
    await expect(page.locator('[data-delete="11"]')).toBeEnabled();
    await expect(page.locator('#catalog-rows tr').filter({ has: page.locator('[data-edit="11"]') }).locator('.catalog-reason')).toHaveCount(0);
    await page.screenshot({ path: path.join(shots, 'reasons-list-' + width + '.png'), fullPage: true });
    for (const id of [22, 33]) {
      const reason = page.locator('#catalog-delete-reason-' + id), edit = page.locator('[data-edit="' + id + '"]');
      await expect(page.locator('[data-delete="' + id + '"]')).toBeDisabled();
      await expect(reason).toHaveText(deleteReason); await expect(reason).toBeVisible();
      assert.equal(await reason.evaluate(el => el.scrollWidth <= el.clientWidth), true);
      await edit.focus(); await expect(edit).toHaveAccessibleDescription(deleteReason);
      await page.keyboard.press('Enter'); await expect(page.locator('#catalog-dialog')).toBeVisible();
      await expect(page.locator('#catalog-name')).toBeDisabled(); await expect(page.locator('#catalog-unit')).toBeDisabled();
      await expect(page.locator('#catalog-identity-reason')).toHaveText(identityReason);
      await expect(page.locator('#catalog-dialog')).toHaveAccessibleDescription(identityReason);
      await expect(page.locator('#catalog-form [name=category]')).toBeFocused();
      await page.keyboard.press('Shift+Tab'); await expect(page.locator('#catalog-form button[type=submit]')).toBeFocused();
      await page.keyboard.press('Tab'); await expect(page.locator('#catalog-form [name=category]')).toBeFocused();
      await page.screenshot({ path: path.join(shots, 'reasons-locked-' + id + '-' + width + '.png'), fullPage: false });
      assert.ok(await page.locator('#catalog-dialog').evaluate(el => { const r = el.getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth && el.scrollWidth <= el.clientWidth; }));
      await page.keyboard.press('Escape'); await expect(edit).toBeFocused();
      await page.locator('[data-edit="11"]').click();
      await expect(page.locator('#catalog-name')).toBeEnabled(); await expect(page.locator('#catalog-unit')).toBeEnabled();
      await expect(page.locator('#catalog-identity-reason')).toBeEmpty(); await expect(page.locator('#catalog-dialog')).not.toHaveAttribute('aria-describedby');
      await page.keyboard.press('Escape');
      await edit.focus(); await page.keyboard.press('Enter'); await page.keyboard.press('Escape');
      await page.locator('#catalog-add').click();
      await expect(page.locator('#catalog-name')).toBeEnabled(); await expect(page.locator('#catalog-name')).toHaveValue('');
      await expect(page.locator('#catalog-unit')).toBeEnabled(); await expect(page.locator('#catalog-unit')).toHaveValue('lần');
      await expect(page.locator('#catalog-identity-reason')).toBeEmpty(); await expect(page.locator('#catalog-dialog')).not.toHaveAttribute('aria-describedby');
      await page.keyboard.press('Escape');
    }
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
  }
  assert.deepEqual(writes, []); assert.deepEqual(errors, []);
  await context.close();
}));

test('other roles cannot open catalog or see menu; inactive and anonymous redirect to login', async () => fixture(async (browser, origin) => {
  for (const role of ['guest', 'receptionist', 'billing', 'housekeeping', 'service_staff', 'inactive', 'anonymous']) {
    const context = await browser.newContext(); if (role !== 'anonymous') await session(context); const managed = [];
    await context.route('**/*', async route => {
      const url = new URL(route.request().url()); if (url.origin !== origin) return route.abort();
      if (!url.pathname.startsWith('/api/')) return route.continue();
      if (url.pathname === '/api/auth/me') return route.fulfill({ status: role === 'inactive' ? 403 : 200, json: { data: { id: 1, name: 'Test', role } } });
      if (url.pathname === '/api/staff/services') managed.push(url.pathname);
      return route.fulfill({ json: { data: [] } });
    });
    const page = await context.newPage(); await page.goto(origin + '/staff/service-catalog.html'); await page.waitForURL(url => !url.pathname.endsWith('/service-catalog.html'));
    await expect(page.locator('.side-nav a[href="service-catalog.html"]')).not.toBeVisible(); assert.deepEqual(managed, []); await context.close();
  }
}));
