const assert = require("node:assert/strict");
const { readFileSync } = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");
const test = require("node:test");

function setup(reply) {
  const storage = new Map(), requests = [];
  let owner = "42";
  const context = {
    URL, URLSearchParams, AbortController, setTimeout, clearTimeout, Date, Intl,
    GuestSession: { token: () => "test-token", owner: () => owner, clear: () => { owner = null; } },
    sessionStorage: { getItem: key => storage.get(key) ?? null, setItem: (key, value) => storage.set(key, value) },
    async fetch(url, options) {
      const route = url.replace("http://127.0.0.1:8000/api", "");
      requests.push({ route, method: options.method, body: options.body && JSON.parse(options.body) });
      const result = await reply(route, options);
      return { ok: !result?.errorStatus, status: result?.errorStatus || 200, json: async () => result?.errorStatus ? { message: "API error" } : { data: result } };
    },
  };
  context.window = context;
  vm.createContext(context);
  for (const file of ["guest-config", "guest-api", "search-validation", "guest-reservations"]) vm.runInContext(readFileSync(path.join(__dirname, "../assets/js", file + ".js"), "utf8"), context);
  return { context, storage, requests, reservations: context.GuestReservations };
}
const created = [
  { id: 10, booking_code: "BK-10", room_id: 1, room: { id: 1, room_number: "101" }, total_room_amount: "1200000", deposit_amount: "500000", status: "checked_in" },
  { id: 11, booking_code: "BK-11", room_id: 2, room: { id: 2, room_number: "102" }, total_room_amount: "1800000", deposit_amount: "600000", status: "checked_in" },
];
const payload = { room_ids: [1, 2], check_in_date: "2099-12-01", check_out_date: "2099-12-04", guest_name: "Test Guest", guest_phone: "0912345678" };

test("multiple rooms use one real POST /bookings and keep every returned booking ID", async () => {
  const p = setup(() => created);
  const result = await p.reservations.create(payload);
  assert.equal(p.requests.length, 1); assert.equal(p.requests[0].route, "/bookings");
  assert.deepEqual(p.requests[0].body, payload);
  assert.equal(JSON.stringify(result.ids), "[10,11]");
  const receipt = JSON.parse(p.storage.get(p.reservations.key));
  assert.deepEqual(receipt, { owner: "42", groups: [[10, 11]] });
  assert.ok(!p.storage.get(p.reservations.key).includes("1200000"));
});

test("server conflict does not create a receipt or retry the booking", async () => {
  const p = setup(() => ({ errorStatus: 409 }));
  await assert.rejects(p.reservations.create(payload));
  assert.equal(p.storage.size, 0); assert.equal(p.requests.length, 1);
});

test("a lost booking response is marked uncertain instead of inviting an automatic retry", async () => {
  const p = setup(() => { throw Error("connection lost"); });
  await assert.rejects(p.reservations.create(payload), error => error.bookingUncertain === true);
  assert.equal(p.storage.size, 0); assert.equal(p.requests.length, 1);
});

test("receipt storage failure after server success is reported as created, preventing blind retry", async () => {
  const p = setup(() => created);
  p.context.sessionStorage.setItem = () => { throw Error("storage unavailable"); };
  await assert.rejects(p.reservations.create(payload), error => error.bookingCreated === true && error.message.includes("BK-10"));
  assert.equal(p.requests.length, 1);
});

test("list loads account bookings from GET /bookings even when session receipts are empty", async () => {
  const accountBookings = created.map(booking => ({ ...booking, user_id: 42 }));
  const p = setup(route => route === "/bookings" ? accountBookings : { ...accountBookings[Number(route.split("/").pop()) - 10] });
  const result = await p.reservations.list();
  assert.equal(result.length, 2);
  assert.equal(result[0].booking_code, "BK-10");
  assert.deepEqual(p.requests.map(request => request.route), ["/bookings"]);

  // load() works for persisted account bookings without needing sessionStorage receipts
  const reloaded = await p.reservations.load([10]);
  assert.equal(reloaded[0].id, 10);

  // Rejects if server somehow returns a booking belonging to another account
  const foreign = setup(() => [{ ...created[0], user_id: 99 }]);
  await assert.rejects(foreign.reservations.list(), /tài khoản khác/);
  await assert.rejects(foreign.reservations.load([10]), /tài khoản khác/);
});

test("service history uses the owned booking endpoint and retains paid, separate and cancelled orders", async () => {
  const orders = [
    { id: 1, booking_id: 10, status: "delivered", charge_to_room: true, is_paid: true },
    { id: 2, booking_id: 10, status: "delivered", charge_to_room: false, is_paid: true },
    { id: 3, booking_id: 10, status: "cancelled", charge_to_room: true, is_paid: false },
  ];
  const p = setup(() => orders);
  const result = await p.reservations.orders({ id: 10, user_id: 42, status: "checked_out" });
  assert.deepEqual(JSON.parse(JSON.stringify(result)), orders);
  assert.deepEqual(p.requests.map(request => request.route), ["/bookings/10/service-orders"]);
  const foreign = setup(() => orders);
  await assert.rejects(foreign.reservations.orders({ id: 10, user_id: 99 }), /tài khoản khác/);
  assert.equal(foreign.requests.length, 0);
  const unexpected = setup(() => [{ id: 1, booking_id: 99 }]);
  await assert.rejects(unexpected.reservations.orders({ id: 10, user_id: 42 }), /booking khác/);
});

test("service history rejects invalid data and account changes while loading", async () => {
  const invalid = setup(() => ({}));
  await assert.rejects(invalid.reservations.orders({ id: 10, user_id: 42 }), /lịch sử dịch vụ hợp lệ/);
  const switched = setup(() => {
    switched.context.GuestSession.owner = () => "99";
    return [];
  });
  await assert.rejects(switched.reservations.orders({ id: 10, user_id: 42 }), /Tài khoản đã thay đổi/);
});

test("changed account cannot inherit receipts", async () => {
  const p = setup(() => created);
  await p.reservations.create(payload);
  p.context.GuestSession.owner = () => "other-user";
  assert.equal(p.reservations.receipts().length, 0);
});

test("availability reload rejects a selected room that the API no longer returns", async () => {
  const p = setup(() => ({ rooms: [{ id: 1, room_number: "101", price_per_night: "500000" }] }));
  await assert.rejects(p.reservations.selectedRooms(payload));
  assert.ok(p.requests[0].route.startsWith("/rooms/available?"));
});

test("invoice preview uses server invoice_items and never issues an invoice", async () => {
  const line = { item_type: "service", room_id: 2, description: "Laundry", quantity: 2, unit_price: "50000", amount: "100000" };
  const p = setup(route => route === "/bookings" ? created : route.startsWith("/invoices?") ? [] : { charges: { total_amount: "1900000" }, invoice_items: [line] });
  await p.reservations.create(payload);
  const result = await p.reservations.invoice(created[1]);
  assert.equal(result.detailAvailable, true); assert.equal(result.invoice_items[0].amount, "100000");
  assert.equal(p.requests[1].route, "/invoices?search=BK-11");
  assert.equal(p.requests[2].route, "/bookings/11/invoice/preview"); assert.equal(p.requests[2].method, "GET");
  assert.equal(p.requests.filter(request => request.method === "POST").length, 1);
});

test("old backend without invoice_items does not receive fabricated detailed lines", async () => {
  const p = setup(route => route === "/bookings" ? created : route.startsWith("/invoices?") ? [] : { charges: { total_amount: "1900000" } });
  await p.reservations.create(payload);
  const result = await p.reservations.invoice(created[1]);
  assert.equal(result.detailAvailable, false); assert.equal(result.invoice_items.length, 0);
});

test("selecting the second legacy room sends its booking_id and room_id", async () => {
  const p = setup(route => route === "/bookings" ? created : { id: 77, total_amount: "100000" });
  await p.reservations.create(payload);
  const allocation = p.context.GuestAPI.allocations(created[1])[0];
  await p.reservations.order(created[1], allocation, [{ service_id: 4, quantity: 2 }], "Laundry");
  assert.deepEqual(p.requests[1], { route: "/service-orders", method: "POST", body: { booking_id: 11, room_id: 2, items: [{ service_id: 4, quantity: 2 }], charge_to_room: true, notes: "Laundry" } });
});

test("official invoice lookup is scoped to the known booking code and verifies booking_id", async () => {
  const p = setup(route => route === "/bookings" ? created : route.startsWith("/invoices?") ? [{ id: 77, booking_id: 11 }] : { id: 77, booking_id: 11, items: [{ room_id: 2, amount: "100000" }], total_amount: "100000" });
  await p.reservations.create(payload);
  const result = await p.reservations.invoice(created[1]);
  assert.equal(result.invoice.id, 77); assert.equal(result.invoice_items[0].room_id, 2);
  assert.deepEqual(p.requests.slice(1).map(request => request.route), ["/invoices?search=BK-11", "/invoices/77"]);
});

test("multi-room booking sends the chosen booking_room_id supported by Khang API", async () => {
  const multi = { id: 50, status: "checked_in", booking_rooms: [{ id: 100, room_id: 1 }, { id: 101, room_id: 2 }] };
  const p = setup(route => route === "/bookings" ? multi : { id: 77 });
  await p.reservations.create(payload);
  await p.reservations.order(multi, multi.booking_rooms[1], [{ service_id: 4, quantity: 1 }], "");
  assert.equal(p.requests[1].body.booking_room_id, 101); assert.equal(p.requests[1].body.room_id, 2);
  await assert.rejects(p.reservations.order(multi, { id: 999, room_id: 99 }, [], ""));
  assert.equal(p.requests.length, 2);
});

test("guest homepage loads custom hero image when configured and falls back on error", async () => {
  const listeners = new Map();
  const heroImg = {
    src: "assets/images/khach-san-da-lat.jpg",
    alt: "Không gian nghỉ ngơi tại Copy Paste Hotel",
    getAttribute(name) { return name === "src" ? this.src : null; },
    addEventListener(type, fn) { listeners.set(type, fn); },
  };
  const host = { replaceChildren() {} };
  const context = {
    URL, URLSearchParams, AbortController, setTimeout, clearTimeout,
    document: {
      getElementById: (id) => (id === "hero-image" ? heroImg : null),
      querySelector: (sel) => (sel === "[data-home-rooms]" ? host : null),
      querySelectorAll: () => [],
    },
    GuestAPI: {
      request: async (route) => {
        if (route === "/settings/hero-image") {
          return { image_url: "http://127.0.0.1:8000/api/settings/hero-image/file?v=42", alt_text: "Ảnh trang chủ mới", is_custom: true };
        }
        if (route === "/rooms") return [];
        return null;
      },
    },
  };
  context.window = context;
  vm.createContext(context);
  vm.runInContext(readFileSync(path.join(__dirname, "../assets/js/home-catalog.js"), "utf8"), context);
  await new Promise((r) => setTimeout(r, 20));

  assert.equal(heroImg.src, "http://127.0.0.1:8000/api/settings/hero-image/file?v=42");
  assert.equal(heroImg.alt, "Ảnh trang chủ mới");
  listeners.get("error")();
  assert.equal(heroImg.src, "assets/images/khach-san-da-lat.jpg");
});

test("guest homepage renders room type primary image and direct room-detail link", async () => {
  const createdNodes = [];
  function makeNode(tag) {
    const node = {
      tagName: String(tag).toUpperCase(),
      className: "",
      textContent: "",
      href: "",
      src: "",
      alt: "",
      children: [],
      append(...items) { this.children.push(...items); },
      replaceChildren(...items) { this.children = [...items]; },
      addEventListener() {},
    };
    createdNodes.push(node);
    return node;
  }
  const host = makeNode("div");
  const context = {
    URL, URLSearchParams, AbortController, setTimeout, clearTimeout,
    GuestSession: { root: "http://127.0.0.1:5500/HotelReservation/frontend/guest/" },
    document: {
      getElementById: () => null,
      querySelector: (sel) => (sel === "[data-home-rooms]" ? host : null),
      createElement: (tag) => makeNode(tag),
    },
    GuestAPI: {
      money: (v) => String(v),
      roomType: (r) => r.room_type,
      request: async (route) => {
        if (route === "/rooms") {
          return [{
            id: 7,
            room_number: "301",
            room_type: "Suite Ocean View",
            price_per_night: "1500000",
            room_type_id: 4,
            room_type_detail: {
              id: 4,
              max_guests: 3,
              area_sqm: 55,
              description: "Phòng view biển",
              images: [{ id: 1, is_primary: true, alt_text: "Ảnh Suite", url: "http://127.0.0.1:8000/api/room-types/4/images/1/file" }],
            },
          }];
        }
        return null;
      },
    },
  };
  context.window = context;
  vm.createContext(context);
  vm.runInContext(readFileSync(path.join(__dirname, "../assets/js/home-catalog.js"), "utf8"), context);
  await new Promise((r) => setTimeout(r, 20));

  const imgs = createdNodes.filter((n) => n.tagName === "IMG");
  const links = createdNodes.filter((n) => n.tagName === "A");
  const spans = createdNodes.filter((n) => n.tagName === "SPAN");
  assert.equal(imgs.length, 1);
  assert.equal(imgs[0].src, "http://127.0.0.1:8000/api/room-types/4/images/1/file");
  assert.ok(spans.some((s) => s.textContent.includes("3 khách")));
  assert.ok(links.some((a) => a.textContent === "Xem chi tiết" && a.href.endsWith("pages/room-detail.html?roomTypeId=4")));
  assert.ok(links.some((a) => a.textContent === "Tìm phòng trống" && a.href.includes("pages/rooms.html?roomType=Suite+Ocean+View")));
});

test("selection preserves guests count and rejects invalid guests", () => {
  const p = setup(() => ({}));
  const params = new URLSearchParams("roomIds=1,2&checkIn=2099-12-01&checkOut=2099-12-04&guests=4");
  const sel = p.reservations.selection(params);
  assert.equal(sel.guests, 4);
  assert.deepEqual([...sel.room_ids], [1, 2]);

  const badParams = new URLSearchParams("roomIds=1&checkIn=2099-12-01&checkOut=2099-12-04&guests=0");
  assert.throws(() => p.reservations.selection(badParams));
});

function runGuestAppPage({ pageName, searchQuery, apiResponses }) {
  const nodes = [];
  const makeNode = (tag) => {
    const node = {
      tagName: String(tag).toUpperCase(),
      textContent: "",
      className: "",
      dataset: {},
      style: {},
      options: [],
      children: [],
      classList: { add() {}, remove() {}, toggle() {}, contains() { return false; } },
      listeners: new Map(),
      _value: "",
      get value() { return this._value; },
      set value(v) { this._value = String(v); },
      setAttribute(k, v) { this[k] = v; },
      addEventListener(type, fn) {
        if (!this.listeners.has(type)) this.listeners.set(type, []);
        this.listeners.get(type).push(fn);
      },
      append(...items) {
        for (const item of items) {
          this.children.push(item);
          if (this.tagName === "SELECT" && item?.tagName === "OPTION") {
            this.options.push(item);
            if (!this._value && item.value === "") this._value = "";
          }
        }
      },
      prepend(item) { this.children.unshift(item); },
      replaceChildren(...items) {
        this.children.length = 0;
        if (this.tagName === "SELECT") this.options.length = 0;
        this.append(...items);
      },
      querySelector() { return null; },
      querySelectorAll() { return []; },
      focus() {},
    };
    nodes.push(node);
    return node;
  };
  const main = makeNode("main");
  main.dataset.guestPage = pageName;
  let replacedUrl = null;

  const context = {
    URL,
    URLSearchParams,
    Date,
    Intl,
    setTimeout,
    clearTimeout,
    location: {
      href: "http://localhost/guest/pages/" + pageName + ".html" + searchQuery,
      search: searchQuery,
      assign() {},
      replace() {},
    },
    history: {
      replaceState(_s, _t, nextUrl) { replacedUrl = nextUrl; },
    },
    document: {
      createElement: makeNode,
      querySelector: (sel) => (sel === "[data-guest-page]" ? main : null),
    },
    GuestSession: {
      root: "http://localhost/guest/",
      token: () => "tok",
      owner: () => "42",
      load: () => ({ guest: { fullName: "Test", phone: "0901234567" } }),
      authURL: () => new URL("http://localhost/guest/pages/login.html"),
      refresh: async () => {},
    },
    GuestAPI: {
      money: (v) => (v == null || !Number.isFinite(Number(v)) ? "Chưa có thông tin" : `${Number(v).toLocaleString("vi-VN")} ₫`),
      date: (v) => String(v).slice(0, 10),
      roomType: (r) => r.room_type,
      bookingLabels: { confirmed: "Đã xác nhận", checked_in: "Đang lưu trú" },
      depositLabels: { unpaid: "Chưa nhận cọc", paid: "Đã nhận cọc" },
      paymentMethodLabel: value => value,
      paymentStatusLabel: value => value,
      allocations: (b) => b.booking_rooms || [],
      groupItems: (items) => [{ room: null, items: items || [] }],
      request: async (route) => {
        for (const [prefix, resp] of Object.entries(apiResponses)) {
          if (route.startsWith(prefix)) return resp;
        }
        return {};
      },
    },
    GuestReservations: {
      readIds: () => [1],
      receipts: () => [],
      selection: () => ({}),
      load: async (ids) => apiResponses.__load ? apiResponses.__load(ids) : [],
      invoice: async (b) => apiResponses.__invoice ? apiResponses.__invoice(b) : { booking: b, invoice: null, invoice_items: [], charges: { room_charges: 1000000, service_charges: 0, late_checkout_fee: 0, other_surcharges: 0, deposit_deducted: 0, tax_amount: 80000, total_amount: 1080000 }, detailAvailable: true },
    },
    GuestValidation: { phoneError: () => "" },
  };
  context.window = context;
  vm.createContext(context);
  vm.runInContext(readFileSync(path.join(__dirname, "../assets/js/search-validation.js"), "utf8"), context);
  vm.runInContext(readFileSync(path.join(__dirname, "../assets/js/guest-app.js"), "utf8"), context);
  return { nodes, getReplacedUrl: () => replacedUrl };
}

test("roomsPage keeps requested roomType when sold out and passes search criteria to detail links", async () => {
  const env = runGuestAppPage({
    pageName: "rooms",
    searchQuery: "?checkIn=2099-12-01&checkOut=2099-12-03&guests=4&roomType=Deluxe",
    apiResponses: {
      "/rooms/available": {
        rooms: [
          { id: 1, room_number: "101", room_type: "Standard", price_per_night: 500000, is_active: true, room_type_detail: { max_guests: 2 } },
        ],
      },
    },
  });
  await new Promise((r) => setTimeout(r, 20));

  const typeSelect = env.nodes.find((n) => n.tagName === "SELECT" && n.name === "roomType");
  assert.equal(typeSelect.value, "Deluxe");
  assert.ok(env.getReplacedUrl().includes("roomType=Deluxe"));
  assert.ok(env.getReplacedUrl().includes("guests=4"));
  const feedback = env.nodes.find((n) => n.className === "guest-feedback");
  assert.match(feedback.textContent, /Không có phòng phù hợp/);

  // Khi có phòng khớp, link "Xem chi tiết" mang theo đầy đủ ngày, số khách và hạng phòng
  const envAvail = runGuestAppPage({
    pageName: "rooms",
    searchQuery: "?checkIn=2099-12-01&checkOut=2099-12-03&guests=4&roomType=Standard",
    apiResponses: {
      "/rooms/available": {
        rooms: [
          { id: 5, room_number: "105", room_type: "Standard", price_per_night: 500000, is_active: true, room_type_detail: { max_guests: 2 } },
        ],
      },
    },
  });
  await new Promise((r) => setTimeout(r, 20));
  const detailLink = envAvail.nodes.find((n) => n.tagName === "A" && n.textContent === "Xem chi tiết");
  assert.ok(detailLink.href.includes("checkIn=2099-12-01"));
  assert.ok(detailLink.href.includes("checkOut=2099-12-03"));
  assert.ok(detailLink.href.includes("guests=4"));
  assert.ok(detailLink.href.includes("roomType=Standard"));
});

test("roomDetailPage preserves checkIn, checkOut, guests, and roomType on back links", async () => {
  const env = runGuestAppPage({
    pageName: "room-detail",
    searchQuery: "?id=5&checkIn=2099-12-01&checkOut=2099-12-03&guests=4&roomType=Deluxe",
    apiResponses: {
      "/rooms/5": {
        id: 5,
        room_number: "205",
        room_type: "Deluxe",
        price_per_night: 800000,
        room_type_detail: { max_guests: 2 },
      },
    },
  });
  await new Promise((r) => setTimeout(r, 20));

  const links = env.nodes.filter((n) => n.tagName === "A");
  const findBtn = links.find((a) => a.textContent === "Tìm ngày trống để đặt");
  const backBtn = links.find((a) => a.textContent === "Quay lại danh sách phòng");
  for (const anchor of [findBtn, backBtn]) {
    assert.ok(anchor.href.includes("checkIn=2099-12-01"));
    assert.ok(anchor.href.includes("checkOut=2099-12-03"));
    assert.ok(anchor.href.includes("guests=4"));
    assert.ok(anchor.href.includes("roomType=Deluxe"));
  }
});

test("invoicePage shows deposit status, remaining, and demo guide for unpaid/partial/full deposit", async () => {
  const collectText = (nodes) => nodes.map((n) => n.textContent).join("\n");

  // 1. Chưa thu cọc: hiện chưa xác nhận cọc + hướng dẫn chuyển khoản demo
  const unpaidEnv = runGuestAppPage({
    pageName: "invoice",
    searchQuery: "?ids=1",
    apiResponses: {
      __load: async () => [{
        id: 1, booking_code: "BK-UNPAID-1", status: "confirmed",
        check_in_date: "2099-12-01", check_out_date: "2099-12-03",
        total_room_amount: 1000000, deposit_amount: 500000, deposit_paid_amount: 0,
        booking_rooms: [{ id: 10, room_id: 1, room: { room_number: "101", room_type: "Standard" }, total_room_amount: 1000000 }],
      }],
    },
  });
  await new Promise((r) => setTimeout(r, 20));
  const unpaidText = collectText(unpaidEnv.nodes);
  assert.match(unpaidText, /Đã ghi nhận đặt phòng — chưa xác nhận nhận cọc/);
  assert.match(unpaidText, /chỉ phục vụ demo, không chuyển tiền thật/);
  assert.match(unpaidText, /BK-UNPAID-1/);
  assert.doesNotMatch(unpaidText, /Đã nhận đủ cọc/);

  // 2. Thu thiếu có xác nhận: hiện phần còn thiếu và chưa báo nhận đủ
  const partialEnv = runGuestAppPage({
    pageName: "invoice",
    searchQuery: "?ids=1",
    apiResponses: {
      __load: async () => [{
        id: 1, booking_code: "BK-PART-2", status: "confirmed",
        check_in_date: "2099-12-01", check_out_date: "2099-12-03",
        total_room_amount: 1000000, deposit_amount: 500000, deposit_paid_amount: 200000,
        deposit_received_at: "2099-11-29T09:00:00Z",
        booking_rooms: [{ id: 10, room_id: 1, room: { room_number: "101", room_type: "Standard" }, total_room_amount: 1000000 }],
      }],
    },
  });
  await new Promise((r) => setTimeout(r, 20));
  const partialText = collectText(partialEnv.nodes);
  assert.match(partialText, /Đã nhận một phần cọc/);
  assert.match(partialText, /300/);
  assert.match(partialText, /chỉ phục vụ demo, không chuyển tiền thật/);
  assert.doesNotMatch(partialText, /Đã nhận đủ cọc/);

  // 3. Có deposit_paid_amount nhưng chưa có deposit_received_at -> coi như chưa nhận cọc
  const unconfirmedEnv = runGuestAppPage({
    pageName: "invoice",
    searchQuery: "?ids=1",
    apiResponses: {
      __load: async () => [{
        id: 1, booking_code: "BK-UNCONF-4", status: "confirmed",
        check_in_date: "2099-12-01", check_out_date: "2099-12-03",
        total_room_amount: 1000000, deposit_amount: 500000, deposit_paid_amount: 500000,
        deposit_received_at: null,
        booking_rooms: [{ id: 10, room_id: 1, room: { room_number: "101", room_type: "Standard" }, total_room_amount: 1000000 }],
      }],
    },
  });
  await new Promise((r) => setTimeout(r, 20));
  const unconfirmedText = collectText(unconfirmedEnv.nodes);
  assert.match(unconfirmedText, /Đã ghi nhận đặt phòng — chưa xác nhận nhận cọc/);
  assert.doesNotMatch(unconfirmedText, /Đã nhận đủ cọc/);

  // 4. Booking đã hủy -> không hiện hướng dẫn nộp cọc
  const cancelledEnv = runGuestAppPage({
    pageName: "invoice",
    searchQuery: "?ids=1",
    apiResponses: {
      __load: async () => [{
        id: 1, booking_code: "BK-CANCEL-5", status: "cancelled",
        check_in_date: "2099-12-01", check_out_date: "2099-12-03",
        total_room_amount: 1000000, deposit_amount: 500000, deposit_paid_amount: 0,
        deposit_received_at: null,
        booking_rooms: [{ id: 10, room_id: 1, room: { room_number: "101", room_type: "Standard" }, total_room_amount: 1000000 }],
      }],
    },
  });
  await new Promise((r) => setTimeout(r, 20));
  const cancelledText = collectText(cancelledEnv.nodes);
  assert.match(cancelledText, /Booking đã hủy — không yêu cầu nộp thêm cọc/);
  assert.doesNotMatch(cancelledText, /Hướng dẫn nộp cọc/);
  assert.doesNotMatch(cancelledText, /Đã ghi nhận đặt phòng — chưa xác nhận nhận cọc/);

  // 5. Nhóm gồm 1 đơn đã hủy (500k) và 1 đơn còn hiệu lực (500k) -> hướng dẫn chỉ tính 500k và chỉ ghi mã đơn còn hiệu lực
  const mixedEnv = runGuestAppPage({
    pageName: "invoice",
    searchQuery: "?ids=1,2",
    apiResponses: {
      __load: async () => [
        {
          id: 1, booking_code: "BK-MIX-CANCEL", status: "cancelled",
          check_in_date: "2099-12-01", check_out_date: "2099-12-03",
          total_room_amount: 1000000, deposit_amount: 500000, deposit_paid_amount: 0, deposit_received_at: null,
          booking_rooms: [{ id: 10, room_id: 1, room: { room_number: "101", room_type: "Standard" }, total_room_amount: 1000000 }],
        },
        {
          id: 2, booking_code: "BK-MIX-ACTIVE", status: "confirmed",
          check_in_date: "2099-12-01", check_out_date: "2099-12-03",
          total_room_amount: 1000000, deposit_amount: 500000, deposit_paid_amount: 0, deposit_received_at: null,
          booking_rooms: [{ id: 11, room_id: 2, room: { room_number: "102", room_type: "Standard" }, total_room_amount: 1000000 }],
        },
      ],
    },
  });
  await new Promise((r) => setTimeout(r, 20));
  const mixedGuideNode = mixedEnv.nodes.find((n) => n.tagName === "SECTION" && n.children.some((c) => c.textContent === "Hướng dẫn nộp cọc (Thông tin phục vụ demo)"));
  assert.ok(mixedGuideNode);
  const mixedGuideText = mixedGuideNode.children.map((c) => c.textContent + (c.children ? c.children.map((x) => x.textContent + (x.children ? x.children.map((y) => y.textContent).join(" ") : "")).join(" ") : "")).join("\n");
  assert.match(mixedGuideText, /500\.000/);
  assert.doesNotMatch(mixedGuideText, /1\.000\.000/);
  assert.match(mixedGuideText, /BK-MIX-ACTIVE/);
  assert.doesNotMatch(mixedGuideText, /BK-MIX-CANCEL/);

  // 6. Thu đủ có xác nhận: hiện "Đã nhận đủ cọc" và ẩn hướng dẫn nộp cọc
  const fullEnv = runGuestAppPage({
    pageName: "invoice",
    searchQuery: "?ids=1",
    apiResponses: {
      __load: async () => [{
        id: 1, booking_code: "BK-FULL-3", status: "confirmed",
        check_in_date: "2099-12-01", check_out_date: "2099-12-03",
        total_room_amount: 1000000, deposit_amount: 500000, deposit_paid_amount: 500000,
        deposit_received_at: "2099-11-29T10:00:00Z",
        booking_rooms: [{ id: 10, room_id: 1, room: { room_number: "101", room_type: "Standard" }, total_room_amount: 1000000 }],
      }],
    },
  });
  await new Promise((r) => setTimeout(r, 20));
  const fullText = collectText(fullEnv.nodes);
  assert.match(fullText, /Đã nhận đủ cọc/);
  assert.doesNotMatch(fullText, /Hướng dẫn nộp cọc/);
});
