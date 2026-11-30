const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
// Reuse the project's installed browser runner; no additional dependency.
const { chromium, expect } = require('../../../backend/tests/Api/node_modules/@playwright/test');

const frontend = path.resolve(__dirname, '../..');
const origin = 'http://staff-cancel.test';

for (const initialStatus of ['pending', 'confirmed']) {
  test(`real Chromium cancellation wiring (${initialStatus}); API responses are mocked`, async () => {
    const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH });
    try {
      const context = await browser.newContext();
      let booking = {
        id: 987654, user_id: 42, booking_code: 'CANCEL-REGRESSION',
        guest_name: 'Isolated Test Guest', guest_phone: '0901234567',
        check_in_date: '2099-12-10', check_out_date: '2099-12-12',
        status: initialStatus, deposit_amount: 500000, deposit_paid_amount: 0,
        room: { id: 7, room_number: 'TEST-7', room_type: 'Standard' },
      };
      const requests = [], errors = [];
      await context.addInitScript(() => {
        window.STAFF_API_BASE_URL = location.origin + '/api';
        window.GUEST_API_BASE_URL = location.origin + '/api';
        sessionStorage.setItem('hotel_staff_token', 'isolated-staff-token');
        sessionStorage.setItem('copyPasteHotel.guestSession', JSON.stringify({
          version: 2, token: 'isolated-guest-token', expiresAt: Date.now() + 3600000,
          guest: { id: '42', fullName: 'Isolated Test Guest', email: 'guest@example.test' },
        }));
      });
      // Every request is intercepted: this test cannot contact the demo backend.
      await context.route('**/*', async route => {
        const request = route.request(), url = new URL(request.url());
        if (url.origin !== origin) return route.abort();
        if (url.pathname.startsWith('/api/')) {
          requests.push({ method: request.method(), path: url.pathname, auth: request.headers().authorization });
          let data;
          if (url.pathname === '/api/auth/me') {
            const guest = request.headers().authorization === 'Bearer isolated-guest-token';
            data = { id: guest ? 42 : 43, name: guest ? 'Isolated Test Guest' : 'Test Staff', role: guest ? 'guest' : 'receptionist' };
          } else if (url.pathname === '/api/bookings' && request.method() === 'GET') data = [booking];
          else if (url.pathname === '/api/rooms' && request.method() === 'GET') data = [];
          else if (url.pathname === '/api/bookings/987654/cancel' && request.method() === 'POST') {
            booking = { ...booking, status: 'cancelled' };
            data = { booking_id: booking.id, status: 'cancelled', refund_amount: 0 };
          } else {
            errors.push('Unexpected API request: ' + request.method() + ' ' + url.pathname);
            return route.fulfill({ status: 500, json: { message: 'Unexpected test request' } });
          }
          return route.fulfill({ json: { status: 'success', data } });
        }
        const filename = path.resolve(frontend, '.' + url.pathname);
        if (!filename.startsWith(frontend + path.sep)) return route.abort();
        try {
          const contentType = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml' }[path.extname(filename)] || 'application/octet-stream';
          return route.fulfill({ contentType, body: await fs.readFile(filename) });
        } catch { return route.fulfill({ status: 404, body: 'Not found' }); }
      });
      const staff = await context.newPage();
      staff.on('pageerror', error => errors.push(error.message));
      await staff.goto(origin + '/staff/bookings.html');
      const cancel = staff.locator('[data-action="cancel"]');
      await expect(cancel).toBeVisible();
      const duplicateIds = await staff.evaluate(() => {
        const ids = [...document.querySelectorAll('[id]')].map(node => node.id);
        return ids.filter((id, index) => ids.indexOf(id) !== index);
      });
      assert.deepEqual(duplicateIds, [], 'HTML IDs must be unique');
      const dialog = staff.locator('dialog#cancel-dialog');
      const cancelPosts = () => requests.filter(request => request.method === 'POST');

      await staff.click('#open-create-modal');
      await expect(staff.locator('#booking-dialog')).toBeVisible();
      await staff.click('#close-create-dialog');
      await expect(staff.locator('#booking-dialog')).not.toBeVisible();

      const background = await cancel.evaluate(node => getComputedStyle(node).backgroundColor);
      await cancel.hover();
      await expect.poll(() => cancel.evaluate(node => getComputedStyle(node).backgroundColor)).not.toBe(background);
      await staff.mouse.move(0, 0);
      await staff.keyboard.press('Tab');
      await cancel.focus();
      await expect(cancel).toBeFocused();
      await expect.poll(() => cancel.evaluate(node => getComputedStyle(node).outlineStyle)).toBe('solid');
      await expect.poll(() => cancel.evaluate(node => getComputedStyle(node).outlineOffset)).toBe('3px');

      await cancel.press('Enter');
      await expect(dialog).toBeVisible();
      assert.equal(await dialog.evaluate(node => node instanceof HTMLDialogElement && node.open && node.matches(':modal')), true);
      await expect(dialog).toContainText('CANCEL-REGRESSION');
      await staff.click('#cancel-abort-btn');
      await expect(dialog).not.toBeVisible();
      await cancel.click();
      await staff.click('#close-cancel-dialog');
      await expect(dialog).not.toBeVisible();
      await cancel.click();
      await staff.keyboard.press('Escape');
      await expect(dialog).not.toBeVisible();
      assert.equal(cancelPosts().length, 0, 'Opening/dismissing must not cancel a booking');

      const guest = await context.newPage();
      guest.on('pageerror', error => errors.push(error.message));
      await guest.goto(origin + '/guest/pages/my-bookings.html');
      await expect(guest.locator('main')).toContainText(initialStatus === 'pending' ? 'Chờ xác nhận' : 'Đã xác nhận');
      const readsBeforeCancel = requests.filter(request => request.path === '/api/bookings').length;
      await cancel.click();
      await staff.click('#cancel-confirm-btn');
      await expect(dialog).not.toBeVisible();
      await expect(staff.locator('#bookings-table-body')).toContainText('Đã hủy');
      await expect(cancel).toHaveCount(0);
      await expect(staff.locator('#summary-cancelled')).toHaveText('1');
      assert.deepEqual(cancelPosts(), [{ method: 'POST', path: '/api/bookings/987654/cancel', auth: 'Bearer isolated-staff-token' }]);
      assert.ok(requests.filter(request => request.path === '/api/bookings').length > readsBeforeCancel, 'Staff must refetch after cancellation');
      await guest.reload();
      await guest.selectOption('#booking-filter', 'cancelled');
      await expect(guest.locator('main')).toContainText('CANCEL-REGRESSION');
      await expect(guest.locator('main')).toContainText('Đã hủy');
      assert.deepEqual(errors, []);
      console.log(`Chromium ${browser.version()}: unique IDs, native modal, close/abort/Escape, hover/focus, POST, Staff refresh, Guest reload verified (${initialStatus}; mocked API).`);
    } finally { await browser.close(); }
  });
}
