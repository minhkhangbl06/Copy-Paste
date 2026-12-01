const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');

const STAFF_JS_DIR = path.join(__dirname, '../js');

function createStorage(initial = {}) {
  const store = new Map(Object.entries(initial));
  return {
    getItem: (k) => (store.has(k) ? store.get(k) : null),
    setItem: (k, v) => store.set(k, String(v)),
    removeItem: (k) => store.delete(k),
    clear: () => store.clear(),
  };
}

function makeElement(tagName = 'div', id = '') {
  const listeners = new Map();
  const children = [];
  const el = {
    tagName: String(tagName).toUpperCase(),
    id,
    hidden: false,
    disabled: false,
    value: '',
    textContent: '',
    innerHTML: '',
    className: '',
    style: {},
    dataset: {},
    attributes: new Map(),
    classList: {
      _set: new Set(),
      add(...cls) { cls.forEach((c) => this._set.add(c)); },
      remove(...cls) { cls.forEach((c) => this._set.delete(c)); },
      toggle(c, force) {
        if (force === undefined) {
          if (this._set.has(c)) this._set.delete(c); else this._set.add(c);
        } else if (force) this._set.add(c); else this._set.delete(c);
      },
      contains(c) { return this._set.has(c); },
    },
    setAttribute(k, v) { this.attributes.set(k, String(v)); },
    getAttribute(k) { return this.attributes.get(k) ?? null; },
    addEventListener(type, fn) {
      if (!listeners.has(type)) listeners.set(type, []);
      listeners.get(type).push(fn);
    },
    async dispatch(type, event = {}) {
      const list = listeners.get(type) || [];
      for (const fn of list) {
        await fn(Object.assign({ target: el, preventDefault() {} }, event));
      }
    },
    append(...nodes) { children.push(...nodes); },
    appendChild(node) { children.push(node); return node; },
    replaceChildren(...nodes) { children.length = 0; children.push(...nodes); },
    querySelectorAll() { return []; },
    querySelector() { return null; },
    closest() { return null; },
    showModal() {},
    close() {},
    reset() {},
  };
  return el;
}

function setupStaffEnv({ role = 'billing', page = 'billing.html', fetchHandler }) {
  const requests = [];
  const localStorage = createStorage();
  const sessionStorage = createStorage({ hotel_staff_token: 'tok-staff' });
  const domListeners = [];
  const elements = new Map();

  function getEl(id, tag = 'div') {
    if (!elements.has(id)) elements.set(id, makeElement(tag, id));
    return elements.get(id);
  }

  const document = {
    documentElement: { style: { visibility: '' } },
    body: {
      classList: makeElement().classList,
      replaceChildren() {},
    },
    createElement: (tag) => makeElement(tag),
    getElementById: (id) => getEl(id),
    querySelector: () => null,
    querySelectorAll: () => [],
    addEventListener(type, fn) {
      if (type === 'DOMContentLoaded') domListeners.push(fn);
    },
  };

  const context = {
    URL,
    URLSearchParams,
    AbortController,
    AbortSignal: { timeout: () => undefined },
    CustomEvent: class CustomEvent { constructor(type, init) { this.type = type; this.detail = init?.detail; } },
    Intl,
    Date,
    Math,
    FormData,
    URL,
    crypto: { randomUUID: () => '11111111-2222-4333-8444-555555555555' },
    setTimeout,
    clearTimeout,
    localStorage,
    sessionStorage,
    document,
    location: {
      pathname: '/staff/' + page,
      replace(target) { context._redirectedTo = target; },
    },
    alert() {},
    confirm: () => true,
    addEventListener() {},
    dispatchEvent() {},
    fetch: async (url, options = {}) => {
      const route = String(url).replace('http://127.0.0.1:8000/api', '');
      const method = (options.method || 'GET').toUpperCase();
      const isForm = typeof FormData !== 'undefined' && options.body instanceof FormData;
      const body = options.body ? (isForm ? options.body : JSON.parse(options.body)) : null;
      if (route === '/auth/me') {
        return {
          ok: true,
          status: 200,
          json: async () => ({ status: 'success', data: { id: 9, name: 'Test Staff', role } }),
        };
      }
      requests.push({ route, method, body, headers: options.headers || {} });
      const res = await fetchHandler(route, method, body);
      const status = res?.status || 200;
      return {
        ok: status >= 200 && status < 300,
        status,
        headers: { get: (name) => (String(name).toLowerCase() === 'content-type' ? 'application/json' : null) },
        json: async () => res?.payload ?? { status: 'success', data: res?.data ?? res },
      };
    },
  };
  context.window = context;
  context.self = context;
  vm.createContext(context);
  vm.runInContext(readFileSync(path.join(STAFF_JS_DIR, 'api.js'), 'utf8'), context);

  return {
    context,
    requests,
    getEl,
    async runPage(scriptName) {
      vm.runInContext(readFileSync(path.join(STAFF_JS_DIR, scriptName), 'utf8'), context);
      for (const fn of domListeners) {
        await fn();
      }
      await context.staffSessionReady;
      await new Promise((r) => setTimeout(r, 15));
    },
  };
}

test('billing role reads /bookings, previews via /bookings/{id}/invoice/preview, and checks out via invoice pay + close', async () => {
  const bookingState = {
    id: 15,
    invoice: {
      id: 88,
      status: 'unpaid',
      closed_at: null,
      other_surcharges: '100000.00',
      total_amount: '648000.00',
      payments: [],
    },
  };

  const env = setupStaffEnv({
    role: 'billing',
    page: 'checkin.html',
    fetchHandler: (route, method, body) => {
      if (route === '/bookings') return { data: [] };
      if (route === '/bookings/15') return { data: bookingState };
      if (route.startsWith('/bookings/15/invoice/preview')) {
        const surcharge = route.includes('other_surcharges=100000') ? 100000 : 0;
        return {
          data: {
            charges: {
              room_charges: 1000000,
              service_charges: 0,
              late_checkout_fee: 0,
              other_surcharges: surcharge,
              deposit_deducted: 500000,
              tax_amount: surcharge > 0 ? 48000 : 40000,
              total_amount: surcharge > 0 ? 648000 : 540000,
            },
          },
        };
      }
      if (route === '/staff/bookings/15/checkout' && method === 'POST') {
        bookingState.invoice.other_surcharges = Number(body.other_surcharges ?? bookingState.invoice.other_surcharges ?? 0).toFixed(2);
        bookingState.invoice.status = 'paid';
        bookingState.invoice.closed_at = '2026-11-12T10:00:00Z';
        bookingState.invoice.payments.push({ status: 'success', amount: String(body.amount) });
        return { data: bookingState.invoice };
      }
      throw new Error('Unexpected request: ' + method + ' ' + route);
    },
  });

  await env.context.staffSessionReady;
  await env.context.StaffAPI.getBookings();
  const previewRes = await env.context.StaffAPI.getInvoicePreview(15);
  assert.equal(previewRes.data.other_surcharges, 100000);
  assert.equal(previewRes.data.remaining, 648000);

  await env.context.StaffAPI.checkOutBooking(15, previewRes.data, 'cash', 'TX-BILL-CHK-1', {
    other_surcharges: 100000,
    finalize: true,
  });

  assert.deepEqual(
    env.requests.map((r) => `${r.method} ${r.route}`),
    [
      'GET /bookings',
      'GET /bookings/15',
      'GET /bookings/15/invoice/preview?other_surcharges=100000.00',
      'POST /staff/bookings/15/checkout',
    ]
  );
  assert.equal(env.requests[3].body.other_surcharges, 100000);
  assert.equal(env.requests[3].body.amount, 648000);
  assert.equal(env.requests[3].body.transaction_code, 'TX-BILL-CHK-1');
});

test('billing checkout uses single atomic endpoint on finalize even for partially_paid or paid unclosed invoices', async () => {
  let serviceAdded = false;
  let lateFeeAdded = false;
  const bookingState = {
    id: 16,
    invoice: {
      id: 89,
      status: 'partially_paid',
      closed_at: null,
      other_surcharges: '0.00',
      total_amount: '540000.00',
      payments: [{ status: 'success', amount: '100000.00' }],
    },
  };

  const env = setupStaffEnv({
    role: 'billing',
    page: 'checkin.html',
    fetchHandler: (route, method, body) => {
      if (route === '/bookings/16') return { data: bookingState };
      if (route.startsWith('/bookings/16/invoice/preview')) {
        const svc = serviceAdded ? 100000 : 0;
        const late = lateFeeAdded ? 250000 : 0;
        const base = 500000 + svc + late;
        const tax = Math.round(base * 0.08);
        return {
          data: {
            charges: {
              room_charges: 1000000,
              service_charges: svc,
              late_checkout_fee: late,
              other_surcharges: 0,
              deposit_deducted: 500000,
              tax_amount: tax,
              total_amount: base + tax,
            },
          },
        };
      }
      if (route === '/staff/bookings/16/checkout' && method === 'POST') {
        const svc = serviceAdded ? 100000 : 0;
        const late = lateFeeAdded ? 250000 : 0;
        const total = Math.round((500000 + svc + late) * 1.08);
        bookingState.invoice.total_amount = total.toFixed(2);
        bookingState.invoice.payments.push({ status: 'success', amount: String(body.amount) });
        bookingState.invoice.status = 'paid';
        bookingState.invoice.closed_at = '2026-11-12T10:00:00Z';
        return { data: bookingState.invoice };
      }
      throw new Error('Unexpected request: ' + method + ' ' + route);
    },
  });

  await env.context.staffSessionReady;

  // 1. Hóa đơn 540k đã thu 100k, phát sinh thêm dịch vụ 100k -> tổng mới 648k, còn lại 548k
  serviceAdded = true;
  const preview1 = await env.context.StaffAPI.getInvoicePreview(16);
  assert.equal(preview1.data.remaining, 548000);
  await env.context.StaffAPI.checkOutBooking(16, preview1.data, 'bank_transfer', 'TX-BILL-PART-2', { finalize: true });

  assert.deepEqual(
    env.requests.map((r) => `${r.method} ${r.route}`),
    [
      'GET /bookings/16',
      'GET /bookings/16/invoice/preview?other_surcharges=0.00',
      'POST /staff/bookings/16/checkout',
    ]
  );
  assert.equal(env.requests[2].body.amount, 548000);

  // 2. Hóa đơn đã thu 648k (status='paid') nhưng chưa đóng, phát sinh thêm phụ thu trả muộn 250k (+VAT = 270k) -> thu nốt và đóng trong 1 request
  env.requests.length = 0;
  bookingState.invoice.closed_at = null;
  lateFeeAdded = true;
  const preview2 = await env.context.StaffAPI.getInvoicePreview(16);
  assert.equal(preview2.data.remaining, 270000);
  await env.context.StaffAPI.checkOutBooking(16, preview2.data, 'cash', 'TX-BILL-LATE-3', { finalize: true });

  assert.deepEqual(
    env.requests.map((r) => `${r.method} ${r.route}`),
    [
      'GET /bookings/16',
      'GET /bookings/16/invoice/preview?other_surcharges=0.00',
      'POST /staff/bookings/16/checkout',
    ]
  );
  assert.equal(env.requests[2].body.amount, 270000);
});

test('billing page renders "Đóng hóa đơn" for paid unclosed invoices when role is billing, and hides it for receptionist', async () => {
  const paidInvoice = {
    id: 42,
    invoice_code: 'INV-42',
    booking_code: 'BK-42',
    guest_name: 'Nguyen Thu Ngan',
    total_amount: '1000000.00',
    room_charges: '1000000.00',
    service_charges: '0.00',
    late_checkout_fee: '0.00',
    deposit_deducted: '0.00',
    status: 'paid',
    closed_at: null,
    issued_at: '2026-11-10',
    payments: [{ status: 'success', amount: '1000000.00' }],
  };

  const billingEnv = setupStaffEnv({
    role: 'billing',
    page: 'billing.html',
    fetchHandler: (route, method) => {
      if (route === '/invoices' && method === 'GET') return { data: [paidInvoice] };
      if (route === '/invoices/42/close' && method === 'POST') {
        paidInvoice.closed_at = '2026-11-10T11:00:00Z';
        return { data: paidInvoice };
      }
      throw new Error('Unexpected request: ' + method + ' ' + route);
    },
  });

  billingEnv.getEl('inv-filter-status', 'select').value = 'all';
  const tableBody = billingEnv.getEl('inv-table-body', 'tbody');
  let capturedCloseBtn = null;
  tableBody.querySelectorAll = (selector) => {
    if (selector === '.inv-close-btn') {
      capturedCloseBtn = makeElement('button');
      capturedCloseBtn.setAttribute('data-id', '42');
      return [capturedCloseBtn];
    }
    return [];
  };

  await billingEnv.runPage('billing.js');

  assert.match(tableBody.innerHTML, /inv-close-btn/);
  assert.match(tableBody.innerHTML, /Đóng hóa đơn/);
  assert.ok(capturedCloseBtn);

  await capturedCloseBtn.dispatch('click');
  await new Promise((r) => setTimeout(r, 10));

  assert.ok(billingEnv.requests.some((r) => r.method === 'POST' && r.route === '/invoices/42/close'));

  // Receptionist should NOT see close invoice button (close route denies receptionist)
  const recepEnv = setupStaffEnv({
    role: 'receptionist',
    page: 'billing.html',
    fetchHandler: (route) => {
      if (route === '/invoices') return { data: [Object.assign({}, paidInvoice, { closed_at: null })] };
      throw new Error('Unexpected route: ' + route);
    },
  });
  recepEnv.getEl('inv-filter-status', 'select').value = 'all';
  const recepTable = recepEnv.getEl('inv-table-body', 'tbody');
  await recepEnv.runPage('billing.js');
  assert.doesNotMatch(recepTable.innerHTML, /inv-close-btn/);
});

test('reports page skips /service-orders and hides service KPI card for billing role', async () => {
  const env = setupStaffEnv({
    role: 'billing',
    page: 'reports.html',
    fetchHandler: (route) => {
      if (route === '/rooms') return { data: [{ id: 1, status: 'occupied' }, { id: 2, status: 'available' }] };
      if (route === '/bookings') return { data: [{ id: 1, status: 'checked_in' }] };
      if (route === '/staff/reports/completed-stay-receipts') return { data: { scope: 'all_time', complete: true, verified_total: '500000.00', verified_bookings_count: 1, reconciliation_bookings_count: 0, breakdown: { deposit: '100000.00', invoice_payments: '350000.00', separate_service_payments: '50000.00' } } };
      if (route === '/service-orders') return { status: 403, payload: { message: 'Forbidden' } };
      throw new Error('Unexpected route: ' + route);
    },
  });

  const svcCard = makeElement('article');
  const kpiServices = env.getEl('kpi-services');
  kpiServices.closest = () => svcCard;

  await env.runPage('reports.js');

  assert.equal(env.requests.some((r) => r.route === '/service-orders'), false);
  assert.ok(env.requests.some((r) => r.route === '/bookings'));
  assert.equal(svcCard.hidden, true);
  assert.equal(env.getEl('report-error').hidden, true);
});

test('checkin page hides check-in and add-service buttons for billing while keeping checkout button', async () => {
  const env = setupStaffEnv({
    role: 'billing',
    page: 'checkin.html',
    fetchHandler: (route) => {
      if (route === '/rooms') return { data: [{ id: 1, room_number: '101', status: 'occupied' }] };
      if (route === '/bookings') {
        return {
          data: [
            { id: 1, booking_code: 'BK-CONF', guest_name: 'Khach 1', room_id: 1, status: 'confirmed', check_in_date: '2026-11-10', check_out_date: '2026-11-12' },
            { id: 2, booking_code: 'BK-STAY', guest_name: 'Khach 2', room_id: 1, status: 'checked_in', check_in_date: '2026-11-10', check_out_date: '2026-11-12' },
          ],
        };
      }
      throw new Error('Unexpected route: ' + route);
    },
  });

  await env.runPage('checkin.js');

  const html = env.getEl('checkin-table-body', 'tbody').innerHTML;
  assert.doesNotMatch(html, /action-trigger-checkin/);
  assert.doesNotMatch(html, /action-trigger-service/);
  assert.match(html, /action-trigger-checkout/);
});

test('staff helpers format VN calendar dates without UTC off-by-one shift and extract roomTypeName', () => {
  const env = setupStaffEnv({ role: 'billing', page: 'billing.html', fetchHandler: () => ({ data: [] }) });
  assert.equal(env.context.StaffAPI.formatDateVN('2026-11-27'), '27/11/2026');
  assert.equal(env.context.StaffAPI.formatDateVN('2026-11-26T17:00:00.000000Z'), '27/11/2026');
  assert.equal(env.context.StaffAPI.roomTypeName({ room_type: { name: 'Standard Single' } }), 'Standard Single');
  assert.equal(env.context.StaffAPI.roomTypeName({ room_type: 'Deluxe' }), 'Deluxe');
});

test('billing checkout can save surcharge and partial payment without closing, and billing panel displays VAT, surcharge, and partial input', async () => {
  const inv = {
    id: 95,
    invoice_code: 'INV-95',
    booking_id: 21,
    booking_code: 'BK-21',
    guest_name: 'Khach UI Full',
    room_charges: '2200000.00',
    service_charges: '75000.00',
    late_checkout_fee: '0.00',
    other_surcharges: '100000.00',
    deposit_deducted: '1350000.00',
    tax_amount: '154400.00',
    total_amount: '2084400.00',
    status: 'partially_paid',
    closed_at: null,
    issued_at: '2026-11-27',
    payments: [{ status: 'success', amount: '500000.00', payment_method: 'cash', transaction_code: 'TX-FIRST-500' }],
  };

  const billingEnv = setupStaffEnv({
    role: 'billing',
    page: 'billing.html',
    fetchHandler: (route, method, body) => {
      if (route === '/invoices' && method === 'GET') return { data: [inv] };
      if (route === '/invoices/95/pay' && method === 'POST') {
        inv.status = 'paid';
        inv.payments.push({ status: 'success', amount: String(body.amount), payment_method: body.payment_method });
        return { data: { invoice: inv } };
      }
      throw new Error('Unexpected: ' + method + ' ' + route);
    },
  });

  billingEnv.getEl('inv-filter-status', 'select').value = 'all';
  const tableBody = billingEnv.getEl('inv-table-body', 'tbody');
  let viewBtn = null;
  tableBody.querySelectorAll = (sel) => {
    if (sel === '.inv-view-btn') {
      viewBtn = makeElement('button');
      viewBtn.setAttribute('data-id', '95');
      return [viewBtn];
    }
    return [];
  };

  await billingEnv.runPage('billing.js');
  assert.ok(viewBtn);
  await viewBtn.dispatch('click');

  const panelBodyHtml = billingEnv.getEl('inv-panel-body').innerHTML;
  const panelActionsHtml = billingEnv.getEl('inv-panel-actions').innerHTML;
  assert.match(panelBodyHtml, /Phụ thu khác:/);
  assert.match(panelBodyHtml, /Thuế VAT \(8%\):/);
  assert.match(panelBodyHtml, /TX-FIRST-500/);
  assert.match(panelActionsHtml, /id="inv-pay-amount"/);
  assert.match(panelActionsHtml, /id="refresh-invoice-btn"/);
  assert.match(panelActionsHtml, /id="update-surcharge-btn"/);

  // Also test checkOutBooking partial mode (other_surcharges + partial pay_amount without closing)
  const checkoutEnv = setupStaffEnv({
    role: 'billing',
    page: 'checkin.html',
    fetchHandler: (route, method, body) => {
      if (route === '/bookings/22') {
        return { data: { id: 22, invoice: null } };
      }
      if (route === '/bookings/22/invoice' && method === 'POST') {
        return { data: { id: 96, total_amount: '2084400.00', status: 'unpaid', payments: [] } };
      }
      if (route === '/invoices/96/pay' && method === 'POST') {
        return { data: { invoice: { id: 96, status: 'partially_paid', payments: [{ status: 'success', amount: String(body.amount) }] } } };
      }
      throw new Error('Unexpected: ' + method + ' ' + route);
    },
  });
  await checkoutEnv.context.staffSessionReady;
  const partialRes = await checkoutEnv.context.StaffAPI.checkOutBooking(
    22,
    { remaining: 2084400 },
    'cash',
    'TX-PART-UI',
    { other_surcharges: 100000, pay_amount: 500000, finalize: false }
  );
  assert.equal(partialRes.partial, true);
  assert.deepEqual(
    checkoutEnv.requests.map((r) => `${r.method} ${r.route}`),
    ['GET /bookings/22', 'POST /bookings/22/invoice', 'POST /invoices/96/pay']
  );
  assert.equal(checkoutEnv.requests[1].body.other_surcharges, 100000);
  assert.equal(checkoutEnv.requests[2].body.amount, 500000);
});

test('staff UI removes mock mode, clears stale mock storage, and surfaces real API errors without fallback', async () => {
  const staffRoot = path.join(__dirname, '..');
  const staffPages = ['index.html', 'bookings.html', 'checkin.html', 'housekeeping.html', 'services.html', 'billing.html', 'reports.html'];

  for (const page of staffPages) {
    const html = readFileSync(path.join(staffRoot, page), 'utf8');
    assert.doesNotMatch(html, /mode-badge|mode-toggle-btn|mode-notice-banner|enable-mock-btn|switch-to-api-btn|KẾT NỐI API BACKEND|DỮ LIỆU MÔ PHỎNG/, `${page} still has mock/mode UI`);
  }

  const env = setupStaffEnv({
    role: 'billing',
    page: 'billing.html',
    fetchHandler: (route) => {
      if (route === '/invoices') {
        return { status: 500, payload: { message: 'Database unavailable' } };
      }
      throw new Error('Unexpected route: ' + route);
    },
  });

  // Legacy browser flag must be cleared and never trigger fake data
  env.context.localStorage.setItem('hotel_staff_mock_mode', 'true');
  assert.equal(env.context.StaffAPI.isMockMode, undefined);
  assert.equal(env.context.StaffAPI.setMockMode, undefined);
  assert.equal(env.context.StaffAPI.toggleMockMode, undefined);
  assert.equal(env.context.StaffAPI.getModeInfo, undefined);

  await env.runPage('billing.js');

  assert.equal(env.getEl('inv-error').hidden, false);
  assert.match(env.getEl('inv-error-msg').textContent, /Database unavailable/);
  assert.equal(env.getEl('inv-table-body', 'tbody').innerHTML, '');
});

test('dashboard hides hero image uploader for non-admin and enables FormData upload and reset for admin', async () => {
  const receptionistEnv = setupStaffEnv({
    role: 'receptionist',
    page: 'index.html',
    fetchHandler: (route) => {
      if (route === '/rooms') return { data: [] };
      if (route === '/bookings') return { data: [] };
      throw new Error('Unexpected route for receptionist: ' + route);
    },
  });
  receptionistEnv.getEl('hero-setting-panel').hidden = true;
  await receptionistEnv.runPage('main.js');
  await new Promise((r) => setTimeout(r, 20));
  assert.equal(receptionistEnv.getEl('hero-setting-panel').hidden, true);
  assert.equal(receptionistEnv.requests.some((r) => r.route.startsWith('/settings/')), false);

  const adminEnv = setupStaffEnv({
    role: 'admin',
    page: 'index.html',
    fetchHandler: (route, method) => {
      if (route === '/rooms') return { data: [] };
      if (route === '/bookings') return { data: [] };
      if (route === '/settings/hero-image' && method === 'GET') {
        return { data: { image_url: null, alt_text: 'Không gian nghỉ ngơi tại Copy Paste Hotel', is_custom: false } };
      }
      if (route === '/settings/hero-image' && method === 'POST') {
        return {
          message: 'Đã cập nhật ảnh giới thiệu trang chủ.',
          data: { image_url: 'http://127.0.0.1:8000/api/settings/hero-image/file?v=99', alt_text: 'Ảnh sảnh mới', is_custom: true },
        };
      }
      if (route === '/settings/hero-image' && method === 'DELETE') {
        return {
          message: 'Đã khôi phục ảnh mặc định cho trang chủ.',
          data: { image_url: null, alt_text: 'Không gian nghỉ ngơi tại Copy Paste Hotel', is_custom: false },
        };
      }
      throw new Error('Unexpected route: ' + method + ' ' + route);
    },
  });
  adminEnv.getEl('hero-setting-panel').hidden = true;
  await adminEnv.runPage('main.js');
  await new Promise((r) => setTimeout(r, 20));

  assert.equal(adminEnv.getEl('hero-setting-panel').hidden, false);
  assert.equal(adminEnv.getEl('hero-setting-reset').disabled, true);

  adminEnv.getEl('hero-image-alt').value = 'Ảnh sảnh mới';
  await adminEnv.getEl('hero-setting-form').dispatch('submit');
  const postReq = adminEnv.requests.find((r) => r.route === '/settings/hero-image' && r.method === 'POST');
  assert.ok(postReq);
  assert.equal(postReq.body instanceof FormData, true);
  assert.equal(postReq.headers['Content-Type'], undefined);
  assert.equal(adminEnv.getEl('hero-setting-preview-img').src, 'http://127.0.0.1:8000/api/settings/hero-image/file?v=99');
  assert.equal(adminEnv.getEl('hero-setting-reset').disabled, false);

  await adminEnv.getEl('hero-setting-reset').dispatch('click');
  const delReq = adminEnv.requests.find((r) => r.route === '/settings/hero-image' && r.method === 'DELETE');
  assert.ok(delReq);
  assert.equal(adminEnv.getEl('hero-setting-preview-img').src, '../guest/assets/images/khach-san-da-lat.jpg');
});

test('admin room type panel stays hidden for non-admin and supports update plus image upload for admin', async () => {
  const staffEnv = setupStaffEnv({
    role: 'receptionist',
    page: 'index.html',
    fetchHandler: () => { throw new Error('Non-admin should not fetch /room-types'); },
  });
  staffEnv.getEl('room-type-admin-panel').hidden = true;
  await staffEnv.runPage('admin-room-types.js');
  await new Promise((r) => setTimeout(r, 20));
  assert.equal(staffEnv.getEl('room-type-admin-panel').hidden, true);

  const sampleType = {
    id: 3,
    name: 'Deluxe Double',
    base_price: '850000.00',
    max_guests: 2,
    bed_count: 1,
    bed_type: 'King',
    area_sqm: '35.00',
    amenities: ['wifi', 'ac'],
    description: 'Mô tả cũ',
    images: [],
  };

  const adminEnv = setupStaffEnv({
    role: 'admin',
    page: 'index.html',
    fetchHandler: (route, method, body) => {
      if (route === '/room-types' && method === 'GET') return { data: [sampleType] };
      if (route === '/room-types/3' && method === 'PATCH') {
        return { data: Object.assign({}, sampleType, body) };
      }
      if (route === '/room-types/3/images' && method === 'POST') {
        return {
          data: Object.assign({}, sampleType, {
            images: [{ id: 10, url: 'http://127.0.0.1:8000/api/room-types/3/images/10/file', is_primary: true, alt_text: 'Deluxe' }],
          }),
        };
      }
      throw new Error('Unexpected route: ' + method + ' ' + route);
    },
  });
  adminEnv.getEl('room-type-admin-panel').hidden = true;
  await adminEnv.runPage('admin-room-types.js');
  await new Promise((r) => setTimeout(r, 20));

  assert.equal(adminEnv.getEl('room-type-admin-panel').hidden, false);
  assert.equal(adminEnv.getEl('rt-name').value, 'Deluxe Double');
  assert.equal(adminEnv.getEl('rt-images-count').textContent, 'Ảnh hạng phòng (0/5)');

  adminEnv.getEl('rt-description').value = 'Mô tả mới cho Deluxe';
  await adminEnv.getEl('room-type-form').dispatch('submit');
  const patchReq = adminEnv.requests.find((r) => r.route === '/room-types/3' && r.method === 'PATCH');
  assert.ok(patchReq);
  assert.equal(patchReq.body.description, 'Mô tả mới cho Deluxe');

  adminEnv.getEl('rt-image-files').files = [{ name: 'room.png', size: 1024 }];
  await adminEnv.getEl('rt-upload-form').dispatch('submit');
  const uploadReq = adminEnv.requests.find((r) => r.route === '/room-types/3/images' && r.method === 'POST');
  assert.ok(uploadReq);
  assert.equal(uploadReq.body instanceof FormData, true);
  assert.equal(uploadReq.headers['Content-Type'], undefined);
  assert.equal(adminEnv.getEl('rt-images-count').textContent, 'Ảnh hạng phòng (1/5)');

  const reportsHtml = readFileSync(path.join(__dirname, '../reports.html'), 'utf8');
  assert.doesNotMatch(reportsHtml, /range-tab-btn|7 ngày qua|Tháng này/);
  assert.match(reportsHtml, /Toàn bộ dữ liệu hệ thống/);
});

test('calculateBR06Refund uses confirmed deposit_paid_amount and hotel +07:00 timezone', async () => {
  const env = setupStaffEnv({ role: 'receptionist', page: 'bookings.html', fetchHandler: () => ({ data: [] }) });
  await env.context.staffSessionReady;

  const unconfirmed = env.context.StaffAPI.calculateBR06Refund({
    check_in_date: '2099-12-10',
    deposit_amount: 1000000,
    deposit_paid_amount: 0,
    deposit_received_at: null,
  });
  assert.equal(unconfirmed.depositAmount, 0);
  assert.equal(unconfirmed.refundAmount, 0);

  const partial = env.context.StaffAPI.calculateBR06Refund({
    check_in_date: '2099-12-10',
    deposit_amount: 1000000,
    deposit_paid_amount: 400000,
    deposit_received_at: '2099-12-01T08:00:00Z',
  });
  assert.equal(partial.refundRate, 1);
  assert.equal(partial.depositAmount, 400000);
  assert.equal(partial.refundAmount, 400000);
});

test('billing role preserves blocking_service_orders in getInvoicePreview and renders them in checkin modal', async () => {
  const booking = {
    id: 22,
    booking_code: 'BK-BLOCK-22',
    guest_name: 'Khach Thu Ngan',
    room_id: 1,
    status: 'checked_in',
    check_in_date: '2026-11-10',
    check_out_date: '2026-11-12',
    invoice: null,
  };

  const env = setupStaffEnv({
    role: 'billing',
    page: 'checkin.html',
    fetchHandler: (route) => {
      if (route === '/rooms') return { data: [{ id: 1, room_number: '101', status: 'occupied' }] };
      if (route === '/bookings') return { data: [booking] };
      if (route === '/bookings/22') return { data: booking };
      if (route.startsWith('/bookings/22/invoice/preview')) {
        return {
          data: {
            charges: {
              room_charges: 1000000,
              service_charges: 100000,
              late_checkout_fee: 0,
              other_surcharges: 0,
              deposit_deducted: 0,
              tax_amount: 88000,
              total_amount: 1188000,
            },
            blocking_service_orders: [
              {
                id: 99,
                order_code: 'SO-BLOCK-01',
                status: 'pending',
                charge_to_room: true,
                is_paid: false,
                total_amount: 100000,
                unfinished: true,
                unpaid_separate: false,
                reason: 'chưa hoàn tất phục vụ (pending)',
              },
            ],
          },
        };
      }
      throw new Error('Unexpected route: ' + route);
    },
  });

  const checkoutBtn = makeElement('button');
  checkoutBtn.dataset = { id: '22' };
  checkoutBtn.setAttribute('data-id', '22');
  const tableBody = env.getEl('checkin-table-body', 'tbody');
  tableBody.querySelectorAll = (sel) => (sel === '.action-trigger-checkout' ? [checkoutBtn] : []);

  await env.runPage('checkin.js');

  const previewRes = await env.context.StaffAPI.getInvoicePreview(22);
  assert.equal(previewRes.data.blocking_service_orders.length, 1);
  assert.equal(previewRes.data.blocking_service_orders[0].order_code, 'SO-BLOCK-01');

  await checkoutBtn.dispatch('click');
  await new Promise((r) => setTimeout(r, 20));

  const modalHtml = env.getEl('checkout-body').innerHTML;
  assert.match(modalHtml, /SO-BLOCK-01/);
  assert.match(modalHtml, /chưa hoàn tất phục vụ \(pending\)/);
});

test('hotelDateKey uses Asia/Ho_Chi_Minh date right after midnight in Vietnam (UTC previous day)', async () => {
  const env = setupStaffEnv({ role: 'receptionist', page: 'bookings.html', fetchHandler: () => ({ data: [] }) });
  await env.context.staffSessionReady;

  // 2026-11-29 00:30:00 +07:00 == 2026-11-28T17:30:00.000Z (UTC vẫn là ngày 28/11)
  const vnAfterMidnight = new Date('2026-11-28T17:30:00.000Z');
  assert.equal(env.context.StaffAPI.hotelDateKey(0, vnAfterMidnight), '2026-11-29');
  assert.equal(env.context.StaffAPI.hotelDateKey(1, vnAfterMidnight), '2026-11-30');
});

test('housekeeping UI renders action buttons strictly according to account role', async () => {
  const rooms = [
    { id: 1, room_number: '101', room_type: 'Standard', status: 'dirty', price_per_night: 500000 },
    { id: 2, room_number: '102', room_type: 'Deluxe', status: 'available', price_per_night: 800000 },
  ];
  const tasks = [
    { id: 10, room_id: 1, status: 'pending', events: [] },
  ];

  // 1. Receptionist: chỉ xem tiến độ, không có nút cập nhật trạng thái hay công việc
  const recEnv = setupStaffEnv({
    role: 'receptionist',
    page: 'housekeeping.html',
    fetchHandler: (route) => (route === '/rooms' ? { data: rooms } : { data: tasks }),
  });
  recEnv.getEl('hk-filter-status', 'select').value = 'all';
  await recEnv.runPage('housekeeping.js');
  const recHtml = recEnv.getEl('room-board-grid').innerHTML;
  assert.doesNotMatch(recHtml, /hk-status-action/);
  assert.doesNotMatch(recHtml, /hk-task-action/);

  // 2. Housekeeping: có nút dọn phòng / task, không có nút Báo bảo trì
  const hkEnv = setupStaffEnv({
    role: 'housekeeping',
    page: 'housekeeping.html',
    fetchHandler: (route) => (route === '/rooms' ? { data: rooms } : { data: tasks }),
  });
  hkEnv.getEl('hk-filter-status', 'select').value = 'all';
  await hkEnv.runPage('housekeeping.js');
  const hkHtml = hkEnv.getEl('room-board-grid').innerHTML;
  assert.match(hkHtml, /hk-task-action/);
  assert.match(hkHtml, /hk-status-action/);
  assert.doesNotMatch(hkHtml, /data-to="maintenance"/);

  // 3. Admin: có thêm nút Báo bảo trì
  const adminEnv = setupStaffEnv({
    role: 'admin',
    page: 'housekeeping.html',
    fetchHandler: (route) => (route === '/rooms' ? { data: rooms } : { data: tasks }),
  });
  adminEnv.getEl('hk-filter-status', 'select').value = 'all';
  await adminEnv.runPage('housekeeping.js');
  const adminHtml = adminEnv.getEl('room-board-grid').innerHTML;
  assert.match(adminHtml, /data-to="maintenance"/);
});

test('StaffAPI uses centralized STAFF_API_BASE_URL when configured', async () => {
  const calledUrls = [];
  const context = {
    URL,
    URLSearchParams,
    AbortController,
    AbortSignal: { timeout: () => undefined },
    Intl,
    Date,
    Math,
    setTimeout,
    clearTimeout,
    crypto: { randomUUID: () => '11111111-2222-4333-8444-555555555555' },
    STAFF_API_BASE_URL: 'http://192.168.1.50:8000/api',
    location: { pathname: '/staff/index.html', replace() {} },
    document: {
      documentElement: { style: { visibility: '' } },
      body: { replaceChildren() {} },
      querySelector: () => null,
      querySelectorAll: () => [],
    },
    localStorage: createStorage(),
    sessionStorage: createStorage({ hotel_staff_token: 'tok-cfg' }),
    fetch: async (url) => {
      calledUrls.push(String(url));
      return {
        ok: true,
        status: 200,
        headers: { get: () => 'application/json' },
        json: async () => ({ status: 'success', data: { id: 1, name: 'Admin', role: 'admin' } }),
      };
    },
  };
  context.window = context;
  context.self = context;
  vm.createContext(context);
  vm.runInContext(readFileSync(path.join(STAFF_JS_DIR, 'config.js'), 'utf8'), context);
  vm.runInContext(readFileSync(path.join(STAFF_JS_DIR, 'api.js'), 'utf8'), context);

  await context.staffSessionReady;
  await context.StaffAPI.getRooms();
  assert.ok(calledUrls.includes('http://192.168.1.50:8000/api/auth/me'));
  assert.ok(calledUrls.includes('http://192.168.1.50:8000/api/rooms'));
});

test('bookings detail modal confirm deposit button obeys role, disables while sending, handles errors, and refreshes on success', async () => {
  function setupBookingsEnv({ role, failDeposit = false, bookingOverride = {} }) {
    const booking = Object.assign({
      id: 77,
      booking_code: 'BK-DEP-77',
      guest_name: 'Khach Coc',
      guest_phone: '0901112222',
      status: 'confirmed',
      check_in_date: '2099-12-01',
      check_out_date: '2099-12-03',
      total_room_amount: 1000000,
      deposit_amount: 500000,
      deposit_paid_amount: 0,
      deposit_received_at: null,
      booking_rooms: [{ id: 1, room: { room_number: '201' } }],
    }, bookingOverride);

    const env = setupStaffEnv({
      role,
      page: 'bookings.html',
      fetchHandler: (route, method) => {
        if (route === '/staff/bookings' || route === '/bookings') return { data: [booking] };
        if (route === '/rooms') return { data: [] };
        if (route === '/staff/bookings/77/deposit' && method === 'POST') {
          if (failDeposit) return { status: 409, payload: { status: 'error', message: 'Lỗi xác nhận cọc test.' } };
          booking.deposit_paid_amount = 500000;
          booking.deposit_received_at = '2099-11-29T10:00:00Z';
          return { data: booking };
        }
        throw new Error('Unexpected request: ' + method + ' ' + route);
      },
    });
    env.context.document.querySelector = (sel) => (sel.startsWith('#') ? env.getEl(sel.slice(1)) : null);
    env.getEl('status-filter', 'select').value = 'all';
    return env;
  }

  // 1. Tài khoản không có quyền (billing) -> ẩn nút xác nhận thu cọc
  const billingEnv = setupBookingsEnv({ role: 'billing' });
  billingEnv.context.staffSessionReady = Promise.resolve(true);
  billingEnv.context.staffCurrentUser = { id: 9, name: 'Billing', role: 'billing' };
  await billingEnv.runPage('bookings.js');
  await billingEnv.getEl('bookings-table-body').dispatch('click', {
    target: { closest: () => ({ dataset: { action: 'detail', id: '77' } }) },
  });
  assert.equal(billingEnv.getEl('detail-confirm-deposit-btn').hidden, true);

  // 2. Lễ tân gặp lỗi API -> hiện thông báo lỗi và mở khóa lại nút
  const errEnv = setupBookingsEnv({ role: 'receptionist', failDeposit: true });
  await errEnv.runPage('bookings.js');
  await errEnv.getEl('bookings-table-body').dispatch('click', {
    target: { closest: () => ({ dataset: { action: 'detail', id: '77' } }) },
  });
  const errBtn = errEnv.getEl('detail-confirm-deposit-btn');
  assert.equal(errBtn.hidden, false);
  await errBtn.dispatch('click');
  assert.equal(errBtn.disabled, false);
  assert.equal(errEnv.getEl('detail-deposit-feedback').hidden, false);
  assert.match(errEnv.getEl('detail-deposit-feedback').textContent, /Lỗi xác nhận cọc test/);

  // 3. Lễ tân xác nhận thành công -> gọi POST /staff/bookings/77/deposit, cập nhật modal và ẩn nút
  const okEnv = setupBookingsEnv({ role: 'receptionist' });
  await okEnv.runPage('bookings.js');
  await okEnv.getEl('bookings-table-body').dispatch('click', {
    target: { closest: () => ({ dataset: { action: 'detail', id: '77' } }) },
  });
  const okBtn = okEnv.getEl('detail-confirm-deposit-btn');
  assert.equal(okBtn.hidden, false);
  await okBtn.dispatch('click');
  assert.ok(okEnv.requests.some((r) => r.method === 'POST' && r.route === '/staff/bookings/77/deposit'));
  assert.equal(okBtn.hidden, true);
  assert.match(okEnv.getEl('booking-detail-content').innerHTML, /Đã nhận đủ cọc/);
});
