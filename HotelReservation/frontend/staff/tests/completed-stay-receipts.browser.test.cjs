const { test } = require('node:test');
const assert = require('node:assert/strict');
const http = require('node:http');
const fs = require('node:fs/promises');
const path = require('node:path');
const { chromium, expect } = require('../../../backend/tests/Api/node_modules/@playwright/test');

test('reports shows verified receipts, unique reconciliation warning and clears stale totals on failure (HTTP assets, mocked API)', async () => {
  const frontend = path.resolve(__dirname, '../..');
  const requests = [], errors = [];
  let role = 'billing', failed = false;
  let receiptGate, releaseReceipt;
  const data = {
    scope: 'all_time', complete: false, checked_out_bookings_count: 5,
    verified_bookings_count: 2, reconciliation_bookings_count: 3, verified_total: '331000.00',
    breakdown: { deposit: '100000.00', invoice_payments: '200000.00', separate_service_payments: '31000.00' },
  };
  const server = http.createServer(async (req, res) => {
    const pathname = new URL(req.url, 'http://localhost').pathname;
    if (pathname.startsWith('/api/')) {
      requests.push(role + ' ' + req.method + ' ' + pathname);
      if (req.method !== 'GET') {
        errors.push('Blocked API write ' + req.method + ' ' + pathname);
        res.writeHead(405);
        return res.end();
      }
      let result;
      if (pathname === '/api/auth/me') result = { id: 1, role, name: 'Report test' };
      else if (['/api/rooms', '/api/bookings', '/api/service-orders'].includes(pathname)) result = [];
      else if (pathname === '/api/staff/reports/completed-stay-receipts') {
        if (receiptGate) await receiptGate;
        if (failed) {
          res.writeHead(500, { 'Content-Type': 'application/json' });
          return res.end(JSON.stringify({ message: 'Test unavailable' }));
        }
        result = data;
      } else {
        errors.push('Unexpected API ' + pathname);
        res.writeHead(404);
        return res.end();
      }
      res.writeHead(200, { 'Content-Type': 'application/json' });
      return res.end(JSON.stringify({ status: 'success', data: result }));
    }
    const file = path.resolve(frontend, '.' + pathname);
    if (!file.startsWith(frontend + path.sep)) { res.writeHead(403); return res.end(); }
    try {
      const contents = await fs.readFile(file);
      res.writeHead(200, { 'Content-Type': { '.js': 'text/javascript', '.html': 'text/html', '.css': 'text/css' }[path.extname(file)] || 'application/octet-stream' });
      res.end(contents);
    } catch { res.writeHead(404); res.end(); }
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  let browser;
  try {
    browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH });
    const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const origin = 'http://127.0.0.1:' + server.address().port;
    await context.addInitScript(() => {
      window.STAFF_API_BASE_URL = location.origin + '/api';
      sessionStorage.setItem('hotel_staff_token', 'isolated-report-test');
    });
    await context.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
    const page = await context.newPage();
    page.on('pageerror', error => errors.push(error.message));
    const money = amount => new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND' }).format(amount);
    const scope = page.locator('#kpi-revenue-scope');
    const info = page.getByLabel('Thông tin phạm vi tính tiền thu');
    const details = page.locator('#kpi-revenue-details');
    const card = page.locator('.kpi-card').filter({ has: page.locator('#kpi-revenue') });
    const breakdown = ['deposit', 'invoices', 'services'].map(id => page.locator('#kpi-revenue-' + id));
    const expectScope = async () => {
      await expect(scope).toBeHidden();
      await info.click();
      await expect(scope).toBeVisible();
      await expect(scope).toHaveText('Toàn thời gian · Chỉ lượt đã trả phòng (checked_out), có hóa đơn đã đóng và thanh toán đủ.');
      await info.press('Enter');
      await expect(scope).toBeHidden();
      await info.press('Space');
      await expect(scope).toBeVisible();
      await info.press('Enter');
      await expect(scope).toBeHidden();
    };
    for (role of ['billing', 'receptionist', 'admin', 'manager']) {
      await page.goto(origin + '/staff/reports.html');
      await expect(page.locator('#kpi-revenue')).toHaveText(money(331000));
      await expect(page.locator('#kpi-revenue-warning')).toBeVisible();
      await expect(page.locator('#kpi-revenue-warning')).toContainText('3 lượt đã trả phòng cần đối soát');
      await expect(card.locator('.kpi-label')).toHaveText('Tiền thu từ lượt ở hoàn tất');
      assert.ok(await page.locator('#kpi-revenue').evaluate(el => parseFloat(getComputedStyle(el).fontSize)) >
        await page.locator('#kpi-revenue-sub').evaluate(el => parseFloat(getComputedStyle(el).fontSize)));
      await expect(page.locator('#kpi-revenue-sub')).toHaveText('2 lượt · Gồm cọc và dịch vụ');
      await expect(page.locator('#kpi-revenue-warning')).toContainText('Tổng đã xác minh chưa đầy đủ');
      await expect(details).not.toHaveAttribute('open');
      for (const amount of breakdown) await expect(amount).toBeHidden();
      await expectScope();
      await details.locator('summary').click();
      for (const [index, amount] of [100000, 200000, 31000].entries()) {
        await expect(breakdown[index]).toBeVisible();
        await expect(breakdown[index]).toHaveText(money(amount));
      }
      await expect(page.locator('#kpi-revenue-status')).toHaveText('Tổng đã xác minh chưa đầy đủ');
      await details.locator('summary').press('Enter');
      await expect(page.locator('#kpi-revenue-warning')).toBeVisible();
      await expect(page.locator('#report-error')).toBeHidden();
      assert.equal(await page.locator('#kpi-services').locator('..').isHidden(), role === 'billing');
    }
    assert.equal(requests.some(request => request === 'billing GET /api/service-orders'), false);
    assert.equal(requests.some(request => request.endsWith('/api/invoices')), false);
    const screenshots = process.env.REPORT_KPI_SCREENSHOT_DIR;
    if (screenshots) {
      await fs.mkdir(screenshots, { recursive: true });
      await page.locator('#kpi-row').screenshot({ path: path.join(screenshots, 'desktop.png') });
    }
    await page.setViewportSize({ width: 390, height: 844 });
    assert.equal(await card.evaluate(el => el.scrollWidth <= el.clientWidth), true);
    if (screenshots) await card.screenshot({ path: path.join(screenshots, 'mobile.png') });
    await info.click();
    if (screenshots) await card.screenshot({ path: path.join(screenshots, 'mobile-info.png') });
    await info.press('Enter');
    await details.locator('summary').click();
    if (screenshots) await card.screenshot({ path: path.join(screenshots, 'mobile-details.png') });
    failed = true;
    receiptGate = new Promise(resolve => { releaseReceipt = resolve; });
    await page.locator('#refresh-btn').click();
    await expect(page.locator('#kpi-revenue-sub')).toContainText('Đang xác minh');
    await expect(page.locator('#kpi-revenue')).toHaveText('—');
    await expect(details).toBeHidden();
    for (const amount of breakdown) await expect(amount).toHaveText('');
    await expect(page.locator('#kpi-revenue-warning')).toBeHidden();
    await expectScope();
    releaseReceipt();
    receiptGate = null;
    await expect(page.locator('#report-error')).toBeVisible();
    await expect(page.locator('#kpi-revenue')).toHaveText('—');
    await expect(page.locator('#kpi-revenue-sub')).toContainText('Chưa xác minh');
    await expect(details).toBeHidden();
    for (const amount of breakdown) await expect(amount).toHaveText('');
    await expectScope();
    failed = false;
    data.complete = true;
    data.reconciliation_bookings_count = 0;
    data.verified_total = '0.00';
    data.verified_bookings_count = 0;
    data.breakdown = { deposit: '0.00', invoice_payments: '0.00', separate_service_payments: '0.00' };
    await page.locator('#retry-btn').click();
    await expect(page.locator('#kpi-revenue')).toHaveText(money(0));
    await expect(page.locator('#kpi-revenue-warning')).toBeHidden();
    await expect(page.locator('#kpi-revenue-sub')).toHaveText('0 lượt · Gồm cọc và dịch vụ');
    await details.locator('summary').click();
    await expect(page.locator('#kpi-revenue-status')).toHaveText('Tổng đã xác minh đầy đủ');
    for (const amount of breakdown) await expect(amount).toHaveText(money(0));
    await expectScope();
    data.verified_bookings_count = 7;
    await page.locator('#refresh-btn').click();
    await expect(page.locator('#kpi-revenue-sub')).toHaveText('7 lượt · Gồm cọc và dịch vụ');
    assert.deepEqual(errors, []);
    assert.ok(requests.every(request => request.includes(' GET ')));
  } finally {
    await browser?.close();
    await new Promise(resolve => server.close(resolve));
  }
});
