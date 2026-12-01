/**
 * Hotel Reservation System - Front Desk Check-in / Check-out Module
 * File: HotelReservation/frontend/staff/js/checkin.js
 * Author: Pham Quang Duy (Staff Frontend Lead)
 *
 * Nghiệp vụ:
 * 1. Check-in: Tiếp nhận khách có đơn confirmed, kiểm tra buồng phòng sẵn sàng, chuyển trạng thái sang checked_in.
 * 2. Check-out: Tính tổng chi phí (tiền phòng + dịch vụ phòng + phụ phí trễ BR-03 - tiền cọc), thu tiền và chuyển phòng sang dirty để dọn dẹp.
 */

document.addEventListener("DOMContentLoaded", function () {
  'use strict';

  // DOM Elements - Shell & Controls
  var sidebarElem = document.getElementById("sidebar");
  var menuToggleBtn = document.getElementById("menu-toggle");
  var backdropElem = document.getElementById("sidebar-backdrop");
  var todayLabelElem = document.getElementById("today-label");
  var refreshBtn = document.getElementById("refresh-btn");
  var toastElem = document.getElementById("toast");

  var retryBtnElem = document.getElementById("retry-btn");

  // Loading & Error States
  var checkinLoadingElem = document.getElementById("checkin-loading");
  var checkinErrorElem = document.getElementById("checkin-error");
  var checkinErrorMsgElem = document.getElementById("checkin-error-msg");

  // Summary Cards
  var statArrivalsElem = document.getElementById("stat-arrivals");
  var statStayingElem = document.getElementById("stat-staying");
  var statDeparturesElem = document.getElementById("stat-departures");

  // Tab & Filters
  var tabAllBtn = document.getElementById("tab-all");
  var tabArrivalBtn = document.getElementById("tab-arrival");
  var tabStayingBtn = document.getElementById("tab-staying");
  var badgeCountAll = document.getElementById("badge-count-all");
  var badgeCountArrival = document.getElementById("badge-count-arrival");
  var badgeCountStaying = document.getElementById("badge-count-staying");
  var searchInputElem = document.getElementById("checkin-search");

  // Table & Empty
  var tableBodyElem = document.getElementById("checkin-table-body");
  var emptyStateElem = document.getElementById("empty-state");

  // Check-in Dialog
  var checkinConfirmDialog = document.getElementById("checkin-confirm-dialog");
  var checkinConfirmBody = document.getElementById("checkin-confirm-body");
  var closeCheckinDialogBtn = document.getElementById("close-checkin-dialog");
  var cancelCheckinBtn = document.getElementById("cancel-checkin-btn");
  var confirmCheckinBtn = document.getElementById("confirm-checkin-btn");

  // Check-out Dialog
  var checkoutDialog = document.getElementById("checkout-dialog");
  var checkoutBody = document.getElementById("checkout-body");
  var closeCheckoutDialogBtn = document.getElementById("close-checkout-dialog");
  var cancelCheckoutBtn = document.getElementById("cancel-checkout-btn");
  var savePartialCheckoutBtn = document.getElementById("save-partial-checkout-btn");
  var confirmCheckoutBtn = document.getElementById("confirm-checkout-btn");

  // State
  var allBookingsCache = [];
  var allRoomsCache = [];
  var currentTab = "all"; // "all" | "arrival" | "staying"
  var activeCheckinBooking = null;
  var activeCheckoutBooking = null;
  var activeInvoicePreview = null;
  var toastTimerId = null;

  // 1. Cập nhật ngày hôm nay
  if (todayLabelElem) {
    try {
      todayLabelElem.textContent = new Intl.DateTimeFormat("vi-VN", {
        weekday: "long",
        day: "2-digit",
        month: "2-digit",
        year: "numeric"
      }).format(new Date());
    } catch (e) {
      todayLabelElem.textContent = new Date().toLocaleDateString("vi-VN");
    }
  }

  // 2. Sidebar Mobile
  function toggleSidebar(isOpen) {
    if (sidebarElem) sidebarElem.classList.toggle("is-open", isOpen);
    if (menuToggleBtn) menuToggleBtn.setAttribute("aria-expanded", String(isOpen));
    if (backdropElem) backdropElem.hidden = !isOpen;
    document.body.classList.toggle("menu-open", isOpen);
  }

  if (menuToggleBtn) {
    menuToggleBtn.addEventListener("click", function () {
      var open = menuToggleBtn.getAttribute("aria-expanded") !== "true";
      toggleSidebar(open);
    });
  }

  if (backdropElem) {
    backdropElem.addEventListener("click", function () {
      toggleSidebar(false);
    });
  }

  // 3. Thử kết nối lại khi lỗi
  if (retryBtnElem) {
    retryBtnElem.addEventListener("click", function () {
      loadAllData();
    });
  }

  // 4. Toast Thông báo
  function showToast(message, type) {
    if (!toastElem) return;
    clearTimeout(toastTimerId);
    toastElem.textContent = message;
    toastElem.className = "toast show " + (type === "error" ? "toast-error" : "toast-success");
    toastElem.hidden = false;
    toastTimerId = setTimeout(function () {
      toastElem.classList.remove("show");
      toastElem.hidden = true;
    }, 3500);
  }

  // 5. Tiện ích Định dạng
  function formatVND(amount) {
    return new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND' }).format(Number(amount) || 0);
  }

  function formatDateVN(dateStr) {
    if (!dateStr) return '—';
    if (typeof StaffAPI !== 'undefined' && StaffAPI.formatDateVN) {
      return StaffAPI.formatDateVN(dateStr);
    }
    var parts = String(dateStr).split('T')[0].split('-');
    if (parts.length === 3) return parts[2] + '/' + parts[1] + '/' + parts[0];
    return dateStr;
  }

  function safeEscape(str) {
    if (str === null || str === undefined) return '';
    return String(str)
      .split('&').join('&amp;')
      .split('<').join('&lt;')
      .split('>').join('&gt;')
      .split('"').join('&quot;')
      .split("'").join('&#39;');
  }

  function getRoomBadgeHTML(room) {
    if (!room) return '<span class="room-badge">—</span>';
    var st = room.status || 'available';
    if (st === 'available') {
      return '<span class="room-badge room-ready">✓ Sẵn sàng</span>';
    } else if (st === 'dirty') {
      return '<span class="room-badge room-dirty">⚠ Cần dọn</span>';
    } else if (st === 'occupied') {
      return '<span class="room-badge room-occupied">● Đang ở</span>';
    } else if (st === 'maintenance') {
      return '<span class="room-badge room-maintenance">✕ Bảo trì</span>';
    }
    return '<span class="room-badge">' + safeEscape(st) + '</span>';
  }

  // 6. Tải dữ liệu chính từ API
  async function loadAllData() {
    if (typeof StaffAPI === 'undefined') return;

    if (checkinLoadingElem) checkinLoadingElem.hidden = false;
    if (checkinErrorElem) checkinErrorElem.hidden = true;

    try {
      var roomResult = await StaffAPI.getRooms();
      var bookingResult = await StaffAPI.getBookings();
      var results = [roomResult, bookingResult];
      allRoomsCache = results[0].data || [];
      allBookingsCache = results[1].data || [];

      // Đồng bộ thông tin phòng vào từng booking nếu chưa có
      for (var i = 0; i < allBookingsCache.length; i++) {
        var b = allBookingsCache[i];
        if (!b.room && b.room_id) {
          var matchedRoom = allRoomsCache.find(function (r) { return r.id === b.room_id; });
          if (matchedRoom) b.room = matchedRoom;
        }
      }

      updateSummaryCounts();
      renderTable();

      if (checkinLoadingElem) checkinLoadingElem.hidden = true;
    } catch (err) {
      if (checkinLoadingElem) checkinLoadingElem.hidden = true;
      if (checkinErrorElem) {
        checkinErrorElem.hidden = false;
        if (checkinErrorMsgElem) {
          checkinErrorMsgElem.textContent = 'Lỗi truy vấn: ' + (err.message || 'Không thể lấy dữ liệu từ máy chủ.');
        }
      }
    }
  }

  // 7. Cập nhật Thống kê
  function updateSummaryCounts() {
    var arrivals = 0;
    var staying = 0;
    var departures = 0;

    var todayStr = StaffAPI.hotelDateKey(0);

    for (var i = 0; i < allBookingsCache.length; i++) {
      var item = allBookingsCache[i];
      if (item.status === 'confirmed') arrivals++;
      if (item.status === 'checked_in') {
        staying++;
        if (item.check_out_date && item.check_out_date <= todayStr) {
          departures++;
        }
      }
    }

    if (statArrivalsElem) statArrivalsElem.textContent = String(arrivals);
    if (statStayingElem) statStayingElem.textContent = String(staying);
    if (statDeparturesElem) statDeparturesElem.textContent = String(departures);

    if (badgeCountAll) badgeCountAll.textContent = String(allBookingsCache.length);
    if (badgeCountArrival) badgeCountArrival.textContent = String(arrivals);
    if (badgeCountStaying) badgeCountStaying.textContent = String(staying);
  }

  // 8. Hiển thị Bảng Dữ Liệu
  function renderTable() {
    if (!tableBodyElem) return;

    var kw = searchInputElem ? searchInputElem.value.trim().toLowerCase() : '';

    var filtered = allBookingsCache.filter(function (b) {
      // Lọc theo Tab
      if (currentTab === 'arrival' && b.status !== 'confirmed') return false;
      if (currentTab === 'staying' && b.status !== 'checked_in') return false;

      // Lọc theo từ khóa
      if (kw) {
        var str = (String(b.booking_code || '') + ' ' +
          String(b.guest_name || '') + ' ' +
          String(b.guest_phone || '') + ' ' +
          StaffAPI.roomLabels(b)).toLowerCase();
        if (str.indexOf(kw) === -1) return false;
      }

      return true;
    });

    if (filtered.length === 0) {
      tableBodyElem.innerHTML = '';
      if (emptyStateElem) {
        emptyStateElem.hidden = false;
        emptyStateElem.textContent = kw
          ? 'Không tìm thấy đơn đặt phòng phù hợp với từ khóa "' + kw + '".'
          : 'Không có đơn đặt phòng nào trong danh mục này.';
      }
      return;
    }

    if (emptyStateElem) emptyStateElem.hidden = true;

    var html = '';
    for (var i = 0; i < filtered.length; i++) {
      var b = filtered[i];
      var roomTitle = StaffAPI.roomLabels(b);
      var roomStatusBadge = StaffAPI.bookingRooms(b).map(function (room) {
        return '<div>' + safeEscape(room.room_number) + ' ' + getRoomBadgeHTML(room) + '</div>';
      }).join('');

      var statusBadge = '';
      if (b.status === 'confirmed') {
        statusBadge = '<span class="status status-confirmed">Đã xác nhận</span>';
      } else if (b.status === 'checked_in') {
        statusBadge = '<span class="status status-checked">Đang lưu trú</span>';
      } else if (b.status === 'checked_out') {
        statusBadge = '<span class="status status-checked" style="background:#f1f5f9; color:#475569;">Đã trả phòng</span>';
      } else if (b.status === 'cancelled') {
        statusBadge = '<span class="status status-cancelled">Đã hủy</span>';
      } else {
        statusBadge = '<span class="status status-pending">Chờ xử lý</span>';
      }

      // Nút Thao tác
      var isBillingOnly = typeof StaffAPI !== 'undefined' && StaffAPI.getCurrentRole() === 'billing';
      var actionBtn = '';
      if (['pending', 'confirmed'].includes(b.status)) {
        actionBtn = isBillingOnly
          ? '<small style="color:var(--text-secondary);">Chờ lễ tân check-in</small>'
          : '<button class="btn-checkin-action action-trigger-checkin" data-id="' + b.id + '" type="button">→ Check-in</button>';
      } else if (b.status === 'checked_in') {
        actionBtn = '<button class="btn-checkout-action action-trigger-checkout" data-id="' + b.id + '" type="button">Thanh toán &amp; Check-out</button>';
        if (!isBillingOnly) {
          actionBtn += ' <button class="btn-checkin-action action-trigger-service" data-id="' + b.id + '" type="button">Ghi dịch vụ</button>';
        }
      } else {
        actionBtn = '<small style="color:var(--text-secondary);">Hoàn tất</small>';
      }

      html += '<tr>' +
        '<td class="booking-code">' + safeEscape(b.booking_code || ('#BK-' + b.id)) + '</td>' +
        '<td><strong>' + safeEscape(b.guest_name || 'Khách vãng lai') + '</strong><br><small style="color:var(--text-secondary);">' + safeEscape(b.guest_phone || '—') + '</small></td>' +
        '<td><strong>' + safeEscape(roomTitle) + '</strong></td>' +
        '<td>' + roomStatusBadge + '</td>' +
        '<td>' + safeEscape(formatDateVN(b.check_in_date)) + '</td>' +
        '<td>' + safeEscape(formatDateVN(b.check_out_date)) + '</td>' +
        '<td>' + statusBadge + '</td>' +
        '<td style="text-align: right;">' + actionBtn + '</td>' +
        '</tr>';
    }

    tableBodyElem.innerHTML = html;
    bindTableActionEvents();
  }

  // 9. Gán sự kiện cho các nút hành động trong bảng
  function bindTableActionEvents() {
    if (!tableBodyElem) return;

    var checkinButtons = tableBodyElem.querySelectorAll(".action-trigger-checkin");
    checkinButtons.forEach(function (btn) {
      btn.addEventListener("click", function () {
        var id = btn.getAttribute("data-id");
        openCheckinDialog(id);
      });
    });

    tableBodyElem.querySelectorAll('.action-trigger-service').forEach(function (button) {
      button.addEventListener('click', function () { openServiceDialog(button.dataset.id); });
    });

    var checkoutButtons = tableBodyElem.querySelectorAll(".action-trigger-checkout");
    checkoutButtons.forEach(function (btn) {
      btn.addEventListener("click", function () {
        var id = btn.getAttribute("data-id");
        openCheckoutDialog(id);
      });
    });
  }

  // 10. Mở Modal Check-in
  var serviceDialog = document.getElementById('staff-room-service-dialog');
  var serviceForm = document.getElementById('staff-room-service-form');
  var serviceError = document.getElementById('staff-room-service-error');
  var serviceSubmit = serviceForm.querySelector('[type="submit"]');
  var serviceAdd = document.getElementById('staff-service-add');
  var serviceItems = document.getElementById('staff-service-items');
  var serviceTotal = document.getElementById('staff-service-total');
  var serviceCatalog = [];
  var selectedServiceItems = [];
  var serviceSending = false;
  var serviceLoadVersion = 0;
  var serviceBookingId;

  function validServiceQuantity(value) {
    return Number.isSafeInteger(Number(value)) && Number(value) > 0;
  }

  function updateServiceTotal() {
    var valid = selectedServiceItems.every(function (item) { return validServiceQuantity(item.quantity); });
    serviceTotal.textContent = valid ? formatVND(selectedServiceItems.reduce(function (total, item) {
      return total + Number(item.service.price) * Number(item.quantity);
    }, 0)) : '— (số lượng không hợp lệ)';
    serviceSubmit.disabled = serviceSending || !selectedServiceItems.length || !valid || !serviceForm.elements.room.value;
  }

  function renderServiceItems() {
    serviceItems.innerHTML = selectedServiceItems.map(function (item) {
      var id = item.service.id;
      return '<div style="display:grid; gap:6px; margin-bottom:12px">' +
        '<label for="staff-service-qty-' + id + '">' + safeEscape(item.service.name) + ' · ' + formatVND(item.service.price) + ' — Số lượng</label>' +
        '<input id="staff-service-qty-' + id + '" data-service-quantity="' + id + '" type="number" min="1" step="1" max="9007199254740991" required value="' + safeEscape(item.quantity) + '">' +
        '<button class="button button-outline" type="button" data-service-remove="' + id + '">Xóa ' + safeEscape(item.service.name) + '</button></div>';
    }).join('') || '<p>Chưa chọn dịch vụ nào.</p>';
    Array.from(serviceForm.elements.service.options).forEach(function (option) {
      option.disabled = selectedServiceItems.some(function (item) { return String(item.service.id) === option.value; });
    });
    var next = Array.from(serviceForm.elements.service.options).find(function (option) { return !option.disabled; });
    serviceForm.elements.service.value = next ? next.value : '';
    serviceAdd.disabled = serviceSending || !next;
    updateServiceTotal();
  }

  async function openServiceDialog(id) {
    if (serviceSending) return;
    var booking = allBookingsCache.find(function (item) { return String(item.id) === id; });
    if (!booking || booking.status !== 'checked_in') return;
    var version = ++serviceLoadVersion;
    serviceBookingId = booking.id;
    selectedServiceItems = [];
    serviceCatalog = [];
    serviceForm.reset();
    document.getElementById('staff-service-booking').textContent = 'Đặt phòng: ' + booking.booking_code + ' · ' + booking.guest_name;
    serviceForm.elements.room.replaceChildren(...StaffAPI.bookingRooms(booking).map(function (room) {
      return new Option(room.room_number, room.id);
    }));
    serviceForm.elements.service.replaceChildren();
    renderServiceItems();
    serviceError.textContent = '';
    serviceSubmit.disabled = true;
    serviceDialog.showModal();
    try {
      var result = await StaffAPI.getServices();
      if (version !== serviceLoadVersion || !serviceDialog.open) return;
      var services = Array.isArray(result.data) ? result.data : result.data.data;
      serviceCatalog = services;
      serviceForm.elements.service.replaceChildren(...services.map(function (service) {
        return new Option(service.name + ' · ' + formatVND(service.price), service.id);
      }));
      renderServiceItems();
      if (!services.length) serviceError.textContent = 'Danh mục dịch vụ đang trống.';
    } catch (error) {
      if (version !== serviceLoadVersion || !serviceDialog.open) return;
      serviceError.textContent = error.message;
    }
  }

  serviceAdd.addEventListener('click', function () {
    if (serviceSending) return;
    var service = serviceCatalog.find(function (item) { return String(item.id) === serviceForm.elements.service.value; });
    if (!service || selectedServiceItems.some(function (item) { return item.service.id === service.id; })) return;
    selectedServiceItems.push({ service: service, quantity: '1' });
    renderServiceItems();
  });
  serviceItems.addEventListener('input', function (event) {
    if (serviceSending) return;
    var item = selectedServiceItems.find(function (item) { return String(item.service.id) === event.target.dataset.serviceQuantity; });
    if (item) item.quantity = event.target.value;
    updateServiceTotal();
  });
  serviceItems.addEventListener('click', function (event) {
    if (serviceSending) return;
    var button = event.target.closest('[data-service-remove]');
    if (!button) return;
    selectedServiceItems = selectedServiceItems.filter(function (item) { return String(item.service.id) !== button.dataset.serviceRemove; });
    renderServiceItems();
  });
  serviceForm.addEventListener('change', function (event) {
    if (event.target.name === 'room') updateServiceTotal();
  });
  serviceDialog.addEventListener('cancel', function (event) { if (serviceSending) event.preventDefault(); });
  document.getElementById('staff-service-cancel').addEventListener('click', function () { if (!serviceSending) serviceDialog.close(); });
  serviceForm.addEventListener('submit', async function (event) {
    event.preventDefault();
    if (serviceSending || !serviceDialog.open) return;
    if (!selectedServiceItems.length || selectedServiceItems.some(function (item) { return !validServiceQuantity(item.quantity); })) {
      serviceError.textContent = 'Chọn ít nhất một dịch vụ; số lượng từng món phải là số nguyên dương hợp lệ.';
      return;
    }
    var booking = allBookingsCache.find(function (item) { return item.id === serviceBookingId; });
    var roomId = Number(serviceForm.elements.room.value);
    if (!booking || !StaffAPI.bookingRooms(booking).some(function (room) { return room.id === roomId; })) {
      serviceError.textContent = 'Vui lòng chọn phòng thuộc đơn đặt phòng này.';
      return;
    }
    serviceSending = true;
    Array.from(serviceForm.elements).forEach(function (element) { element.disabled = true; });
    serviceSubmit.textContent = 'Đang gửi...';
    serviceError.textContent = '';
    try {
      await StaffAPI.createServiceOrder({
        booking_id: serviceBookingId,
        room_id: roomId,
        items: selectedServiceItems.map(function (item) {
          return { service_id: Number(item.service.id), quantity: Number(item.quantity) };
        }),
        charge_to_room: true
      });
      serviceDialog.close();
      showToast('Đã ghi dịch vụ vào phòng được chọn.', 'success');
    } catch (error) {
      serviceError.textContent = 'Không thể tạo đơn dịch vụ: ' + (error.message || 'Vui lòng thử lại.') + ' Các lựa chọn được giữ nguyên để thử lại.';
    } finally {
      serviceSending = false;
      Array.from(serviceForm.elements).forEach(function (element) { element.disabled = false; });
      serviceAdd.disabled = !Array.from(serviceForm.elements.service.options).some(function (option) { return !option.disabled; });
      serviceSubmit.textContent = 'Xác nhận tạo đơn dịch vụ';
      updateServiceTotal();
    }
  });

  function openCheckinDialog(bookingId) {
    activeCheckinBooking = allBookingsCache.find(function (b) { return String(b.id) === String(bookingId); });
    if (!activeCheckinBooking || !checkinConfirmBody || !checkinConfirmDialog) return;

    var rooms = StaffAPI.bookingRooms(activeCheckinBooking);
    var unavailable = rooms.filter(function (room) { return room.status !== 'available'; });
    var receivedDeposit = activeCheckinBooking.deposit_received_at ? Number(activeCheckinBooking.deposit_paid_amount) || 0 : 0;
    var needsDeposit = Number(activeCheckinBooking.deposit_amount) > 0 && !activeCheckinBooking.deposit_received_at;
    var warningHtml = unavailable.length
      ? '<p>Phòng chưa sẵn sàng: ' + safeEscape(unavailable.map(function (room) { return room.room_number; }).join(', ')) + '</p>'
      : '';
    var content = warningHtml +
      '<div class="detail-grid" style="margin-bottom: 16px;">' +
      '<div class="detail-item"><span class="detail-label">Mã đặt phòng</span><strong class="detail-value booking-code">' + safeEscape(activeCheckinBooking.booking_code) + '</strong></div>' +
      '<div class="detail-item"><span class="detail-label">Khách hàng</span><strong class="detail-value">' + safeEscape(activeCheckinBooking.guest_name) + '</strong></div>' +
      '<div class="detail-item"><span class="detail-label">Số điện thoại</span><strong class="detail-value">' + safeEscape(activeCheckinBooking.guest_phone || '—') + '</strong></div>' +
      '<div class="detail-item"><span class="detail-label">Phòng tiếp nhận</span><strong class="detail-value">' + safeEscape(StaffAPI.roomLabels(activeCheckinBooking)) + '</strong></div>' +
      '<div class="detail-item"><span class="detail-label">Thời gian lưu trú</span><strong class="detail-value">' + safeEscape(formatDateVN(activeCheckinBooking.check_in_date)) + ' → ' + safeEscape(formatDateVN(activeCheckinBooking.check_out_date)) + '</strong></div>' +
      '<div class="detail-item"><span class="detail-label">Cọc yêu cầu</span><strong class="detail-value" style="color:#0b6b3a;">' + safeEscape(formatVND(activeCheckinBooking.deposit_amount)) + '</strong></div>' +
      '<div class="detail-item"><span class="detail-label">Cọc đã nhận (được xác nhận)</span><strong class="detail-value">' + formatVND(receivedDeposit) + '</strong></div>' +
      '</div>' +
      '<p style="font-size: 12px; color: var(--text-secondary); margin: 0;">' +
      'Thủ tục nhận phòng tiêu chuẩn bắt đầu từ <strong>14:00</strong>. Khi xác nhận, phòng sẽ được cập nhật trạng thái <strong>Đang sử dụng (Occupied)</strong>.' +
      '</p>';

    checkinConfirmBody.innerHTML = content;
    if (needsDeposit) {
      var depositButton = document.createElement('button');
      depositButton.type = 'button';
      depositButton.className = 'button';
      depositButton.textContent = 'Xác nhận đã thu cọc';
      checkinConfirmBody.append(depositButton);
      depositButton.addEventListener('click', async function () {
        depositButton.disabled = true;
        try {
          var result = await StaffAPI.confirmDeposit(bookingId);
          Object.assign(activeCheckinBooking, result.data);
          checkinConfirmDialog.close();
          openCheckinDialog(bookingId);
        } catch (error) {
          showToast(error.message, 'error');
          depositButton.disabled = false;
        }
      });
    }
    if (confirmCheckinBtn) confirmCheckinBtn.disabled = Boolean(unavailable.length || needsDeposit);
    checkinConfirmDialog.showModal();
  }

  // Xác nhận Check-in
  if (confirmCheckinBtn) {
    confirmCheckinBtn.addEventListener("click", async function () {
      if (!activeCheckinBooking || typeof StaffAPI === 'undefined') return;
      confirmCheckinBtn.disabled = true;
      confirmCheckinBtn.textContent = 'Đang xử lý...';

      try {
        await StaffAPI.checkInBooking(activeCheckinBooking.id);
        showToast('Check-in thành công cho khách ' + activeCheckinBooking.guest_name + '! Phòng đã chuyển sang Occupied.', 'success');
        if (checkinConfirmDialog) checkinConfirmDialog.close();
        loadAllData();
      } catch (err) {
        showToast('Lỗi Check-in: ' + (err.message || 'Không thể cập nhật'), 'error');
      } finally {
        confirmCheckinBtn.disabled = false;
        confirmCheckinBtn.textContent = '✓ Xác nhận Nhận Phòng';
      }
    });
  }

  if (cancelCheckinBtn) {
    cancelCheckinBtn.addEventListener("click", function () {
      if (checkinConfirmDialog) checkinConfirmDialog.close();
    });
  }
  if (closeCheckinDialogBtn) {
    closeCheckinDialogBtn.addEventListener("click", function () {
      if (checkinConfirmDialog) checkinConfirmDialog.close();
    });
  }

  // 11. Mở Modal Check-out & Xem trước Hóa đơn
  function renderCheckoutReceipt(booking, preview) {
    var roomCharge = Number(preview.room_charges ?? booking.total_room_amount) || 0;
    var serviceCharge = Number(preview.service_charges) || 0;
    var lateFee = Number(preview.late_checkout_fee) || 0;
    var otherSurcharges = Number(preview.other_surcharges) || 0;
    var depositDeducted = Number(preview.deposit_deducted) || 0;
    var netPayable = Number(preview.remaining ?? preview.total_amount);
    var alreadyPaid = Math.max(0, Math.round(((Number(preview.total_amount) || 0) - netPayable) * 100) / 100);
    var hasPayments = Boolean(preview.has_payments) || alreadyPaid > 0.005;
    var receivedDeposit = booking.deposit_received_at ? Number(booking.deposit_paid_amount) || 0 : 0;

    var blockers = Array.isArray(preview.blocking_service_orders) ? preview.blocking_service_orders : [];
    var blockersHtml = '';
    if (blockers.length > 0) {
      blockersHtml = '<div class="checkout-blockers-alert" style="background:#fef2f2; border:1px solid #fecaca; color:#991b1b; padding:10px 12px; border-radius:6px; margin-bottom:12px; font-size:13px;">' +
        '<strong>Chưa thể Check-out — còn đơn dịch vụ cần xử lý:</strong>' +
        '<ul style="margin:6px 0 0 18px; padding:0;">' +
        blockers.map(function (b) {
          var code = b.order_code || ('#' + b.id);
          return '<li><strong>' + safeEscape(code) + '</strong>: ' + safeEscape(b.reason || b.status) + '</li>';
        }).join('') +
        '</ul>' +
        '</div>';
    }

    var receiptHtml = blockersHtml + '<div class="checkout-receipt">' +
      '<div class="receipt-header">' +
      '<h3>BẢNG KÊ XEM TRƯỚC TRẢ PHÒNG</h3>' +
      '<p>Khách hàng: <strong>' + safeEscape(booking.guest_name) + '</strong> | Mã: ' + safeEscape(booking.booking_code) + '</p>' +
      '<p>Phòng: ' + safeEscape(StaffAPI.roomLabels(booking)) + '</p>' +
      '</div>' +
      '<div class="receipt-row"><span>Tiền phòng:</span><strong>' + formatVND(roomCharge) + '</strong></div>' +
      '<div class="receipt-row"><span>Dịch vụ phát sinh (F&amp;B / Minibar / Spa):</span><strong>' + formatVND(serviceCharge) + '</strong></div>';

    if (lateFee > 0) {
      receiptHtml += '<div class="receipt-row receipt-late-fee"><span>Phụ phí Check-out trễ (BR-07):</span><strong>+' + formatVND(lateFee) + '</strong></div>';
    }

    receiptHtml +=
      '<div class="receipt-row" style="align-items:center; gap:8px;">' +
        '<label for="checkout-other-surcharges">Phụ thu khác (VND):</label>' +
        '<span style="display:inline-flex; gap:6px; align-items:center;">' +
          '<input id="checkout-other-surcharges" type="number" min="0" step="1000" value="' + otherSurcharges + '"' +
            (hasPayments ? ' disabled title="Hóa đơn đã phát sinh thanh toán, không thể đổi phụ thu"' : '') +
            ' style="width:120px; padding:4px 8px; border:1px solid var(--color-border); text-align:right;">' +
          (!hasPayments ? '<button type="button" class="button button-outline button-small" id="apply-surcharge-btn">Áp dụng</button>' : '') +
        '</span>' +
      '</div>' +
      '<div class="receipt-row"><span>Thuế VAT:</span><strong>' + formatVND(preview.tax_amount) + '</strong></div>' +
      '<div class="receipt-row"><span>Tổng chi phí gồm thuế (trước cọc):</span><strong>' + formatVND((Number(preview.total_amount) || 0) + depositDeducted) + '</strong></div>' +
      '<div class="receipt-row receipt-discount"><span>Cọc dự kiến khấu trừ:</span><strong>-' + formatVND(depositDeducted) + '</strong></div>' +
      '<div class="receipt-row"><span>Cọc đã nhận (được xác nhận):</span><strong>' + formatVND(receivedDeposit) + '</strong></div>' +
      '<div class="receipt-row"><span>Phải thanh toán sau cọc:</span><strong>' + formatVND(preview.total_amount) + '</strong></div>' +
      '<div class="receipt-row"><span>Đã thanh toán phần sau cọc:</span><strong>' + formatVND(alreadyPaid) + '</strong></div>' +
      '<div class="receipt-row total-due"><span>Còn phải thu:</span><strong style="font-size: 18px; color: var(--color-ink);">' + formatVND(netPayable) + '</strong></div>' +
      '<div class="receipt-row"><span>Tổng đã thu gồm cọc (được xác nhận):</span><strong>' + formatVND(receivedDeposit + alreadyPaid) + '</strong></div>' +
      '<p>Bảng kê xem trước; cọc dự kiến khấu trừ không phải chứng từ thu tiền.</p>' +
      '</div>' +
      '<div class="payment-method-group">' +
      '<label for="checkout-pay-amount">Số tiền thu đợt này (VND):</label>' +
      '<input id="checkout-pay-amount" type="number" min="0" max="' + netPayable + '" step="1000" value="' + netPayable + '" style="width:100%; padding:8px 10px; border:1px solid var(--color-border); margin-bottom:10px; font-weight:600;">' +
      '<label>Phương thức thanh toán:</label>' +
      '<div class="payment-options">' +
      '<label class="payment-option-label"><input type="radio" name="checkout_pay_method" value="cash" checked> <span>Tiền mặt</span></label>' +
      '<label class="payment-option-label"><input type="radio" name="checkout_pay_method" value="credit_card"> <span>Thẻ (POS)</span></label>' +
      '<label class="payment-option-label"><input type="radio" name="checkout_pay_method" value="bank_transfer"> <span>Chuyển khoản QR</span></label>' +
      '</div>' +
      '</div>' +
      '<p style="font-size: 11px; color: var(--text-secondary); margin: 0;">' +
      'Lưu ý: Có thể lưu hóa đơn / thu một phần, hoặc thu đủ để Check-out và chuyển phòng sang <strong>Cần dọn (Dirty)</strong>.' +
      '</p>';

    checkoutBody.innerHTML = receiptHtml;

    var applySurchargeBtn = document.getElementById('apply-surcharge-btn');
    if (applySurchargeBtn) {
      applySurchargeBtn.addEventListener('click', async function () {
        var input = document.getElementById('checkout-other-surcharges');
        var surchargeVal = Math.max(0, Number(input ? input.value : 0) || 0);
        applySurchargeBtn.disabled = true;
        try {
          var updatedRes = await StaffAPI.getInvoicePreview(booking.id, surchargeVal);
          activeInvoicePreview = updatedRes.data || {};
          renderCheckoutReceipt(booking, activeInvoicePreview);
          showToast('Đã cập nhật tạm tính phụ thu ' + formatVND(surchargeVal) + '.', 'success');
        } catch (err) {
          showToast('Lỗi cập nhật phụ thu: ' + (err.message || 'Thất bại'), 'error');
          applySurchargeBtn.disabled = false;
        }
      });
    }
  }

  async function openCheckoutDialog(bookingId) {
    activeCheckoutBooking = allBookingsCache.find(function (b) { return String(b.id) === String(bookingId); });
    if (!activeCheckoutBooking || !checkoutBody || !checkoutDialog || typeof StaffAPI === 'undefined') return;

    activeInvoicePreview = null;
    if (confirmCheckoutBtn) confirmCheckoutBtn.disabled = true;
    if (savePartialCheckoutBtn) savePartialCheckoutBtn.disabled = true;
    checkoutBody.innerHTML = '<div class="loading-state"><div class="loading-spinner"></div><span>Đang đối chiếu số liệu hóa đơn &amp; dịch vụ...</span></div>';
    checkoutDialog.showModal();

    try {
      var previewRes = await StaffAPI.getInvoicePreview(activeCheckoutBooking.id);
      activeInvoicePreview = previewRes.data || {};
      renderCheckoutReceipt(activeCheckoutBooking, activeInvoicePreview);
      if (confirmCheckoutBtn) confirmCheckoutBtn.disabled = false;
      if (savePartialCheckoutBtn) savePartialCheckoutBtn.disabled = false;
    } catch (err) {
      checkoutBody.innerHTML = '<div class="error-state"><h3>Không thể tạo hóa đơn xem trước</h3><p>' + safeEscape(err.message) + '</p></div>';
    }
  }

  // Xác nhận Check-out hoặc Thu một phần / Lưu hóa đơn
  var pendingCheckoutAttempt = null;
  async function submitCheckoutAction(finalizeCheckout) {
    if (!activeCheckoutBooking || !activeInvoicePreview) return;
    var selectedMethodElem = document.querySelector('input[name="checkout_pay_method"]:checked');
    var payMethod = selectedMethodElem ? selectedMethodElem.value : 'cash';
    var surchargeElem = document.getElementById('checkout-other-surcharges');
    var payAmountElem = document.getElementById('checkout-pay-amount');

    var surchargeValue = surchargeElem && !surchargeElem.disabled
      ? Math.max(0, Number(surchargeElem.value) || 0)
      : Number(activeInvoicePreview.other_surcharges || 0);

    // Nếu người dùng vừa đổi phụ thu mà chưa bấm "Áp dụng", đồng bộ lại preview trước khi thu tiền
    if (surchargeElem && !surchargeElem.disabled && Math.abs(surchargeValue - Number(activeInvoicePreview.other_surcharges || 0)) >= 0.005) {
      var refreshed = await StaffAPI.getInvoicePreview(activeCheckoutBooking.id, surchargeValue);
      activeInvoicePreview = refreshed.data || {};
      renderCheckoutReceipt(activeCheckoutBooking, activeInvoicePreview);
    }

    var netRemaining = Number(activeInvoicePreview.remaining ?? activeInvoicePreview.total_amount) || 0;
    var payAmount = payAmountElem ? Number(payAmountElem.value) : netRemaining;
    if (!Number.isFinite(payAmount) || payAmount < 0 || payAmount > netRemaining + 0.005) {
      showToast('Số tiền thu phải từ 0đ đến ' + formatVND(netRemaining) + '.', 'error');
      return;
    }
    if (finalizeCheckout && payAmount + 0.005 < netRemaining) {
      showToast('Để Check-out hoàn tất cần thu đủ ' + formatVND(netRemaining) + '. Hãy dùng nút "Lưu HĐ / Thu một phần".', 'error');
      return;
    }

    if (confirmCheckoutBtn) confirmCheckoutBtn.disabled = true;
    if (savePartialCheckoutBtn) savePartialCheckoutBtn.disabled = true;

    try {
      var attemptKey = String(activeCheckoutBooking.id) + '|' + String(payAmount) + '|' + payMethod + '|' + String(finalizeCheckout);
      if (!pendingCheckoutAttempt || pendingCheckoutAttempt.key !== attemptKey) {
        pendingCheckoutAttempt = {
          key: attemptKey,
          code: StaffAPI.generateTransactionCode('CHK')
        };
      }
      var res = await StaffAPI.checkOutBooking(activeCheckoutBooking.id, activeInvoicePreview, payMethod, pendingCheckoutAttempt.code, {
        other_surcharges: surchargeValue,
        pay_amount: payAmount,
        finalize: finalizeCheckout
      });
      pendingCheckoutAttempt = null;

      if (res && res.partial) {
        showToast(res.message || 'Đã lưu hóa đơn và ghi nhận thu một phần.', 'success');
      } else {
        showToast('Check-out thành công cho khách ' + activeCheckoutBooking.guest_name + '! Phòng đã chuyển sang Cần dọn (Dirty).', 'success');
      }
      if (checkoutDialog) checkoutDialog.close();
      loadAllData();
    } catch (err) {
      showToast('Lỗi thanh toán / Check-out: ' + (err.message || 'Không thể hoàn tất'), 'error');
    } finally {
      if (confirmCheckoutBtn) confirmCheckoutBtn.disabled = false;
      if (savePartialCheckoutBtn) savePartialCheckoutBtn.disabled = false;
    }
  }

  if (confirmCheckoutBtn) {
    confirmCheckoutBtn.addEventListener("click", function () { submitCheckoutAction(true); });
  }
  if (savePartialCheckoutBtn) {
    savePartialCheckoutBtn.addEventListener("click", function () { submitCheckoutAction(false); });
  }

  if (cancelCheckoutBtn) {
    cancelCheckoutBtn.addEventListener("click", function () {
      if (checkoutDialog) checkoutDialog.close();
    });
  }
  if (closeCheckoutDialogBtn) {
    closeCheckoutDialogBtn.addEventListener("click", function () {
      if (checkoutDialog) checkoutDialog.close();
    });
  }

  // 12. Xử lý Chuyển Tab
  function setActiveTab(tabKey, targetBtn) {
    currentTab = tabKey;
    [tabAllBtn, tabArrivalBtn, tabStayingBtn].forEach(function (btn) {
      if (btn) {
        btn.classList.remove('is-active');
        btn.setAttribute('aria-selected', 'false');
      }
    });
    if (targetBtn) {
      targetBtn.classList.add('is-active');
      targetBtn.setAttribute('aria-selected', 'true');
    }
    renderTable();
  }

  if (tabAllBtn) {
    tabAllBtn.addEventListener("click", function () { setActiveTab('all', tabAllBtn); });
  }
  if (tabArrivalBtn) {
    tabArrivalBtn.addEventListener("click", function () { setActiveTab('arrival', tabArrivalBtn); });
  }
  if (tabStayingBtn) {
    tabStayingBtn.addEventListener("click", function () { setActiveTab('staying', tabStayingBtn); });
  }

  // 13. Tìm kiếm
  if (searchInputElem) {
    searchInputElem.addEventListener("input", function () {
      renderTable();
    });
  }

  // 14. Nút Tải Lại
  if (refreshBtn) {
    refreshBtn.addEventListener("click", function () {
      refreshBtn.innerHTML = '<span aria-hidden="true">↻</span> Đang tải...';
      loadAllData().finally(function () {
        refreshBtn.innerHTML = '<span aria-hidden="true">✓</span> Đã làm mới';
        setTimeout(function () {
          refreshBtn.innerHTML = '<span aria-hidden="true">↻</span> Tải lại danh sách';
        }, 1200);
      });
    });
  }

  // Khởi động
  Promise.resolve(window.staffSessionReady).finally(function () {
    loadAllData();
  });
});
