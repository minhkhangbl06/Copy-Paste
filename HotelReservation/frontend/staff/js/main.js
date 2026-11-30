/**
 * Hotel Reservation System - Staff Dashboard Module
 * File: HotelReservation/frontend/staff/js/main.js
 * Author: Pham Quang Duy (Staff Frontend Lead)
 *
 * Chức năng:
 * - Hiển thị tổng quan các chỉ số phòng và đặt phòng theo thời gian thực.
 * - Hiển thị công suất sử dụng phòng (occupancy rate).
 * - Kết nối trực tiếp StaffAPI.getDashboardSummary() với Backend Laravel.
 * - Hỗ trợ Mock Mode chủ động có chỉ dẫn rõ ràng.
 * - Xử lý tìm kiếm nhanh trên bảng đặt phòng gần đây.
 */

document.addEventListener("DOMContentLoaded", function () {
  'use strict';

  // Các phần tử DOM giao diện
  var sidebarElem = document.getElementById("sidebar");
  var menuToggleBtn = document.getElementById("menu-toggle");
  var backdropElem = document.getElementById("sidebar-backdrop");
  var todayLabelElem = document.getElementById("today-label");
  var refreshBtn = document.getElementById("refresh-button");

  // Error & loading states
  var dashboardLoadingElem = document.getElementById("dashboard-loading");
  var dashboardErrorElem = document.getElementById("dashboard-error");
  var dashboardErrorMsgElem = document.getElementById("dashboard-error-msg");
  var retryDashboardBtnElem = document.getElementById("retry-dashboard-btn");

  // Stat values
  var statTotalRoomsElem = document.getElementById("stat-total-rooms");
  var statAvailableRoomsElem = document.getElementById("stat-available-rooms");
  var statOccupiedRoomsElem = document.getElementById("stat-occupied-rooms");
  var statPendingBookingsElem = document.getElementById("stat-pending-bookings");

  // Occupancy elements
  var occupancyRateTextElem = document.getElementById("occupancy-rate-text");
  var occupancyBarFillElem = document.getElementById("occupancy-bar-fill");
  var legendAvailableElem = document.getElementById("legend-available");
  var legendOccupiedElem = document.getElementById("legend-occupied");
  var legendMaintenanceElem = document.getElementById("legend-maintenance");
  var occupancyDataSourceElem = document.getElementById("occupancy-data-source");

  // Recent bookings table
  var searchInputElem = document.getElementById("booking-search");
  var tableBodyElem = document.getElementById("booking-table-body");
  var emptyStateElem = document.getElementById("empty-state");
  var tableFooterStatusElem = document.getElementById("table-footer-status");

  // Dữ liệu bộ nhớ tạm
  var currentRecentBookings = [];

  // 1. Cập nhật nhãn ngày hôm nay (tiếng Việt)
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

  // 2. Xử lý Sidebar Mobile
  function setSidebarState(isOpen) {
    if (sidebarElem) sidebarElem.classList.toggle("is-open", isOpen);
    if (menuToggleBtn) menuToggleBtn.setAttribute("aria-expanded", String(isOpen));
    if (backdropElem) backdropElem.hidden = !isOpen;
    document.body.classList.toggle("menu-open", isOpen);
  }

  if (menuToggleBtn) {
    menuToggleBtn.addEventListener("click", function () {
      var isOpen = menuToggleBtn.getAttribute("aria-expanded") !== "true";
      setSidebarState(isOpen);
    });
  }

  if (backdropElem) {
    backdropElem.addEventListener("click", function () {
      setSidebarState(false);
    });
  }

  // 3. Thử kết nối lại khi lỗi
  if (retryDashboardBtnElem) {
    retryDashboardBtnElem.addEventListener("click", function () {
      loadDashboardData();
    });
  }

  // 4. Các hàm tiện ích định dạng
  function formatVND(amount) {
    return new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND' }).format(Number(amount) || 0);
  }

  function formatDateVN(dateStr) {
    if (!dateStr) return '—';
    if (typeof StaffAPI !== 'undefined' && StaffAPI.formatDateVN) {
      return StaffAPI.formatDateVN(dateStr);
    }
    var parts = String(dateStr).split('T')[0].split('-');
    if (parts.length === 3) {
      return parts[2] + '/' + parts[1] + '/' + parts[0];
    }
    return dateStr;
  }

  function getStatusLabelAndClass(status) {
    switch (status) {
      case 'confirmed':
        return { label: 'Đã xác nhận', cls: 'status-confirmed' };
      case 'checked_in':
        return { label: 'Đang lưu trú', cls: 'status-checked' };
      case 'checked_out':
        return { label: 'Đã trả phòng', cls: 'status-checked' };
      case 'cancelled':
        return { label: 'Đã hủy', cls: 'status-cancelled' };
      case 'pending':
      default:
        return { label: 'Chờ xác nhận', cls: 'status-pending' };
    }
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

  // 5. Hiển thị danh sách Đặt phòng gần đây
  function renderRecentBookingsTable(bookings) {
    currentRecentBookings = bookings || [];
    if (!tableBodyElem) return;

    if (currentRecentBookings.length === 0) {
      tableBodyElem.innerHTML = '';
      if (emptyStateElem) {
        emptyStateElem.hidden = false;
        emptyStateElem.textContent = 'Chưa có đơn đặt phòng nào trong hệ thống.';
      }
      return;
    }

    if (emptyStateElem) emptyStateElem.hidden = true;

    var rowsHtml = '';
    for (var i = 0; i < currentRecentBookings.length; i++) {
      var item = currentRecentBookings[i];
      var roomDisplay = StaffAPI.roomLabels(item);
      var statusInfo = getStatusLabelAndClass(item.status);

      rowsHtml += '<tr>' +
        '<td class="booking-code">' + safeEscape(item.booking_code || ('#BK-' + item.id)) + '</td>' +
        '<td><strong>' + safeEscape(item.guest_name || 'Khách vãng lai') + '</strong><br><small style="color:var(--text-secondary);">' + safeEscape(item.guest_phone || '') + '</small></td>' +
        '<td>' + safeEscape(roomDisplay) + '</td>' +
        '<td>' + safeEscape(formatDateVN(item.check_in_date)) + '</td>' +
        '<td>' + safeEscape(formatDateVN(item.check_out_date)) + '</td>' +
        '<td><span class="status ' + statusInfo.cls + '">' + safeEscape(statusInfo.label) + '</span></td>' +
        '</tr>';
    }

    tableBodyElem.innerHTML = rowsHtml;
  }

  // 6. Tải dữ liệu Dashboard từ StaffAPI
  async function loadDashboardData() {
    if (typeof StaffAPI === 'undefined') return;

    if (dashboardLoadingElem) dashboardLoadingElem.hidden = false;
    if (dashboardErrorElem) dashboardErrorElem.hidden = true;

    try {
      var response = await StaffAPI.getDashboardSummary();
      var data = response.data || {};

      // Cập nhật 4 chỉ số thống kê
      if (statTotalRoomsElem) statTotalRoomsElem.textContent = data.total_rooms != null ? data.total_rooms : '—';
      if (statAvailableRoomsElem) statAvailableRoomsElem.textContent = data.available_rooms != null ? data.available_rooms : '—';
      if (statOccupiedRoomsElem) statOccupiedRoomsElem.textContent = data.occupied_rooms != null ? data.occupied_rooms : '—';
      if (statPendingBookingsElem) statPendingBookingsElem.textContent = data.pending_bookings != null ? data.pending_bookings : '0';

      // Cập nhật công suất phòng
      var rate = Number(data.occupancy_rate) || 0;
      if (occupancyRateTextElem) occupancyRateTextElem.textContent = rate.toFixed(1) + '%';
      if (occupancyBarFillElem) occupancyBarFillElem.style.width = Math.min(100, Math.max(0, rate)) + '%';

      if (legendAvailableElem) legendAvailableElem.textContent = data.available_rooms != null ? data.available_rooms : '—';
      if (legendOccupiedElem) legendOccupiedElem.textContent = data.occupied_rooms != null ? data.occupied_rooms : '—';
      if (legendMaintenanceElem) legendMaintenanceElem.textContent = data.maintenance_rooms != null ? data.maintenance_rooms : '—';

      // Render danh sách gần đây
      renderRecentBookingsTable(data.recent_bookings || []);

      if (occupancyDataSourceElem) {
        occupancyDataSourceElem.textContent = 'Dữ liệu công suất phòng được cập nhật từ máy chủ';
      }

      if (tableFooterStatusElem) {
        tableFooterStatusElem.textContent = 'Dữ liệu được cập nhật từ máy chủ';
      }

      if (dashboardLoadingElem) dashboardLoadingElem.hidden = true;
    } catch (err) {
      if (dashboardLoadingElem) dashboardLoadingElem.hidden = true;
      if (dashboardErrorElem) {
        dashboardErrorElem.hidden = false;
        if (dashboardErrorMsgElem) {
          dashboardErrorMsgElem.textContent = 'Lỗi kết nối API Backend: ' + (err.message || 'Không thể truy cập máy chủ.');
        }
      }
    }
  }

  // 7. Lọc bảng tìm kiếm nhanh
  if (searchInputElem) {
    searchInputElem.addEventListener("input", function () {
      var keyword = searchInputElem.value.trim().toLocaleLowerCase("vi");
      var rows = tableBodyElem ? Array.from(tableBodyElem.querySelectorAll("tr")) : [];
      var visibleCount = 0;

      rows.forEach(function (row) {
        var matches = row.textContent.toLocaleLowerCase("vi").indexOf(keyword) !== -1;
        row.hidden = !matches;
        if (matches) visibleCount += 1;
      });

      if (emptyStateElem) {
        emptyStateElem.hidden = visibleCount !== 0;
        if (visibleCount === 0) {
          emptyStateElem.textContent = 'Không tìm thấy đặt phòng phù hợp với từ khóa "' + searchInputElem.value + '".';
        }
      }
    });
  }

  // 8. Nút làm mới
  if (refreshBtn) {
    refreshBtn.addEventListener("click", function () {
      refreshBtn.innerHTML = '<span aria-hidden="true">↻</span> Đang tải...';
      loadDashboardData().finally(function () {
        refreshBtn.innerHTML = '<span aria-hidden="true">✓</span> Đã cập nhật';
        setTimeout(function () {
          refreshBtn.innerHTML = '<span aria-hidden="true">↻</span> Làm mới dữ liệu';
        }, 1200);
      });
    });
  }

  // 9. Cấu hình ảnh giới thiệu trang chủ (chỉ Admin)
  var heroPanelElem = document.getElementById("hero-setting-panel");
  var heroFormElem = document.getElementById("hero-setting-form");
  var heroFileElem = document.getElementById("hero-image-file");
  var heroAltElem = document.getElementById("hero-image-alt");
  var heroPreviewElem = document.getElementById("hero-setting-preview-img");
  var heroBadgeElem = document.getElementById("hero-setting-badge");
  var heroStatusElem = document.getElementById("hero-setting-status");
  var heroSaveBtnElem = document.getElementById("hero-setting-save");
  var heroResetBtnElem = document.getElementById("hero-setting-reset");
  var DEFAULT_HERO_PREVIEW = "../guest/assets/images/khach-san-da-lat.jpg";
  var pendingPreviewUrl = null;

  function setHeroStatus(message, tone) {
    if (!heroStatusElem) return;
    heroStatusElem.textContent = message || "";
    heroStatusElem.className = "hero-setting-status" + (tone ? " is-" + tone : "");
  }

  function applyHeroSettingData(setting) {
    var data = setting || {};
    var isCustom = Boolean(data.is_custom && data.image_url);
    if (heroPreviewElem) {
      heroPreviewElem.src = isCustom ? data.image_url : DEFAULT_HERO_PREVIEW;
      heroPreviewElem.alt = data.alt_text || "Xem trước ảnh trang chủ Guest";
    }
    if (heroAltElem) {
      heroAltElem.value = data.alt_text || "";
    }
    if (heroBadgeElem) {
      heroBadgeElem.textContent = isCustom ? "Đang dùng ảnh tùy chỉnh" : "Đang dùng ảnh mặc định";
      heroBadgeElem.classList.toggle("is-custom", isCustom);
    }
    if (heroResetBtnElem) {
      heroResetBtnElem.disabled = !isCustom;
    }
  }

  async function initAdminHeroSetting() {
    if (!heroPanelElem) return;
    if (typeof window.staffSessionReady !== "undefined") {
      await window.staffSessionReady;
    }
    if (StaffAPI.getCurrentRole() !== "admin") {
      heroPanelElem.hidden = true;
      return;
    }
    heroPanelElem.hidden = false;
    try {
      var res = await StaffAPI.getHeroImageSetting();
      applyHeroSettingData(res && res.data ? res.data : null);
    } catch (err) {
      setHeroStatus(err.message || "Không tải được cấu hình ảnh trang chủ.", "error");
    }
  }

  if (heroFileElem) {
    heroFileElem.addEventListener("change", function () {
      var file = heroFileElem.files && heroFileElem.files[0];
      if (pendingPreviewUrl) {
        URL.revokeObjectURL(pendingPreviewUrl);
        pendingPreviewUrl = null;
      }
      if (!file) return;
      if (file.size > 4 * 1024 * 1024) {
        setHeroStatus("Tệp ảnh vượt quá giới hạn 4 MB.", "error");
        heroFileElem.value = "";
        return;
      }
      pendingPreviewUrl = URL.createObjectURL(file);
      if (heroPreviewElem) heroPreviewElem.src = pendingPreviewUrl;
      setHeroStatus("Đã chọn ảnh mới. Nhấn \"Lưu ảnh trang chủ\" để áp dụng.", "");
    });
  }

  if (heroFormElem) {
    heroFormElem.addEventListener("submit", async function (event) {
      event.preventDefault();
      var file = heroFileElem && heroFileElem.files ? heroFileElem.files[0] : null;
      var altText = heroAltElem ? heroAltElem.value.trim() : "";
      if (!file && !altText) {
        setHeroStatus("Vui lòng chọn tệp ảnh hoặc nhập mô tả trước khi lưu.", "error");
        return;
      }
      var formData = new FormData();
      if (file) formData.append("image", file);
      if (heroAltElem) formData.append("alt_text", altText);

      if (heroSaveBtnElem) heroSaveBtnElem.disabled = true;
      setHeroStatus("Đang tải ảnh lên hệ thống…", "");
      try {
        var res = await StaffAPI.updateHeroImageSetting(formData);
        if (heroFileElem) heroFileElem.value = "";
        applyHeroSettingData(res && res.data ? res.data : null);
        setHeroStatus((res && res.message) || "Đã cập nhật ảnh trang chủ.", "success");
      } catch (err) {
        setHeroStatus(err.message || "Không thể lưu ảnh trang chủ.", "error");
      } finally {
        if (heroSaveBtnElem) heroSaveBtnElem.disabled = false;
      }
    });
  }

  if (heroResetBtnElem) {
    heroResetBtnElem.addEventListener("click", async function () {
      heroResetBtnElem.disabled = true;
      setHeroStatus("Đang khôi phục ảnh mặc định…", "");
      try {
        var res = await StaffAPI.resetHeroImageSetting();
        if (heroFileElem) heroFileElem.value = "";
        applyHeroSettingData(res && res.data ? res.data : null);
        setHeroStatus((res && res.message) || "Đã khôi phục ảnh mặc định.", "success");
      } catch (err) {
        setHeroStatus(err.message || "Không thể khôi phục ảnh mặc định.", "error");
        heroResetBtnElem.disabled = false;
      }
    });
  }

  // Khởi động
  loadDashboardData();
  initAdminHeroSetting();
});
