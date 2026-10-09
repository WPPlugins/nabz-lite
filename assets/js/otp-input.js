/* Six visible capsules backed by one native input for SMS autofill and paste. */
(function () {
    'use strict';
    function enhance(input) {
        if (input.closest('.nbz-otp-capsules')) return;
        var wrap = document.createElement('div');
        wrap.className = 'nbz-otp-capsules';
        wrap.dir = 'ltr';
        input.parentNode.insertBefore(wrap, input);
        wrap.appendChild(input);
        input.classList.add('nbz-otp-native');
        input.minLength = input.maxLength = 6;
        var cells = [];
        for (var i = 0; i < 6; i++) {
            var cell = document.createElement('span');
            cell.className = 'nbz-otp-capsule';
            cell.setAttribute('aria-hidden', 'true');
            wrap.appendChild(cell);
            cells.push(cell);
        }
        function render() {
            var digits = input.value.replace(/[۰-۹]/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'.indexOf(d); })
                .replace(/[٠-٩]/g, function (d) { return '٠١٢٣٤٥٦٧٨٩'.indexOf(d); })
                .replace(/\D/g, '').slice(0, 6);
            if (input.value !== digits) input.value = digits;
            var active = Math.min(input.selectionStart == null ? digits.length : input.selectionStart, 5);
            cells.forEach(function (cell, index) {
                cell.textContent = digits[index] || '';
                cell.classList.toggle('is-filled', !!digits[index]);
                cell.classList.toggle('is-active', document.activeElement === input && index === active);
            });
        }
        ['input', 'focus', 'blur', 'keyup', 'click'].forEach(function (event) {
            input.addEventListener(event, render);
        });
        if (input.form) input.form.addEventListener('reset', function () { setTimeout(render, 0); });
        render();
    }
    function resendCooldown(button, countdown) {
        var deadlines = {};
        var mobile = '';
        var busy = false;
        var timer = 0;
        var number = new Intl.NumberFormat('fa-IR', { minimumIntegerDigits: 2, useGrouping: false });
        function remaining() {
            return Math.max(0, Math.ceil(((deadlines[mobile] || 0) - Date.now()) / 1000));
        }
        function render() {
            var seconds = remaining();
            if (button) button.disabled = busy || !mobile || seconds > 0;
            if (countdown) {
                countdown.textContent = seconds > 0 ? number.format(Math.floor(seconds / 60)) + ':' + number.format(seconds % 60) : '';
                countdown.hidden = seconds === 0;
            }
            Object.keys(deadlines).forEach(function (key) {
                if (deadlines[key] <= Date.now()) delete deadlines[key];
            });
            if (!Object.keys(deadlines).length && timer) {
                clearInterval(timer);
                timer = 0;
            }
        }
        render();
        return {
            remaining: remaining,
            select: function (value) { mobile = value || ''; render(); },
            setBusy: function (value) { busy = !!value; render(); },
            start: function (value, seconds) {
                mobile = value;
                var duration = Number(seconds);
                if (!Number.isFinite(duration) || duration <= 0) duration = 60;
                deadlines[mobile] = Math.max(deadlines[mobile] || 0, Date.now() + duration * 1000);
                if (!timer) timer = setInterval(render, 1000);
                render();
            }
        };
    }
    window.NabzOtpInput = {
        refresh: function (input) { input.dispatchEvent(new Event('input', { bubbles: true })); },
        resendCooldown: resendCooldown
    };
    function init() {
        document.querySelectorAll('[data-nbz-otp-input]').forEach(enhance);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
}());
