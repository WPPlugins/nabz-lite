(function () {
  'use strict';

  // Preview choices are transient. No action contacts the API or saves settings.
  function selectMode(button) {
    var root = button.closest('[data-nbz-premium-preview]');
    var mode = button.getAttribute('data-campaign-mode');
    root.querySelectorAll('[data-campaign-mode]').forEach(function (item) {
      var selected = item === button;
      item.classList.toggle('is-active', selected);
      item.setAttribute('aria-selected', selected ? 'true' : 'false');
      item.tabIndex = selected ? 0 : -1;
    });
    root.querySelectorAll('[data-campaign-mode-panel]').forEach(function (panel) {
      panel.hidden = panel.getAttribute('data-campaign-mode-panel') !== mode;
    });
    var templates = root.querySelector('[data-campaign-templates]');
    if (templates) templates.hidden = mode !== 'manual';
  }

  document.querySelectorAll('[data-nbz-premium-preview]').forEach(function (root) {
    function syncChoices() {
      root.querySelectorAll('input[data-nbz-preview-control][type="radio"]').forEach(function (input) {
        var card = input.closest('.ss-pick');
        if (card) card.style.borderColor = input.checked ? '#0a0a0a' : '';
      });
      var all = root.querySelector('input[data-cta-all][data-nbz-preview-control]');
      if (all) root.querySelectorAll('input[data-cta-single][data-nbz-preview-control]').forEach(function (input) {
        input.disabled = all.checked;
        input.closest('.ss-msg-item').classList.toggle('is-preview-dependent', all.checked);
      });
    }
    root.addEventListener('change', syncChoices);
    syncChoices();
    root.querySelectorAll('[data-tab-target], [data-campaign-mode]').forEach(function (tab) {
      tab.tabIndex = tab.getAttribute('aria-selected') === 'true' ? 0 : -1;
    });
    root.addEventListener('click', function (event) {
      var button = event.target.closest('[data-campaign-mode]');
      if (button) selectMode(button);
    });
    root.addEventListener('keydown', function (event) {
      var button = event.target.closest('[data-campaign-mode]');
      if (!button || ['ArrowLeft', 'ArrowRight', 'Home', 'End'].indexOf(event.key) === -1) return;
      var tabs = Array.from(root.querySelectorAll('[data-campaign-mode]'));
      var index = tabs.indexOf(button);
      var rtl = window.getComputedStyle(button).direction === 'rtl';
      if (event.key === 'Home') index = 0;
      else if (event.key === 'End') index = tabs.length - 1;
      else index = (index + ((event.key === 'ArrowLeft') === rtl ? 1 : -1) + tabs.length) % tabs.length;
      event.preventDefault();
      selectMode(tabs[index]);
      tabs[index].focus();
    });
  });
}());
