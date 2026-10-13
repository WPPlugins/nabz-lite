(function () {
    'use strict';

    function initialize(control) {
        var select = control.querySelector('#nabz_shipping_method');
        var button = control.querySelector('[data-nbz-custom-shipping]');
        var fields = control.querySelector('[data-nbz-custom-shipping-fields]');
        var name = control.querySelector('[data-nbz-custom-shipping-name]');

        if (!select || !button || !fields || !name) {
            return;
        }

        function sync() {
            var custom = select.value === 'custom';
            fields.hidden = !custom;
            name.required = custom;
            button.setAttribute('aria-expanded', custom ? 'true' : 'false');
            control.classList.toggle('is-custom', custom);
        }

        select.addEventListener('change', sync);
        button.addEventListener('click', function () {
            select.value = 'custom';
            sync();
            name.focus();
        });
        sync();
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-nbz-shipping-control]').forEach(initialize);
    });
}());
