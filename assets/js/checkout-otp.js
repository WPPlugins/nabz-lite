/* Nabz — ورود OTP در صفحه پرداخت (بدون رفرش).
 *
 * مهمان «ثبت سفارش» می‌زند → رویداد پرداخت کلاسیک یا Checkout Block
 * ووکامرس قطع می‌شود،
 * مودال OTP باز شده و کد همان لحظه پیامک می‌شود. بعد از تأیید (و در صورت نیاز
 * گرفتن فیلدهای خالی حساب)، توکن اثبات به فرم تزریق و سفارش دوباره ثبت می‌شود
 * — هنوز به‌عنوان مهمان، پس nonce معتبر است؛ سرور حین پردازش سفارش حساب را
 * می‌سازد/لاگین می‌کند. برای کاربر لاگین فقط اورلی «انتقال به درگاه» را داریم.
 */
(function () {
    'use strict';

    var CFG = window.NabzCheckoutOtp || {};
    if (!CFG.ajaxUrl) return;

    /* ====== Utilities ====== */

    function toLatinDigits(str) {
        var p = { '۰':'0','۱':'1','۲':'2','۳':'3','۴':'4','۵':'5','۶':'6','۷':'7','۸':'8','۹':'9' };
        var a = { '٠':'0','١':'1','٢':'2','٣':'3','٤':'4','٥':'5','٦':'6','٧':'7','٨':'8','٩':'9' };
        return String(str).split('').map(function (c) { return p[c] || a[c] || c; }).join('');
    }

    function normalizeMobile(raw) {
        var m = toLatinDigits(raw || '').replace(/\D/g, '');
        if (m.indexOf('98') === 0 && m.length === 12) m = '0' + m.slice(2);
        if (m.charAt(0) === '9' && m.length === 10) m = '0' + m;
        return /^09\d{9}$/.test(m) ? m : '';
    }

    function post(action, data) {
        var params = new URLSearchParams();
        params.append('action', action);
        params.append('_wpnonce', CFG.nonce);
        Object.keys(data || {}).forEach(function (k) {
            var v = data[k];
            if (v && typeof v === 'object') {
                Object.keys(v).forEach(function (kk) { params.append(k + '[' + kk + ']', v[kk]); });
            } else {
                params.append(k, v);
            }
        });
        return fetch(CFG.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: params.toString()
        }).then(function (r) { return r.json(); });
    }

    function billingValue(field) {
        // Checkout کلاسیک id را با underscore و Checkout Block با dash
        // می‌سازد. name در هر دو حالت billing_* است.
        var el = document.getElementById('billing_' + field)
            || document.getElementById('billing-' + field)
            || document.querySelector('[name="billing_' + field + '"]');
        return el ? el.value.trim() : '';
    }

    function phoneField() {
        return document.getElementById('billing_phone')
            || document.getElementById('billing-phone')
            || document.querySelector('[name="billing_phone"]');
    }

    function classicForm() {
        return document.querySelector('form.woocommerce-checkout');
    }

    function blockPlaceOrderButton() {
        return document.querySelector('.wc-block-components-checkout-place-order-button');
    }

    function setHiddenField(form, name, value) {
        var input = form.querySelector('input[name="' + name + '"]');
        if (!input) {
            input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            form.appendChild(input);
        }
        input.value = value;
    }

    /* ====== اورلی «در حال انتقال به درگاه پرداخت» ====== */

    var overlayEl = null;
    var overlayTimer = null;

    function showOverlay() {
        if (overlayEl) return;
        overlayEl = document.createElement('div');
        overlayEl.className = 'nbz-cotp-redirect';
        overlayEl.setAttribute('role', 'status');
        overlayEl.setAttribute('aria-live', 'polite');
        overlayEl.innerHTML =
            '<div class="nbz-cotp-redirect__box">' +
                '<span class="nbz-cotp-redirect__spinner" aria-hidden="true"></span>' +
                '<span class="nbz-cotp-redirect__text"></span>' +
            '</div>';
        overlayEl.querySelector('.nbz-cotp-redirect__text').textContent = CFG.overlayText || 'در حال انتقال…';
        document.body.appendChild(overlayEl);

        // اگر درگاه یا Store API پاسخی نداد، صفحه برای همیشه قفل نماند.
        overlayTimer = window.setTimeout(function () {
            hideOverlay();
            showToast(
                (CFG.i18n && CFG.i18n.redirectTimeout) || 'انتقال کامل نشد؛ لطفاً دوباره تلاش کنید.',
                'error'
            );
        }, 30000);
    }

    function hideOverlay() {
        if (overlayTimer) {
            window.clearTimeout(overlayTimer);
            overlayTimer = null;
        }
        if (overlayEl) {
            overlayEl.remove();
            overlayEl = null;
        }
    }

    function watchCheckoutErrors() {
        if (!window.MutationObserver || !document.body) return;
        var observer = new MutationObserver(function () {
            var error = document.querySelector(
                '.woocommerce-error,' +
                '.wc-block-components-notice-banner.is-error,' +
                '.wc-block-components-notice-banner[role="alert"]'
            );
            if (error) hideOverlay();
        });
        observer.observe(document.body, {
            childList: true,
            subtree: true,
            attributes: true,
            characterData: true
        });
    }

    /* ====== وضعیت رسمی WooCommerce Checkout Block ====== */

    function checkoutBlockApi() {
        var wpData = window.wp && window.wp.data;
        var wcData = window.wc && window.wc.wcBlocksData;
        var store = wcData && wcData.checkoutStore;
        if (!wpData || !store) return null;
        return { wpData: wpData, store: store };
    }

    function bindBlockCheckoutLifecycle() {
        var api = checkoutBlockApi();
        if (api && typeof api.wpData.subscribe === 'function') {
            var sync = function () {
                try {
                    var checkout = api.wpData.select(api.store);
                    if (!checkout) return;

                    // اورلی فقط وقتی نشان داده شود که اعتبارسنجی تمام شده و
                    // WooCommerce واقعاً ثبت سفارش را شروع کرده است.
                    if (
                        (checkout.isProcessing && checkout.isProcessing()) ||
                        (checkout.isAfterProcessing && checkout.isAfterProcessing()) ||
                        (checkout.isComplete && checkout.isComplete())
                    ) {
                        showOverlay();
                    } else if (
                        checkout.isIdle && checkout.isIdle() &&
                        checkout.hasError && checkout.hasError()
                    ) {
                        hideOverlay();
                    }
                } catch (e) {}
            };
            api.wpData.subscribe(sync, api.store);
        }

        var eventApi = window.wc && window.wc.blocksCheckoutEvents;
        var events = eventApi && eventApi.checkoutEvents;
        if (!events) return;
        if (typeof events.onCheckoutFail === 'function') {
            events.onCheckoutFail(function () { hideOverlay(); });
        }
        if (typeof events.onCheckoutSuccess === 'function') {
            events.onCheckoutSuccess(function () { showOverlay(); });
        }
    }

    function resumeBlockCheckout() {
        var api = checkoutBlockApi();
        if (api) {
            try {
                var actions = api.wpData.dispatch(api.store);
                if (actions && typeof actions.__internalSetBeforeProcessing === 'function') {
                    // همان مسیری که onSubmit رسمی دکمه Checkout Block اجرا می‌کند:
                    // validation → Store API → payment → redirect.
                    actions.__internalSetBeforeProcessing();
                    return true;
                }
            } catch (e) {}
        }

        // سازگاری با نسخه‌های قدیمی‌تر ووکامرس که store عمومی ندارند.
        var button = blockPlaceOrderButton();
        if (button && !button.disabled) {
            window.setTimeout(function () { button.click(); }, 0);
            return true;
        }
        return false;
    }

    /* ====== Toast اعلان ====== */

    function showToast(msg, type) {
        window.nbzToast(msg, type || 'success');
    }

    /* ====== مودال OTP ====== */

    var modal = null;
    var state = {
        mobile: '',
        challengeId: '',
        token: '',
        loading: false,
        countdown: 0,
        timer: null
    };

    function $(sel, root) { return (root || modal).querySelector(sel); }
    function $$(sel, root) { return Array.prototype.slice.call((root || modal).querySelectorAll(sel)); }

    function digitBoxes() { return $$('.nbz-cotp__digit'); }

    function setStatus(step, msg, ok) {
        var el = $('[data-cotp-step="' + step + '"] [data-cotp-status]');
        if (!el) return;
        el.textContent = msg || '';
        el.classList.toggle('is-ok', !!ok);
    }

    function setLoading(on) {
        state.loading = on;
        var sp = $('[data-cotp-spinner]');
        if (sp) { if (on) sp.removeAttribute('hidden'); else sp.setAttribute('hidden', ''); }
        if (modal) modal.classList.toggle('is-loading', on);
    }

    function showStep(name) {
        $$('[data-cotp-step]').forEach(function (s) {
            if (s.getAttribute('data-cotp-step') === name) s.removeAttribute('hidden');
            else s.setAttribute('hidden', '');
        });
    }

    function openModal(mobile) {
        state.mobile = mobile;
        state.challengeId = '';
        state.token = '';
        digitBoxes().forEach(function (b) { b.value = ''; });
        setStatus('otp', '');
        var sub = $('[data-cotp-subtitle]');
        if (sub) sub.textContent = (CFG.i18n.subtitle || '').replace('{mobile}', mobile);
        showStep('otp');
        modal.removeAttribute('hidden');
        document.body.style.overflow = 'hidden';
        var first = digitBoxes()[0];
        if (first) try { first.focus(); } catch (e) {}
    }

    function closeModal() {
        modal.setAttribute('hidden', '');
        document.body.style.overflow = '';
        stopCountdown();
    }

    /* ====== شمارش معکوس ارسال مجدد ====== */

    function startCountdown(seconds) {
        stopCountdown();
        state.countdown = seconds;
        renderResend();
        state.timer = setInterval(function () {
            state.countdown--;
            renderResend();
            if (state.countdown <= 0) stopCountdown();
        }, 1000);
    }

    function stopCountdown() {
        if (state.timer) { clearInterval(state.timer); state.timer = null; }
        state.countdown = Math.max(0, state.countdown);
        renderResend();
    }

    function renderResend() {
        var btn = $('[data-cotp-resend]');
        if (!btn) return;
        if (state.countdown > 0) {
            btn.textContent = (CFG.i18n.resendIn || '{s}').replace('{s}', state.countdown);
            btn.disabled = true;
        } else {
            btn.textContent = CFG.i18n.resend || 'ارسال مجدد کد';
            btn.disabled = false;
        }
    }

    /* ====== ارسال / تأیید ====== */

    function sendOtp() {
        setLoading(true);
        setStatus('otp', '');
        post('nabz_checkout_send', { mobile: state.mobile, challenge_id: state.challengeId })
            .then(function (res) {
                if (res.success) {
                    state.challengeId = (res.data && res.data.challenge_id) || state.challengeId;
                    startCountdown(res.data && res.data.retry_after ? res.data.retry_after : 30);
                    if (!(res.data && res.data.already)) showToast(CFG.i18n.sent, 'success');
                } else {
                    showToast((res.data && res.data.msg) || CFG.i18n.network, 'error');
                }
            })
            .catch(function () { showToast(CFG.i18n.network, 'error'); })
            .then(function () {
                setLoading(false);
                // اگر کاربر در حین ارسال SMS کد را تایپ کرده بود، حالا تأیید کن
                var boxes = digitBoxes();
                if (boxes.length && boxes.every(function (b) { return b.value !== ''; })) {
                    verifyOtp();
                }
            });
    }

    function verifyOtp() {
        var boxes = digitBoxes();
        var code  = boxes.map(function (b) { return toLatinDigits(b.value); }).join('');
        // تعداد واقعی باکس‌ها مبنا است؛ CFG.otpLen از wp_localize_script رشته
        // برمی‌گردد ("6") و مقایسهٔ سخت‌گیرانه با عدد همیشه false می‌شود.
        if (code.length !== boxes.length || state.loading) return;

        setLoading(true);
        setStatus('otp', '');
        post('nabz_checkout_verify', { mobile: state.mobile, challenge_id: state.challengeId, code: code })
            .then(function (res) {
                if (!res.success) {
                    setStatus('otp', (res.data && res.data.msg) || CFG.i18n.invalidOtp);
                    digitBoxes().forEach(function (b) { b.value = ''; });
                    var first = digitBoxes()[0];
                    if (first) first.focus();
                    return;
                }
                state.token = res.data.token;
                if (res.data.registration) {
                    showStep('register');
                    var registrationForm = modal.querySelector('[data-cotp-step="register"] .ssl-form');
                    if (!registrationForm) {
                        setStatus('otp', 'فرم ثبت‌نام در دسترس نیست؛ صفحه را دوباره باز کنید.');
                        showStep('otp');
                        return;
                    }
                    registrationForm.dispatchEvent(new CustomEvent('nabz:complete-registration', { detail: res.data.registration }));
                    return;
                }
                finish();
            })
            .catch(function () { setStatus('otp', CFG.i18n.network); })
            .then(function () { setLoading(false); });
    }

    /* توکن را به فرم تزریق کن و سفارش را دوباره ثبت کن. */
    var verified = false;

    function finish() {
        var form = classicForm();
        if (form) {
            setHiddenField(form, 'nabz_verified_token', state.token);
            setHiddenField(form, 'nabz_verified_phone', state.mobile);
            var billingPhone = form.querySelector('[name="billing_phone"]');
            if (billingPhone) {
                if (!billingPhone.value.trim()) billingPhone.value = state.mobile;
            } else {
                setHiddenField(form, 'billing_phone', state.mobile);
            }
        }
        verified = true;
        closeModal();

        // Checkout Block یک فرم React است؛ click مصنوعی همیشه state داخلی آن را
        // وارد مرحله processing نمی‌کند. آن را با اکشن رسمی store ادامه می‌دهیم.
        if (!form && blockPlaceOrderButton()) {
            if (!resumeBlockCheckout()) {
                showToast(
                    (CFG.i18n && CFG.i18n.submitRetry) || 'کد تأیید شد؛ لطفاً دوباره روی ثبت سفارش بزنید.',
                    'info'
                );
            }
            return;
        }

        showOverlay();
        var place = document.getElementById('place_order')
            || document.querySelector('[name="woocommerce_checkout_place_order"]')
            || document.querySelector('.woocommerce-checkout button[type="submit"]')
            || document.querySelector('form.woocommerce-checkout button[type="submit"]');
        if (place) {
            place.click();
        } else {
            hideOverlay();
            showToast(
                (CFG.i18n && CFG.i18n.submitRetry) || 'کد تأیید شد؛ لطفاً دوباره روی ثبت سفارش بزنید.',
                'info'
            );
        }
    }

    /* ====== ورودی‌های ۶ رقمی ====== */

    function bindDigits() {
        var boxes = digitBoxes();
        boxes.forEach(function (box, idx) {
            box.addEventListener('input', function () {
                var digits = toLatinDigits(box.value).replace(/\D/g, '');
                if (digits.length > 1) {
                    boxes.forEach(function (b, i) { b.value = digits[i] || ''; });
                    boxes[Math.min(digits.length, boxes.length - 1)].focus();
                } else {
                    box.value = digits;
                    if (digits && idx < boxes.length - 1) boxes[idx + 1].focus();
                }
                if (boxes.every(function (b) { return b.value !== ''; })) verifyOtp();
            });
            box.addEventListener('keydown', function (e) {
                if (e.key === 'Backspace' && !box.value && idx > 0) {
                    boxes[idx - 1].value = '';
                    boxes[idx - 1].focus();
                    e.preventDefault();
                }
            });
            box.addEventListener('paste', function (e) {
                var text = (e.clipboardData && e.clipboardData.getData('text')) || '';
                var digits = toLatinDigits(text).replace(/\D/g, '').slice(0, boxes.length);
                if (!digits) return;
                e.preventDefault();
                boxes.forEach(function (b, i) { b.value = digits[i] || ''; });
                boxes[Math.min(digits.length, boxes.length - 1)].focus();
                if (digits.length === boxes.length) verifyOtp();
            });
        });
    }

    /* ====== اتصال به فرم پرداخت ووکامرس ====== */

    function init() {
        if (!window.jQuery) return;
        var $form = window.jQuery('form.woocommerce-checkout');

        // از body class وردپرس به‌عنوان منبع اصلی وضعیت ورود استفاده می‌کنیم تا
        // در صورت caching، مقدار PHP-generated صحیح باشد.
        var isLoggedIn = document.body.classList.contains('logged-in') || !!CFG.loggedIn;

        watchCheckoutErrors();
        bindBlockCheckoutLifecycle();

        // Checkout Block فرم را بعد از DOMContentLoaded با React می‌سازد؛
        // لیسنر delegation روی document باعث می‌شود وابسته به زمان mount نباشیم.
        document.addEventListener('click', function (e) {
            var place = e.target.closest && e.target.closest('.wc-block-components-checkout-place-order-button');
            if (!place) return;

            // کاربر واردشده دیگر به OTP نیاز ندارد. در ارسال دوم مهمان هم
            // verified=true است و رویداد طبیعی React اجرا می‌شود.
            if (isLoggedIn || verified) return;

            // قبل از رسیدن click به React آن را متوقف می‌کنیم؛ بنابراین
            // لودر پیش‌فرض ووکامرس پیش از OTP فعال نمی‌شود.
            e.preventDefault();
            e.stopPropagation();
            if (e.stopImmediatePropagation) e.stopImmediatePropagation();

            var mobile = normalizeMobile(billingValue('phone'));
            if (!mobile) {
                var invalidPhone = phoneField();
                if (invalidPhone) {
                    invalidPhone.setCustomValidity(CFG.i18n.invalidPhone || 'شماره موبایل وارد شده معتبر نیست.');
                    if (invalidPhone.reportValidity) invalidPhone.reportValidity();
                    try { invalidPhone.focus(); } catch (err) {}
                } else {
                    showToast(CFG.i18n.invalidPhone || 'شماره موبایل وارد شده معتبر نیست.', 'error');
                }
                return;
            }

            var blockPhone = phoneField();
            if (blockPhone) blockPhone.setCustomValidity('');
            openModal(mobile);
            sendOtp();
        }, true);

        // کاربر لاگین: ثبت سفارش مستقیم به درگاه می‌رود — اورلی را همان لحظه نشان بده.
        if (isLoggedIn) {
            if ($form.length) {
                $form.on('checkout_place_order', function () {
                    showOverlay();
                    return true;
                });
            }
            window.jQuery(document.body).on('checkout_error', hideOverlay);
            return;
        }

        modal = document.querySelector('.nbz-cotp');
        if (!modal) return;
        bindDigits();
        modal.addEventListener('nabz:login-success', function (event) {
            if (!event.target.closest('[data-cotp-step="register"]')) return;
            event.preventDefault();
            finish();
        });

        modal.addEventListener('click', function (e) {
            if (e.target.closest('[data-cotp-close]')) { closeModal(); return; }
            if (e.target.closest('[data-cotp-verify]')) { verifyOtp(); return; }
            if (e.target.closest('[data-cotp-resend]')) { if (state.countdown <= 0) sendOtp(); return; }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !modal.hasAttribute('hidden')) { closeModal(); return; }
        });

        // مهمان «ثبت سفارش» می‌زند → رویداد را قطع می‌کنیم، شماره را می‌خوانیم و
        // مودال OTP اختصاصی را باز می‌کنیم. هیچ‌وقت کاربر را وسط چک‌اوت لاگین
        // نمی‌کنیم؛ سرور فقط یک توکن اثبات می‌دهد و سفارش به‌عنوان مهمان (با nonce
        // معتبر) ثبت می‌شود — پس نه رفرشی لازم است نه nonce باطل می‌شود.
        if ($form.length) $form.on('checkout_place_order', function () {
            if (verified) return; // شماره تأیید شده — بگذار ووکامرس ادامه دهد

            var mobile = normalizeMobile(billingValue('phone'));

            if (!mobile) {
                var phone = document.getElementById('billing_phone') || document.querySelector('[name="billing_phone"]');
                if (phone) {
                    phone.setCustomValidity(CFG.i18n.invalidPhone || 'شماره موبایل وارد شده معتبر نیست.');
                    if (phone.reportValidity) phone.reportValidity();
                    try { phone.focus(); } catch (e) {}
                } else {
                    showToast(CFG.i18n.invalidPhone || 'شماره موبایل وارد شده معتبر نیست.', 'error');
                }
                return false;
            }

            var validPhone = phoneField();
            if (validPhone) validPhone.setCustomValidity('');

            openModal(mobile);
            sendOtp();
            return false;
        });

        window.jQuery(document.body).on('checkout_error', function () {
            hideOverlay();
            // اگر توکن سمت سرور منقضی شده بود، چرخه تأیید را ریست کن تا با
            // کلیک بعدی مودال دوباره باز شود و کد تازه گرفته شود.
            var err = document.querySelector('.woocommerce-error');
            if (verified && err && err.textContent.indexOf('تأیید شماره منقضی') !== -1) {
                verified = false;
                var form = document.querySelector('form.woocommerce-checkout');
                if (form) {
                    setHiddenField(form, 'nabz_verified_token', '');
                    setHiddenField(form, 'nabz_verified_phone', '');
                }
            }
        });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
