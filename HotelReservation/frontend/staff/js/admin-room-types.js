/**
 * Admin Room Type & Gallery Management Module
 * File: HotelReservation/frontend/staff/js/admin-room-types.js
 */
document.addEventListener("DOMContentLoaded", function () {
  "use strict";

  var MAX_IMAGES = 5;
  var panel = document.getElementById("room-type-admin-panel");
  if (!panel) return;

  var selectElem = document.getElementById("room-type-select");
  var newBtn = document.getElementById("room-type-new-btn");
  var formElem = document.getElementById("room-type-form");
  var nameInput = document.getElementById("rt-name");
  var priceInput = document.getElementById("rt-base-price");
  var guestsInput = document.getElementById("rt-max-guests");
  var areaInput = document.getElementById("rt-area-sqm");
  var bedCountInput = document.getElementById("rt-bed-count");
  var bedTypeInput = document.getElementById("rt-bed-type");
  var amenitiesOptions = document.getElementById("rt-amenities-options");
  var amenitiesOtherInput = document.getElementById("rt-amenities-other");
  var amenityChecks = [];
  var amenityLabels = {
    wifi: "Wi-Fi", ac: "Điều hòa", tv: "TV", smart_tv: "Smart TV", desk: "Bàn làm việc",
    hot_water: "Nước nóng", refrigerator: "Tủ lạnh", balcony: "Ban công", sea_view_balcony: "Ban công hướng biển",
    bathtub: "Bồn tắm", jacuzzi: "Bồn sục Jacuzzi", minibar: "Minibar", espresso_machine: "Máy pha cà phê",
    kitchen: "Bếp nhỏ", kitchenette: "Khu bếp nhẹ", dining_table: "Bàn ăn", safe: "Két sắt"
  };
  var descInput = document.getElementById("rt-description");
  var syncPriceInput = document.getElementById("rt-sync-room-prices");
  var statusElem = document.getElementById("rt-status");
  var saveBtn = document.getElementById("rt-save-btn");

  var imagesSection = document.getElementById("rt-images-section");
  var imagesCountElem = document.getElementById("rt-images-count");
  var uploadForm = document.getElementById("rt-upload-form");
  var filesInput = document.getElementById("rt-image-files");
  var altInput = document.getElementById("rt-image-alt");
  var uploadBtn = document.getElementById("rt-upload-btn");
  var imageStatusElem = document.getElementById("rt-image-status");
  var imageGridElem = document.getElementById("rt-image-grid");

  var roomTypes = [];
  var selectedId = null;

  function setStatus(elem, msg, tone) {
    if (!elem) return;
    elem.textContent = msg || "";
    elem.className = "hero-setting-status" + (tone ? " is-" + tone : "");
  }

  function currentRoomType() {
    return roomTypes.find(function (item) {
      return Number(item.id) === Number(selectedId);
    }) || null;
  }

  function renderSelectOptions() {
    if (!selectElem) return;
    selectElem.replaceChildren();
    roomTypes.forEach(function (rt) {
      var opt = document.createElement("option");
      opt.value = String(rt.id);
      opt.textContent = rt.name + " (" + Number(rt.base_price || 0).toLocaleString("vi-VN") + "đ)";
      selectElem.appendChild(opt);
    });
    if (selectedId !== null) {
      selectElem.value = String(selectedId);
    }
  }

  function renderImages(rt) {
    if (!imagesSection || !imageGridElem) return;
    if (!rt) {
      imagesSection.hidden = true;
      imageGridElem.replaceChildren();
      return;
    }

    imagesSection.hidden = false;
    var images = Array.isArray(rt.images) ? rt.images : [];
    if (imagesCountElem) {
      imagesCountElem.textContent = "Ảnh hạng phòng (" + images.length + "/" + MAX_IMAGES + ")";
    }
    if (uploadBtn) {
      uploadBtn.disabled = images.length >= MAX_IMAGES;
    }

    imageGridElem.replaceChildren();
    if (!images.length) {
      var empty = document.createElement("p");
      empty.className = "hero-setting-status";
      empty.textContent = "Chưa có ảnh nào cho hạng phòng này.";
      imageGridElem.appendChild(empty);
      return;
    }

    images.forEach(function (img) {
      var card = document.createElement("div");
      card.className = "rt-image-card";

      var photo = document.createElement("img");
      photo.src = img.url || "";
      photo.alt = img.alt_text || rt.name || "Ảnh phòng";
      card.appendChild(photo);

      var actions = document.createElement("div");
      actions.className = "rt-image-actions";

      if (img.is_primary) {
        var badge = document.createElement("span");
        badge.className = "rt-primary-pill";
        badge.textContent = "Đại diện";
        actions.appendChild(badge);
      } else {
        var primaryBtn = document.createElement("button");
        primaryBtn.type = "button";
        primaryBtn.className = "button button-outline";
        primaryBtn.textContent = "Đặt đại diện";
        primaryBtn.addEventListener("click", function () {
          handleSetPrimary(rt.id, img.id);
        });
        actions.appendChild(primaryBtn);
      }

      var deleteBtn = document.createElement("button");
      deleteBtn.type = "button";
      deleteBtn.className = "button button-outline";
      deleteBtn.textContent = "Xóa";
      deleteBtn.addEventListener("click", function () {
        handleDeleteImage(rt.id, img.id);
      });
      actions.appendChild(deleteBtn);

      card.appendChild(actions);
      imageGridElem.appendChild(card);
    });
  }

  function renderAmenities(values) {
    if (!amenitiesOptions) return;
    amenitiesOptions.replaceChildren();
    amenityChecks = [];
    if (amenitiesOtherInput) amenitiesOtherInput.value = "";
    var selected = new Set(values);
    var choices = Object.entries(amenityLabels);
    values.forEach(function (value) {
      if (!Object.hasOwn(amenityLabels, value) && !choices.some(function (choice) { return choice[0] === value; })) choices.push([value, value]);
    });
    choices.forEach(function (choice) {
      var label = document.createElement("label"); label.className = "rt-amenity-choice";
      var input = document.createElement("input"); input.type = "checkbox"; input.value = choice[0]; input.checked = selected.has(choice[0]);
      var caption = document.createElement("span"); caption.textContent = choice[1];
      label.append(input, caption); amenitiesOptions.appendChild(label); amenityChecks.push(input);
    });
  }

  function populateForm(rt) {
    if (!rt) {
      if (nameInput) nameInput.value = "";
      if (priceInput) priceInput.value = "";
      if (guestsInput) guestsInput.value = "2";
      if (areaInput) areaInput.value = "";
      if (bedCountInput) bedCountInput.value = "1";
      if (bedTypeInput) bedTypeInput.value = "King";
      renderAmenities([]);
      if (descInput) descInput.value = "";
      if (syncPriceInput) syncPriceInput.checked = false;
      if (saveBtn) saveBtn.textContent = "Tạo hạng phòng mới";
      renderImages(null);
      return;
    }

    if (nameInput) nameInput.value = rt.name || "";
    if (priceInput) priceInput.value = rt.base_price != null ? String(Number(rt.base_price)) : "";
    if (guestsInput) guestsInput.value = rt.max_guests != null ? String(rt.max_guests) : "2";
    if (areaInput) areaInput.value = rt.area_sqm != null ? String(Number(rt.area_sqm)) : "";
    if (bedCountInput) bedCountInput.value = rt.bed_count != null ? String(rt.bed_count) : "1";
    if (bedTypeInput) bedTypeInput.value = rt.bed_type || "";
    renderAmenities(Array.isArray(rt.amenities) ? rt.amenities : []);
    if (descInput) descInput.value = rt.description || "";
    if (syncPriceInput) syncPriceInput.checked = false;
    if (saveBtn) saveBtn.textContent = "Lưu thông tin hạng phòng";
    renderImages(rt);
  }

  function upsertRoomType(updated) {
    var idx = roomTypes.findIndex(function (item) {
      return Number(item.id) === Number(updated.id);
    });
    if (idx >= 0) roomTypes[idx] = updated;
    else roomTypes.push(updated);
    selectedId = updated.id;
    renderSelectOptions();
    populateForm(updated);
  }

  async function handleSetPrimary(roomTypeId, imageId) {
    setStatus(imageStatusElem, "Đang cập nhật ảnh đại diện…", "");
    try {
      var res = await StaffAPI.setPrimaryRoomTypeImage(roomTypeId, imageId);
      if (res && res.data) upsertRoomType(res.data);
      setStatus(imageStatusElem, (res && res.message) || "Đã đặt ảnh đại diện.", "success");
    } catch (err) {
      setStatus(imageStatusElem, err.message || "Không thể đặt ảnh đại diện.", "error");
    }
  }

  async function handleDeleteImage(roomTypeId, imageId) {
    setStatus(imageStatusElem, "Đang xóa ảnh…", "");
    try {
      var res = await StaffAPI.deleteRoomTypeImage(roomTypeId, imageId);
      if (res && res.data) upsertRoomType(res.data);
      setStatus(imageStatusElem, (res && res.message) || "Đã xóa ảnh.", "success");
    } catch (err) {
      setStatus(imageStatusElem, err.message || "Không thể xóa ảnh.", "error");
    }
  }

  if (selectElem) {
    selectElem.addEventListener("change", function () {
      selectedId = Number(selectElem.value);
      setStatus(statusElem, "", "");
      setStatus(imageStatusElem, "", "");
      populateForm(currentRoomType());
    });
  }

  if (newBtn) {
    newBtn.addEventListener("click", function () {
      selectedId = null;
      setStatus(statusElem, "Nhập thông tin để tạo hạng phòng mới.", "");
      setStatus(imageStatusElem, "", "");
      populateForm(null);
    });
  }

  if (formElem) {
    formElem.addEventListener("submit", async function (event) {
      event.preventDefault();
      var extraAmenities = (amenitiesOtherInput ? amenitiesOtherInput.value : "")
        .split(",")
        .map(function (s) { return s.trim(); })
        .filter(Boolean);
      var amenities = Array.from(new Set(amenityChecks.filter(function (input) { return input.checked; })
        .map(function (input) { return input.value; }).concat(extraAmenities)));

      var payload = {
        name: nameInput ? nameInput.value.trim() : "",
        base_price: priceInput ? Number(priceInput.value) : 0,
        max_guests: guestsInput ? Number(guestsInput.value) : 2,
        bed_count: bedCountInput && bedCountInput.value ? Number(bedCountInput.value) : 1,
        bed_type: bedTypeInput ? bedTypeInput.value.trim() : "King",
        area_sqm: areaInput && areaInput.value ? Number(areaInput.value) : null,
        amenities: amenities,
        description: descInput ? descInput.value.trim() : "",
        sync_room_prices: Boolean(syncPriceInput && syncPriceInput.checked)
      };

      if (saveBtn) saveBtn.disabled = true;
      setStatus(statusElem, "Đang lưu hạng phòng…", "");
      try {
        var res = selectedId === null
          ? await StaffAPI.createRoomType(payload)
          : await StaffAPI.updateRoomType(selectedId, payload);
        if (res && res.data) upsertRoomType(res.data);
        setStatus(statusElem, (res && res.message) || "Đã lưu hạng phòng.", "success");
      } catch (err) {
        setStatus(statusElem, err.message || "Không thể lưu hạng phòng.", "error");
      } finally {
        if (saveBtn) saveBtn.disabled = false;
      }
    });
  }

  if (uploadForm) {
    uploadForm.addEventListener("submit", async function (event) {
      event.preventDefault();
      var rt = currentRoomType();
      if (!rt) return;

      var files = filesInput && filesInput.files ? Array.from(filesInput.files) : [];
      if (!files.length) {
        setStatus(imageStatusElem, "Vui lòng chọn ít nhất 1 ảnh.", "error");
        return;
      }
      var existing = Array.isArray(rt.images) ? rt.images.length : 0;
      if (existing + files.length > MAX_IMAGES) {
        setStatus(imageStatusElem, "Mỗi hạng phòng tối đa " + MAX_IMAGES + " ảnh (hiện có " + existing + ").", "error");
        return;
      }
      for (var i = 0; i < files.length; i += 1) {
        if (files[i].size > 4 * 1024 * 1024) {
          setStatus(imageStatusElem, "Ảnh \"" + files[i].name + "\" vượt quá 4 MB.", "error");
          return;
        }
      }

      var formData = new FormData();
      files.forEach(function (file) { formData.append("images[]", file); });
      if (altInput && altInput.value.trim()) {
        formData.append("alt_text", altInput.value.trim());
      }

      if (uploadBtn) uploadBtn.disabled = true;
      setStatus(imageStatusElem, "Đang tải ảnh lên…", "");
      try {
        var res = await StaffAPI.uploadRoomTypeImages(rt.id, formData);
        if (filesInput) filesInput.value = "";
        if (altInput) altInput.value = "";
        if (res && res.data) upsertRoomType(res.data);
        setStatus(imageStatusElem, (res && res.message) || "Đã tải ảnh lên.", "success");
      } catch (err) {
        setStatus(imageStatusElem, err.message || "Không thể tải ảnh lên.", "error");
        if (uploadBtn) uploadBtn.disabled = false;
      }
    });
  }

  async function init() {
    if (typeof window.staffSessionReady !== "undefined") {
      await window.staffSessionReady;
    }
    if (StaffAPI.getCurrentRole() !== "admin") {
      panel.hidden = true;
      return;
    }
    panel.hidden = false;
    try {
      var res = await StaffAPI.getRoomTypes();
      roomTypes = Array.isArray(res && res.data) ? res.data : [];
      selectedId = roomTypes.length ? roomTypes[0].id : null;
      renderSelectOptions();
      populateForm(currentRoomType());
    } catch (err) {
      setStatus(statusElem, err.message || "Không tải được danh sách hạng phòng.", "error");
    }
  }

  init();
});
