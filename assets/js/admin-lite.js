(function () {
  'use strict';

  function selectTab(tab) {
    var root = tab.closest('.ss-tabs-wrap');
    if (!root) return;
    root.querySelectorAll('[data-tab-target]').forEach(function (item) {
      var active = item === tab;
      item.classList.toggle('is-active', active);
      item.setAttribute('aria-selected', active ? 'true' : 'false');
      item.setAttribute('tabindex', active ? '0' : '-1');
    });
    root.querySelectorAll('[data-tab-panel]').forEach(function (panel) {
      panel.classList.toggle('is-active', panel.getAttribute('data-tab-panel') === tab.getAttribute('data-tab-target'));
    });
  }

  document.addEventListener('keydown', function (event) {
    var tab = event.target.closest('[data-tab-target]');
    if (!tab || ['ArrowLeft', 'ArrowRight', 'Home', 'End'].indexOf(event.key) === -1) return;
    var tabs = Array.from(tab.closest('[role="tablist"]').querySelectorAll('[data-tab-target]'));
    var index = tabs.indexOf(tab);
    var rtl = window.getComputedStyle(tab).direction === 'rtl';
    if (event.key === 'Home') index = 0;
    else if (event.key === 'End') index = tabs.length - 1;
    else index = (index + ((event.key === 'ArrowLeft') === rtl ? 1 : -1) + tabs.length) % tabs.length;
    event.preventDefault();
    selectTab(tabs[index]);
    tabs[index].focus();
  });

  document.addEventListener('click', function (event) {
    var tab = event.target.closest('[data-tab-target]');
    if (tab) {
      selectTab(tab);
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
    if (label) label.textContent = input.checked
      ? (input.getAttribute('data-switch-label-on') || 'فعال')
      : (input.getAttribute('data-switch-label-off') || 'غیرفعال');
  });
}());
