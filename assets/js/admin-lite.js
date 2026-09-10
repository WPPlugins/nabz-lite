(function () {
  'use strict';

  document.addEventListener('click', function (event) {
    var tab = event.target.closest('[data-tab-target]');
    if (tab) {
      var root = tab.closest('.ss-tabs-wrap');
      if (!root) return;
      root.querySelectorAll('[data-tab-target]').forEach(function (item) {
        var active = item === tab;
        item.classList.toggle('is-active', active);
        item.setAttribute('aria-selected', active ? 'true' : 'false');
      });
      root.querySelectorAll('[data-tab-panel]').forEach(function (panel) {
        panel.classList.toggle('is-active', panel.getAttribute('data-tab-panel') === tab.getAttribute('data-tab-target'));
      });
      return;
    }

    var remove = event.target.closest('[data-admin-remove]');
    if (remove) {
      var row = remove.closest('[data-admin-row]');
      if (row) row.remove();
      return;
    }

    var add = event.target.closest('[data-admin-add]');
    if (add) {
      var block = add.closest('[data-admin-next]');
      var form = add.closest('form');
      var template = form && form.querySelector('template[data-admin-tpl]');
      var list = form && form.querySelector('[data-admin-list]');
      if (!block || !template || !list) return;
      var index = parseInt(block.getAttribute('data-admin-next') || '0', 10);
      var html = template.innerHTML.replace(/__i__/g, String(index));
      var wrapper = document.createElement('div');
      wrapper.innerHTML = html.trim();
      var row = wrapper.firstElementChild;
      if (!row) return;
      var name = form.querySelector('#nbz-admin-new-name');
      var phone = form.querySelector('#nbz-admin-new-phone');
      row.querySelector('[name$="[name]"]').value = name ? name.value.trim() : '';
      row.querySelector('[name$="[phone]"]').value = phone ? phone.value.trim() : '';
      if (!row.querySelector('[name$="[phone]"]').value) return;
      list.appendChild(row);
      block.setAttribute('data-admin-next', String(index + 1));
      if (name) name.value = '';
      if (phone) phone.value = '';
      return;
    }

    var preview = event.target.closest('[data-nbz-message-preview]');
    if (preview) {
      var bundle = window.NabzMessagePreviews || {};
      var data = bundle.previews || {};
      var item = data[preview.getAttribute('data-nbz-message-preview')] || {};
      var sample = item.sample || item.text || item.message || 'نمونه‌ای برای این پیام روی سرویس نبض ثبت نشده است.';
      window.alert(String(sample));
    }
  });

  document.addEventListener('change', function (event) {
    var input = event.target.closest('.ss-switch input[type="checkbox"]');
    if (!input) return;
    var label = input.parentElement && input.parentElement.querySelector('.ss-switch__label');
    if (label) label.textContent = input.checked ? 'فعال' : 'غیرفعال';
  });
}());
