/**
 * Hotel Reservation System - Billing & Invoices Module
 * File: HotelReservation/frontend/staff/js/billing.js
 * Author: Pham Quang Duy (Staff Frontend Lead)
 */

document.addEventListener("DOMContentLoaded", function () {
  'use strict';

  /* ── DOM References ── */
  var sidebarElem      = document.getElementById("sidebar");
  var menuToggleBtn    = document.getElementById("menu-toggle");
  var backdropElem     = document.getElementById("sidebar-backdrop");
  var todayLabelElem   = document.getElementById("today-label");
  var refreshBtn       = document.getElementById("refresh-btn");
  var toastElem        = document.getElementById("toast");

  var retryBtnElem         = document.getElementById("retry-btn");

  var invLoadingElem   = document.getElementById("inv-loading");
  var invErrorElem     = document.getElementById("inv-error");
  var invErrorMsgElem  = document.getElementById("inv-error-msg");

  var invTotalElem   = document.getElementById("inv-total");
  var invUnpaidElem  = document.getElementById("inv-unpaid");
  var invPaidElem    = document.getElementById("inv-paid");
  var invRevenueElem = document.getElementById("inv-revenue");

  var filterStatusElem = document.getElementById("inv-filter-status");
  var searchInputElem  = document.getElementById("inv-search");
  var tableBodyElem    = document.getElementById("inv-table-body");
  var emptyStateElem   = document.getElementById("empty-state");

  /* Side Panel */
  var invDetailPanel     = document.getElementById("inv-detail-panel");
  var invPanelTitle      = document.getElementById("inv-panel-title");
  var invPanelBody       = document.getElementById("inv-panel-body");
  var invPanelActions    = document.getElementById("inv-panel-actions");
  var closeInvPanelBtn   = document.getElementById("close-inv-panel");
  var invPanelBackdrop   = document.getElementById("inv-panel-backdrop");

  /* ── State ── */
  var allInvoicesCache   = [];
  var activeInvoice      = null;
  var toastTimerId       = null;

  /* ── 1. Ngày hiện tại ── */
  if (todayLabelElem) {
    try {
      todayLabelElem.textContent = new Intl.DateTimeFormat("vi-VN", {
        weekday: "long", day: "2-digit", month: "2-digit", year: "numeric"
      }).format(new Date());
    } catch (e) { todayLabelElem.textContent = new Date().toLocaleDateString("vi-VN"); }
  }

  /* ── 2. Sidebar Mobile ── */
  function setSidebarState(open) {
    if (sidebarElem)   sidebarElem.classList.toggle("is-open", open);
    if (menuToggleBtn) menuToggleBtn.setAttribute("aria-expanded", String(open));
    if (backdropElem)  backdropElem.hidden = !open;
    document.body.classList.toggle("menu-open", open);
  }
  if (menuToggleBtn) {
    menuToggleBtn.addEventListener("click", function () {
      setSidebarState(menuToggleBtn.getAttribute("aria-expanded") !== "true");
    });
  }
  if (backdropElem) backdropElem.addEventListener("click", function () { setSidebarState(false); });

  /* ── 3. Thử kết nối lại ── */
  if (retryBtnElem) retryBtnElem.addEventListener("click", function () { loadInvoices(); });

  /* ── 4. Toast ── */
  function showToast(message, type) {
    if (!toastElem) return;
    clearTimeout(toastTimerId);
    toastElem.textContent = message;
    toastElem.className   = "toast show " + (type === "error" ? "toast-error" : "toast-success");
    toastElem.hidden      = false;
    toastTimerId = setTimeout(function () { toastElem.classList.remove("show"); toastElem.hidden = true; }, 3200);
  }

  /* ── 5. Helpers ── */
  function safeEscape(str) {
    if (str == null) return '';
    return String(str).split('&').join('&amp;').split('<').join('&lt;').split('>').join('&gt;');
  }
  function formatVND(amount) {
    return new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND' }).format(Number(amount) || 0);
  }
  function formatDateVN(isoStr) {
    if (!isoStr) return '—';
    if (typeof StaffAPI !== 'undefined' && StaffAPI.formatDateVN) {
      return StaffAPI.formatDateVN(isoStr);
    }
    var parts = String(isoStr).split('T')[0].split('-');
    if (parts.length === 3) return parts[2] + '/' + parts[1] + '/' + parts[0];
    return isoStr;
  }
  function canCloseInvoices() {
    if (typeof StaffAPI === 'undefined') return false;
    var role = StaffAPI.getCurrentRole();
    if (!role) return false;
    return role === 'billing' || role === 'admin' || role === 'manager';
  }
  function invoiceDisplayStatus(inv) {
    return (inv && (inv.closed_at || inv.status === 'closed')) ? 'closed' : (inv ? inv.status : 'unpaid');
  }
  function paidAmountForInvoice(inv) {
    return (inv && Array.isArray(inv.payments) ? inv.payments : []).reduce(function (total, payment) {
      return total + (payment.status === 'success' ? Number(payment.amount) || 0 : 0);
    }, 0);
  }

  /* ── 6. Tải Hóa đơn ── */
  async function loadInvoices() {
    if (typeof StaffAPI === 'undefined') return;
    if (invLoadingElem) invLoadingElem.hidden = false;
    if (invErrorElem)   invErrorElem.hidden   = true;

    try {
      var res = await StaffAPI.getInvoices();
      allInvoicesCache = res.data || [];
      updateSummaryStats();
      renderTable();
      if (invLoadingElem) invLoadingElem.hidden = true;
    } catch (err) {
      if (invLoadingElem) invLoadingElem.hidden = true;
      if (invErrorElem) {
        invErrorElem.hidden = false;
        if (invErrorMsgElem) invErrorMsgElem.textContent = 'Lỗi: ' + (err.message || 'Không thể lấy hóa đơn.');
      }
    }
  }

  /* ── 7. Thống kê ── */
  function updateSummaryStats() {
    var totalCount  = allInvoicesCache.length;
    var unpaidCount = allInvoicesCache.filter(function (i) {
      var st = invoiceDisplayStatus(i);
      return st === 'unpaid' || st === 'partially_paid';
    }).length;
    var paidCount   = allInvoicesCache.filter(function (i) {
      var st = invoiceDisplayStatus(i);
      return st === 'paid' || st === 'closed';
    }).length;
    // One deposit snapshot per booking, independent of room count or duplicate invoices.
    var deposits = new Map();
    var revenue = allInvoicesCache.filter(function (i) { return i.status !== 'cancelled'; })
      .reduce(function (sum, i) {
        var key = String(i.booking_id || (i.booking && i.booking.id) || ('invoice-' + i.id));
        deposits.set(key, Math.max(deposits.get(key) || 0, Number(i.deposit_deducted) || 0));
        return sum + paidAmountForInvoice(i);
      }, 0);
    deposits.forEach(function (deposit) { revenue += deposit; });

    if (invTotalElem)   invTotalElem.textContent   = String(totalCount);
    if (invUnpaidElem)  invUnpaidElem.textContent   = String(unpaidCount);
    if (invPaidElem)    invPaidElem.textContent     = String(paidCount);
    if (invRevenueElem) invRevenueElem.textContent  = formatVND(revenue);
  }

  /* ── 8. Render Bảng ── */
  function renderTable() {
    if (!tableBodyElem) return;

    var filterStatus = filterStatusElem ? filterStatusElem.value : 'all';
    var kw           = searchInputElem  ? searchInputElem.value.trim().toLowerCase() : '';

    var filtered = allInvoicesCache.filter(function (inv) {
      if (filterStatus !== 'all' && (inv.closed_at ? 'closed' : inv.status) !== filterStatus) return false;
      if (kw) {
        var haystack = (String(inv.invoice_code || '') + ' ' +
          String(inv.booking_code || '') + ' ' +
          String(inv.guest_name || '')).toLowerCase();
        if (haystack.indexOf(kw) === -1) return false;
      }
      return true;
    });

    if (filtered.length === 0) {
      tableBodyElem.innerHTML = '';
      if (emptyStateElem) emptyStateElem.hidden = false;
      return;
    }
    if (emptyStateElem) emptyStateElem.hidden = true;

    var html = '';
    var allowClose = canCloseInvoices();
    filtered.forEach(function (inv) {
      var displayStatus = invoiceDisplayStatus(inv);
      var payBadgeClass = displayStatus === 'paid'   ? 'paid'   :
                          displayStatus === 'closed' ? 'closed' : 'unpaid';
      var payBadgeLabel = displayStatus === 'paid'           ? 'Đã thanh toán' :
                          displayStatus === 'closed'         ? 'Đã đóng'       :
                          displayStatus === 'partially_paid' ? 'Thanh toán 1 phần' : 'Chờ thanh toán';

      var actionHtml = '';
      if (displayStatus === 'unpaid' || displayStatus === 'partially_paid') {
        actionHtml = '<button class="button button-primary button-small inv-pay-btn" data-id="' + inv.id + '" type="button">Thu tiền</button>';
      } else if (displayStatus === 'paid' && allowClose) {
        actionHtml = '<button class="button button-primary button-small inv-close-btn" data-id="' + inv.id + '" type="button">Đóng hóa đơn</button>';
      } else if (displayStatus === 'closed') {
        actionHtml = '<span style="font-size:11px; color:var(--text-secondary);">Đã đóng</span>';
      } else {
        actionHtml = '<span style="font-size:11px; color:var(--text-secondary);">Đã thanh toán</span>';
      }

      html +=
        '<tr>' +
          '<td class="invoice-code">' + safeEscape(inv.invoice_code || ('#INV-' + inv.id)) + '</td>' +
          '<td>' + safeEscape(inv.booking_code || '—') + '</td>' +
          '<td><strong>' + safeEscape(inv.guest_name || '—') + '</strong></td>' +
          '<td style="text-align:right; font-weight:700;">' + formatVND(inv.total_amount) + '</td>' +
          '<td><span class="pay-badge ' + payBadgeClass + '">' + payBadgeLabel + '</span></td>' +
          '<td>' + safeEscape(formatDateVN(inv.issued_at)) + '</td>' +
          '<td style="text-align:right; display:flex; gap:6px; justify-content:flex-end;">' +
            '<button class="button button-outline button-small inv-view-btn" data-id="' + inv.id + '" type="button">Xem</button>' +
            actionHtml +
          '</td>' +
        '</tr>';
    });

    tableBodyElem.innerHTML = html;
    bindTableActions();
  }

  /* ── 9. Gán sự kiện bảng ── */
  function bindTableActions() {
    if (!tableBodyElem) return;

    tableBodyElem.querySelectorAll(".inv-view-btn").forEach(function (btn) {
      btn.addEventListener("click", function () {
        var id = btn.getAttribute("data-id");
        openInvoicePanel(id);
      });
    });

    tableBodyElem.querySelectorAll(".inv-pay-btn").forEach(function (btn) {
      btn.addEventListener("click", function () {
        var id = btn.getAttribute("data-id");
        openInvoicePanel(id, true);
      });
    });

    tableBodyElem.querySelectorAll(".inv-close-btn").forEach(function (btn) {
      btn.addEventListener("click", function () {
        var id = btn.getAttribute("data-id");
        var inv = allInvoicesCache.find(function (i) { return String(i.id) === String(id); });
        if (inv) handleCloseInvoice(inv, btn, 'Đóng hóa đơn');
      });
    });
  }

  async function handleCloseInvoice(inv, btn, idleLabel) {
    if (!inv || typeof StaffAPI === 'undefined') return;
    if (btn) {
      btn.disabled = true;
      btn.textContent = 'Đang đóng...';
    }
    try {
      await StaffAPI.closeInvoice(inv.id);
      showToast('Đã đóng hóa đơn ' + (inv.invoice_code || ('#INV-' + inv.id)) + ' và hoàn tất check-out!', 'success');
      closePanelFn();
      loadInvoices();
    } catch (err) {
      showToast('Lỗi đóng hóa đơn: ' + (err.message || 'Thất bại'), 'error');
      if (btn) {
        btn.disabled = false;
        btn.textContent = idleLabel;
      }
    }
  }

  /* ── 10. Mở Side Panel Chi Tiết Hóa Đơn ── */
  function openInvoicePanel(invoiceId, focusPayment) {
    activeInvoice = allInvoicesCache.find(function (i) { return String(i.id) === String(invoiceId); });
    if (!activeInvoice || !invDetailPanel) return;

    var inv = activeInvoice;
    if (invPanelTitle) invPanelTitle.textContent = inv.invoice_code || ('#INV-' + inv.id);

    var bodyHtml =
      '<div style="margin-bottom:14px; padding-bottom:14px; border-bottom:1px solid var(--color-border);">' +
        '<p style="margin:0 0 4px; font-size:11px; color:var(--text-secondary);">Khách hàng</p>' +
        '<strong style="font-size:15px;">' + safeEscape(inv.guest_name) + '</strong><br>' +
        '<span style="font-size:12px; color:var(--text-secondary);">Mã đặt phòng: ' + safeEscape(inv.booking_code || '—') + '</span><br>' +
        '<span>Phòng: ' + safeEscape(inv.booking ? StaffAPI.roomLabels(inv.booking) : inv.room_number || '—') + '</span>' +
      '</div>' +
      '<div class="inv-breakdown-row"><span>Tiền phòng:</span><strong>' + formatVND(inv.room_charges) + '</strong></div>' +
      '<div class="inv-breakdown-row"><span>Dịch vụ phòng (F&B / Minibar / Spa):</span><strong>' + formatVND(inv.service_charges) + '</strong></div>';

    if (Number(inv.late_checkout_fee) > 0) {
      bodyHtml += '<div class="inv-breakdown-row" style="color:#b91c1c;"><span>Phụ phí trả phòng trễ (BR-03):</span><strong>+' + formatVND(inv.late_checkout_fee) + '</strong></div>';
    }

    bodyHtml += '<div class="inv-breakdown-row"><span>Phụ thu khác:</span><strong>+' + formatVND(inv.other_surcharges || 0) + '</strong></div>';

    var paidAlready = paidAmountForInvoice(inv);
    var remainingAmount = Math.max(0, Math.round(((Number(inv.total_amount) || 0) - paidAlready) * 100) / 100);
    var displayStatus = invoiceDisplayStatus(inv);
    var paymentRowsHtml = (Array.isArray(inv.payments) ? inv.payments : [])
      .filter(function (p) { return p.status === 'success'; })
      .map(function (p) {
        return '<li style="display:flex; justify-content:space-between; font-size:12px; padding:2px 0;">' +
          '<span>' + safeEscape(StaffAPI.paymentMethodLabel(p.payment_method)) + (p.transaction_code ? ' (' + safeEscape(p.transaction_code) + ')' : '') + '</span>' +
          '<strong>' + formatVND(p.amount) + '</strong></li>';
      }).join('');

    bodyHtml +=
      '<div class="inv-breakdown-row"><span>Thuế VAT (8%):</span><strong>+' + formatVND(inv.tax_amount || 0) + '</strong></div>' +
      '<div class="inv-breakdown-row"><span>Tổng chi phí gồm thuế (trước cọc):</span><strong>' + formatVND((Number(inv.total_amount) || 0) + (Number(inv.deposit_deducted) || 0)) + '</strong></div>' +
      '<div class="inv-breakdown-row" style="color:#059669;"><span>Cọc đã khấu trừ (theo hóa đơn):</span><strong>-' + formatVND(inv.deposit_deducted) + '</strong></div>' +
      '<div class="inv-total-row"><span>Phải thanh toán sau cọc:</span><span>' + formatVND(inv.total_amount) + '</span></div>' +
      '<div class="inv-breakdown-row"><span>Đã thanh toán phần sau cọc:</span><strong>' + formatVND(paidAlready) + '</strong></div>' +
      '<div class="inv-breakdown-row"><span>Còn phải thu:</span><strong>' + formatVND(remainingAmount) + '</strong></div>' +
      '<div class="inv-breakdown-row"><span>Tổng đã thu gồm cọc (theo hóa đơn):</span><strong>' + formatVND((Number(inv.deposit_deducted) || 0) + paidAlready) + '</strong></div>' +
      (paymentRowsHtml ? '<div style="margin-top:10px;"><p style="margin:0 0 4px; font-size:11px; color:var(--text-secondary);">Lịch sử thanh toán phần sau cọc:</p><ul style="margin:0; padding-left:16px;">' + paymentRowsHtml + '</ul></div>' : '') +
      '<div style="margin-top:16px; font-size:12px; color:var(--text-secondary);">' +
        '<p style="margin:0 0 2px;">Phát hành: ' + safeEscape(formatDateVN(inv.issued_at)) + '</p>' +
        (inv.paid_at ? '<p style="margin:0;">Đã thanh toán: ' + safeEscape(formatDateVN(inv.paid_at)) + '</p>' : '') +
        (inv.closed_at ? '<p style="margin:2px 0 0;">Đã đóng: ' + safeEscape(formatDateVN(inv.closed_at)) + '</p>' : '') +
        (inv.payment_method ? '<p style="margin:4px 0 0;">Phương thức: ' + safeEscape(StaffAPI.paymentMethodLabel(inv.payment_method)) + '</p>' : '') +
      '</div>';

    if (invPanelBody) invPanelBody.innerHTML = bodyHtml;

    /* Nút hành động */
    var actionsHtml = '';
    var isOpenInvoice = !inv.closed_at && displayStatus !== 'cancelled' && displayStatus !== 'closed';
    var openInvoiceToolsHtml = isOpenInvoice
      ? '<div style="display:flex; gap:6px; align-items:center; margin-bottom:10px;">' +
          '<label for="inv-other-surcharges" style="font-size:12px; white-space:nowrap;">Phụ thu khác:</label>' +
          '<input id="inv-other-surcharges" type="number" min="0" step="1000" value="' + (Number(inv.other_surcharges) || 0) + '" style="flex:1; padding:6px 8px; border:1px solid var(--color-border);">' +
          '<button class="button button-outline button-small" id="update-surcharge-btn" type="button">Lưu phụ thu</button>' +
        '</div>' +
        '<button class="button button-outline" id="refresh-invoice-btn" type="button" style="width:100%; margin-bottom:8px;">Cập nhật hóa đơn (lấy phí mới)</button>'
      : '';

    if (displayStatus === 'unpaid' || displayStatus === 'partially_paid') {
      actionsHtml =
        openInvoiceToolsHtml +
        '<label for="inv-pay-amount" style="display:block; font-size:12px; margin-bottom:4px;">Số tiền thu đợt này (tối đa ' + formatVND(remainingAmount) + '):</label>' +
        '<input id="inv-pay-amount" type="number" min="1" max="' + remainingAmount + '" step="1000" value="' + remainingAmount + '" style="width:100%; padding:8px 10px; border:1px solid var(--color-border); margin-bottom:8px; font-weight:600;">' +
        '<select class="inv-payment-select" id="inv-pay-method">' +
          '<option value="cash">Tiền mặt</option>' +
          '<option value="credit_card">Thẻ (POS)</option>' +
          '<option value="bank_transfer">Chuyển khoản</option>' +
        '</select>' +
        '<button class="button button-primary" id="confirm-pay-btn" type="button" style="width:100%;">Xác nhận Thu tiền</button>' +
        '<button class="button button-outline" id="close-inv-panel-alt" type="button" style="width:100%;">Đóng lại</button>';
    } else if (displayStatus === 'paid' && canCloseInvoices()) {
      actionsHtml =
        openInvoiceToolsHtml +
        '<button class="button button-primary" id="confirm-close-inv-btn" type="button" style="width:100%;">Đóng hóa đơn &amp; Hoàn tất Check-out</button>' +
        '<button class="button button-outline" id="close-inv-panel-alt" type="button" style="width:100%;">Đóng lại</button>';
    } else if (displayStatus === 'paid') {
      actionsHtml =
        openInvoiceToolsHtml +
        '<p style="text-align:center; color:var(--text-secondary); font-size:12px; padding:8px 0;">Hóa đơn đã thanh toán đủ (chờ thu ngân/quản lý đóng hóa đơn).</p>' +
        '<button class="button button-outline" id="close-inv-panel-alt" type="button" style="width:100%;">Đóng lại</button>';
    } else {
      actionsHtml =
        '<p style="text-align:center; color:var(--text-secondary); font-size:12px; padding:8px 0;">Hóa đơn này đã được đóng và hoàn tất.</p>' +
        '<button class="button button-outline" id="close-inv-panel-alt" type="button" style="width:100%;">Đóng lại</button>';
    }
    if (invPanelActions) invPanelActions.innerHTML = actionsHtml;

    var confirmCloseBtn = document.getElementById("confirm-close-inv-btn");
    if (confirmCloseBtn) {
      confirmCloseBtn.addEventListener("click", function () {
        handleCloseInvoice(activeInvoice, confirmCloseBtn, 'Đóng hóa đơn & Hoàn tất Check-out');
      });
    }

    var updateSurchargeBtn = document.getElementById("update-surcharge-btn");
    if (updateSurchargeBtn) {
      updateSurchargeBtn.addEventListener("click", async function () {
        var input = document.getElementById("inv-other-surcharges");
        var surchargeVal = Math.max(0, Number(input ? input.value : 0) || 0);
        updateSurchargeBtn.disabled = true;
        updateSurchargeBtn.textContent = 'Đang lưu...';
        try {
          var payload = { other_surcharges: surchargeVal };
          if (activeInvoice.quoted_checkout_at) payload.checkout_time = activeInvoice.quoted_checkout_at;
          var updatedRes = await StaffAPI.generateInvoice(activeInvoice.booking_id, payload);
          var updatedInvoice = updatedRes && updatedRes.data ? updatedRes.data : null;
          if (updatedInvoice) {
            var idx = allInvoicesCache.findIndex(function (i) { return String(i.id) === String(updatedInvoice.id); });
            if (idx !== -1) allInvoicesCache[idx] = updatedInvoice;
            updateSummaryStats();
            renderTable();
            openInvoicePanel(updatedInvoice.id);
          } else {
            await loadInvoices();
          }
          showToast('Đã cập nhật phụ thu khác thành ' + formatVND(surchargeVal) + '.', 'success');
        } catch (err) {
          showToast('Lỗi cập nhật phụ thu: ' + (err.message || 'Thất bại'), 'error');
          updateSurchargeBtn.disabled = false;
          updateSurchargeBtn.textContent = 'Lưu phụ thu';
        }
      });
    }

    var refreshInvoiceBtn = document.getElementById("refresh-invoice-btn");
    if (refreshInvoiceBtn) {
      refreshInvoiceBtn.addEventListener("click", async function () {
        var input = document.getElementById("inv-other-surcharges");
        var surchargeVal = Math.max(0, Number(input ? input.value : (activeInvoice.other_surcharges || 0)) || 0);
        refreshInvoiceBtn.disabled = true;
        refreshInvoiceBtn.textContent = 'Đang cập nhật hóa đơn...';
        try {
          var updatedRes = await StaffAPI.generateInvoice(activeInvoice.booking_id, { other_surcharges: surchargeVal });
          var updatedInvoice = updatedRes && updatedRes.data ? updatedRes.data : null;
          if (updatedInvoice) {
            var idx = allInvoicesCache.findIndex(function (i) { return String(i.id) === String(updatedInvoice.id); });
            if (idx !== -1) allInvoicesCache[idx] = updatedInvoice;
            updateSummaryStats();
            renderTable();
            openInvoicePanel(updatedInvoice.id);
          } else {
            await loadInvoices();
          }
          showToast('Đã cập nhật hóa đơn theo các khoản phí mới nhất.', 'success');
        } catch (err) {
          showToast('Lỗi cập nhật hóa đơn: ' + (err.message || 'Thất bại'), 'error');
          refreshInvoiceBtn.disabled = false;
          refreshInvoiceBtn.textContent = 'Cập nhật hóa đơn (lấy phí mới)';
        }
      });
    }

    /* Gán sự kiện động */
    var confirmPayBtn = document.getElementById("confirm-pay-btn");
    var pendingPayAttempt = null;
    if (confirmPayBtn) {
      confirmPayBtn.addEventListener("click", async function () {
        var method = document.getElementById("inv-pay-method");
        var payMethod = method ? method.value : 'cash';
        var amountInput = document.getElementById("inv-pay-amount");
        var paid = paidAmountForInvoice(activeInvoice);
        var maxRemaining = Math.max(0, Math.round(((Number(activeInvoice.total_amount) || 0) - paid) * 100) / 100);
        var payableAmount = amountInput ? Number(amountInput.value) : maxRemaining;
        if (!Number.isFinite(payableAmount) || payableAmount < 1 || payableAmount > maxRemaining + 0.005) {
          showToast('Số tiền thu phải từ 1đ đến ' + formatVND(maxRemaining) + '.', 'error');
          return;
        }
        confirmPayBtn.disabled = true;
        confirmPayBtn.textContent = 'Đang xử lý...';

        try {
          var attemptKey = String(activeInvoice.id) + '|' + String(payableAmount) + '|' + payMethod;
          if (!pendingPayAttempt || pendingPayAttempt.key !== attemptKey) {
            pendingPayAttempt = {
              key: attemptKey,
              code: StaffAPI.generateTransactionCode('PAY')
            };
          }
          var payRes = await StaffAPI.payInvoice(activeInvoice.id, payMethod, payableAmount, pendingPayAttempt.code);
          pendingPayAttempt = null;
          var updatedInvoice = payRes && payRes.data && payRes.data.invoice ? payRes.data.invoice : null;
          showToast('Thu ' + formatVND(payableAmount) + ' cho hóa đơn ' + activeInvoice.invoice_code + ' thành công!', 'success');
          if (updatedInvoice && updatedInvoice.status === 'partially_paid') {
            var idx = allInvoicesCache.findIndex(function (i) { return String(i.id) === String(updatedInvoice.id); });
            if (idx !== -1) allInvoicesCache[idx] = updatedInvoice;
            updateSummaryStats();
            renderTable();
            openInvoicePanel(updatedInvoice.id);
          } else {
            closePanelFn();
            loadInvoices();
          }
        } catch (err) {
          showToast('Lỗi thanh toán: ' + (err.message || 'Thất bại'), 'error');
          confirmPayBtn.disabled = false;
          confirmPayBtn.textContent = 'Xác nhận Thu tiền';
        }
      });
    }

    var closeAlt = document.getElementById("close-inv-panel-alt");
    if (closeAlt) closeAlt.addEventListener("click", closePanelFn);

    invDetailPanel.classList.add("is-open");
    if (invPanelBackdrop) invPanelBackdrop.hidden = false;
  }

  function closePanelFn() {
    if (invDetailPanel) invDetailPanel.classList.remove("is-open");
    if (invPanelBackdrop) invPanelBackdrop.hidden = true;
    activeInvoice = null;
  }

  if (closeInvPanelBtn)  closeInvPanelBtn.addEventListener("click",  closePanelFn);
  if (invPanelBackdrop)  invPanelBackdrop.addEventListener("click",   closePanelFn);

  /* ── 11. Lọc & Tìm kiếm ── */
  if (filterStatusElem) filterStatusElem.addEventListener("change", renderTable);
  if (searchInputElem)  searchInputElem.addEventListener("input",  renderTable);

  /* ── 12. Nút làm mới ── */
  if (refreshBtn) {
    refreshBtn.addEventListener("click", function () {
      refreshBtn.innerHTML = '<span aria-hidden="true">↻</span> Đang tải...';
      loadInvoices().finally(function () {
        refreshBtn.innerHTML = '<span aria-hidden="true">✓</span> Đã cập nhật';
        setTimeout(function () { refreshBtn.innerHTML = '<span aria-hidden="true">↻</span> Tải lại danh sách'; }, 1200);
      });
    });
  }

  /* ── Khởi động ── */
  Promise.resolve(window.staffSessionReady).finally(function () {
    loadInvoices();
  });
});
