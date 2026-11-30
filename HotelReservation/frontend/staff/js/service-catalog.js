'use strict';
document.addEventListener('DOMContentLoaded', async () => {
  if (!(await window.staffSessionReady)) return;
  const $ = id => document.getElementById(id), form = $('catalog-form'), dialog = $('catalog-dialog'), confirmDialog = $('catalog-confirm-dialog');
  let services = [], editing = null, pending = null, sending = false, loading = false;
  const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  function feedback(text, error = false) { $('catalog-feedback').textContent = text; $('catalog-feedback').classList.toggle('is-error', error); }
  function render() {
    $('catalog-rows').innerHTML = services.map(s => '<tr><td data-label="Tên">' + escape(s.name) + '</td><td data-label="Nhóm">' + escape(s.category || '—') + '</td><td data-label="Giá">' + escape(new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND', maximumFractionDigits: 2 }).format(s.price)) + '</td><td data-label="Đơn vị">' + escape(s.unit) + '</td><td data-label="Tình trạng">' + (s.is_available ? 'Đang phục vụ' : 'Ngừng phục vụ') + '</td><td data-label="Thao tác"><div class="catalog-actions"><button class="button" data-edit="' + s.id + '"' + (!s.capabilities.can_delete ? ' aria-describedby="catalog-delete-reason-' + s.id + '"' : '') + '>Sửa</button><button class="button" data-toggle="' + s.id + '">' + (s.is_available ? 'Ngừng phục vụ' : 'Kích hoạt') + '</button><button class="button" data-delete="' + s.id + '"' + (!s.capabilities.can_delete ? ' disabled' : '') + '>Xóa</button></div>' + (!s.capabilities.can_delete ? '<small class="catalog-reason" id="catalog-delete-reason-' + s.id + '">Dịch vụ đã có lịch sử đặt. Bạn có thể ngừng cung cấp.</small>' : '') + '</td></tr>').join('');
  }
  function controls() {
    document.querySelectorAll('#catalog-filters input, #catalog-filters select, #catalog-filters button, #catalog-add, #catalog-rows button, #catalog-form input, #catalog-form select, #catalog-form textarea, #catalog-form button, #catalog-confirm-dialog button').forEach(el => { el.disabled = sending || loading; });
    for (const s of services) if (!s.capabilities.can_delete) document.querySelector('[data-delete="' + s.id + '"]')?.setAttribute('disabled', '');
    if (editing && !editing.capabilities.can_change_identity) { form.elements.name.disabled = true; form.elements.unit.disabled = true; }
  }
  async function load() {
    if (loading) return;
    const filters = Object.fromEntries([...$('catalog-filters').elements].filter(el => el.name).map(el => [el.name, el.value]));
    loading = true; controls(); feedback('Đang tải…');
    try {
      Object.keys(filters).forEach(k => { if (filters[k] === '') delete filters[k]; });
      const result = await StaffAPI.getManagedServices(filters);
      services = result.data; render();
      const selected = $('catalog-category-filter').value;
      $('catalog-category-filter').innerHTML = '<option value="">Tất cả nhóm</option>' + result.categories.map(c => '<option>' + escape(c) + '</option>').join('');
      $('catalog-category-filter').value = selected;
      $('catalog-groups').innerHTML = result.categories.map(c => '<option value="' + escape(c) + '"></option>').join('');
      feedback(services.length ? services.length + ' dịch vụ.' : 'Không có dịch vụ phù hợp.');
    } catch (err) { feedback(err.message, true); }
    finally { loading = false; controls(); }
  }
  function open(service = null) {
    editing = service; form.reset(); $('catalog-form-error').textContent = '';
    $('catalog-title').textContent = service ? 'Sửa dịch vụ' : 'Thêm dịch vụ';
    if (service) for (const field of ['name', 'unit', 'category', 'price', 'description']) form.elements[field].value = service[field] ?? '';
    form.elements.is_available.value = service?.is_available === false ? '0' : '1';
    const identityLocked = service && !service.capabilities.can_change_identity;
    $('catalog-identity-reason').textContent = identityLocked ? 'Tên và đơn vị: Không thể thay đổi vì dịch vụ đã có lịch sử đặt. Muốn đổi, hãy ngừng dịch vụ cũ và tạo mới.' : '';
    if (identityLocked) dialog.setAttribute('aria-describedby', 'catalog-identity-reason');
    else dialog.removeAttribute('aria-describedby');
    controls(); dialog.showModal();
  }
  function errorText(err) { return Object.values(err.data?.errors || {}).flat().join(' ') || err.message; }
  $('catalog-add').addEventListener('click', () => open());
  $('catalog-close').addEventListener('click', () => { if (!sending) dialog.close(); });
  $('catalog-cancel').addEventListener('click', () => { if (!sending) confirmDialog.close(); });
  for (const d of [dialog, confirmDialog]) {
    d.addEventListener('cancel', e => { if (sending) e.preventDefault(); });
    d.addEventListener('keydown', e => {
      if (e.key !== 'Tab') return;
      const fields = [...d.querySelectorAll('input, select, textarea, button')].filter(el => !el.disabled);
      const first = fields[0], last = fields.at(-1);
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last?.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first?.focus(); }
      else if (!fields.length) e.preventDefault();
    });
  }
  $('catalog-filters').addEventListener('submit', e => { e.preventDefault(); if (!sending) load(); });
  $('catalog-rows').addEventListener('click', e => {
    const button = e.target.closest('button'); if (!button || sending || loading) return;
    const action = ['edit', 'toggle', 'delete'].find(key => button.dataset[key]);
    const service = services.find(s => String(s.id) === button.dataset[action]); if (!service) return;
    if (action === 'edit') return open(service);
    pending = { action, service };
    $('catalog-confirm-title').textContent = action === 'delete' ? 'Xóa dịch vụ?' : (service.is_available ? 'Ngừng phục vụ?' : 'Kích hoạt dịch vụ?');
    $('catalog-confirm-description').textContent = service.name + (action === 'delete' ? ' — Sau khi xóa, dịch vụ sẽ không còn trong danh sách.' : ' — Thay đổi chỉ áp dụng cho đơn mới.');
    $('catalog-confirm-error').textContent = ''; confirmDialog.showModal();
  });
  $('catalog-confirm').addEventListener('click', async () => {
    if (sending || !pending) return;
    sending = true; controls(); $('catalog-confirm-error').textContent = 'Đang lưu…';
    try {
      if (pending.action === 'delete') await StaffAPI.deleteService(pending.service.id);
      else await StaffAPI.updateService(pending.service.id, { is_available: !pending.service.is_available });
      confirmDialog.close(); await load();
    } catch (err) { $('catalog-confirm-error').textContent = errorText(err); }
    finally { sending = false; controls(); }
  });
  form.addEventListener('submit', async e => {
    e.preventDefault(); if (sending) return;
    const payload = Object.fromEntries(new FormData(form));
    payload.is_available = form.elements.is_available.value === '1';
    payload.category = payload.category?.trim() || null; payload.description = payload.description || null;
    sending = true; controls(); $('catalog-form-error').textContent = 'Đang lưu…';
    try {
      if (editing) await StaffAPI.updateService(editing.id, payload); else await StaffAPI.createService(payload);
      dialog.close(); await load();
    } catch (err) { $('catalog-form-error').textContent = errorText(err); }
    finally { sending = false; controls(); }
  });
  const toggle = $('menu-toggle'), backdrop = $('sidebar-backdrop');
  function menu(open) { $('sidebar').classList.toggle('is-open', open); toggle.setAttribute('aria-expanded', String(open)); backdrop.hidden = !open; document.body.classList.toggle('menu-open', open); }
  toggle.addEventListener('click', () => menu(toggle.getAttribute('aria-expanded') !== 'true'));
  backdrop.addEventListener('click', () => menu(false));
  await load();
});
