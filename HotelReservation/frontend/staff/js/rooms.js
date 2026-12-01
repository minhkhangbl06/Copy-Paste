'use strict';
document.addEventListener('DOMContentLoaded', async function () {
  if (!(await window.staffSessionReady)) return;
  const $ = id => document.getElementById(id);
  const dialog = $('room-dialog'), form = $('room-form');
  let rooms = [], types = [], editing = null, sending = false, loading = false;
  const money = value => new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND' }).format(Number(value));
  const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const groups = { identity: 'Đổi số phòng/hạng', floor: 'Sửa tầng', price: 'Đổi giá', deactivate: 'Ngừng hoạt động', delete: 'Xóa' };
  const deleteDialog = $('room-delete-dialog'), reasonsDialog = $('room-reasons-dialog');
  let deleting = null;
  function groupDetails(room) {
    return Object.entries(groups).map(([key, label]) => '<section><h3>' + label + '</h3><p>' + escape((room.capabilities.reasons[key] || []).join(' ') || 'Được phép thực hiện.') + '</p></section>').join('');
  }
  function summary(room) {
    const reasons = room.capabilities.reasons;
    const occupied = room.status === 'occupied';
    const briefs = {
      identity: occupied ? 'đang có khách' : 'đã có dữ liệu sử dụng',
      floor: occupied ? 'đang có khách' : 'còn đơn chưa hoàn tất',
      price: 'cần đối soát giá',
      deactivate: occupied ? 'đang có khách' : (reasons.floor?.length ? 'còn đơn chưa hoàn tất' : 'còn việc buồng phòng'),
      delete: occupied ? 'đang có khách' : 'đã có dữ liệu sử dụng'
    };
    return Object.entries(groups).filter(([key]) => reasons[key]?.length).map(([key, label]) => '<small class="room-reasons">' + label + ': ' + briefs[key] + '</small>').join('');
  }
  function feedback(message, error) { $('room-feedback').textContent = message; $('room-feedback').classList.toggle('is-error', Boolean(error)); }
  function render() {
    $('room-rows').innerHTML = rooms.map(room => {
      const caps = room.capabilities;
      const blocked = room.is_active && !caps.can_deactivate;
      return '<tr><td>' + escape(room.room_number) + '</td><td>' + escape(StaffAPI.roomTypeName(room)) + '</td><td>' + escape(room.floor ?? '—') + '</td><td>' + escape(money(room.price_per_night)) + '</td><td>' + escape(({ available: 'Sẵn sàng', occupied: 'Đang ở', dirty: 'Cần dọn', maintenance: 'Bảo trì' })[room.status] || room.status) + '</td><td>' + (room.is_active ? 'Đang hoạt động' : 'Ngừng hoạt động') + '</td><td><div class="room-row-actions"><button class="button" data-edit="' + room.id + '">Sửa</button> <button class="button" data-toggle="' + room.id + '"' + (blocked || sending ? ' disabled' : '') + '>' + (room.is_active ? 'Ngừng hoạt động' : 'Kích hoạt lại') + '</button> <button class="button" data-delete="' + room.id + '"' + (!caps.can_delete || sending ? ' disabled' : '') + '>Xóa</button>' + '<button class="button" data-reasons="' + room.id + '">Xem lý do</button></div>' + summary(room) + '</td></tr>';
    }).join('');
  }
  async function load() {
    if (loading) return;
    loading = true;
    feedback('Đang tải…');
    try {
      const filters = Object.fromEntries(new FormData($('room-filters')));
      Object.keys(filters).forEach(k => { if (filters[k] === '') delete filters[k]; });
      rooms = (await StaffAPI.getManagedRooms(filters)).data;
      render(); feedback(rooms.length ? rooms.length + ' phòng.' : 'Không có phòng phù hợp.');
    } catch (err) { feedback(err.message, true); }
    finally { loading = false; }
  }
  function previewType() {
    const type = types.find(t => String(t.id) === $('room-type').value);
    $('room-price-hint').textContent = type ? 'Giá hạng gợi ý: ' + money(type.base_price) + ' / đêm.' : 'Chọn hạng để xem giá gợi ý.';
    $('room-type-images').replaceChildren();
    for (const img of type?.images || []) {
      const image = document.createElement('img'); image.src = img.url; image.alt = img.alt_text || type.name;
      $('room-type-images').append(image);
    }
    $('room-use-type-price').disabled = !type || (editing && !editing.capabilities.can_change_price) || sending;
  }
  function open(room) {
    editing = room || null; form.reset();
    $('room-dialog-title').textContent = room ? 'Sửa phòng ' + room.room_number : 'Thêm phòng';
    $('room-form-error').textContent = '';
    $('room-number').value = room?.room_number || '';
    $('room-type').value = room?.room_type_id || '';
    $('room-floor').value = room?.floor ?? 0;
    $('room-price').value = room?.price_per_night ?? '';
    const caps = room?.capabilities;
    $('room-number').disabled = $('room-type').disabled = Boolean(caps && !caps.can_change_identity);
    $('room-floor').disabled = Boolean(caps && !caps.can_change_floor);
    $('room-price').disabled = Boolean(caps && !caps.can_change_price);
    $('room-lock-reasons').textContent = room ? 'Các lý do khóa được hiển thị cạnh từng mục.' : 'Phòng mới mặc định đang hoạt động và sẵn sàng.';
    for (const key of ['identity', 'floor', 'price']) $('room-' + key + '-reasons').textContent = room ? (caps.reasons[key] || []).join(' ') : '';
    previewType(); dialog.showModal();
  }
  $('room-type').addEventListener('change', () => {
    previewType();
    // Only an empty new-room price takes a suggestion; switching types preserves user input.
    if (!editing && $('room-price').value === '') {
      const type = types.find(t => String(t.id) === $('room-type').value);
      if (type) $('room-price').value = type.base_price;
    }
  });
  $('room-use-type-price').addEventListener('click', () => {
    const type = types.find(t => String(t.id) === $('room-type').value);
    if (type) $('room-price').value = type.base_price;
  });
  $('room-add').addEventListener('click', () => open());
  $('room-close').addEventListener('click', () => { if (!sending) dialog.close(); });
  dialog.addEventListener('cancel', e => { if (sending) e.preventDefault(); });
  $('room-filters').addEventListener('submit', e => { e.preventDefault(); load(); });
  $('room-rows').addEventListener('click', async e => {
    const button = e.target.closest('button');
    if (!button || sending) return;
    const room = rooms.find(r => r.id === Number(button.dataset.edit || button.dataset.toggle || button.dataset.delete || button.dataset.reasons));
    if (!room) return;
    if (button.dataset.edit) { open(room); return; }
    if (button.dataset.reasons) {
      $('room-reasons-title').textContent = 'Lý do — Phòng ' + room.room_number;
      $('room-reasons-groups').innerHTML = groupDetails(room); reasonsDialog.showModal(); return;
    }
    if (button.dataset.delete) {
      if (!room.capabilities.can_delete) return;
      deleting = room; $('room-delete-title').textContent = 'Xóa phòng ' + room.room_number + '?';
      $('room-delete-error').textContent = ''; deleteDialog.showModal(); return;
    }
    sending = true; render();
    try { await StaffAPI.updateRoom(room.id, { is_active: !room.is_active }); await load(); }
    catch (err) { feedback(err.message, true); }
    finally { sending = false; render(); }
  });
  $('room-reasons-close').addEventListener('click', () => reasonsDialog.close());
  $('room-delete-cancel').addEventListener('click', () => { if (!sending) deleteDialog.close(); });
  deleteDialog.addEventListener('cancel', e => { if (sending) e.preventDefault(); });
  $('room-delete-confirm').addEventListener('click', async () => {
    if (sending || !deleting) return;
    sending = true; $('room-delete-confirm').disabled = $('room-delete-cancel').disabled = true;
    $('room-delete-error').textContent = 'Đang xóa…'; render();
    try {
      await StaffAPI.deleteRoom(deleting.id);
      rooms = rooms.filter(room => room.id !== deleting.id);
      deleteDialog.close(); render(); feedback('Đã xóa phòng ' + deleting.room_number + '.');
    } catch (err) { $('room-delete-error').textContent = err.message; }
    finally { sending = false; $('room-delete-confirm').disabled = $('room-delete-cancel').disabled = false; render(); }
  });
  form.addEventListener('submit', async e => {
    e.preventDefault(); if (sending) return;
    const payload = {};
    for (const [field, id] of [['room_number', 'room-number'], ['room_type_id', 'room-type'], ['floor', 'room-floor'], ['price_per_night', 'room-price']]) {
      if (!$(id).disabled) payload[field] = $(id).value;
    }
    sending = true; $('room-save').disabled = $('room-close').disabled = true; previewType();
    $('room-form-error').textContent = 'Đang lưu…';
    try {
      if (editing) await StaffAPI.updateRoom(editing.id, payload); else await StaffAPI.createRoom(payload);
      dialog.close(); await load();
    } catch (err) {
      const details = err.data?.errors ? Object.values(err.data.errors).flat().join(' ') : '';
      $('room-form-error').textContent = [err.message, details].filter(Boolean).join(' ');
    } finally { sending = false; $('room-save').disabled = $('room-close').disabled = false; previewType(); render(); }
  });
  const toggle = $('menu-toggle'), backdrop = $('sidebar-backdrop');
  function menu(open) { $('sidebar').classList.toggle('is-open', open); toggle.setAttribute('aria-expanded', String(open)); backdrop.hidden = !open; document.body.classList.toggle('menu-open', open); }
  toggle.addEventListener('click', () => menu(toggle.getAttribute('aria-expanded') !== 'true'));
  backdrop.addEventListener('click', () => menu(false));
  try {
    types = (await StaffAPI.getRoomTypes()).data;
    const options = types.map(t => '<option value="' + t.id + '">' + escape(t.name) + '</option>').join('');
    $('room-type').insertAdjacentHTML('beforeend', options); $('room-filter-type').insertAdjacentHTML('beforeend', options);
    $('room-add').disabled = false; await load();
  } catch (err) { feedback(err.message, true); }
});
