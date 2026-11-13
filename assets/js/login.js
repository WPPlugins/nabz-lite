/* Nabz — Smart login/register in one flow.
 * شماره → کد OTP → اگر کاربر موجود بود ورود، اگر جدید بود فیلدهای ثبت‌نام → ثبت و ورود.
 * برای method=password|both: مرحله شماره شامل فیلد رمز عبور هم هست. */
(function () {
    'use strict';
    if (!window.NabzLogin) return;
    var CFG = window.NabzLogin;
    var loginComplete = false;

    /* ====== Utilities ====== */
    function $$(root, sel) { return Array.prototype.slice.call(root.querySelectorAll(sel)); }
    function $(root, sel)  { return root.querySelector(sel); }

    function postForm(action, data) {
        var body = new URLSearchParams();
        body.append('action', action);
        body.append('_wpnonce', CFG.nonce);
        Object.keys(data || {}).forEach(function (k) { body.append(k, data[k] == null ? '' : data[k]); });
        return fetch(CFG.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            body: body
        }).then(function (r) { return r.json(); }).catch(function () {
            return { success: false, data: { msg: 'خطای ارتباط با سرور.' } };
        });
    }

    /* Active stage helpers — فرم می‌تواند چند .ssl-stage داشته باشد. */
    function activeStage(form) {
        return $$(form, '.ssl-stage').filter(function (s) { return !s.hasAttribute('hidden'); })[0] || null;
    }
    function activeBtn(form) {
        var s = activeStage(form);
        return s ? $(s, '[data-action="primary"]') : $(form, '[data-action="primary"]');
    }

    function setStatus(form, msg, kind) {
        var s = activeStage(form);
        var el = s ? $(s, '.ssl-status') : $(form, '.ssl-status');
        if (el) {
            el.classList.remove('is-error', 'is-success');
            el.textContent = '';
        }
        if (msg) toast(msg, kind);
    }

    function setLoading(form, on) {
        var btn = activeBtn(form);
        if (!btn) return;
        btn.classList.toggle('is-loading', !!on);
        btn.disabled = !!on;
    }

    function setBtnLabel(form, label) {
        var btn = activeBtn(form);
        var lbl = btn ? $(btn, '.ssl-btn__label') : null;
        if (lbl) lbl.textContent = label;
    }

    function showStageEl(form, name) {
        $$(form, '.ssl-stage').forEach(function (s) {
            if (s.getAttribute('data-stage') === name) s.removeAttribute('hidden');
            else s.setAttribute('hidden', '');
        });
    }

    function handleLoginSuccess(redirectUrl, form) {
        if (form && !form.dispatchEvent(new CustomEvent('nabz:login-success', {
            bubbles: true, cancelable: true, detail: { redirect: redirectUrl }
        }))) return;
        // The old guest document can remain interactive while the next page
        // loads. Do not let its modal or checkout gate start authentication again.
        loginComplete = true;
        CFG.loggedIn = true;
        document.body.classList.add('logged-in');
        var target = redirectUrl || CFG.redirect || '/';
        var sameDocument = false;
        try {
            var destination = new URL(target, window.location.href);
            var current = new URL(window.location.href);
            sameDocument = destination.origin === current.origin
                && destination.pathname === current.pathname
                && destination.search === current.search;
        } catch (err) {}
        // Start exactly one document request: assigning href and then reloading
        // can race WooCommerce's migration of the guest cart into the account.
        if (sameDocument) {
            // Keep the requested fragment without starting another navigation.
            if (destination.hash !== current.hash) {
                window.history.replaceState(window.history.state, '', destination.href);
            }
            window.location.reload();
        } else {
            window.location.href = target;
        }
    }

    /* ====== Toast ====== */
    function toast(msg, kind) {
        window.nbzToast(msg, kind);
    }

    /* ====== Password strength ====== */
    function pwScore(pwd) {
        if (!pwd) return 0;
        var length = typeof Array.from === 'function' ? Array.from(pwd).length : pwd.length;
        var s = 0;
        if (length >= 8)  s++;
        if (length >= 12) s++;
        if (/[0-9]/.test(pwd) && /[A-Za-z؀-ۿ]/.test(pwd)) s++;
        if (/[^A-Za-z0-9؀-ۿ\s]/.test(pwd)) s++;
        return Math.min(s, 4);
    }
    function passwordStrengthEnabled(form) {
        var root = form && form.closest ? form.closest('.nabz-auth') : null;
        if (root && root.getAttribute('data-password-strength') === '0') return false;
        return CFG.passwordStrengthEnabled !== false
            && CFG.passwordStrengthEnabled !== 0
            && CFG.passwordStrengthEnabled !== '0'
            && CFG.passwordStrengthEnabled !== '';
    }
    function bindPasswordMeter(form, i18n) {
        var pwd = $(form, 'input[name=reg_password]');
        if (!pwd) return;
        var box = pwd.closest('.ssl-field') && pwd.closest('.ssl-field').querySelector('.ssl-strength');
        if (!box) return;
        if (!passwordStrengthEnabled(form)) {
            box.setAttribute('hidden', '');
            return;
        }
        var fill = box.querySelector('.ssl-strength__fill');
        var text = box.querySelector('.ssl-strength__text');
        var labels = [
            i18n.pw_strength_0 || 'خیلی ضعیف',
            i18n.pw_strength_1 || 'ضعیف',
            i18n.pw_strength_2 || 'متوسط',
            i18n.pw_strength_3 || 'قوی',
            i18n.pw_strength_4 || 'خیلی قوی'
        ];
        pwd.addEventListener('input', function () {
            if (!pwd.value) { box.setAttribute('hidden', ''); return; }
            box.removeAttribute('hidden');
            var s = pwScore(pwd.value);
            box.setAttribute('data-score', String(s));
            fill.style.width = (s * 25) + '%';
            text.textContent = labels[s];
        });
    }

    /* ====== تبدیل اعداد فارسی/عربی به لاتین ====== */
    var FA_AR_MAP = {'۰':'0','۱':'1','۲':'2','۳':'3','۴':'4','۵':'5','۶':'6','۷':'7','۸':'8','۹':'9','٠':'0','١':'1','٢':'2','٣':'3','٤':'4','٥':'5','٦':'6','٧':'7','٨':'8','٩':'9'};
    function toLatinDigits(str) {
        return str.replace(/[۰-۹٠-٩]/g, function (c) { return FA_AR_MAP[c] || c; });
    }

    /* ====== OTP باکس‌های رقمی ====== */
    function bindOtpBoxes(form) {
        var boxes  = $$(form, '.ssl-otp-box');
        var hidden = $(form, 'input[name=code]');
        if (!boxes.length) return;

        function toDigit(c) { return FA_AR_MAP[c] || c; }
        function sync() {
            var v = boxes.map(function (b) { return b.value; }).join('');
            if (hidden) hidden.value = v;
            return v;
        }
        function tryAutoSubmit() {
            if (sync().length === boxes.length) {
                form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
            }
        }

        boxes.forEach(function (box, i) {
            box.addEventListener('input', function () {
                var digits = toLatinDigits(box.value).replace(/\D/g, '');
                if (digits.length > 1) {
                    boxes.forEach(function (b, j) { b.value = digits[j] || ''; });
                    boxes[Math.min(digits.length, boxes.length - 1)].focus();
                } else {
                    box.value = digits;
                    if (box.value && i < boxes.length - 1) boxes[i + 1].focus();
                }
                tryAutoSubmit();
            });
            box.addEventListener('keydown', function (e) {
                if (e.key === 'Backspace' && !box.value && i > 0) {
                    boxes[i - 1].value = '';
                    boxes[i - 1].focus();
                    e.preventDefault();
                }
            });
            box.addEventListener('paste', function (e) {
                var raw = (e.clipboardData && e.clipboardData.getData('text')) || '';
                var digits = raw.split('').map(toDigit).join('').replace(/\D/g, '');
                if (!digits) return;
                e.preventDefault();
                boxes.forEach(function (b, j) { b.value = digits[j] || ''; });
                boxes[Math.min(digits.length, boxes.length - 1)].focus();
                tryAutoSubmit();
            });
        });
    }

    /* ====== Smart form ====== */
    function initSmartForm(root, form) {
        if (form.dataset.sslInit === '1') return;
        form.dataset.sslInit = '1';

        var i18n    = CFG.i18n || {};
        var method  = root.dataset.method || CFG.method || 'otp';
        var activeMode = method === 'password' ? 'password' : 'otp';
        var stage   = 'mobile';
        var mobile  = '';
        var challengeId = '';
        var registerToken = '';
        var completionMode = 'register';
        var completionFields = [];
        var requestPending = false;
        var otpDeadline = null;
        var expiryTimer = null;
        var otpMode = method === 'password' ? 'register' : 'smart';
        var otpOrigin = 'mobile';

        function clearCode() {
            $$(form, '.ssl-otp-box').forEach(function (box) { box.value = ''; });
            if (hidden) hidden.value = '';
        }

        function updateExpiry() {
            var el = $(form, '[data-otp-expiry]');
            if (!el || otpDeadline === null) return;
            var seconds = Math.max(0, Math.ceil((otpDeadline - Date.now()) / 1000));
            el.textContent = seconds > 0
                ? 'اعتبار کد: ' + Math.floor(seconds / 60) + ':' + ('0' + (seconds % 60)).slice(-2)
                : 'زمان اعتبار کد تمام شد؛ ارسال مجدد کد را بزنید.';
            if (!seconds) { clearInterval(expiryTimer); expiryTimer = null; }
        }

        function startExpiry(data) {
            clearInterval(expiryTimer);
            var seconds = data && data.expires_in;
            otpDeadline = typeof seconds === 'number' && isFinite(seconds)
                ? Date.now() + Math.max(0, seconds) * 1000 : null;
            var el = $(form, '[data-otp-expiry]');
            if (!el && otpDeadline !== null) {
                el = document.createElement('p');
                el.className = 'ssl-hint';
                el.setAttribute('data-otp-expiry', '');
                var otpStage = $(form, '.ssl-stage[data-stage="otp"]');
                if (otpStage) otpStage.appendChild(el);
            }
            if (el) el.textContent = '';
            if (otpDeadline !== null) {
                updateExpiry();
                expiryTimer = setInterval(updateExpiry, 1000);
            }
        }

        function setBusy(on) {
            requestPending = !!on;
            setLoading(form, on);
        }
        var hidden  = $(form, 'input[name=code]');

        function goStage(name) {
            showStageEl(form, name);
            stage = name;
            setStatus(form, '');
        }

        function configureCompletion(data) {
            data = data || {};
            completionMode = data.profile ? 'profile' : 'register';
            completionFields = Array.isArray(data.fields) ? data.fields : [];
            registerToken = data.token || '';

            $$(form, '[data-profile-field]').forEach(function (wrapper) {
                var field = wrapper.getAttribute('data-profile-field');
                if (completionFields.indexOf(field) !== -1) wrapper.removeAttribute('hidden');
                else wrapper.setAttribute('hidden', '');
            });

            var passwordWrapper = $(form, '[data-register-password]');
            if (passwordWrapper) {
                if (completionMode === 'register' && root.getAttribute('data-needs-password') === '1') {
                    passwordWrapper.removeAttribute('hidden');
                } else {
                    passwordWrapper.setAttribute('hidden', '');
                }
            }

            var hint = $(form, '[data-completion-hint]');
            if (hint) {
                hint.textContent = completionMode === 'profile'
                    ? (i18n.profile_hint || 'برای تکمیل حساب، اطلاعات ثبت‌نشده را وارد کنید')
                    : (i18n.register_hint || 'برای ساخت حساب کاربری، اطلاعات زیر را تکمیل کنید');
            }
            var label = $(form, '[data-completion-label]');
            if (label) {
                label.textContent = completionMode === 'profile'
                    ? (i18n.save_profile || 'ذخیره و ورود')
                    : (i18n.complete || 'ثبت‌نام و ورود');
            }

            goStage('register');
            var first = $$(form, '.ssl-stage[data-stage="register"] [data-profile-field]:not([hidden]) [name]')[0];
            if (first) try { first.focus(); } catch (err) {}
        }

        form.addEventListener('nabz:complete-registration', function (event) {
            var data = event.detail || {};
            if (!data.mobile || !data.token) return;
            mobile = data.mobile;
            configureCompletion(data);
        });

        /* OTP/password sub-tabs (method=both) */
        $$(form, '.ssl-tab').forEach(function (t) {
            t.addEventListener('click', function () {
                if (requestPending) return;
                $$(form, '.ssl-tab').forEach(function (x) { x.classList.remove('is-active'); x.setAttribute('aria-pressed', 'false'); });
                t.classList.add('is-active');
                t.setAttribute('aria-pressed', 'true');
                activeMode = t.dataset.tab === 'password' ? 'password' : 'otp';
                var pwdField = $(form, '.ssl-field--password');
                if (pwdField) {
                    if (activeMode === 'password') pwdField.removeAttribute('hidden');
                    else pwdField.setAttribute('hidden', '');
                }
                var identity = $(form, 'input[name=mobile]');
                var identityLabel = $(form, '[data-identity-label]');
                if (identity) {
                    if (activeMode === 'otp' && identity.value.indexOf('@') !== -1) identity.value = '';
                    identity.type = activeMode === 'password' ? 'text' : 'tel';
                    identity.setAttribute('inputmode', activeMode === 'password' ? 'text' : 'tel');
                    identity.setAttribute('autocomplete', activeMode === 'password' ? 'username' : 'tel');
                    identity.placeholder = activeMode === 'password' ? i18n.identifier_ph : i18n.mobile_ph;
                }
                if (identityLabel) identityLabel.textContent = activeMode === 'password' ? i18n.identifier : i18n.mobile;
                setBtnLabel(form, activeMode === 'password' ? i18n.continue : i18n.send_otp);
                setStatus(form, '');
            });
        });

        /* کلیک‌های درون فرم: ویرایش شماره + ارسال مجدد کد */
        form.addEventListener('click', function (e) {
            if (e.target.closest('[data-action="register-start"]')) {
                if (requestPending) return;
                var registrationMobile = $(form, 'input[name=registration_mobile]');
                var loginIdentity = $(form, 'input[name=mobile]');
                if (registrationMobile) {
                    registrationMobile.readOnly = false;
                    registrationMobile.value = loginIdentity && loginIdentity.value.indexOf('@') === -1
                        ? toLatinDigits(loginIdentity.value.trim()) : '';
                }
                goStage('registration-start');
                if (registrationMobile) try { registrationMobile.focus(); } catch (err) {}
                return;
            }
            var forgot = e.target.closest('[data-action="forgot-password"]');
            if (forgot) {
                e.preventDefault();
                if (requestPending) return;
                var resetEmail = $(form, 'input[name=password_reset_email]');
                var emailIdentity = $(form, 'input[name=mobile]');
                if (resetEmail) resetEmail.value = emailIdentity && emailIdentity.value.indexOf('@') !== -1
                    ? emailIdentity.value.trim() : '';
                goStage('password-reset');
                if (resetEmail) try { resetEmail.focus(); } catch (err) {}
                return;
            }
            if (e.target.closest('[data-action="password-reset-back"], [data-action="registration-back"]')) {
                if (requestPending) return;
                goStage('mobile');
                var identity = $(form, 'input[name=mobile]');
                if (identity) try { identity.focus(); } catch (err) {}
                return;
            }
            if (e.target.closest('[data-action="change-mobile"]')) {
                if (requestPending) return;
                startExpiry(null);
                clearCode();
                goStage(otpOrigin);
                mobile = '';
                challengeId = '';
                registerToken = '';
                var mInp = $(form, otpOrigin === 'registration-start' ? 'input[name=registration_mobile]' : 'input[name=mobile]');
                if (mInp) { mInp.readOnly = false; mInp.value = ''; }
                try { if (mInp) mInp.focus(); } catch (err) {}
                return;
            }
            if (e.target.closest('[data-action="resend"]')) {
                if (!mobile || requestPending || loginComplete) return;
                setBusy(true);
                postForm('nabz_request_otp', { mobile: mobile, mode: otpMode, challenge_id: challengeId }).then(function (j) {
                    if (j && j.success) {
                        challengeId = (j.data && j.data.challenge_id) || challengeId;
                        if (!(j.data && j.data.already)) clearCode();
                        startExpiry(j.data);
                        setStatus(form, (j.data && j.data.msg) || i18n.sent || 'کد مجدداً ارسال شد.', 'success');
                    }
                    else setStatus(form, (j && j.data && j.data.msg) || 'خطا', 'error');
                    setBusy(false);
                });
            }
        });

        /* تبدیل اعداد فارسی در فیلد شماره موبایل */
        var mobileInp = $(form, 'input[name=mobile]');
        [mobileInp, $(form, 'input[name=registration_mobile]')].forEach(function (input) {
            if (!input) return;
            input.addEventListener('input', function () {
                var pos = input.selectionStart;
                var converted = input === mobileInp && activeMode === 'password' && input.value.indexOf('@') !== -1 ? input.value : toLatinDigits(input.value);
                if (converted !== input.value) {
                    input.value = converted;
                    try { input.setSelectionRange(pos, pos); } catch (e) {}
                }
            });
        });

        /* متر قدرت رمز عبور */
        bindPasswordMeter(form, i18n);

        /* باکس‌های OTP */
        bindOtpBoxes(form);

        /* ====== submit ====== */
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (requestPending || loginComplete) return;
            setBusy(true);
            setStatus(form, '');

            var mInp    = $(form, stage === 'registration-start' ? 'input[name=registration_mobile]' : 'input[name=mobile]');
            var mobileVal = mInp ? mInp.value.trim() : '';

            /* ── بازیابی رمز عبور با ایمیل ───────────────── */
            if (stage === 'password-reset') {
                var resetEmail = $(form, 'input[name=password_reset_email]');
                var emailValue = resetEmail ? resetEmail.value.trim() : '';
                if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(emailValue)) {
                    setBusy(false);
                    setStatus(form, i18n.password_reset_invalid_email || 'ایمیل واردشده معتبر نیست.', 'error');
                    if (resetEmail) try { resetEmail.focus(); } catch (err) {}
                    return;
                }
                postForm('nabz_request_password_reset', { email: emailValue }).then(function (j) {
                    setBusy(false);
                    if (j && j.success) {
                        setStatus(form, (j.data && j.data.msg) || i18n.password_reset_sent || 'لینک بازیابی ارسال شد.', 'success');
                    } else {
                        setStatus(form, (j && j.data && j.data.msg) || 'ارسال ایمیل بازیابی ناموفق بود.', 'error');
                    }
                });
                return;
            }

            /* ── مرحله شماره ─────────────────────────── */
            if (stage === 'mobile' || stage === 'registration-start') {
                if (!mobileVal) {
                    setBusy(false);
                    setStatus(form, i18n.invalid_mobile || 'شماره موبایل لازم است', 'error');
                    if (mInp) try { mInp.focus(); } catch (err) {}
                    return;
                }
                mobile = mobileVal;

                /* حالت رمز عبور */
                if (stage === 'mobile' && activeMode === 'password') {
                    var pwdInp = $(form, '.ssl-field--password input');
                    var pwd    = pwdInp ? pwdInp.value : '';
                    if (!pwd) {
                        setBusy(false);
                        setStatus(form, i18n.pw_required, 'error');
                        if (pwdInp) pwdInp.focus();
                        return;
                    }
                    postForm('nabz_pwd_login', { identifier: mobile, password: pwd, redirect_to: CFG.redirect })
                        .then(function (j) {
                            if (j && j.success) {
                                if (j.data && j.data.redirect) {
                                    handleLoginSuccess(j.data.redirect, form);
                                } else {
                                    setBusy(false);
                                    configureCompletion(j.data || {});
                                }
                            } else {
                                setBusy(false);
                                setStatus(form, (j && j.data && j.data.msg) || i18n.invalid_pwd, 'error');
                            }
                        });
                    return;
                }

                /* حالت OTP */
                otpOrigin = stage;
                otpMode = stage === 'registration-start' || method === 'password' ? 'register' : 'smart';
                postForm('nabz_request_otp', { mobile: mobile, mode: otpMode }).then(function (j) {
                    setBusy(false);
                    if (!j || !j.success) {
                        setStatus(form, (j && j.data && j.data.msg) || 'خطا', 'error');
                        return;
                    }
                    challengeId = (j.data && j.data.challenge_id) || '';
                    var hint = $(form, '[data-otp-hint]');
                    if (hint) hint.textContent = (i18n.otp_hint || 'کد ارسال‌شده به {mobile} را وارد کنید').replace('{mobile}', mobile);
                    if (mInp) mInp.readOnly = true;
                    goStage('otp');
                    clearCode();
                    startExpiry(j.data);
                    var firstBox = $(form, '.ssl-otp-box');
                    if (firstBox) try { firstBox.focus(); } catch (err) {}
                    toast(i18n.sent || 'کد تأیید برای شما پیامک شد.', 'success');
                });
                return;
            }

            /* ── مرحله کد OTP ─────────────────────────── */
            if (stage === 'otp') {
                if (otpDeadline !== null && Date.now() >= otpDeadline) {
                    setBusy(false);
                    setStatus(form, '');
                    updateExpiry();
                    return;
                }
                var codeInp = $(form, 'input[name=code]');
                var code    = codeInp ? codeInp.value.trim() : '';
                if (!/^[0-9]{6}$/.test(code)) {
                    setBusy(false);
                    setStatus(form, i18n.invalid_otp || 'کد تأیید لازم است', 'error');
                    return;
                }
                postForm('nabz_verify_otp', { mobile: mobile, challenge_id: challengeId, code: code, mode: otpMode, redirect_to: CFG.redirect })
                    .then(function (j) {
                        if (!j || !j.success) {
                            setBusy(false);
                            setStatus(form, (j && j.data && j.data.msg) || i18n.invalid_otp, 'error');
                            return;
                        }
                        if (j.data && j.data.redirect) {
                            handleLoginSuccess(j.data.redirect, form);
                            return;
                        }
                        setBusy(false);
                        startExpiry(null);
                        /* کاربر جدید: نمایش فیلدهای اختیاری ثبت‌نام. */
                        configureCompletion(j.data || {});
                    });
                return;
            }

            /* ── مرحله ثبت‌نام ─────────────────────────── */
            if (stage === 'register') {
                for (var i = 0; i < completionFields.length; i++) {
                    var field = completionFields[i];
                    var fieldInput = $(form, '[name="reg_' + field + '"]');
                    var value = fieldInput ? fieldInput.value.trim() : '';
                    if (fieldInput && fieldInput.required && !value) {
                        setBusy(false);
                        setStatus(form, i18n.required || 'تکمیل این فیلد الزامی است.', 'error');
                        try { fieldInput.focus(); } catch (err) {}
                        return;
                    }
                    if (field === 'email' && value && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)) {
                        setBusy(false);
                        setStatus(form, i18n.invalid_email || 'ایمیل وارد شده معتبر نیست.', 'error');
                        if (fieldInput) try { fieldInput.focus(); } catch (err) {}
                        return;
                    }
                }

                if (completionMode === 'register' && root.getAttribute('data-needs-password') === '1') {
                    var pwInp = $(form, 'input[name=reg_password]');
                    if (passwordStrengthEnabled(form) && pwInp && pwInp.value && pwScore(pwInp.value) < 2) {
                        setBusy(false);
                        setStatus(form, i18n.password_weak || 'رمز عبور ضعیف است', 'error');
                        try { pwInp.focus(); } catch (err) {}
                        return;
                    }
                }
                var data = { mobile: mobile, token: registerToken, redirect_to: CFG.redirect };
                completionFields.forEach(function (field) {
                    var inp = $(form, '[name="reg_' + field + '"]');
                    if (inp) data[inp.name] = inp.value;
                });
                if (completionMode === 'register') {
                    var passwordInput = $(form, 'input[name=reg_password]');
                    if (passwordInput) data.reg_password = passwordInput.value;
                }
                postForm('nabz_complete', data).then(function (j) {
                    if (j && j.success) {
                        handleLoginSuccess((j.data && j.data.redirect) || CFG.redirect || '/', form);
                    } else {
                        setBusy(false);
                        var d = j && j.data;
                        if (d && d.field) {
                            var bad = $(form, '[name="' + d.field + '"]');
                            if (bad) try { bad.focus(); } catch (err) {}
                        }
                        setStatus(form, (d && d.msg) || 'خطا', 'error');
                    }
                });
            }
        });
    }

    /* ====== Init ====== */
    function init(root) {
        if (root.dataset.sslInit === '1') return;
        root.dataset.sslInit = '1';
        var smartForm = $(root, '.ssl-form--smart');
        if (smartForm) initSmartForm(root, smartForm);
    }

    /* ====== Modal/popup ====== */
    function openModal(modal) {
        if (!modal) return;
        modal.removeAttribute('hidden');
        document.body.style.overflow = 'hidden';
        var first = modal.querySelector('input, button');
        if (first) try { first.focus(); } catch (e) {}
    }
    function closeModal(modal) {
        if (!modal) return;
        modal.setAttribute('hidden', '');
        document.body.style.overflow = '';
    }

    function bindHrefTriggers() {
        document.addEventListener('click', function (e) {
            var href = e.target.closest('[data-nabz-href]');
            if (!href) return;
            e.preventDefault();
            var url = href.getAttribute('data-nabz-href');
            if (url) window.location.href = url;
        });
    }

    function bindPopup() {
        var modal = document.querySelector('.nabz-modal');
        if (!modal) return;

        var interceptMyAccount = CFG.display === 'popup' && CFG.myAccountUrl;
        var myAccountPath = '';
        if (interceptMyAccount) {
            try { myAccountPath = new URL(CFG.myAccountUrl, window.location.origin).pathname.replace(/\/+$/, ''); }
            catch (e) { myAccountPath = ''; }
        }

        document.addEventListener('click', function (e) {
            var t = e.target.closest('[data-nabz-login]');
            if (t) {
                e.preventDefault();
                if (loginComplete) window.location.href = CFG.myAccountUrl || CFG.redirect || '/';
                else openModal(modal);
                return;
            }
            var c = e.target.closest('[data-close]');
            if (c && modal.contains(c)) { closeModal(modal); return; }
            if (!loginComplete && interceptMyAccount && myAccountPath) {
                var a = e.target.closest('a[href]');
                if (a) {
                    try {
                        var u = new URL(a.href, window.location.origin);
                        if (u.pathname.replace(/\/+$/, '') === myAccountPath) {
                            e.preventDefault();
                            openModal(modal);
                        }
                    } catch (err) {}
                }
            }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') closeModal(modal);
        });
    }

    /* ====== Digikala-style cart/checkout login gate ====== */
    function samePath(a, b) {
        if (!a || !b) return false;
        try {
            var first = new URL(a, window.location.origin);
            var second = new URL(b, window.location.origin);
            return first.pathname.replace(/\/+$/, '') === second.pathname.replace(/\/+$/, '');
        } catch (e) { return false; }
    }

    function bindCheckoutGate() {
        if (!CFG.checkoutGate) return;
        var modal = document.querySelector('.nabz-modal');
        if (!modal) return;

        var isCheckout = function () {
            return document.body.classList.contains('woocommerce-checkout')
                || !!document.querySelector('form.woocommerce-checkout')
                || !!document.querySelector('.wc-block-checkout, .wp-block-woocommerce-checkout');
        };
        var openGate = function () { openModal(modal); };
        var isGuest = function () {
            return !document.body.classList.contains('logged-in') && !CFG.loggedIn;
        };

        // Block both classic and Checkout Block place-order controls before
        // WooCommerce starts validation/payment. Cart checkout links are also
        // held until the same login form has completed.
        document.addEventListener('click', function (e) {
            if (!isGuest() || !e.target || !e.target.closest) return;
            var place = e.target.closest(
                '#place_order,' +
                '[name="woocommerce_checkout_place_order"],' +
                '.wc-block-components-checkout-place-order-button'
            );
            var proceed = e.target.closest(
                'a.checkout-button,' +
                '.wc-proceed-to-checkout a,' +
                'a.wc-block-cart__submit-button'
            );
            var isCheckoutLink = proceed && samePath(proceed.href, CFG.checkoutUrl);
            if ((place && isCheckout()) || isCheckoutLink) {
                e.preventDefault();
                e.stopPropagation();
                if (e.stopImmediatePropagation) e.stopImmediatePropagation();
                // Preserve the action the guest attempted so a successful
                // login can resume at checkout instead of always returning to
                // the cart page.
                CFG.redirect = isCheckoutLink ? proceed.href : window.location.href;
                openGate();
            }
        }, true);

        // Pressing Enter in a classic checkout can submit without a click.
        document.addEventListener('submit', function (e) {
            if (!isGuest() || !isCheckout() || !e.target || !e.target.matches) return;
            if (!e.target.matches('form.woocommerce-checkout')) return;
            e.preventDefault();
            e.stopPropagation();
            if (e.stopImmediatePropagation) e.stopImmediatePropagation();
            openGate();
        }, true);

        // The modal is visible immediately on page entry, matching the
        // requested Digikala-style gate. A short delay lets theme/WooCommerce
        // finish mounting before focus is moved into the form.
        window.setTimeout(openGate, 0);
    }

    function fallbackCopy(text) {
        try {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.setAttribute('readonly', '');
            ta.style.position = 'fixed';
            ta.style.top = '-9999px';
            document.body.appendChild(ta);
            ta.select();
            var ok = document.execCommand('copy');
            document.body.removeChild(ta);
            return ok;
        } catch (e) { return false; }
    }

    function copyTextToClipboard(text) {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            return navigator.clipboard.writeText(text).then(
                function () { return true; },
                function () { return fallbackCopy(text); }
            );
        }
        return Promise.resolve(fallbackCopy(text));
    }

    function bindProductCta() {
        var cta = document.querySelector('[data-nabz-prod-cta]');
        if (!cta) return;
        try {
            if (sessionStorage.getItem('nbzProdCtaClosed') === '1') {
                cta.parentNode && cta.parentNode.removeChild(cta);
                return;
            }
        } catch (e) {}

        cta.addEventListener('click', function (e) {
            // کپی کد تخفیف: متن کپی شده، آیکن موفقیت نمایش و سپس به آیکن کپی برمی‌گردد.
            var copyBtn = e.target.closest('[data-nabz-cta-copy]');
            if (copyBtn) {
                var codeEl = cta.querySelector('[data-nabz-cta-code]');
                var text = codeEl ? (codeEl.textContent || '').trim() : '';
                if (!text) return;
                copyTextToClipboard(text).then(function (ok) {
                    if (!ok) return;
                    copyBtn.classList.add('is-copied');
                    if (copyBtn._nbzCopyTimer) clearTimeout(copyBtn._nbzCopyTimer);
                    copyBtn._nbzCopyTimer = setTimeout(function () {
                        copyBtn.classList.remove('is-copied');
                    }, 1800);
                });
                return;
            }
            if (!e.target.closest('[data-nabz-cta-dismiss]')) return;
            cta.classList.add('is-closing');
            try { sessionStorage.setItem('nbzProdCtaClosed', '1'); } catch (err) {}
            setTimeout(function () {
                cta.parentNode && cta.parentNode.removeChild(cta);
            }, 200);
        });

        var trigger = cta.getAttribute('data-trigger') || 'immediate';
        var value   = parseInt(cta.getAttribute('data-trigger-value'), 10) || 0;
        function reveal() {
            if (cta.hasAttribute('hidden')) cta.removeAttribute('hidden');
        }
        if (trigger === 'scroll') {
            var onScroll = function () {
                if ((window.pageYOffset || document.documentElement.scrollTop) >= value) {
                    reveal();
                    window.removeEventListener('scroll', onScroll);
                }
            };
            window.addEventListener('scroll', onScroll, { passive: true });
            onScroll();
        } else if (trigger === 'time') {
            setTimeout(reveal, Math.max(0, value) * 1000);
        } else {
            reveal();
        }
    }

    function boot() {
        $$(document, '.nabz-auth').forEach(init);
        bindPopup();
        bindCheckoutGate();
        bindHrefTriggers();
        bindProductCta();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
