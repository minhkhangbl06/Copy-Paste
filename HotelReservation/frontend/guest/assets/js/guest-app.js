"use strict";
(() => {
  const api = window.GuestAPI, session = window.GuestSession, reservations = window.GuestReservations;
  const main = document.querySelector("[data-guest-page]");
  if (!main || !api || !session || !reservations) return;
  const params = new URLSearchParams(location.search);
  const page = main.dataset.guestPage;
  const make = (tag, text = "", cls = "") => { const node = document.createElement(tag); node.textContent = text; if (cls) node.className = cls; return node; };
  const url = (name, query = {}) => { const target = new URL("pages/" + name + ".html", session.root); target.search = new URLSearchParams(query).toString(); return target.href; };
  const link = (text, href, cls = "button button-outline") => { const node = make("a", text, cls); node.href = href; return node; };
  const button = (text, action, cls = "button button-primary") => { const node = make("button", text, cls); node.type = "button"; node.addEventListener("click", action); return node; };
  function card(title, parent = main) { const node = make("section", "", "guest-card"); if (title) node.append(make("h2", title)); parent.append(node); return node; }
  function facts(rows, parent) { const dl = make("dl", "", "guest-facts"); for (const [label, value] of rows) { const row = make("div"); row.append(make("dt", label), make("dd", String(value ?? "Chưa có thông tin"))); dl.append(row); } parent.append(dl); }
  const heading = make("h1");
  const feedback = make("p", "Đang tải dữ liệu…", "guest-feedback"); feedback.setAttribute("role", "status"); feedback.tabIndex = -1;
  main.append(heading, feedback);
  function message(text, error = false) { feedback.textContent = text; feedback.hidden = !text; feedback.dataset.error = String(error); }
  function report(error) {
    message(error.status === 401 ? "Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại." : error.message, true);
    if (!session.token() && !main.querySelector("[data-login-link]")) { const login = link("Đăng nhập", session.authURL("login", location.href).href); login.dataset.loginLink = ""; main.append(login); }
    feedback.focus({ preventScroll: true });
  }
  async function busy(control, action) { if (control.disabled) return; control.disabled = true; try { await action(); } catch (error) { if (error.bookingCreated || error.bookingUncertain) control.dataset.completed = "true"; report(error); } finally { control.disabled = control.dataset.completed === "true"; } }
  function field(form, label, name, type = "text", value = "") {
    const wrap = make("div", "", "guest-field"), id = "guest-" + name;
    const caption = make("label", label); caption.htmlFor = id;
    const input = make(type === "select" ? "select" : type === "textarea" ? "textarea" : "input");
    if (input.tagName === "INPUT") input.type = type;
    input.id = id; input.name = name; input.value = value;
    wrap.append(caption, input); form.append(wrap); return input;
  }
  function option(select, text, value) { const item = make("option", text); item.value = value; select.append(item); }
  function table(headers, rows, parent) {
    const wrap = make("div", "", "guest-table-wrap"), result = make("table", "", "guest-table");
    result.dataset.columns = String(headers.length);
    const head = make("thead"), tr = make("tr");
    headers.forEach(text => { const th = make("th", text); th.scope = "col"; tr.append(th); }); head.append(tr);
    const body = make("tbody");
    for (const row of rows) { const item = make("tr"); row.forEach(value => item.append(make("td", String(value ?? "—")))); body.append(item); }
    result.append(head, body); wrap.append(result); parent.append(wrap);
  }
  const dateLabel = value => api.date(value).split("-").reverse().join("/");
  const bookingIds = () => reservations.readIds(params.get("ids") || params.get("id") || params.get("reference"));
  const groupFor = id => reservations.receipts().find(group => group.includes(Number(id))) || [Number(id)];
  function depositInfo(bookingsList) {
    const list = Array.isArray(bookingsList) ? bookingsList : [bookingsList];
    const allCancelled = list.length > 0 && list.every(b => b.status === "cancelled");
    const activeList = list.filter(b => b.status !== "cancelled");
    const scope = allCancelled ? list : activeList;
    const hasAllRequired = scope.every(b => b.deposit_amount != null && Number.isFinite(Number(b.deposit_amount)));
    const required = hasAllRequired ? scope.reduce((s, b) => s + Number(b.deposit_amount), 0) : null;
    const paid = scope.reduce((s, b) => s + (b.deposit_received_at ? (Number(b.deposit_paid_amount) || 0) : 0), 0);
    const remaining = allCancelled ? 0 : (required == null ? null : Math.max(0, Math.round((required - paid) * 100) / 100));

    const guideBookings = list.filter(b => {
      if (!["pending", "confirmed"].includes(b.status)) return false;
      const req = Number(b.deposit_amount) || 0;
      const p = b.deposit_received_at ? (Number(b.deposit_paid_amount) || 0) : 0;
      return req > 0.005 && req - p > 0.005;
    });
    const guideAmount = Math.round(guideBookings.reduce((s, b) => {
      const req = Number(b.deposit_amount) || 0;
      const p = b.deposit_received_at ? (Number(b.deposit_paid_amount) || 0) : 0;
      return s + Math.max(0, req - p);
    }, 0) * 100) / 100;
    const guideCodes = guideBookings.map(b => b.booking_code).filter(Boolean).join(", ");
    const canShowGuide = guideBookings.length > 0 && guideAmount > 0.005;

    let statusText = "Chưa có xác nhận từ khách sạn";
    if (allCancelled) {
      statusText = "Booking đã hủy — không yêu cầu nộp thêm cọc";
    } else if (required != null) {
      if (required <= 0.005) statusText = "Không yêu cầu cọc";
      else if (remaining <= 0.005) statusText = "Đã nhận đủ cọc";
      else if (paid > 0.005) statusText = "Đã nhận một phần cọc — còn thiếu " + api.money(remaining);
      else statusText = "Đã ghi nhận đặt phòng — chưa xác nhận nhận cọc";
    }
    return { required, paid, remaining, statusText, canShowGuide, guideAmount, guideCodes };
  }

  function staySummary(booking, parent = main) {
    const node = card("Thông tin booking", parent), rooms = api.allocations(booking);
    const dep = depositInfo(booking);
    facts([
      ["Mã booking", booking.booking_code], ["Trạng thái", api.bookingLabels[booking.status] || booking.status],
      ["Nhận phòng", dateLabel(booking.check_in_date)], ["Trả phòng", dateLabel(booking.check_out_date)],
      ["Phòng đã chọn", rooms.map(item => item.room?.room_number || item.room_id).join(", ")],
      ["Tổng tiền phòng", api.money(booking.total_room_amount)], ["Cọc yêu cầu", api.money(dep.required)],
      ["Cọc đã nhận", api.money(dep.paid)],
      ["Cọc còn thiếu", api.money(dep.remaining)],
      ["Tình trạng cọc", dep.statusText],
    ], node);
    table(["Phòng", "Loại phòng", "Tiền phòng"], rooms.map(item => [item.room?.room_number || item.room_id, api.roomType ? api.roomType(item.room) : item.room?.room_type, api.money(item.total_room_amount)]), node);
    return node;
  }

  async function roomsPage() {
    heading.textContent = "Tìm và chọn phòng";
    const panel = card("Thời gian lưu trú"), form = make("form", "", "guest-form guest-room-search");
    const start = field(form, "Ngày nhận phòng", "checkIn", "date", params.get("checkIn") || "");
    const end = field(form, "Ngày trả phòng", "checkOut", "date", params.get("checkOut") || "");
    start.required = end.required = true; start.min = window.RoomSearchValidation.dateKey(new Date());
    const guestsInput = field(form, "Số khách", "guests", "number", params.get("guests") || "1");
    guestsInput.min = "1"; guestsInput.required = true;
    const type = field(form, "Loại phòng", "roomType", "select"); option(type, "Tất cả", "");
    const submit = make("button", "Tìm phòng", "button button-primary"); submit.type = "submit"; form.append(submit); panel.append(form);
    const toolbar = make("div", "", "guest-room-results-toolbar"); toolbar.append(feedback);
    const sort = field(toolbar, "Sắp xếp giá", "sort", "select"); option(sort, "Mặc định", ""); option(sort, "Tăng dần", "asc"); option(sort, "Giảm dần", "desc");
    const results = make("div", "", "guest-grid guest-room-grid"); main.append(toolbar, results);
    const selection = card("Phòng đã chọn"); selection.classList.add("guest-selection");
    const selectedText = make("p"), proceed = button("Tiếp tục đặt phòng", () => {}); selection.append(selectedText, proceed);
    let inventory = [], selected = new Set(), applied = null, requestVersion = 0;
    let pendingRoomType = params.get("roomType") || "";
    const roomTypeOf = room => api.roomType ? api.roomType(room) : room.room_type;
    const roomCapacity = room => {
      const detail = room.room_type_detail || (typeof room.room_type === "object" ? room.room_type : null);
      return Math.max(1, Number(detail?.max_guests ?? detail?.max_capacity ?? 2) || 2);
    };
    const matchOptionValue = (options, desired) => {
      const norm = String(desired || "").trim().toLowerCase();
      if (!norm) return "";
      const hit = [...options].find(item => String(item.value).trim().toLowerCase() === norm);
      return hit ? hit.value : "";
    };
    const ensureAndSelectRoomType = desired => {
      const trimmed = String(desired || "").trim();
      if (!trimmed) { type.value = ""; return; }
      const matched = matchOptionValue(type.options, trimmed);
      if (matched) { type.value = matched; return; }
      option(type, trimmed, trimmed);
      type.value = trimmed;
    };
    const detailQueryFor = roomId => {
      const q = { id: roomId };
      if (start.value) q.checkIn = start.value;
      if (end.value) q.checkOut = end.value;
      if (guestsInput.value) q.guests = String(Number(guestsInput.value) || 1);
      const activeType = type.value || pendingRoomType;
      if (activeType) q.roomType = activeType;
      return q;
    };
    function sync() {
      selection.dataset.empty = String(!selected.size);
      const chosen = inventory.filter(room => selected.has(room.id));
      const totalCap = chosen.reduce((sum, room) => sum + roomCapacity(room), 0);
      const neededGuests = Math.max(1, Number(applied?.guests || guestsInput.value || 1) || 1);
      const enoughCapacity = totalCap >= neededGuests;
      if (!selected.size) {
        selectedText.textContent = "Chưa chọn phòng.";
      } else if (!enoughCapacity) {
        selectedText.textContent = chosen.map(room => "Phòng " + room.room_number).join(", ") +
          ` (Sức chứa ${totalCap}/${neededGuests} khách — chưa đủ chỗ, vui lòng chọn thêm phòng).`;
      } else {
        selectedText.textContent = chosen.map(room => "Phòng " + room.room_number).join(", ") +
          ` (Đáp ứng ${totalCap}/${neededGuests} khách)`;
      }
      proceed.disabled = !selected.size || !applied || !enoughCapacity;
    }
    function invalidate() { requestVersion++; applied = null; selected.clear(); results.replaceChildren(); sync(); message("Tiêu chí đã thay đổi. Vui lòng tìm lại phòng."); }
    start.addEventListener("input", () => { end.min = start.value; invalidate(); }); end.addEventListener("input", invalidate);
    guestsInput.addEventListener("input", invalidate);
    function render() {
      results.replaceChildren();
      let filtered = inventory.filter(room => !type.value || String(roomTypeOf(room) || "").trim().toLowerCase() === String(type.value).trim().toLowerCase());
      if (sort.value) filtered = [...filtered].sort((a, b) => (Number(a.price_per_night) - Number(b.price_per_night)) * (sort.value === "asc" ? 1 : -1));
      for (const room of filtered) {
        const detail = room.room_type_detail || (typeof room.room_type === "object" ? room.room_type : null);
        const images = Array.isArray(detail?.images) ? detail.images : [];
        const primaryImg = images.find(img => img.is_primary) || images[0] || null;
        const node = card("", results);
        node.classList.add("guest-room-card");
        const media = make("div", "", "guest-room-media");
        if (primaryImg && primaryImg.url) {
          const photo = make("img", "", "guest-room-photo");
          photo.src = primaryImg.url;
          photo.alt = primaryImg.alt_text || ("Phòng " + room.room_number);
          photo.loading = "lazy";
          media.append(photo);
        } else {
          media.classList.add("guest-room-placeholder");
          media.append(make("span", "Ảnh đang cập nhật"));
        }
        node.prepend(media);
        const maxGuests = detail ? (detail.max_guests ?? detail.max_capacity) : null;
        const identity = make("div", "", "guest-room-identity");
        identity.append(make("h2", "Phòng " + room.room_number), make("p", roomTypeOf(room), "guest-room-type"));
        const metaParts = [room.floor != null ? "Tầng " + room.floor : "", maxGuests ? maxGuests + " khách" : "", detail?.area_sqm ? detail.area_sqm + " m²" : ""].filter(Boolean);
        identity.append(make("p", metaParts.join(" · "), "guest-room-meta")); node.append(identity);
        if (detail?.description) node.append(make("p", detail.description, "guest-room-description"));
        const pricing = make("div", "", "guest-room-pricing"), price = make("p", "", "guest-room-price");
        price.append(make("strong", api.money(room.price_per_night)), make("span", "/ đêm"));
        pricing.append(price, make("p", "Giá cơ bản", "guest-room-price-note")); node.append(pricing);
        const actions = make("div", "", "guest-room-actions");
        if (applied) {
          const label = make("label", "", "guest-choice"), check = make("input"); check.type = "checkbox"; check.checked = selected.has(room.id);
          check.addEventListener("change", () => { check.checked ? selected.add(room.id) : selected.delete(room.id); sync(); });
          label.append(check, make("span", "Chọn phòng " + room.room_number)); actions.append(label);
        } else node.append(make("p", "Chọn ngày để kiểm tra phòng trống.", "guest-room-hint"));
        actions.append(link("Xem chi tiết", url("room-detail", detailQueryFor(room.id)), "text-link")); node.append(actions);
      }
      message(filtered.length ? `${filtered.length} phòng${applied ? " còn trống trong thời gian đã chọn" : " trong danh mục"}.` : "Không có phòng phù hợp."); sync();
    }
    async function search() {
      const invalid = window.RoomSearchValidation.validate({ checkIn: start.value, checkOut: end.value, guests: guestsInput.value, roomType: "" });
      if (Object.keys(invalid).length) throw new Error(Object.values(invalid).join(" "));
      const version = ++requestVersion;
      const desiredType = type.value || pendingRoomType;
      const criteria = { checkIn: start.value, checkOut: end.value, guests: String(Number(guestsInput.value)) };
      selected.clear(); applied = null; results.replaceChildren(); sync(); message("Đang tìm phòng trống…");
      const found = await api.request("/rooms/available?" + new URLSearchParams({ check_in_date: criteria.checkIn, check_out_date: criteria.checkOut }));
      if (version !== requestVersion) return;
      inventory = found.rooms;
      const types = [...new Set(inventory.map(room => roomTypeOf(room)).filter(Boolean))];
      type.replaceChildren(); option(type, "Tất cả", ""); types.forEach(name => option(type, name, name));
      ensureAndSelectRoomType(desiredType);
      pendingRoomType = "";
      if (type.value) criteria.roomType = type.value;
      applied = criteria;
      history.replaceState(null, "", url("rooms", criteria)); render();
    }
    form.addEventListener("submit", event => { event.preventDefault(); busy(submit, search); });
    type.addEventListener("change", () => {
      if (applied) {
        if (type.value) applied.roomType = type.value; else delete applied.roomType;
        history.replaceState(null, "", url("rooms", applied));
      }
      render();
    });
    sort.addEventListener("change", render);
    proceed.addEventListener("click", () => { if (selected.size && applied) location.assign(url("booking", { ...applied, roomIds: [...selected].join(",") })); });
    if (start.value || end.value) await search();
    else {
      inventory = (await api.request("/rooms")).filter(room => room.is_active !== false);
      [...new Set(inventory.map(room => roomTypeOf(room)).filter(Boolean))].forEach(name => option(type, name, name));
      ensureAndSelectRoomType(pendingRoomType);
      pendingRoomType = "";
      render();
    }
  }

  async function bookingPage() {
    heading.textContent = "Xác nhận đặt phòng";
    const payload = reservations.selection(params);
    const rooms = await reservations.selectedRooms(payload);
    const totalCapacity = rooms.reduce((sum, room) => {
      const detail = room.room_type_detail || (typeof room.room_type === "object" ? room.room_type : null);
      return sum + Math.max(1, Number(detail?.max_guests ?? detail?.max_capacity ?? 2) || 2);
    }, 0);
    if (totalCapacity < payload.guests) {
      throw new Error(`Số khách (${payload.guests}) vượt quá tổng sức chứa của các phòng đã chọn (${totalCapacity} khách). Vui lòng chọn thêm phòng.`);
    }
    const nights = Math.round((Date.parse(payload.check_out_date) - Date.parse(payload.check_in_date)) / 86400000);
    const estimate = rooms.reduce((total, room) => total + Number(room.price_per_night) * nights, 0);
    const summary = card("Các phòng đã chọn");
    table(["Phòng", "Loại phòng", "Giá cơ bản / đêm"], rooms.map(room => [room.room_number, api.roomType ? api.roomType(room) : room.room_type, api.money(room.price_per_night)]), summary);
    facts([["Nhận phòng", dateLabel(payload.check_in_date)], ["Trả phòng", dateLabel(payload.check_out_date)], ["Số đêm", nights], ["Số khách", payload.guests], ["Tạm tính theo giá cơ bản", api.money(estimate)]], summary);
    summary.append(make("p", "Giá tạm tính chưa gồm phụ thu cuối tuần. Tổng tiền và cọc được xác định khi đặt phòng.", "guest-note"));
    const contact = card("Thông tin liên hệ"), form = make("form", "", "guest-form"), guest = session.load().guest;
    const name = field(form, "Họ và tên", "guest_name", "text", guest.fullName); name.required = true; name.minLength = 2; name.maxLength = 255;
    const phone = field(form, "Số điện thoại", "guest_phone", "tel", guest.phone); phone.required = true; phone.maxLength = 20;
    const submit = make("button", "Xác nhận đặt phòng", "button button-primary"); submit.type = "submit"; form.append(submit); contact.append(form);
    form.addEventListener("submit", event => { event.preventDefault(); busy(submit, async () => {
      const phoneError = window.GuestValidation.phoneError(phone.value); if (phoneError) throw new Error(phoneError);
      const result = await reservations.create({ ...payload, guest_name: name.value.trim(), guest_phone: phone.value.trim() });
      submit.dataset.completed = "true";
      location.assign(url("invoice", { ids: result.ids.join(",") }));
    }); });
    const reselectQuery = { checkIn: payload.check_in_date, checkOut: payload.check_out_date, guests: String(payload.guests) };
    if (params.get("roomType")) reselectQuery.roomType = params.get("roomType");
    main.append(link("Chọn lại phòng", url("rooms", reselectQuery)));
    message("");
  }

  async function bookingsPage() {
    heading.textContent = "Booking của tôi";
    const bookings = await reservations.list();
    main.append(make("p", "Danh sách các booking thuộc tài khoản của bạn. Thông tin và số tiền được tải trực tiếp từ khách sạn. Nếu cần hủy hoặc thay đổi đặt phòng, vui lòng liên hệ lễ tân để được hỗ trợ.", "guest-note"));
    const toolbar = make("div", "", "guest-toolbar"), label = make("label", "Trạng thái booking"); label.htmlFor = "booking-filter";
    const filter = make("select"); filter.id = "booking-filter"; option(filter, "Tất cả", ""); Object.entries(api.bookingLabels).forEach(([value, text]) => option(filter, text, value)); toolbar.append(label, filter, link("Đặt thêm phòng", url("rooms"))); main.append(toolbar);
    const list = make("div"); main.append(list);
    function render() {
      list.replaceChildren(); const visible = bookings.filter(booking => !filter.value || booking.status === filter.value);
      for (const booking of visible) {
        const node = staySummary(booking, list), actions = make("div", "", "guest-actions");
        actions.append(link("Xem hóa đơn lượt đặt", url("invoice", { ids: groupFor(booking.id).join(",") })));
        if (booking.status === "checked_in") actions.append(link("Gọi dịch vụ", url("services", { ids: groupFor(booking.id).join(",") })));
        node.append(actions);
      }
      message(visible.length ? "" : "Bạn chưa có booking trong nhóm này.");
    }
    filter.addEventListener("change", render); render();
  }

  async function invoicePage() {
    heading.textContent = "Hóa đơn lưu trú";
    const ids = bookingIds(), bookings = await reservations.load(ids);
    const totalOf = key => bookings.every(booking => booking[key] != null && Number.isFinite(Number(booking[key]))) ? bookings.reduce((total, booking) => total + Number(booking[key]), 0) : null;
    const dep = depositInfo(bookings);
    const overview = card("Các phòng trong lượt đặt");
    facts([
      ["Mã booking", bookings.map(booking => booking.booking_code).join(", ")],
      ["Phòng đã chọn", bookings.flatMap(booking => api.allocations(booking).map(room => room.room?.room_number || room.room_id)).join(", ")],
      ["Tổng tiền phòng", api.money(totalOf("total_room_amount"))],
      ["Tổng cọc yêu cầu", api.money(dep.required)],
      ["Tổng cọc đã nhận", api.money(dep.paid)],
      ["Cọc còn thiếu", api.money(dep.remaining)],
      ["Trạng thái cọc", dep.statusText],
    ], overview);
    if (dep.canShowGuide) {
      const guide = card("Hướng dẫn nộp cọc (Thông tin phục vụ demo)");
      facts([
        ["Số tiền cọc còn phải nộp", api.money(dep.guideAmount)],
        ["Phương thức nộp cọc", "Chuyển khoản ngân hàng hoặc nộp trực tiếp tại quầy lễ tân"],
        ["Tài khoản nhận mẫu", "Vietcombank — 0123456789 — COPY PASTE HOTEL"],
        ["Nội dung chuyển khoản", dep.guideCodes],
      ], guide);
      guide.append(make("p", "Thông tin chuyển khoản mẫu chỉ phục vụ demo, không chuyển tiền thật. Lễ tân sẽ đối chiếu tiền thực nhận và xác nhận thu cọc trước khi check-in. Nếu cần hủy đơn, vui lòng liên hệ lễ tân khách sạn.", "guest-note"));
    }
    bookings.forEach(booking => staySummary(booking));
    const results = await Promise.allSettled(bookings.map(booking => reservations.invoice(booking)));
    let complete = true, total = 0;
    results.forEach((result, index) => {
      if (result.status === "rejected") {
        complete = false;
        card("Hóa đơn " + bookings[index].booking_code).append(make("p", result.reason.message, "guest-note"));
        return;
      }
      const data = result.value, parent = card(data.invoice ? "Hóa đơn " + data.invoice.invoice_code : "Bảng kê tạm tính " + data.booking.booking_code);
      if (!data.detailAvailable) parent.append(make("p", "Khách sạn chưa cung cấp chi tiết các khoản theo từng phòng.", "guest-note"));
      for (const group of api.groupItems(data.invoice_items, api.allocations(data.booking))) {
        const node = card(group.room ? "Chi tiết phòng " + (group.room.room?.room_number || group.room.room_id) : "Các khoản chung của booking", parent);
        if (!group.items.length) { node.append(make("p", "Chưa có dòng hóa đơn cho phòng này.")); continue; }
        table(["Nội dung", "Số lượng", "Đơn giá", "Thành tiền"], group.items.map(item => [item.description, item.quantity, api.money(item.unit_price), api.money(item.amount)]), node);
        node.append(make("p", "Cộng các dòng: " + api.money(group.items.reduce((sum, item) => sum + Number(item.amount), 0))));
      }
      const charges = data.charges;
      facts([
        ["Tiền phòng", api.money(charges.room_charges)], ["Tiền dịch vụ", api.money(charges.service_charges)],
        ["Phụ thu trả muộn", api.money(charges.late_checkout_fee)], ["Phụ thu khác", api.money(charges.other_surcharges)],
        ["Thuế", api.money(charges.tax_amount)],
        ["Tổng chi phí gồm thuế (trước cọc)", api.money(Number(charges.total_amount) + Number(charges.deposit_deducted || 0))],
        [data.invoice ? "Cọc đã khấu trừ (theo hóa đơn)" : "Cọc dự kiến khấu trừ", api.money(charges.deposit_deducted)],
        ["Phải thanh toán sau cọc", api.money(charges.total_amount)],
      ], parent);
      if (data.invoice) {
        const payments = Array.isArray(data.invoice.payments) ? data.invoice.payments : [];
        const paid = payments.filter(payment => payment.status === "success").reduce((sum, payment) => sum + (Number(payment.amount) || 0), 0);
        facts([
          ["Đã thanh toán phần sau cọc", api.money(paid)],
          ["Còn phải thu", api.money(Math.max(0, Number(charges.total_amount) - paid))],
          ["Tổng đã thu gồm cọc (theo hóa đơn)", api.money(Number(charges.deposit_deducted || 0) + paid)],
        ], parent);
        table(["Thời gian", "Phương thức", "Trạng thái", "Số tiền (phần sau cọc)"], payments.map(payment => [dateLabel(payment.created_at), api.paymentMethodLabel(payment.payment_method), api.paymentStatusLabel(payment.status), api.money(payment.amount)]), parent);
      } else {
        facts([["Cọc đã nhận (được xác nhận)", api.money(data.booking.deposit_received_at ? Number(data.booking.deposit_paid_amount) || 0 : 0)]], parent);
        parent.append(make("p", "Bảng kê dự kiến, chưa có hóa đơn và chứng từ thanh toán phần sau cọc.", "guest-note"));
      }
      if (charges.total_amount == null || !Number.isFinite(Number(charges.total_amount))) complete = false;
      else total += Number(charges.total_amount);
    });
    const summary = card("Tổng phải thanh toán sau cọc trong lượt đặt (gồm bảng kê tạm tính)"); summary.append(make("p", complete ? api.money(total) : "Chưa tải đủ các hóa đơn để tính tổng.", "guest-amount"));
    message("Tổng tiền và khoản khấu trừ lấy từ khách sạn. Bảng kê tạm tính không phải xác nhận đã nhận cọc.");
    const actions = make("div", "", "guest-actions"); actions.append(link("Booking của tôi", url("my-bookings")));
    if (bookings.some(booking => booking.status === "checked_in")) actions.append(link("Gọi dịch vụ", url("services", { ids: ids.join(",") })));
    main.append(actions);
  }

  async function servicesPage(historyOnly = false) {
    heading.textContent = historyOnly ? "Lịch sử dịch vụ" : "Gọi dịch vụ theo phòng";
    const [bookings, catalog] = await Promise.all([reservations.list(), historyOnly ? Promise.resolve([]) : api.request("/services")]);
    const eligible = historyOnly ? bookings : bookings.filter(booking => booking.status === "checked_in");
    if (!eligible.length) { message(historyOnly ? "Bạn chưa có booking." : "Bạn cần có booking đang lưu trú để gọi dịch vụ."); main.append(link("Booking của tôi", url("my-bookings"))); return; }
    const picker = card("Chọn booking và phòng"), controls = make("div", "", "guest-form"), bookingSelect = field(controls, "Booking", "booking", "select");
    const receiptGroups = reservations.receipts().map(ids => eligible.filter(booking => ids.includes(Number(booking.id)))).filter(group => group.length);
    const groupedIds = new Set(receiptGroups.flat().map(booking => Number(booking.id)));
    const groups = [...receiptGroups, ...eligible.filter(booking => !groupedIds.has(Number(booking.id))).map(booking => [booking])];
    groups.forEach(group => option(bookingSelect, group.map(booking => booking.booking_code).join(", "), group.map(booking => booking.id).join(",")));
    const requested = params.get("ids") || params.get("id");
    if ([...bookingSelect.options].some(item => item.value === requested)) bookingSelect.value = requested;
    const roomSelect = historyOnly ? null : field(controls, "Phòng sử dụng dịch vụ", "booking_room_id", "select"); picker.append(controls);
    const orderArea = make("div"), historyArea = make("div"); main.append(orderArea, historyArea);
    let version = 0;
    async function render() {
      const currentVersion = ++version, selectedIds = reservations.readIds(bookingSelect.value);
      orderArea.replaceChildren(); historyArea.replaceChildren();
      const selectedBookings = eligible.filter(item => selectedIds.includes(Number(item.id)));
      const choices = selectedBookings.flatMap(booking => api.allocations(booking).map(room => ({ booking, room, key: booking.id + ":" + (room.id ?? "legacy") })));
      if (roomSelect) {
        roomSelect.replaceChildren(); option(roomSelect, "Chọn phòng", "");
        choices.forEach(choice => option(roomSelect, "Phòng " + (choice.room.room?.room_number || choice.room.room_id) + " — " + choice.booking.booking_code, choice.key));
        if (roomSelect.options.length === 1) message("Chưa có thông tin phòng cho lượt đặt này. Vui lòng liên hệ lễ tân.");
      }
      if (!historyOnly) {
        const node = card("Danh mục dịch vụ", orderArea), form = make("form", "", "guest-service-form");
        const catalogGrid = make("div", "", "guest-service-catalog"); form.append(catalogGrid);
        const quantities = [];
        for (const service of catalog) {
          const item = make("div", "", "guest-service-item"), info = make("div", "", "guest-service-info");
          const price = make("p", "", "guest-service-price");
          price.append(make("strong", api.money(service.price)), make("span", " / " + (service.unit || "lượt")));
          info.append(make("h3", service.name), price); item.append(info); catalogGrid.append(item);
          const input = field(item, "Số lượng", "service-" + service.id, "number", "0");
          input.setAttribute("aria-label", "Số lượng " + service.name); input.setAttribute("inputmode", "numeric");
          input.min = 0; input.max = 100; input.step = 1; quantities.push({ service, input });
        }
        const notesPanel = make("div", "", "guest-service-notes"); form.append(notesPanel);
        const notes = field(notesPanel, "Ghi chú", "service_notes", "textarea"); notes.maxLength = 2000;
        notes.placeholder = "Yêu cầu thêm về món hoặc cách phục vụ (không bắt buộc).";
        const footer = make("div", "", "guest-service-footer"), summary = make("div", "", "guest-service-summary");
        const selectedCount = make("p", "Chưa chọn dịch vụ"), total = make("strong", api.money(0));
        const totalLine = make("p", "Tạm tính: "); totalLine.append(total);
        summary.setAttribute("role", "status"); summary.setAttribute("aria-live", "polite");
        summary.append(selectedCount, totalLine);
        function updateSummary() {
          const invalid = quantities.some(({ input }) => input.validity?.badInput || !Number.isInteger(Number(input.value)) || Number(input.value) < 0 || Number(input.value) > 100);
          const chosen = quantities.filter(({ input }) => Number(input.value) > 0);
          selectedCount.textContent = invalid ? "Số lượng cần là số nguyên từ 0 đến 100." : chosen.length ? "Đã chọn " + chosen.length + " dịch vụ" : "Chưa chọn dịch vụ";
          total.textContent = invalid ? "—" : api.money(chosen.reduce((sum, { service, input }) => sum + Number(service.price) * Number(input.value), 0));
        }
        quantities.forEach(({ input }) => input.addEventListener("input", updateSummary));
        const submit = make("button", "Gửi yêu cầu dịch vụ", "button button-primary"); submit.type = "submit";
        submit.disabled = !catalog.length; footer.append(summary, submit); form.append(footer); node.append(form);
        if (!catalog.length) node.append(make("p", "Chưa có dịch vụ đang phục vụ."));
        form.addEventListener("submit", event => { event.preventDefault(); busy(submit, async () => {
          if (!roomSelect.value) throw new Error("Vui lòng chọn phòng trong booking.");
          const items = quantities.filter(row => Number(row.input.value) > 0).map(row => ({ service_id: row.service.id, quantity: Number(row.input.value) }));
          if (!items.length || items.some(item => !Number.isInteger(item.quantity) || item.quantity < 1 || item.quantity > 100)) throw new Error("Chọn ít nhất một dịch vụ với số lượng từ 1 đến 100.");
          const choice = choices.find(item => item.key === roomSelect.value);
          if (!choice) throw new Error("Phòng đã chọn không thuộc lượt đặt này.");
          const order = await reservations.order(choice.booking, choice.room, items, notes.value.trim());
          if (currentVersion !== version) return;
          quantities.forEach(row => { row.input.value = "0"; }); notes.value = "";
          updateSummary();
          message("Đã gửi yêu cầu " + order.order_code + ". Tổng tiền: " + api.money(order.total_amount));
          await loadHistory(selectedBookings, currentVersion);
        }); });
      }
      await loadHistory(selectedBookings, currentVersion);
    }
    async function loadHistory(selectedBookings, expectedVersion) {
      const orders = (await Promise.all(selectedBookings.map(booking => reservations.orders(booking)))).flat();
      if (expectedVersion !== version) return;
      historyArea.replaceChildren(); const node = card("Đơn dịch vụ của booking", historyArea);
      node.append(make("p", "Bao gồm đơn đã thanh toán, thanh toán riêng và đã hủy; vẫn xem được sau khi trả phòng."));
      if (!orders.length) node.append(make("p", "Booking này chưa có đơn dịch vụ."));
      for (const order of orders) {
        const entry = card(order.order_code, node);
        const allocation = selectedBookings.flatMap(booking => api.allocations(booking)).find(room => String(room.room_id) === String(order.room_id));
        facts([["Phòng", order.booking_room?.room?.room_number || order.room?.room_number || allocation?.room?.room_number || order.room_id], ["Trạng thái", ({ pending: "Chờ xác nhận", confirmed: "Đã xác nhận", in_progress: "Đang thực hiện", delivered: "Đã phục vụ", cancelled: "Đã hủy" })[order.status] || order.status], ["Tổng tiền", api.money(order.total_amount)]], entry);
        facts([["Hình thức", order.charge_to_room ? "Ghi vào hóa đơn phòng" : "Thanh toán riêng"], ["Thanh toán", order.status === "cancelled" ? "Đơn đã hủy" : order.is_paid ? "Đã thanh toán" : "Chưa thanh toán"]], entry);
        table(["Dịch vụ", "Số lượng", "Thành tiền"], order.items.map(item => [item.service?.name, item.quantity, api.money(item.amount ?? item.subtotal)]), entry);
      }
    }
    bookingSelect.addEventListener("change", () => { message(""); render().catch(report); });
    message(""); await render();
  }

  async function profilePage() {
    heading.textContent = "Thông tin tài khoản";
    const guest = session.load().guest;
    facts([["Họ và tên", guest.fullName], ["Email", guest.email], ["Số điện thoại", guest.phone || "Chưa cập nhật"]], card("Hồ sơ khách hàng"));
    main.append(link("Booking của tôi", url("my-bookings")));
    message("");
  }
  const amenityLabels = {
    wifi: "Wi-Fi", ac: "Điều hòa", tv: "TV", smart_tv: "Smart TV", desk: "Bàn làm việc",
    hot_water: "Nước nóng", refrigerator: "Tủ lạnh", balcony: "Ban công", sea_view_balcony: "Ban công hướng biển",
    bathtub: "Bồn tắm", jacuzzi: "Bồn sục Jacuzzi", minibar: "Minibar", espresso_machine: "Máy pha cà phê",
    kitchen: "Bếp nhỏ", kitchenette: "Khu bếp nhẹ", dining_table: "Bàn ăn", safe: "Két sắt"
  };

  async function roomDetailPage() {
    const roomTypeId = params.get("roomTypeId");
    const id = params.get("id");
    if (!roomTypeId && !id) { await roomsPage(); return; }

    let typeName = "Phòng nghỉ", detail = null, factRows = [];
    if (roomTypeId) {
      detail = await api.request("/room-types/" + encodeURIComponent(roomTypeId));
      typeName = detail.name || "Hạng phòng";
      heading.textContent = typeName;
      factRows = [
        ["Hạng phòng", typeName],
        ["Giá tham chiếu", api.money(detail.base_price) + " / đêm"],
        ["Sức chứa tối đa", detail.max_guests ? detail.max_guests + " khách" : "Chưa có thông tin"],
        ["Giường", detail.bed_type ? `${detail.bed_count || 1} (${detail.bed_type})` : "Chưa có thông tin"],
        ["Diện tích", detail.area_sqm ? detail.area_sqm + " m²" : "Chưa có thông tin"],
        ["Số phòng thuộc hạng này", detail.rooms_count != null ? detail.rooms_count + " phòng" : "Chưa có thông tin"],
      ];
    } else {
      const room = await api.request("/rooms/" + encodeURIComponent(id));
      typeName = api.roomType ? api.roomType(room) : (room.room_type || "Phòng nghỉ");
      detail = room.room_type_detail || (typeof room.room_type === "object" ? room.room_type : null);
      heading.textContent = "Phòng " + room.room_number + (typeName ? " — " + typeName : "");
      factRows = [
        ["Số phòng", room.room_number],
        ["Hạng phòng", typeName],
        ["Tầng", room.floor != null ? "Tầng " + room.floor : "Chưa có thông tin"],
        ["Sức chứa tối đa", detail?.max_guests ? detail.max_guests + " khách" : (detail?.max_capacity ? detail.max_capacity + " khách" : "Chưa có thông tin")],
        ["Giường", detail?.bed_type ? `${detail.bed_count || 1} (${detail.bed_type})` : "Chưa có thông tin"],
        ["Diện tích", detail?.area_sqm ? detail.area_sqm + " m²" : "Chưa có thông tin"],
        ["Giá cơ bản", api.money(room.price_per_night) + " / đêm"],
      ];
    }

    document.title = heading.textContent + " | Copy Paste Hotel";
    const layout = make("div", "", "guest-room-detail-layout"), information = make("div", "", "guest-room-detail-info");
    main.append(layout);
    const images = (Array.isArray(detail?.images) ? detail.images : []).filter(image => image?.url);
    if (images.length) {
      const galleryCard = card("Hình ảnh hạng phòng", layout);
      const primary = images.find(img => img.is_primary) || images[0];
      const mainImg = make("img", "", "guest-gallery-main");
      const openImage = button("", () => {
        previousOverflow = document.body.style.overflow;
        viewer.showModal(); document.body.style.overflow = "hidden";
      }, "guest-gallery-open");
      openImage.setAttribute("aria-label", "Xem ảnh phóng lớn — " + typeName);
      openImage.setAttribute("aria-haspopup", "dialog");
      openImage.append(mainImg, make("span", "Xem ảnh phóng lớn", "guest-gallery-open-label"));
      galleryCard.append(openImage);
      let selectedIndex = images.indexOf(primary), previousOverflow = "";
      const thumbButtons = [];
      const viewer = make("dialog", "", "guest-image-viewer");
      viewer.setAttribute("aria-labelledby", "guest-image-viewer-title");
      const viewerHeader = make("div", "", "guest-image-viewer-header"), viewerTitle = make("h2", "Ảnh — " + typeName);
      viewerTitle.id = "guest-image-viewer-title";
      const closeImage = button("Đóng ×", () => viewer.close(), "guest-image-viewer-close");
      closeImage.setAttribute("aria-label", "Đóng trình xem ảnh"); closeImage.setAttribute("autofocus", "");
      viewerHeader.append(viewerTitle, closeImage);
      const stage = make("div", "", "guest-image-viewer-stage"), largeImg = make("img", "", "guest-image-viewer-photo");
      const previousImage = button("‹", () => selectImage(selectedIndex - 1), "guest-image-viewer-arrow");
      const nextImage = button("›", () => selectImage(selectedIndex + 1), "guest-image-viewer-arrow");
      previousImage.setAttribute("aria-label", "Ảnh trước"); nextImage.setAttribute("aria-label", "Ảnh tiếp theo");
      previousImage.hidden = nextImage.hidden = images.length === 1;
      if (images.length === 1) stage.classList.add("is-single");
      stage.append(previousImage, largeImg, nextImage);
      const counter = make("p", "", "guest-image-viewer-count"); counter.setAttribute("role", "status");
      viewer.append(viewerHeader, stage, counter); document.body.append(viewer);
      function selectImage(index) {
        selectedIndex = (index + images.length) % images.length;
        const image = images[selectedIndex];
        mainImg.src = largeImg.src = image.url;
        mainImg.alt = largeImg.alt = image.alt_text || typeName;
        counter.textContent = "Ảnh " + (selectedIndex + 1) + " / " + images.length;
        thumbButtons.forEach((thumb, position) => {
          thumb.classList.toggle("is-active", position === selectedIndex);
          thumb.setAttribute("aria-pressed", String(position === selectedIndex));
        });
      }
      viewer.addEventListener("keydown", event => {
        if (event.key === "Tab") {
          const controls = [...viewer.querySelectorAll("button:not([hidden]):not(:disabled)")];
          const first = controls[0], last = controls[controls.length - 1];
          if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
          else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
          return;
        }
        if (!["ArrowLeft", "ArrowRight"].includes(event.key)) return;
        event.preventDefault(); selectImage(selectedIndex + (event.key === "ArrowRight" ? 1 : -1));
      });
      viewer.addEventListener("close", () => {
        document.body.style.overflow = previousOverflow;
        openImage.focus({ preventScroll: true });
      });
      if (images.length > 1) {
        const thumbs = make("div", "", "guest-gallery-thumbs");
        images.forEach((img, index) => {
          const btn = make("button", "", "guest-gallery-thumb");
          btn.type = "button";
          btn.setAttribute("aria-label", "Chọn ảnh " + (index + 1) + " — " + (img.alt_text || typeName));
          const thumbImg = make("img");
          thumbImg.src = img.url;
          thumbImg.alt = img.alt_text || typeName;
          btn.append(thumbImg);
          btn.addEventListener("click", () => selectImage(index));
          thumbButtons.push(btn);
          thumbs.append(btn);
        });
        galleryCard.append(thumbs);
      }
      selectImage(selectedIndex);
    } else {
      layout.classList.add("guest-room-detail-no-gallery");
    }
    layout.append(information);
    const overview = card(roomTypeId ? "Thông tin hạng phòng" : "Thông tin chi tiết", information);
    facts(factRows, overview);
    if (detail?.description) {
      const descCard = card("Mô tả hạng phòng", information);
      descCard.append(make("p", detail.description));
    }
    const amenities = Array.isArray(detail?.amenities) ? detail.amenities : [];
    if (amenities.length) {
      const amenCard = card("Tiện nghi phòng", information);
      const list = make("ul", "", "guest-amenities");
      amenities.forEach(code => list.append(make("li", amenityLabels[code] || code)));
      amenCard.append(list);
    }
    const preserved = {};
    ["checkIn", "checkOut", "guests", "roomType"].forEach(key => {
      const val = params.get(key);
      if (val) preserved[key] = val;
    });
    const searchQuery = { ...preserved };
    if (typeName && !searchQuery.roomType) searchQuery.roomType = typeName;

    const actions = make("div", "", "guest-actions");
    actions.append(
      link("Tìm ngày trống để đặt", url("rooms", searchQuery), "button button-primary"),
      link("Quay lại danh sách phòng", url("rooms", preserved))
    );
    information.append(actions);
    message("");
  }

  async function init() {
    if (!["rooms", "room-detail"].includes(page)) {
      if (!session.token()) { location.replace(session.authURL("login", location.href).href); return; }
      await session.refresh();
    }
    if (page === "rooms") await roomsPage();
    else if (page === "room-detail") await roomDetailPage();
    else if (page === "booking") await bookingPage();
    else if (page === "my-bookings") await bookingsPage();
    else if (["invoice", "booking-detail", "booking-payment"].includes(page)) await invoicePage();
    else if (["services", "food-menu", "food-cart"].includes(page)) await servicesPage();
    else if (page === "service-history") await servicesPage(true);
    else if (page === "profile") await profilePage();
    else { heading.textContent = "Đánh giá lưu trú"; message("Chức năng đánh giá hiện chưa khả dụng."); main.append(link("Booking của tôi", url("my-bookings"))); }
  }
  init().catch(report);
})();
