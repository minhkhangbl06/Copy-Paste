/**
 * Hotel Reservation System - Staff API Client Module
 * File: HotelReservation/frontend/staff/js/api.js
 * Author: Pham Quang Duy (Staff Frontend)
 *
 * Quy tắc kiến trúc:
 * 1. Luôn kết nối trực tiếp Backend Laravel API.
 * 2. Khi API lỗi, trả về lỗi rõ ràng để UI hiển thị và cho phép thử lại.
 * 3. Tuân thủ chuẩn Response của dự án: { status: "success"|"error", message: "...", data: {...} }
 */

(function (root, factory) {
  if (typeof define === 'function' && define.amd) {
    define([], factory);
  } else if (typeof module === 'object' && module.exports) {
    module.exports = factory();
  } else {
    root.StaffAPI = factory();
  }
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  // Cấu hình URL Backend Laravel (tập trung tại window.STAFF_API_BASE_URL trong js/config.js)
  var DEFAULT_API_BASE = (typeof window !== 'undefined' && window.STAFF_API_BASE_URL)
    ? String(window.STAFF_API_BASE_URL).replace(/\/+$/, '')
    : 'http://127.0.0.1:8000/api';
  function generateTransactionCode(prefix) {
    var tag = prefix || 'TX';
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
      return tag + '-' + crypto.randomUUID();
    }
    return tag + '-' + Date.now() + '-' + Math.random().toString(36).slice(2, 10).toUpperCase();
  }

  function dateKey(value) {
    if (typeof value !== 'string') return '';
    var trimmed = value.trim();
    if (!trimmed) return '';
    if (/^\d{4}-\d{2}-\d{2}$/.test(trimmed)) return trimmed;
    if (/T.*(?:Z|[+-]\d{2}:?\d{2})$/i.test(trimmed)) {
      var parsed = new Date(trimmed);
      if (!isNaN(parsed.getTime())) {
        return new Intl.DateTimeFormat('en-CA', {
          timeZone: 'Asia/Ho_Chi_Minh',
          year: 'numeric',
          month: '2-digit',
          day: '2-digit'
        }).format(parsed);
      }
    }
    return trimmed.slice(0, 10);
  }

  function hotelDateKey(offsetDays, referenceDate) {
    var base = referenceDate instanceof Date ? referenceDate : new Date();
    var shifted = new Date(base.getTime() + (Number(offsetDays) || 0) * 86400000);
    return new Intl.DateTimeFormat('en-CA', {
      timeZone: 'Asia/Ho_Chi_Minh',
      year: 'numeric',
      month: '2-digit',
      day: '2-digit'
    }).format(shifted);
  }

  function formatDateVN(value) {
    var key = dateKey(value);
    if (!key) return '—';
    var parts = key.split('-');
    return parts.length === 3 ? (parts[2] + '/' + parts[1] + '/' + parts[0]) : key;
  }

  function roomTypeName(room) {
    if (!room) return '';
    if (room.room_type && typeof room.room_type === 'object') {
      return String(room.room_type.name || room.room_type.title || '');
    }
    if (room.room_type) return String(room.room_type);
    if (room.room_type_detail && room.room_type_detail.name) return String(room.room_type_detail.name);
    return '';
  }

  function bookingRooms(booking) {
    var links = booking.booking_rooms || [];
    if (links.length) return links.map(function (link) { return link.room; }).filter(Boolean);
    return booking.rooms && booking.rooms.length ? booking.rooms : (booking.room ? [booking.room] : []);
  }

  function roomLabels(booking) {
    return bookingRooms(booking).map(function (room) { return room.room_number; }).join(', ') ||
      (booking.room_id ? '#' + booking.room_id : '—');
  }

  try {
    [
      'hotel_staff_mock_mode',
      'hotel_staff_mock_bookings',
      'hotel_staff_mock_rooms',
      'hotel_staff_mock_services',
      'hotel_staff_mock_orders',
      'hotel_staff_mock_invoices'
    ].forEach(function (key) {
      if (typeof localStorage !== 'undefined' && localStorage.getItem(key) !== null) {
        localStorage.removeItem(key);
      }
    });
  } catch (e) {}

  /**
   * ==========================================
   * HTTP CLIENT GỌI API BACKEND
   * ==========================================
   */
  async function requestAPI(endpoint, options) {
    if (typeof window !== 'undefined' && window.staffSessionReady) {
      if (!(await window.staffSessionReady)) {
        throw new Error('Phiên đăng nhập chưa được xác thực.');
      }
    }

    options = options || {};
    var isFormData = typeof FormData !== 'undefined' && options.body instanceof FormData;
    var url = endpoint.indexOf('http') === 0 ? endpoint : DEFAULT_API_BASE + endpoint;
    var defaultHeaders = {
      'Accept': 'application/json'
    };
    if (!isFormData) {
      defaultHeaders['Content-Type'] = 'application/json';
    }

    var token = sessionStorage.getItem('hotel_staff_token');
    if (token && new URL(url).origin === new URL(DEFAULT_API_BASE).origin) {
      defaultHeaders.Authorization = 'Bearer ' + token;
    }
    var config = Object.assign({}, options, {
      headers: Object.assign({}, defaultHeaders, options.headers || {})
    });

    var controller = new AbortController();
    var timeoutId = setTimeout(function () { controller.abort(); }, 7000);
    config.signal = controller.signal;

    try {
      var response = await fetch(url, config);
      clearTimeout(timeoutId);

      var contentType = response.headers.get('content-type') || '';
      var data = null;
      if (contentType.indexOf('application/json') !== -1) {
        data = await response.json();
      } else {
        throw new Error('Máy chủ trả về dữ liệu không hợp lệ. Vui lòng thử lại.');
      }

      if (!response.ok) {
        var errorMsg = data && data.message ? data.message : 'Không thể xử lý yêu cầu. Vui lòng thử lại.';
        var err = new Error(errorMsg);
        err.status = response.status;
        err.data = data;
        throw err;
      }

      return data;
    } catch (error) {
      clearTimeout(timeoutId);
      if (error.name === 'AbortError') {
        var timeoutErr = new Error('Yêu cầu máy chủ vượt quá thời gian chờ (Timeout 7s).');
        timeoutErr.status = 408;
        throw timeoutErr;
      }
      throw error;
    }
  }

  /**
   * ==========================================
   * 4. BUSINESS LOGIC BR-06 (CANCELLATION)
   * Kế thừa đúng Báo cáo Cuối kỳ Chương 3 & 10
   * ==========================================
   */
  function calculateBR06Refund(booking) {
    if (!booking || !booking.check_in_date) {
      return { hoursRemaining: 0, refundRate: 0, refundPercentText: '0%', refundAmount: 0, ruleCode: 'INVALID' };
    }

    var checkInDateTime = new Date(dateKey(booking.check_in_date) + 'T14:00:00+07:00');
    var now = new Date();
    var diffMs = checkInDateTime.getTime() - now.getTime();
    var diffHours = diffMs / (1000 * 60 * 60);

    var refundRate = 0.0;
    var ruleCode = 'UT-CAN-03';
    var ruleDescription = 'Hủy dưới 24h hoặc No-show: Không hoàn tiền';

    if (diffHours >= 48) {
      refundRate = 1.0;
      ruleCode = 'UT-CAN-01';
      ruleDescription = 'Hủy trước hoặc đúng 48 giờ: Hoàn 100% tiền cọc';
    } else if (diffHours >= 24) {
      refundRate = 0.5;
      ruleCode = 'UT-CAN-02';
      ruleDescription = 'Hủy từ 24h đến dưới 48 giờ: Hoàn 50% tiền cọc';
    } else {
      refundRate = 0.0;
      ruleCode = 'UT-CAN-03';
      ruleDescription = 'Hủy dưới 24h hoặc No-show: Không hoàn tiền';
    }

    var hasConfirmedDeposit = Boolean(booking.deposit_received_at);
    var paidDeposit = hasConfirmedDeposit
      ? Number(booking.deposit_paid_amount != null ? booking.deposit_paid_amount : booking.deposit_amount) || 0
      : 0;
    var deposit = Math.max(0, paidDeposit);
    var refundAmount = Math.round(deposit * refundRate);

    return {
      hoursRemaining: Math.round(diffHours * 10) / 10,
      refundRate: refundRate,
      refundPercentText: Math.round(refundRate * 100) + '%',
      depositAmount: deposit,
      refundAmount: refundAmount,
      ruleCode: ruleCode,
      ruleDescription: ruleDescription
    };
  }

  /**
   * ==========================================
   * 5. TÍNH TIỀN PHÒNG VÀ TIỀN CỌC (BR-04, BR-05)
   * ==========================================
   */
  function calculateStayCost(room, checkInDateStr, checkOutDateStr) {
    if (!room || !checkInDateStr || !checkOutDateStr) {
      return { nights: 0, totalAmount: 0, depositAmount: 0 };
    }

    var checkIn = new Date(checkInDateStr + 'T00:00:00');
    var checkOut = new Date(checkOutDateStr + 'T00:00:00');
    var nights = Math.round((checkOut - checkIn) / (1000 * 60 * 60 * 24));

    if (nights <= 0) {
      return { nights: 0, totalAmount: 0, depositAmount: 0 };
    }

    var basePrice = Number(room.price_per_night) || 0;
    var totalRoomAmount = 0;
    var cur = new Date(checkIn);

    for (var i = 0; i < nights; i++) {
      var day = cur.getDay(); // 5 = Thứ sáu, 6 = Thứ bảy
      var isWeekend = (day === 5 || day === 6);
      var nightRate = isWeekend ? (basePrice * 1.15) : basePrice;
      totalRoomAmount += nightRate;
      cur.setDate(cur.getDate() + 1);
    }

    var depositAmount = 0;
    if (nights >= 2) {
      depositAmount = Math.max(totalRoomAmount * 0.3, basePrice);
    }

    return {
      nights: nights,
      basePrice: basePrice,
      totalAmount: Math.round(totalRoomAmount),
      depositAmount: Math.round(depositAmount)
    };
  }

  /**
   * ==========================================
   * 6. STAFF API FACADE
   * Cung cấp hàm đồng nhất cho giao diện
   * ==========================================
   */
  return {
    paymentMethodLabel: function (value) {
      var labels = { cash: 'Tiền mặt', credit_card: 'Thẻ tín dụng', bank_transfer: 'Chuyển khoản', vnpay: 'VNPay', momo: 'MoMo' };
      return Object.hasOwn(labels, value) ? labels[value] : (value || '—');
    },
    bookingRooms: bookingRooms,
    roomLabels: roomLabels,
    roomTypeName: roomTypeName,
    dateKey: dateKey,
    hotelDateKey: hotelDateKey,
    formatDateVN: formatDateVN,
    getCurrentUser: function () {
      return typeof window !== 'undefined' ? (window.staffCurrentUser || null) : null;
    },
    getCurrentRole: function () {
      var user = this.getCurrentUser();
      return user && user.role ? String(user.role).toLowerCase() : null;
    },
    calculateBR06Refund: calculateBR06Refund,
    calculateStayCost: calculateStayCost,

    // ==========================================
    // MODULE: DASHBOARD SUMMARY
    // ==========================================
    getDashboardSummary: async function () {
      var roomRes = await this.getRooms();
      var bookingRes = await this.getBookings();
      var rooms = roomRes.data;
      var bookings = bookingRes.data;
      var occupied = new Set(bookings.flatMap(function (booking) {
        if (booking.status !== 'checked_in') return [];
        if (booking.booking_rooms && booking.booking_rooms.length) {
          return booking.booking_rooms.filter(function (link) { return link.status === 'occupied'; })
            .map(function (link) { return link.room_id; });
        }
        return booking.room_id ? [booking.room_id] : [];
      }));
      return {
        status: 'success',
        data: {
          total_rooms: rooms.length,
          available_rooms: rooms.filter(function (room) { return room.status === 'available'; }).length,
          occupied_rooms: occupied.size,
          maintenance_rooms: rooms.filter(function (room) { return ['maintenance', 'dirty'].includes(room.status); }).length,
          occupancy_rate: rooms.length ? Math.round(occupied.size / rooms.length * 1000) / 10 : 0,
          total_bookings: bookings.length,
          pending_bookings: bookings.filter(function (booking) { return booking.status === 'pending'; }).length,
          confirmed_bookings: bookings.filter(function (booking) { return booking.status === 'confirmed'; }).length,
          staying_guests: bookings.filter(function (booking) { return booking.status === 'checked_in'; }).length,
          recent_bookings: bookings.slice(0, 5)
        }
      };
    },

    // ==========================================
    // MODULE: ROOMS
    // ==========================================
    getHousekeepingTasks: function () {
      return requestAPI('/staff/housekeeping/tasks');
    },

    updateHousekeepingTask: function (id, status) {
      return requestAPI('/staff/housekeeping/tasks/' + id, { method: 'PATCH', body: JSON.stringify({ status: status }) });
    },

    getRooms: async function (filters) {
      filters = filters || {};
      var query = new URLSearchParams();
      if (filters.status) query.append('status', filters.status);
      if (filters.room_type) query.append('room_type', filters.room_type);
      var qs = query.toString() ? ('?' + query.toString()) : '';

      return requestAPI('/rooms' + qs);
    },

    updateRoomStatus: async function (roomId, newStatus) {
      return requestAPI('/rooms/' + roomId + '/status', {
        method: 'PATCH',
        body: JSON.stringify({ status: newStatus })
      });
    },

    // ==========================================
    // MODULE: BOOKINGS
    // ==========================================
    getBookings: async function (filters) {
      filters = filters || {};
      var query = new URLSearchParams();
      if (filters.search) query.append('search', filters.search);
      if (filters.status && filters.status !== 'all') query.append('status', filters.status);
      if (filters.check_in_date) query.append('check_in_date', filters.check_in_date);
      var qs = query.toString() ? ('?' + query.toString()) : '';

      return requestAPI('/bookings' + qs);
    },

    getBookingById: async function (id) {
      return requestAPI('/bookings/' + id);
    },

    createBooking: async function (bookingPayload) {
      return requestAPI('/staff/bookings', {
        method: 'POST',
        body: JSON.stringify(bookingPayload)
      });
    },

    cancelBooking: async function (id) {
      return requestAPI('/bookings/' + id + '/cancel', {
        method: 'POST'
      });
    },

    // ==========================================
    // MODULE: CHECK-IN / CHECK-OUT
    // ==========================================
    confirmDeposit: async function (id) {
      return requestAPI('/staff/bookings/' + id + '/deposit', { method: 'POST' });
    },

    createServiceOrder: function (data) {
      return requestAPI('/staff/service-orders', { method: 'POST', body: JSON.stringify(data) });
    },

    checkInBooking: async function (id) {
      return requestAPI('/staff/bookings/' + id + '/check-in', {
        method: 'POST'
      });
    },

    checkOutBooking: async function (id, preview, paymentMethod, transactionCode, options) {
      options = options || {};

      var hasCustomSurcharge = options.other_surcharges != null;
      var explicitPayAmount = options.pay_amount != null ? Number(options.pay_amount) : null;
      var wantsPartialOrInvoiceOnly = options.finalize === false || (
        explicitPayAmount != null && preview && preview.remaining != null
        && explicitPayAmount + 0.005 < Number(preview.remaining)
      );

      if (wantsPartialOrInvoiceOnly) {
        var bookingRes = await requestAPI('/bookings/' + id);
        var existingInvoice = bookingRes.data && bookingRes.data.invoice ? bookingRes.data.invoice : null;
        var canRefreshInvoice = !existingInvoice || (
          !existingInvoice.closed_at
          && existingInvoice.status !== 'cancelled'
        );

        var invoice = existingInvoice;
        if (canRefreshInvoice) {
          var invOptions = { method: 'POST' };
          var surchargeValue = hasCustomSurcharge
            ? Number(options.other_surcharges)
            : (existingInvoice && existingInvoice.other_surcharges != null ? Number(existingInvoice.other_surcharges) : null);
          if (surchargeValue != null && !isNaN(surchargeValue)) {
            invOptions.body = JSON.stringify({ other_surcharges: surchargeValue });
          }
          var invRes = await requestAPI('/bookings/' + id + '/invoice', invOptions);
          invoice = invRes.data;
        }
        if (!invoice || !invoice.id) {
          throw new Error('Không thể tạo hoặc tải hóa đơn để hoàn tất checkout.');
        }

        var paid = (invoice.payments || []).reduce(function (sum, payment) {
          return sum + (payment.status === 'success' ? Number(payment.amount) || 0 : 0);
        }, 0);
        var remaining = Math.max(0, Math.round(((Number(invoice.total_amount) || 0) - paid) * 100) / 100);
        if (preview && preview.remaining != null && Math.abs(remaining - Number(preview.remaining)) >= 0.005) {
          var err = new Error('Số tiền đã thay đổi. Hãy mở lại hóa đơn để kiểm tra.');
          err.status = 409;
          throw err;
        }

        var payAmount = explicitPayAmount != null ? explicitPayAmount : remaining;
        if (payAmount > remaining + 0.005) {
          throw new Error('Số tiền thu vượt quá số dư còn lại.');
        }
        if (payAmount > 0 && invoice.status !== 'paid') {
          var payRes = await this.payInvoice(invoice.id, paymentMethod, payAmount, transactionCode);
          if (payRes && payRes.data && payRes.data.invoice) {
            invoice = payRes.data.invoice;
          }
        }
        if (wantsPartialOrInvoiceOnly) {
          return {
            status: 'success',
            partial: true,
            message: payAmount > 0
              ? 'Đã lưu hóa đơn và ghi nhận thu một phần.'
              : 'Đã lưu hóa đơn thành công.',
            data: invoice
          };
        }
        return this.closeInvoice(invoice.id);
      }

      var checkoutPayload = {
        amount: preview.remaining,
        payment_method: paymentMethod,
        transaction_code: transactionCode || generateTransactionCode('CHK')
      };
      if (hasCustomSurcharge && !preview.has_payments) {
        checkoutPayload.other_surcharges = Number(options.other_surcharges) || 0;
      }
      return requestAPI('/staff/bookings/' + id + '/checkout', {
        method: 'POST',
        body: JSON.stringify(checkoutPayload)
      });
    },

    // ==========================================
    // MODULE: ROOM SERVICE QUEUE
    // ==========================================
    getManagedServices: function (filters) {
      return requestAPI('/staff/services?' + new URLSearchParams(filters || {}));
    },
    createService: function (data) { return requestAPI('/services', { method: 'POST', body: JSON.stringify(data) }); },
    updateService: function (id, data) { return requestAPI('/services/' + id, { method: 'PATCH', body: JSON.stringify(data) }); },
    deleteService: function (id) { return requestAPI('/services/' + id, { method: 'DELETE' }); },
    getServices: async function () {
      return requestAPI('/services');
    },

    getServiceOrders: async function () {
      return requestAPI('/service-orders');
    },

    updateServiceOrderStatus: async function (orderId, newStatus) {
      return requestAPI('/service-orders/' + orderId + '/status', {
        method: 'PATCH',
        body: JSON.stringify({ status: newStatus })
      });
    },

    // ==========================================
    // MODULE: BILLING & INVOICES
    // ==========================================
    getInvoices: async function () {
      return requestAPI('/invoices');
    },

    getCompletedStayReceipts: async function () {
      return requestAPI('/staff/reports/completed-stay-receipts');
    },

    generateInvoice: async function (bookingId, payload) {
      payload = payload || {};
      return requestAPI('/bookings/' + bookingId + '/invoice', {
        method: 'POST',
        body: JSON.stringify(payload)
      });
    },

    getInvoicePreview: async function (bookingId, otherSurcharges) {
      if (this.getCurrentRole() === 'billing') {
        var bookingRes = await requestAPI('/bookings/' + bookingId);
        var existingInvoice = bookingRes.data && bookingRes.data.invoice ? bookingRes.data.invoice : null;
        var hasPayments = Boolean(
          existingInvoice
          && Array.isArray(existingInvoice.payments)
          && existingInvoice.payments.some(function (p) { return p.status === 'success'; })
        );
        var surchargeQuery = null;
        if (!hasPayments && otherSurcharges != null) {
          surchargeQuery = String(Number(otherSurcharges) || 0);
        } else if (existingInvoice && existingInvoice.other_surcharges != null) {
          surchargeQuery = String(existingInvoice.other_surcharges);
        }
        var previewQuery = surchargeQuery != null ? ('?other_surcharges=' + encodeURIComponent(surchargeQuery)) : '';
        var previewRes = await requestAPI('/bookings/' + bookingId + '/invoice/preview' + previewQuery);
        var previewData = previewRes.data || {};
        var charges = Object.assign({}, previewData.charges || {});
        var paid = 0;
        if (existingInvoice && Array.isArray(existingInvoice.payments)) {
          paid = existingInvoice.payments.reduce(function (sum, payment) {
            return sum + (payment.status === 'success' ? Number(payment.amount) || 0 : 0);
          }, 0);
        }
        charges.has_payments = hasPayments;
        charges.remaining = Math.max(0, Math.round(((Number(charges.total_amount) || 0) - paid) * 100) / 100);
        charges.blocking_service_orders = Array.isArray(previewData.blocking_service_orders)
          ? previewData.blocking_service_orders
          : [];
        return Object.assign({}, previewRes, { data: charges });
      }

      var staffQuery = otherSurcharges != null ? ('?other_surcharges=' + encodeURIComponent(String(Number(otherSurcharges) || 0))) : '';
      return requestAPI('/staff/bookings/' + bookingId + '/checkout' + staffQuery);
    },

    generateTransactionCode: generateTransactionCode,

    payInvoice: async function (invoiceId, paymentMethod, amount, transactionCode) {
      return requestAPI('/invoices/' + invoiceId + '/pay', {
        method: 'POST',
        body: JSON.stringify({
          payment_method: paymentMethod,
          amount: amount,
          transaction_code: transactionCode || generateTransactionCode('PAY')
        })
      });
    },

    closeInvoice: async function (invoiceId) {
      return requestAPI('/invoices/' + invoiceId + '/close', {
        method: 'POST'
      });
    },

    getHeroImageSetting: async function () {
      return requestAPI('/settings/hero-image');
    },

    updateHeroImageSetting: async function (formData) {
      return requestAPI('/settings/hero-image', {
        method: 'POST',
        body: formData
      });
    },

    resetHeroImageSetting: async function () {
      return requestAPI('/settings/hero-image', {
        method: 'DELETE'
      });
    },

    getManagedRooms: function (filters) {
      return requestAPI('/staff/rooms?' + new URLSearchParams(filters || {}));
    },
    deleteRoom: function (id) {
      return requestAPI('/staff/rooms/' + encodeURIComponent(id), { method: 'DELETE' });
    },
    createRoom: function (data) {
      return requestAPI('/staff/rooms', { method: 'POST', body: JSON.stringify(data) });
    },
    updateRoom: function (id, data) {
      return requestAPI('/staff/rooms/' + encodeURIComponent(id), { method: 'PATCH', body: JSON.stringify(data) });
    },
    getRoomTypes: async function () {
      return requestAPI('/room-types');
    },

    createRoomType: async function (payload) {
      return requestAPI('/room-types', {
        method: 'POST',
        body: JSON.stringify(payload)
      });
    },

    updateRoomType: async function (id, payload) {
      return requestAPI('/room-types/' + id, {
        method: 'PATCH',
        body: JSON.stringify(payload)
      });
    },

    uploadRoomTypeImages: async function (id, formData) {
      return requestAPI('/room-types/' + id + '/images', {
        method: 'POST',
        body: formData
      });
    },

    setPrimaryRoomTypeImage: async function (id, imageId) {
      return requestAPI('/room-types/' + id + '/images/' + imageId + '/primary', {
        method: 'PATCH'
      });
    },

    deleteRoomTypeImage: async function (id, imageId) {
      return requestAPI('/room-types/' + id + '/images/' + imageId, {
        method: 'DELETE'
      });
    }
  };
});

// them moi 
window.staffSessionReady = (async function checkStaffSession() {
  const receptionPages = ['index.html', 'bookings.html', 'checkin.html',
    'housekeeping.html', 'services.html', 'billing.html', 'reports.html'];
  const pagesByRole = {
    receptionist: receptionPages,
    admin: receptionPages.concat(['rooms.html', 'service-catalog.html']),
    manager: receptionPages.concat(['rooms.html', 'service-catalog.html']),
    housekeeping: ['housekeeping.html'],
    service_staff: ['services.html'],
    billing: ['billing.html', 'checkin.html', 'reports.html']
  };
  const roleLabels = {
    receptionist: 'Lễ tân',
    admin: 'Quản trị viên',
    manager: 'Quản lý',
    housekeeping: 'Buồng phòng',
    service_staff: 'Dịch vụ phòng',
    billing: 'Thu ngân'
  };

  const page = location.pathname.split('/').pop() || 'index.html';
  const staffPages = receptionPages.concat(['rooms.html', 'service-catalog.html']);
  if (!staffPages.includes(page)) return;

  const tokenKey = 'hotel_staff_token';
  const token = sessionStorage.getItem(tokenKey);
  const goToLogin = () => {
    sessionStorage.removeItem(tokenKey);
    location.replace('login.html');
  };

  if (!token) {
    goToLogin();
    return;
  }

  const headers = {
    Accept: 'application/json',
    Authorization: 'Bearer ' + token
  };
  const authBase = (typeof window !== 'undefined' && window.STAFF_API_BASE_URL
    ? String(window.STAFF_API_BASE_URL).replace(/\/+$/, '')
    : 'http://127.0.0.1:8000/api') + '/auth';

  document.documentElement.style.visibility = 'hidden';

  try {
    const response = await fetch(authBase + '/me', {
      headers,
      signal: AbortSignal.timeout(7000)
    });
    if (response.status === 401 || response.status === 403) {
      goToLogin();
      return;
    }
    if (!response.ok) throw new Error('HTTP ' + response.status);

    const { data: user } = await response.json();
    window.staffCurrentUser = user;
    const allowed = Object.hasOwn(pagesByRole, user.role)
      ? pagesByRole[user.role]
      : null;

    if (!allowed) {
      goToLogin();
      return;
    }
    if (!allowed.includes(page)) {
      location.replace(allowed[0]);
      return;
    }

    document.querySelectorAll('a[href]').forEach((link) => {
      const target = link.getAttribute('href');
      if (staffPages.includes(target) && !allowed.includes(target)) {
        if (link.classList.contains('brand')) link.href = allowed[0];
        else link.style.display = 'none';
      }
    });

    document.querySelectorAll('.user-copy strong').forEach((element) => {
      element.textContent = user.name;
    });
    document.querySelectorAll('.user-copy span').forEach((element) => {
      element.textContent = roleLabels[user.role];
    });
    document.querySelectorAll('.avatar').forEach((element) => {
      element.textContent = user.name.trim().charAt(0).toUpperCase();
    });

    const greeting = document.querySelector('.page-heading .page-description');
    if (page === 'index.html' && greeting) {
      greeting.textContent =
        `Xin chào ${user.name}! Đây là tình hình hoạt động của khách sạn.`;
    }

    const topbar = document.querySelector('.topbar-actions');
    if (topbar) {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'button button-outline';
      button.textContent = 'Đăng xuất';
      topbar.appendChild(button);

      button.addEventListener('click', async () => {
        button.disabled = true;
        try {
          const result = await fetch(authBase + '/logout', {
            method: 'POST',
            headers,
            signal: AbortSignal.timeout(7000)
          });
          if (!result.ok && result.status !== 401) {
            throw new Error('HTTP ' + result.status);
          }
          goToLogin();
        } catch {
          alert('Chưa đăng xuất được. Vui lòng kiểm tra kết nối và thử lại.');
          button.disabled = false;
        }
      });
    }

    document.documentElement.style.visibility = '';
    return user;
  } catch {
    const message = document.createElement('p');
    message.textContent = 'Không kiểm tra được phiên Staff. Hãy kiểm tra Laravel rồi tải lại trang.';
    document.body.replaceChildren(message);
    document.documentElement.style.visibility = '';
  }
})();
