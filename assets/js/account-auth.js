(function () {
    'use strict';

    var card = document.querySelector('[data-nbz-account-card]');
    if (!card || typeof NabzAccount === 'undefined') return;

    var login = card.querySelector('[data-nbz-account-login]');
    var summary = card.querySelector('[data-nbz-account-summary]');
    var details = document.querySelector('[data-nbz-account-details]');
    var description = card.querySelector('[data-nbz-account-description]');
    var pageSubtitle = document.querySelector('[data-nbz-page-subtitle]');
    var mobileForm = card.querySelector('[data-nbz-account-mobile-form]');
    var mobileStatus = card.querySelector('[data-nbz-account-mobile-status]');
    var mobileCooldownHint = card.querySelector('[data-nbz-account-mobile-cooldown]');
    var requestButton = card.querySelector('[data-nbz-account-request]');
    var requestLabel = card.querySelector('[data-nbz-account-request-label]');
    var otpForm = card.querySelector('[data-nbz-account-otp]');
    var otpStatus = card.querySelector('[data-nbz-account-otp-status]');
    var otpMobile = card.querySelector('[data-nbz-account-otp-mobile]');
    var resendButton = card.querySelector('[data-nbz-account-resend]');
    var resendCountdown = card.querySelector('[data-nbz-account-resend-countdown]');
    var editMobileButton = card.querySelector('[data-nbz-account-edit-mobile]');
    var verifyButton = card.querySelector('[data-nbz-account-verify]');
    var summaryStatus = card.querySelector('[data-nbz-account-summary-status]');
    var logoutModal = card.querySelector('[data-nbz-account-logout-modal]');
    var logoutDialog = card.querySelector('[data-nbz-account-logout-dialog]');
    var logoutConfirm = card.querySelector('[data-nbz-account-logout-confirm]');
    var logoutStatus = card.querySelector('[data-nbz-account-logout-status]');
    var mobileInput = card.querySelector('[data-nbz-account-mobile]');
    var codeInput = card.querySelector('[data-nbz-account-code]');
    var challengeId = '';
    var mobile = '';
    var stage = 'mobile';
    var pending = false;
    var cooldowns = {};
    var cooldownTimer = 0;
    var logoutPreviousFocus = null;
    var countdownNumber = new Intl.NumberFormat('fa-IR', { minimumIntegerDigits: 2, useGrouping: false });

    var digitMap = {
        '۰': '0', '۱': '1', '۲': '2', '۳': '3', '۴': '4',
        '۵': '5', '۶': '6', '۷': '7', '۸': '8', '۹': '9',
        '٠': '0', '١': '1', '٢': '2', '٣': '3', '٤': '4',
        '٥': '5', '٦': '6', '٧': '7', '٨': '8', '٩': '9'
    };

    function latin(value) {
        return String(value || '').replace(/[۰-۹٠-٩]/g, function (c) { return digitMap[c] || c; });
    }

    function normalizeMobile(value) {
        var digits = latin(value).replace(/\D/g, '');
        if (digits.indexOf('0098') === 0) digits = '0' + digits.slice(4);
        else if (digits.indexOf('98') === 0) digits = '0' + digits.slice(2);
        return digits;
    }

    function setMessage(element, message, kind) {
        if (!element) return;
        element.textContent = message || '';
        element.classList.remove('is-error', 'is-success');
        if (kind) element.classList.add('is-' + kind);
    }

    function secondsLeft(number) {
        return Math.max(0, Math.ceil(((cooldowns[number] || 0) - Date.now()) / 1000));
    }

    function countdownLabel(seconds) {
        return countdownNumber.format(Math.floor(seconds / 60)) + ':' + countdownNumber.format(seconds % 60);
    }

    function updateCooldown() {
        var enteredMobile = mobileInput ? normalizeMobile(mobileInput.value) : '';
        var sameChallenge = !!challengeId && enteredMobile === mobile;
        var requestRemaining = secondsLeft(enteredMobile);
        var otpRemaining = secondsLeft(mobile);
        if (requestLabel) requestLabel.textContent = sameChallenge ? 'بازگشت به کد تأیید' : 'ارسال کد تأیید';
        if (requestButton) requestButton.disabled = pending || (stage === 'mobile' && requestRemaining > 0 && !sameChallenge);
        if (verifyButton) verifyButton.disabled = pending;
        if (editMobileButton) editMobileButton.disabled = pending;
        if (resendButton) resendButton.disabled = pending || stage !== 'otp' || !challengeId || otpRemaining > 0;
        if (resendCountdown) {
            resendCountdown.textContent = otpRemaining > 0 ? countdownLabel(otpRemaining) : '';
            resendCountdown.hidden = otpRemaining === 0;
        }
        if (mobileCooldownHint) {
            mobileCooldownHint.textContent = requestRemaining > 0
                ? (sameChallenge ? 'کد قبلی هنوز قابل استفاده است.' : 'ارسال دوباره به این شماره تا ' + countdownLabel(requestRemaining) + ' امکان‌پذیر است.')
                : '';
            mobileCooldownHint.hidden = !(stage === 'mobile' && requestRemaining > 0);
        }
        Object.keys(cooldowns).forEach(function (number) {
            if (secondsLeft(number) === 0) delete cooldowns[number];
        });
        if (Object.keys(cooldowns).length === 0 && cooldownTimer) {
            clearInterval(cooldownTimer);
            cooldownTimer = 0;
        }
    }

    function setCooldown(seconds, number) {
        cooldowns[number] = Math.max(cooldowns[number] || 0, Date.now() + Math.max(1, Number(seconds) || 60) * 1000);
        if (!cooldownTimer) cooldownTimer = setInterval(updateCooldown, 1000);
        updateCooldown();
    }

    function clearCooldown() {
        cooldowns = {};
        if (cooldownTimer) clearInterval(cooldownTimer);
        cooldownTimer = 0;
        updateCooldown();
    }

    function busy(on, button) {
        pending = !!on;
        [requestButton, verifyButton, resendButton].forEach(function (item) {
            if (item) item.classList.toggle('is-loading', pending && item === button);
        });
        updateCooldown();
    }

    function setLogoutModal(open) {
        if (!logoutModal) return;
        if (open) {
            logoutPreviousFocus = document.activeElement;
            setMessage(logoutStatus, '');
            logoutModal.hidden = false;
            document.body.classList.add('nbz-account-logout-modal-open');
            if (logoutDialog && typeof logoutDialog.focus === 'function') logoutDialog.focus();
        } else {
            logoutModal.hidden = true;
            document.body.classList.remove('nbz-account-logout-modal-open');
            if (logoutPreviousFocus && typeof logoutPreviousFocus.focus === 'function') logoutPreviousFocus.focus();
            logoutPreviousFocus = null;
        }
    }

    function setLogoutPending(on) {
        if (!logoutConfirm) return;
        logoutConfirm.disabled = !!on;
        logoutConfirm.classList.toggle('is-loading', !!on);
    }

    function request(action, data) {
        var body = new URLSearchParams();
        body.set('action', action);
        body.set('_wpnonce', NabzAccount.nonce);
        Object.keys(data || {}).forEach(function (key) { body.set(key, data[key] == null ? '' : data[key]); });
        return fetch(NabzAccount.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString()
        }).then(function (response) {
            return response.json();
        }).catch(function () {
            return { success: false, data: { msg: 'ارتباط با سرور وردپرس برقرار نشد.' } };
        });
    }

    function setStage(next) {
        stage = next;
        if (mobileForm) mobileForm.hidden = next !== 'mobile';
        if (otpForm) otpForm.hidden = next !== 'otp';
        setMessage(mobileStatus, '');
        setMessage(otpStatus, '');
        if (description && card.getAttribute('data-authenticated') !== '1') {
            description.textContent = next === 'otp'
                ? 'کد تأیید پیامک‌شده را وارد کنید.'
                : 'برای اتصال همین دامنه، شماره موبایل خود را وارد کنید و با کد تأیید پیامکی وارد شوید.';
        }
        updateCooldown();
    }

    var renewalRequested = false;

    function applyState(state) {
        state = state || {};
        var authenticated = !!state.authenticated;
        card.setAttribute('data-authenticated', authenticated ? '1' : '0');
        if (!authenticated || !state.reauth_required) renewalRequested = false;
        if (login) login.hidden = authenticated && !renewalRequested;
        var reauthHint = card.querySelector('[data-nbz-account-reauth]');
        if (reauthHint) reauthHint.hidden = !renewalRequested;
        if (summary) summary.hidden = !authenticated;
        if (details) details.hidden = !authenticated;
        if (description) description.textContent = authenticated
            ? 'وضعیت حساب و اتصال همین دامنه را اینجا ببینید.'
            : 'برای اتصال همین دامنه، شماره موبایل خود را وارد کنید و با کد تأیید پیامکی وارد شوید.';
        if (pageSubtitle) pageSubtitle.textContent = authenticated
            ? 'در این صفحه وضعیت اتصال سرویس‌ها و کیف پول را می‌بینید.'
            : 'برای اتصال به حساب نبض با کد تأیید پیامکی وارد شوید.';
        var badge = card.querySelector('[data-nbz-account-badge]');
        if (badge) badge.hidden = !authenticated;
        var phone = card.querySelector('[data-nbz-account-phone]');
        if (phone) phone.textContent = state.phone_display || state.phone || '—';
        var balance = card.querySelector('[data-nbz-account-balance]');
        var balanceIrr = Math.max(0, Number(state.balance_irr || 0));
        var money = new Intl.NumberFormat('fa-IR');
        if (balance) balance.textContent = money.format(Math.floor(balanceIrr / 10));
        document.querySelectorAll('[data-nbz-wallet-balance]').forEach(function (element) {
            element.textContent = money.format(Math.floor(balanceIrr / 10));
        });
        document.querySelectorAll('[data-nbz-wallet-capacity]').forEach(function (element) {
            element.textContent = money.format(Math.floor(balanceIrr / Number(element.getAttribute('data-nbz-wallet-capacity'))));
        });
        var messageConnection = document.querySelector('[data-nbz-message-connection]');
        if (messageConnection) {
            messageConnection.classList.toggle('ss-stat--success', !!state.backend_connected);
            messageConnection.classList.toggle('ss-stat--danger', !state.backend_connected);
            var messageLabel = messageConnection.querySelector('[data-nbz-message-connection-label]');
            if (messageLabel) messageLabel.textContent = state.backend_connected ? 'متصل' : 'قطع';
        }
        var connectionStatus = document.querySelector('[data-nbz-delivery-status]');
        if (connectionStatus) connectionStatus.textContent = state.delivery_connected ? 'متصل' : 'متصل نیست';
        var connectionBadge = document.querySelector('[data-nbz-connection-badge]');
        if (connectionBadge) {
            var connected = !!state.backend_connected;
            connectionBadge.classList.toggle('ss-badge--success', connected);
            connectionBadge.classList.toggle('ss-badge--danger', !connected);
            connectionBadge.innerHTML = '<span class="ss-dot"></span> ' + (connected ? 'متصل' : 'قطع');
        }
        var syncErrorRow = document.querySelector('[data-nbz-sync-error-row]');
        if (syncErrorRow) syncErrorRow.hidden = !!state.backend_connected;
        setMessage(summaryStatus, state.last_error || '', state.last_error ? 'error' : '');
        if (!authenticated) {
            challengeId = '';
            mobile = '';
            if (mobileInput) mobileInput.value = '';
            if (codeInput) {
                codeInput.value = '';
                if (window.NabzOtpInput) window.NabzOtpInput.refresh(codeInput);
            }
            clearCooldown();
            setStage('mobile');
        }
    }

    function responseMessage(result, fallback) {
        return (result && result.data && result.data.msg) || fallback;
    }

    if (mobileInput) {
        mobileInput.addEventListener('input', function () {
            mobileInput.value = latin(mobileInput.value);
            setMessage(mobileStatus, '');
            updateCooldown();
        });
    }
    if (codeInput) {
        codeInput.addEventListener('input', function () {
            codeInput.value = latin(codeInput.value).replace(/\D/g, '').slice(0, 6);
            setMessage(otpStatus, '');
        });
    }

    card.addEventListener('click', function (event) {
        var target = event.target.closest('[data-nbz-account-logout-open]');
        if (target) {
            if (!pending) setLogoutModal(true);
            return;
        }
        var close = event.target.closest('[data-nbz-account-logout-close], [data-nbz-account-logout-cancel]');
        if (close) {
            if (!pending) setLogoutModal(false);
            return;
        }
        var confirm = event.target.closest('[data-nbz-account-logout-confirm]');
        if (confirm) {
            if (pending || confirm.disabled) return;
            busy(true);
            setLogoutPending(true);
            request('nbz_account_logout', {}).then(function (result) {
                busy(false);
                setLogoutPending(false);
                if (result && result.success) {
                    setLogoutModal(false);
                    applyState(result.data && result.data.state);
                    window.nbzToast('از حساب خارج شدید. می‌توانید با شمارهٔ دیگری وارد شوید.', 'success');
                } else {
                    setMessage(logoutStatus, responseMessage(result, 'خروج از حساب ناموفق بود.'), 'error');
                }
            });
            return;
        }
        var refresh = event.target.closest('[data-nbz-account-refresh]');
        if (refresh) {
            refresh.disabled = true;
            request('nbz_account_context', {}).then(function (result) {
                refresh.disabled = false;
                if (result && result.success) {
                    applyState(result.data && result.data.state);
                    if (!(result.data && result.data.state && result.data.state.last_error)) {
                        setMessage(summaryStatus, 'وضعیت حساب به‌روز شد.', 'success');
                    }
                } else {
                    if (result && result.data && result.data.state) applyState(result.data.state);
                    setMessage(summaryStatus, responseMessage(result, 'به‌روزرسانی وضعیت ناموفق بود.'), 'error');
                }
            });
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && logoutModal && !logoutModal.hidden && !pending) {
            event.preventDefault();
            setLogoutModal(false);
        }
    });

    // Wallet actions request renewal explicitly; background refreshes keep it hidden.
    document.addEventListener('nbz:account-state', function (event) {
        renewalRequested = !!(event.detail && event.detail.authenticated && event.detail.reauth_required);
        applyState(event.detail);
        if (renewalRequested && mobileInput) mobileInput.focus();
    });

    if (card.getAttribute('data-authenticated') === '1') {
        request('nbz_account_context', {}).then(function (result) {
            if (result && result.data && result.data.state) applyState(result.data.state);
        });
    }

    // The invoice opens in this tab. Refresh the wallet after a browser Back
    // navigation restores WordPress from its page cache.
    window.addEventListener('pageshow', function (event) {
        if (event.persisted && card.getAttribute('data-authenticated') === '1') {
            request('nbz_account_context', {}).then(function (result) {
                if (result && result.data && result.data.state) applyState(result.data.state);
            });
        }
    });

    function requestOtp(number, resend) {
        if (pending) return;
        var button = resend ? resendButton : requestButton;
        var message = resend ? otpStatus : mobileStatus;
        busy(true, button);
        setMessage(message, '');
        request('nbz_account_request_otp', { mobile: number }).then(function (result) {
            busy(false);
            if (!result || !result.success) {
                if (result && result.data && result.data.code === 'rate_limited') {
                    setCooldown(result.data.retry_after || 60, number);
                }
                setMessage(message, responseMessage(result, 'ارسال کد تأیید ناموفق بود.'), 'error');
                return;
            }
            var nextChallenge = result.data && result.data.challenge_id;
            if (!nextChallenge) {
                setMessage(message, 'پاسخ سرویس OTP کامل نیست.', 'error');
                return;
            }
            mobile = number;
            challengeId = nextChallenge;
            if (mobileInput) mobileInput.value = number;
            if (otpMobile) otpMobile.textContent = number;
            if (codeInput) {
                codeInput.value = '';
                if (window.NabzOtpInput) window.NabzOtpInput.refresh(codeInput);
            }
            setCooldown(result.data.retry_after || 60, number);
            setStage('otp');
            window.nbzToast(responseMessage(result, result.data.sent === false
                ? 'کد قبلی هنوز معتبر است؛ همان کد را وارد کنید.'
                : 'کد تأیید برای شما پیامک شد.'), result.data.sent === false ? 'info' : 'success');
            if (codeInput) codeInput.focus();
        });
    }

    if (mobileForm) {
        mobileForm.addEventListener('submit', function (event) {
            event.preventDefault();
            if (pending) return;
            var number = normalizeMobile(mobileInput ? mobileInput.value : '');
            if (!/^09\d{9}$/.test(number)) {
                setMessage(mobileStatus, 'شماره موبایل معتبر وارد کنید؛ مانند ۰۹۱۲۳۴۵۶۷۸۹.', 'error');
                if (mobileInput) mobileInput.focus();
                return;
            }
            if (challengeId && number === mobile) {
                setStage('otp');
                if (codeInput) codeInput.focus();
                return;
            }
            if (secondsLeft(number) > 0) {
                updateCooldown();
                return;
            }
            requestOtp(number, false);
        });
    }

    if (editMobileButton) {
        editMobileButton.addEventListener('click', function () {
            if (pending) return;
            setStage('mobile');
            if (mobileInput) {
                mobileInput.focus();
                mobileInput.select();
            }
        });
    }

    if (resendButton) {
        resendButton.addEventListener('click', function () {
            if (pending || stage !== 'otp' || !challengeId || secondsLeft(mobile) > 0) return;
            requestOtp(mobile, true);
        });
    }

    if (otpForm) {
        otpForm.addEventListener('submit', function (event) {
            event.preventDefault();
            if (pending) return;
            var code = latin(codeInput ? codeInput.value : '').replace(/\D/g, '');
            if (!challengeId || !/^[0-9]{6}$/.test(code)) {
                setMessage(otpStatus, 'کد تأیید را کامل وارد کنید.', 'error');
                if (codeInput) codeInput.focus();
                return;
            }
            busy(true, verifyButton);
            setMessage(otpStatus, '');
            request('nbz_account_verify_otp', { mobile: mobile, challenge_id: challengeId, code: code }).then(function (result) {
                busy(false);
                if (!result || !result.success) {
                    setMessage(otpStatus, responseMessage(result, 'کد تأیید نامعتبر یا منقضی است.'), 'error');
                    if (codeInput) codeInput.focus();
                    return;
                }
                window.location.reload();
            });
        });
    }
})();
