const { test } = require('node:test');
const assert = require('node:assert/strict');
const http = require('node:http');
const fs = require('node:fs/promises');
const path = require('node:path');
const { chromium, expect } = require('../../../backend/tests/Api/node_modules/@playwright/test');

test('invoice amounts agree across Guest, Billing and checkout, with real HTTP assets and isolated API', async () => {
  const root = path.resolve(__dirname, '../..');
  const server = http.createServer(async (req, res) => {
    const file = path.resolve(root, '.' + new URL(req.url, 'http://localhost').pathname);
    if (!file.startsWith(root + path.sep)) { res.writeHead(403).end(); return; }
    try {
      const body = await fs.readFile(file);
      res.setHeader('Content-Type', { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css' }[path.extname(file)] || 'application/octet-stream');
      res.end(body);
    } catch { res.writeHead(404).end(); }
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const origin = 'http://127.0.0.1:' + server.address().port;
  const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH });
  try {
    const context = await browser.newContext();
    const errors = [], writes = [];
    const invoices = [
      { id: 1, status: 'unpaid', deposit_deducted: 500000, total_amount: 648000, payments: [] },
      { id: 2, status: 'partially_paid', deposit_deducted: 500000, total_amount: 648000, payments: [{ status: 'success', amount: 100000 }, { status: 'success', amount: 50000 }, { status: 'failed', amount: 999999 }, { status: 'pending', amount: 999999 }] },
      { id: 3, status: 'paid', deposit_deducted: 500000, total_amount: 648000, payments: [{ status: 'success', amount: 648000 }] },
      { id: 4, status: 'unpaid', deposit_deducted: 0, total_amount: 108000, payments: [] },
      { id: 5, status: 'paid', deposit_deducted: 0, total_amount: 0, room_charges: 0, payments: [] },
      { id: 6, status: 'cancelled', deposit_deducted: 900000, total_amount: 100000, payments: [{ status: 'success', amount: 100000 }] },
      // Legacy paid status is not evidence of a receipt.
      { id: 7, status: 'paid', deposit_deducted: 0, total_amount: 100000 },
      { id: 8, status: 'unpaid', deposit_deducted: 500000, total_amount: 648000, payments: [] },
    ].map(i => ({ room_charges: 1000000, tax_amount: 48000, ...i, booking_id: i.id === 8 ? 1 : i.id, invoice_code: 'INV-' + i.id, guest_name: 'Test Guest', booking_code: 'BK-' + i.id }));
    invoices.forEach(invoice => (invoice.payments || []).forEach((payment, index) => {
      payment.payment_method = index % 2 ? 'bank_transfer' : 'cash';
    }));
    const bookings = invoices.filter(i => i.id !== 8).map(i => ({
      id: i.id, user_id: 42, booking_code: 'BK-' + i.id, guest_name: 'Test Guest', status: 'checked_in',
      total_room_amount: 1000000, deposit_amount: 500000, deposit_paid_amount: i.deposit_deducted,
      deposit_received_at: i.deposit_deducted ? '2026-11-30T00:00:00Z' : null,
      check_in_date: '2026-11-28', check_out_date: '2026-11-30', invoice: i,
      service_orders: [{ id: 999, charge_to_room: false, is_paid: true, total_amount: 999999 }],
      booking_rooms: [101, 102].map(id => ({ id, room_id: id, room: { id, room_number: String(id), status: 'occupied' } })),
    }));
    bookings.push({ ...bookings[0], id: 9, booking_code: 'BK-9', invoice: null, deposit_paid_amount: 500000, deposit_received_at: null });
    invoices.forEach(i => { i.booking = { ...bookings.find(b => b.id === i.booking_id), invoice: undefined }; });
    await context.addInitScript(() => {
      window.STAFF_API_BASE_URL = location.origin + '/api';
      window.GUEST_API_BASE_URL = location.origin + '/api';
      sessionStorage.setItem('hotel_staff_token', 'staff-test');
      sessionStorage.setItem('copyPasteHotel.guestSession', JSON.stringify({ version: 2, token: 'guest-test', expiresAt: Date.now() + 3600000, guest: { id: '42', fullName: 'Test Guest' } }));
    });
    await context.route('**/*', async route => {
      const req = route.request(), url = new URL(req.url());
      if (url.origin !== origin) return route.abort();
      if (!url.pathname.startsWith('/api/')) return route.continue();
      if (req.method() !== 'GET') {
        writes.push({ path: url.pathname, body: req.postDataJSON() });
        return route.fulfill({ status: 422, json: { message: 'Test blocks writes' } });
      }
      let data;
      const p = url.pathname;
      if (p === '/api/auth/me') data = { id: 42, name: 'Test Guest', role: req.headers().authorization === 'Bearer guest-test' ? 'guest' : 'billing' };
      else if (p === '/api/invoices') data = url.search ? [] : invoices;
      else if (/^\/api\/invoices\/\d+$/.test(p)) data = invoices.find(i => i.id === Number(p.split('/').pop()));
      else if (p === '/api/bookings') data = bookings;
      else if (/^\/api\/bookings\/\d+$/.test(p)) data = bookings.find(b => b.id === Number(p.split('/').pop()));
      else if (/\/invoice\/preview$/.test(p)) {
        const invoice = invoices.find(i => i.id === Number(p.split('/')[3]));
        data = { charges: invoice || { room_charges: 0, service_charges: 0, total_amount: 0, deposit_deducted: 0, tax_amount: 0 } };
      }
      else if (p === '/api/rooms') data = [];
      else { errors.push('Unexpected GET ' + p); return route.fulfill({ status: 500, json: {} }); }
      return route.fulfill({ json: { status: 'success', data } });
    });
    const staff = await context.newPage();
    staff.on('pageerror', e => errors.push(e.message));
    await staff.goto(origin + '/staff/billing.html');
    const money = n => new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND' }).format(n);
    // Three 500k deposits, once per booking, plus 150k partial + 648k full payments.
    await expect(staff.locator('#inv-revenue')).toHaveText(money(2298000));
    await expect(staff.locator('thead')).toContainText('PHẢI THANH TOÁN SAU CỌC');
    const labels = ['Tổng chi phí gồm thuế (trước cọc):', 'Cọc đã khấu trừ (theo hóa đơn):', 'Phải thanh toán sau cọc:', 'Đã thanh toán phần sau cọc:', 'Còn phải thu:', 'Tổng đã thu gồm cọc (theo hóa đơn):'];
    for (const i of invoices.filter(i => i.id !== 6)) {
      await staff.locator('.inv-view-btn[data-id="' + i.id + '"]').click();
      const paid = (i.payments || []).filter(p => p.status === 'success').reduce((s, p) => s + p.amount, 0);
      const amounts = [i.total_amount + i.deposit_deducted, i.deposit_deducted, i.total_amount, paid, Math.max(0, i.total_amount - paid), i.deposit_deducted + paid];
      for (let k = 0; k < labels.length; k++) await expect(staff.locator('#inv-panel-body > div').filter({ has: staff.locator('span', { hasText: labels[k] }) }).last()).toContainText(money(amounts[k]));
      if (paid > 0) {
        await expect(staff.locator('#inv-panel-body ul')).toContainText('Tiền mặt');
        assert.doesNotMatch(await staff.locator('#inv-panel-body ul').innerText(), /\bcash\b|bank_transfer/);
      }
      if (i.status === 'unpaid' || i.status === 'partially_paid') await expect(staff.locator('#inv-pay-amount')).toHaveValue(String(Math.max(0, i.total_amount - paid)));
      await staff.locator('#close-inv-panel').click();
    }
    const guest = await context.newPage();
    guest.on('pageerror', e => errors.push(e.message));
    await guest.goto(origin + '/guest/pages/invoice.html?ids=1,2,3,4,5,7,9');
    for (const i of invoices.filter(i => ![6, 8].includes(i.id))) {
      const section = guest.locator('section.guest-card').filter({ has: guest.getByRole('heading', { name: 'Hóa đơn INV-' + i.id, exact: true }) });
      await expect(section).toContainText('Tổng chi phí gồm thuế (trước cọc)');
      const paid = (i.payments || []).filter(p => p.status === 'success').reduce((s, p) => s + p.amount, 0);
      const fact = label => section.locator('dl > div').filter({ has: guest.locator('dt', { hasText: label }) }).locator('dd');
      await expect(fact('Đã thanh toán phần sau cọc')).toHaveText(money(paid));
      await expect(fact('Còn phải thu')).toHaveText(money(Math.max(0, i.total_amount - paid)));
      await expect(fact('Tổng đã thu gồm cọc (theo hóa đơn)')).toHaveText(money(i.deposit_deducted + paid));
      if (i.payments?.length) {
        await expect(section.getByRole('cell', { name: 'Tiền mặt', exact: true })).not.toHaveCount(0);
        await expect(section.getByRole('cell', { name: 'Thành công', exact: true })).toHaveCount(i.payments.filter(payment => payment.status === 'success').length);
        await expect(section.getByRole('cell', { name: 'Thất bại', exact: true })).toHaveCount(i.payments.filter(payment => payment.status === 'failed').length);
        await expect(section.getByRole('cell', { name: 'Đang xử lý', exact: true })).toHaveCount(i.payments.filter(payment => payment.status === 'pending').length);
      }
    }
    const preview = guest.locator('section.guest-card').filter({ has: guest.getByRole('heading', { name: 'Bảng kê tạm tính BK-9', exact: true }) });
    await expect(preview).toContainText('chưa có hóa đơn và chứng từ thanh toán phần sau cọc');
    await expect(preview.locator('dl > div').filter({ hasText: 'Cọc đã nhận (được xác nhận)' }).locator('dd')).toHaveText(money(0));
    assert.doesNotMatch(await guest.locator('main').innerText(), /API/);
    await expect(guest.locator('main')).toContainText('Tổng phải thanh toán sau cọc trong lượt đặt');
    await expect(guest.locator('main')).toContainText(money(2152000));
    assert.equal(writes.length, 0, 'Viewing every invoice never creates a payment');
    // A deliberate submit is intercepted; verify the existing API amount excludes the deposit.
    await staff.locator('.inv-pay-btn[data-id="2"]').click();
    await staff.locator('#confirm-pay-btn').click();
    await expect(staff.locator('#toast')).toContainText('Test blocks writes');
    assert.equal(writes.length, 1);
    assert.equal(writes[0].body.amount, 498000);
    assert.equal(writes[0].path, '/api/invoices/2/pay');
    assert.equal(writes[0].body.payment_method, 'cash', 'Translated labels keep the payment API code unchanged');
    // Checkout preview preserves a legitimate zero and never treats an unconfirmed deposit as received.
    await staff.goto(origin + '/staff/checkin.html');
    await staff.locator('.action-trigger-checkout[data-id="9"]').click();
    await expect(staff.locator('#checkout-body')).toContainText('Bảng kê xem trước');
    await expect(staff.locator('#checkout-pay-amount')).toHaveValue('0');
    await expect(staff.locator('[name="checkout_pay_method"][value="bank_transfer"]')).toHaveCount(1);
    await expect(staff.locator('#checkout-body')).not.toContainText('Chuyển khoản QR');
    await expect(staff.locator('.receipt-row').filter({ hasText: 'Cọc đã nhận (được xác nhận):' })).toContainText(money(0));
    await expect(staff.locator('.receipt-row').filter({ hasText: 'Tiền phòng:' })).toContainText(money(0));
    await staff.locator('#checkout-dialog').evaluate(dialog => dialog.close());
    await staff.locator('.action-trigger-checkout[data-id="2"]').click();
    await expect(staff.locator('#checkout-pay-amount')).toHaveValue('498000');
    await expect(staff.locator('.receipt-row').filter({ hasText: 'Đã thanh toán phần sau cọc:' })).toContainText(money(150000));
    await expect(staff.locator('.receipt-row').filter({ hasText: 'Tổng đã thu gồm cọc (được xác nhận):' })).toContainText(money(650000));
    assert.equal(writes.length, 1, 'Preview never mutates payments');
    assert.deepEqual(errors, []);
  } finally {
    await browser.close();
    await new Promise(resolve => server.close(resolve));
  }
});
