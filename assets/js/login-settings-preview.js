/* Nabz admin — option preview popup (auth method + display mode cards) */
(function () {
    function $(s, r) { return (r || document).querySelector(s); }
    function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
    var opener = null;
    var previousOverflow = '';

    function loginSample(key, root) {
        var selectedMethod = $('input[name="sms_login_auth_method"]:checked', root);
        var selectedDisplay = $('input[name="sms_login_display_mode"]:checked', root);
        var method = key.indexOf('auth-') === 0 ? key.slice(5) : (selectedMethod ? selectedMethod.value : 'otp');
        var display = key.indexOf('display-') === 0 ? key.slice(8) : (selectedDisplay ? selectedDisplay.value : 'popup');
        var template = $('template[data-nbz-login-sample="' + method + '"]', root);
        if (!template) return null;
        var sample = document.createElement('div');
        sample.className = 'nbz-login-demo nbz-login-demo--' + (display === 'page' ? 'page' : 'popup');
        var surface = document.createElement('div');
        surface.className = 'nbz-login-demo__surface';
        surface.appendChild(template.content.cloneNode(true));
        var accent = $('input[name="sms_login_accent_color"]', root);
        var authForm = $('.nabz-auth', surface);
        if (accent && authForm) authForm.style.setProperty('--ssl-accent', accent.value);
        sample.appendChild(surface);
        var note = document.createElement('p');
        note.className = 'nbz-login-demo__note';
        note.textContent = 'پیش‌نمایش ظاهر فرم؛ ورود و ارسال پیامک در این نمایش اجرا نمی‌شود.';
        sample.appendChild(note);
        return sample;
    }

    var PV_PARAM = {
        'auth-otp': 'auth=otp',
        'auth-password': 'auth=password',
        'auth-both': 'auth=both',
        'display-shortcode': 'display=shortcode',
        'display-page': 'display=page',
        'display-popup': 'display=popup',
        'checkout-loader': '',
        'checkout-overlay': '',
        'cta-position-right': '',
        'cta-position-left': '',
        'cta-guest': '',
        'cta-user': ''
    };
    var PV_TITLE = {
        'auth-otp': 'پیش‌نمایش: ورود با کد یکبارمصرف (OTP)',
        'auth-password': 'پیش‌نمایش: ورود با رمز عبور',
        'auth-both': 'پیش‌نمایش: هر دو روش (OTP + رمز)',
        'display-shortcode': 'پیش‌نمایش: نمایش با شورت‌کد در صفحه',
        'display-page': 'پیش‌نمایش: صفحه‌ی اختصاصی ورود',
        'display-popup': 'پیش‌نمایش: حالت پنجره (Popup)',
        'checkout-loader': 'پیش‌نمایش: لودر صفحه پرداخت',
        'checkout-overlay': 'پیش‌نمایش: اورلی انتقال به درگاه',
        'cta-position-right': 'پیش‌نمایش: باکس در پایین سمت راست',
        'cta-position-left': 'پیش‌نمایش: باکس در پایین سمت چپ',
        'cta-guest': 'پیش‌نمایش: باکس کاربر مهمان',
        'cta-user': 'پیش‌نمایش: باکس کاربر واردشده'
    };

    function checkoutPreviewMarkup(key) {
        var input = document.querySelector('input[name="checkout_otp_overlay_text"]');
        var overlayText = input && input.value.trim() ? input.value.trim() : 'در حال انتقال به درگاه پرداخت…';
        var hiddenLoader = document.querySelector('input[name="checkout_otp_hide_blockui"]');
        var loaderHidden = !hiddenLoader || hiddenLoader.checked;
        var overlayClass = key === 'checkout-overlay' || loaderHidden ? ' is-nabz' : ' is-woocommerce';
        var center = overlayClass === ' is-nabz'
            ? '<div class="ss-checkout-preview__transfer"><span class="ss-checkout-preview__spinner"></span><strong></strong></div>'
            : '<div class="ss-checkout-preview__wc-loader"><span></span></div>';
        var html = '<div class="ss-checkout-preview">' +
            '<div class="ss-checkout-preview__top"><span></span><span></span></div>' +
            '<div class="ss-checkout-preview__content">' +
                '<div class="ss-checkout-preview__form"><i></i><i></i><i></i><i></i></div>' +
                '<div class="ss-checkout-preview__order"><i></i><i></i><i></i><button>ثبت سفارش</button></div>' +
            '</div>' +
            '<div class="ss-checkout-preview__overlay' + overlayClass + '">' + center + '</div>' +
        '</div>';
        var wrap = document.createElement('div');
        wrap.innerHTML = html;
        var strong = wrap.querySelector('.ss-checkout-preview__transfer strong');
        if (strong) strong.textContent = overlayText;
        return wrap.firstElementChild;
    }

    function ctaPreviewMarkup(key) {
        var isUser = key === 'cta-user';
        var positionRadio = document.querySelector('input[name="product_login_cta_position"]:checked');
        var position = key === 'cta-position-left' ? 'left' :
            (key === 'cta-position-right' ? 'right' : (positionRadio ? positionRadio.value : 'right'));
        var discountInput = document.querySelector('input[name="product_login_cta_discount"]');
        var discountNumber = discountInput && discountInput.value !== '' ? Number(discountInput.value) : 10;
        var discount = Number.isFinite(discountNumber) ? new Intl.NumberFormat('fa-IR').format(discountNumber) : '۱۰';
        var guestTextInput = document.querySelector('textarea[name="product_login_cta_text"]');
        var userTextInput = document.querySelector('textarea[name="product_login_cta_text_user"]');
        var buttonInput = document.querySelector('input[name="product_login_cta_button"]');
        var rawText = isUser
            ? (userTextInput && userTextInput.value.trim() ? userTextInput.value.trim() : 'به جمع ما خوش آمدید! کد تخفیف {discount}٪ ویژه‌ی شماست:')
            : (guestTextInput && guestTextInput.value.trim() ? guestTextInput.value.trim() : 'برای دریافت کد تخفیف {discount}٪ کافیست وارد شوید');
        var sampleCode = 'WELCOME-A1B2C3';
        var renderedText = rawText
            .replace(/\{discount\}|\{n\}/g, discount);
        if (isUser) renderedText = renderedText.replace(/\{code\}/g, '').replace(/\s{2,}/g, ' ').trim();
        var buttonText = buttonInput && buttonInput.value.trim() ? buttonInput.value.trim() : 'ورود و دریافت تخفیف';

        var root = document.createElement('div');
        root.className = 'ss-cta-preview';
        root.innerHTML =
            '<div class="ss-cta-preview__top"><span></span><span></span><span></span></div>' +
            '<div class="ss-cta-preview__page">' +
                '<div class="ss-cta-preview__hero"><i></i><i></i><i></i></div>' +
                '<div class="ss-cta-preview__cards"><i></i><i></i><i></i></div>' +
            '</div>' +
            '<div class="ss-cta-preview__box is-' + position + '">' +
                '<span class="ss-cta-preview__dismiss">×</span>' +
                '<span class="ss-cta-preview__icon"></span>' +
                '<div class="ss-cta-preview__body">' +
                    '<p class="ss-cta-preview__text"></p>' +
                    '<div class="ss-cta-preview__code"><code></code><span class="ss-cta-preview__copy"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg></span></div>' +
                    '<button type="button" class="ss-cta-preview__button"></button>' +
                '</div>' +
            '</div>';

        root.querySelector('.ss-cta-preview__text').textContent = renderedText;
        root.querySelector('.ss-cta-preview__button').textContent = buttonText;
        root.querySelector('.ss-cta-preview__code code').textContent = sampleCode;

        var selectedIcon = document.querySelector('input[name="product_login_cta_icon"]:checked');
        var selectedSvg = selectedIcon && selectedIcon.parentElement ? selectedIcon.parentElement.querySelector('svg') : null;
        var iconWrap = root.querySelector('.ss-cta-preview__icon');
        if (selectedSvg) iconWrap.appendChild(selectedSvg.cloneNode(true));
        else iconWrap.textContent = '٪';

        root.classList.toggle('is-user', isUser);
        return root;
    }

    function openPreview(key, trigger) {
        var modal = $('.ss-preview');
        if (!modal) return;
        var body = $('.ss-preview__body', modal);
        var title = $('.ss-preview__title', modal);
        title.textContent = PV_TITLE[key] || 'پیش‌نمایش';
        modal.classList.remove('is-frame-ready');
        body.innerHTML = '<div class="ss-preview__loading"><span class="ss-preview__spinner"></span> در حال ایجاد صفحه پیش‌نمایش…</div>';
        modal.removeAttribute('hidden');
        opener = trigger;
        previousOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        $('.ss-preview__close', modal).focus();

        var root = trigger.closest('[data-nbz-premium-preview]');
        if (root && (key.indexOf('auth-') === 0 || key.indexOf('display-') === 0)) {
            var sample = loginSample(key, root);
            body.innerHTML = '';
            if (sample) body.appendChild(sample);
            else body.textContent = 'پیش‌نمایش فرم در دسترس نیست.';
            modal.classList.add('is-frame-ready');
            return;
        }

        if (key === 'checkout-loader' || key === 'checkout-overlay') {
            body.innerHTML = '';
            body.appendChild(checkoutPreviewMarkup(key));
            modal.classList.add('is-frame-ready');
            return;
        }

        if (key.indexOf('cta-') === 0) {
            body.innerHTML = '';
            body.appendChild(ctaPreviewMarkup(key));
            modal.classList.add('is-frame-ready');
            return;
        }

        if (!window.NabzAdmin || !NabzAdmin.previewUrl) {
            body.innerHTML = '<p style="padding:40px;text-align:center;color:#52525b">آدرس پیش‌نمایش در دسترس نیست.</p>';
            return;
        }
        var p = PV_PARAM[key] || '';

        // Send the current (possibly unsaved) settings form state so the preview reflects it.
        var extra = '';
        var actionInput = document.querySelector('form input[name="action"][value="nabz_save_login"]');
        var settingsForm = actionInput ? actionInput.form : null;
        if (settingsForm && window.FormData && window.URLSearchParams) {
            var params = new URLSearchParams();
            new FormData(settingsForm).forEach(function (val, k) {
                if (k === 'action' || k === '_wpnonce' || k === '_wp_http_referer') return;
                if (typeof val === 'string') params.append(k, val);
            });
            var s = params.toString();
            if (s) extra = '&' + s;
        }

        var frame = document.createElement('iframe');
        frame.className = 'ss-preview__frame';
        frame.setAttribute('title', 'پیش‌نمایش فرم ورود');
        var done = false;
        frame.addEventListener('load', function () {
            if (done) return;
            done = true;
            var loading = modal.querySelector('.ss-preview__loading');
            if (loading && loading.parentNode) loading.parentNode.removeChild(loading);
            modal.classList.add('is-frame-ready');
        });
        // Set src before appending to avoid an initial about:blank load event.
        frame.src = NabzAdmin.previewUrl + (p ? '&' + p : '') + extra;
        body.appendChild(frame);
    }
    function closePreview() {
        var modal = $('.ss-preview');
        if (!modal) return;
        modal.setAttribute('hidden', '');
        modal.classList.remove('is-frame-ready');
        var body = $('.ss-preview__body', modal);
        if (body) body.innerHTML = ''; // stop the iframe
        document.body.style.overflow = previousOverflow;
        if (opener) opener.focus();
        opener = null;
    }

    function init() {
        if (!$('.ss-preview')) return;
        document.addEventListener('click', function (e) {
            var trig = e.target.closest('[data-ss-preview]');
            if (trig) {
                e.preventDefault();
                e.stopPropagation();
                openPreview(trig.getAttribute('data-ss-preview'), trig);
                return;
            }
            var sampleTab = e.target.closest('[data-nbz-demo-tab]');
            if (sampleTab) {
                e.preventDefault();
                var sampleForm = sampleTab.closest('.nabz-auth');
                var passwordMode = sampleTab.getAttribute('data-nbz-demo-tab') === 'password';
                $$('.ssl-tab', sampleForm).forEach(function (item) { item.classList.toggle('is-active', item === sampleTab); });
                $('.ssl-field--password', sampleForm).hidden = !passwordMode;
                var otpNote = $('.ssl-otp-note', sampleForm);
                if (otpNote) otpNote.hidden = passwordMode;
                $('.ssl-btn__label', sampleForm).textContent = passwordMode ? 'ادامه' : 'دریافت کد تأیید';
            }
            var close = e.target.closest('[data-ss-close]');
            if (close) { closePreview(); }
        });
        document.addEventListener('keydown', function (e) {
            var modal = $('.ss-preview');
            if (!modal || modal.hidden) return;
            if (e.key === 'Escape') { e.preventDefault(); closePreview(); }
            if (e.key === 'Tab') {
                var controls = $$('button:not(:disabled), a[href], input:not(:disabled), select:not(:disabled), textarea:not(:disabled), iframe', modal).filter(function (item) { return item.getClientRects().length > 0; });
                var first = controls[0], last = controls[controls.length - 1];
                if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
                else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
            }
        });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();

