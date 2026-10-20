(function () {
    'use strict';
    var modal = document.getElementById('nbz-wallet-topup');
    var opener = document.querySelector('[data-nbz-wallet-open]');
    if (!modal || !opener || typeof NabzAccount === 'undefined') return;
    var dialog = modal.querySelector('[data-nbz-wallet-dialog]');
    var form = modal.querySelector('[data-nbz-wallet-form]');
    var input = modal.querySelector('[data-nbz-wallet-amount]');
    var status = modal.querySelector('[data-nbz-wallet-status]');
    var submit = modal.querySelector('[data-nbz-wallet-submit]');
    var presets = modal.querySelectorAll('[data-nbz-wallet-preset]');
    var min = 10000;
    var available = false, pending = false, revision = 0;
    var requestId = '', requestAmount = 0;
    var money = new Intl.NumberFormat('fa-IR');

    function digits(value) {
        return String(value).replace(/[۰-۹]/g, function (c) { return String('۰۱۲۳۴۵۶۷۸۹'.indexOf(c)); })
            .replace(/[٠-٩]/g, function (c) { return String('٠١٢٣٤٥٦٧٨٩'.indexOf(c)); })
            .replace(/[,٬\s]/g, '');
    }
    function formatAmountInput() {
        var raw = digits(input.value);
        if (raw && (!/^[0-9]+$/.test(raw) || !Number.isSafeInteger(Number(raw)))) return;
        var cursor = typeof input.selectionStart === 'number' ? input.selectionStart : input.value.length;
        var digitsBeforeCursor = digits(input.value.slice(0, cursor)).length;
        input.value = raw ? Number(raw).toLocaleString('en-US') : '';
        var nextCursor = 0, seen = 0;
        while (nextCursor < input.value.length && seen < digitsBeforeCursor) {
            if (/\d/.test(input.value.charAt(nextCursor))) seen++;
            nextCursor++;
        }
        if (document.activeElement === input && input.setSelectionRange) {
            input.setSelectionRange(nextCursor, nextCursor);
        }
    }
    function message(text, error) {
        status.textContent = text;
        status.classList.toggle('is-error', !!error);
    }
    function request(action, data) {
        var body = new URLSearchParams({ action: action, _wpnonce: NabzAccount.nonce });
        Object.keys(data || {}).forEach(function (key) { body.set(key, data[key]); });
        return fetch(NabzAccount.ajaxUrl, { method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' }, body: body.toString()
        }).then(function (response) { return response.json(); });
    }
    function selected() {
        presets.forEach(function (button) {
            button.setAttribute('aria-pressed', digits(input.value) === button.getAttribute('data-nbz-wallet-preset') ? 'true' : 'false');
        });
    }
    function uuid() {
        if (window.crypto.randomUUID) return window.crypto.randomUUID();
        var bytes = new Uint8Array(16);
        window.crypto.getRandomValues(bytes);
        bytes[6] = (bytes[6] & 15) | 64;
        bytes[8] = (bytes[8] & 63) | 128;
        var hex = Array.prototype.map.call(bytes, function (byte) { return ('0' + byte.toString(16)).slice(-2); }).join('');
        return hex.slice(0, 8) + '-' + hex.slice(8, 12) + '-' + hex.slice(12, 16) + '-' + hex.slice(16, 20) + '-' + hex.slice(20);
    }
    function busy(on) {
        pending = on;
        submit.disabled = on || !available;
        input.disabled = on;
        presets.forEach(function (button) {
            var amount = Number(button.getAttribute('data-nbz-wallet-preset'));
            button.disabled = on || amount < min;
        });
        dialog.setAttribute('aria-busy', on ? 'true' : 'false');
    }
    function close() {
        if (pending) return;
        revision++;
        modal.hidden = true;
        document.body.classList.remove('nbz-wallet-modal-open');
        opener.setAttribute('aria-expanded', 'false');
        opener.focus();
    }
    function renewSession(result) {
        if (!result || !result.data || result.data.code !== 'account_reauth_required') return false;
        busy(false);
        close();
        document.dispatchEvent(new CustomEvent('nbz:account-state', { detail: result.data.state }));
        return true;
    }
    opener.addEventListener('click', function () {
        modal.hidden = false;
        document.body.classList.add('nbz-wallet-modal-open');
        opener.setAttribute('aria-expanded', 'true');
        if (!input.value) input.value = '300000';
        formatAmountInput();
        selected();
        input.focus();
        available = false;
        submit.disabled = true;
        message('در حال دریافت اطلاعات شارژ…');
        var current = ++revision;
        request('nbz_account_checkout_options', {}).then(function (result) {
            if (current !== revision) return;
            if (renewSession(result)) return;
            if (!result.success) throw new Error((result.data && result.data.msg) || 'دریافت اطلاعات شارژ ممکن نشد.');
            var options = result.data || {};
            min = Math.ceil(Number(options.credit_min_irr) / 10);
            available = !!options.credit_available && Number.isSafeInteger(min) && min > 0;
            modal.querySelector('[data-nbz-wallet-range]').textContent = 'حداقل ' + money.format(min) + ' تومان';
            submit.disabled = !available;
            presets.forEach(function (button) {
                var amount = Number(button.getAttribute('data-nbz-wallet-preset'));
                button.disabled = amount < min;
            });
            message(available ? '' : 'ابتدا اتصال همین سایت به حساب نبض را کامل کنید.', !available);
        }).catch(function (error) {
            if (current === revision) message(error.message || 'ارتباط برقرار نشد؛ پنجره را دوباره باز کنید.', true);
        });
    });
    modal.querySelectorAll('[data-nbz-wallet-close]').forEach(function (button) { button.addEventListener('click', close); });
    presets.forEach(function (button) {
        button.addEventListener('click', function () {
            input.value = button.getAttribute('data-nbz-wallet-preset');
            formatAmountInput();
            selected();
            if (available) message('');
        });
    });
    input.addEventListener('input', function () { formatAmountInput(); selected(); if (available) message(''); });
    form.addEventListener('submit', function (event) {
        event.preventDefault();
        if (pending || !available) return;
        var value = digits(input.value);
        var amount = Number(value);
        if (!/^[0-9]+$/.test(value) || !Number.isSafeInteger(amount * 10) || amount < min) {
            message('مبلغ معتبر و حداقل ' + money.format(min) + ' تومان وارد کنید.', true);
            input.focus();
            return;
        }
        if (requestAmount !== amount || !requestId) {
            requestId = uuid();
            requestAmount = amount;
        }
        busy(true);
        message('در حال ساخت فاکتور…');
        request('nbz_account_create_invoice', { kind: 'sms_credit', amount_irr: amount * 10, request_id: requestId }).then(function (result) {
            if (renewSession(result)) return;
            if (!result.success || !result.data || !result.data.invoice_url) {
                throw new Error((result.data && result.data.msg) || 'ساخت فاکتور ممکن نشد.');
            }
            window.location.assign(result.data.invoice_url);
        }).catch(function (error) {
            busy(false);
            message(error.message || 'ارتباط برقرار نشد؛ دوباره تلاش کنید.', true);
        });
    });
    document.addEventListener('keydown', function (event) {
        if (modal.hidden) return;
        if (event.key === 'Escape') { event.preventDefault(); close(); return; }
        if (event.key !== 'Tab') return;
        var items = Array.prototype.slice.call(dialog.querySelectorAll('button:not([disabled]), input:not([disabled])'));
        var first = items[0], last = items[items.length - 1];
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
        else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    });
})();
