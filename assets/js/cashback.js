(function () {
    'use strict';

    var config = window.NabzCashback || {};

    function ready(callback) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', callback, { once: true });
        } else {
            callback();
        }
    }

    function faNumber(value, maximumDigits) {
        var number = Number(value);
        if (!Number.isFinite(number)) number = 0;
        try {
            return new Intl.NumberFormat('fa-IR', {
                maximumFractionDigits: typeof maximumDigits === 'number' ? maximumDigits : 2
            }).format(number);
        } catch (ignore) {
            return String(Math.round(number * 100) / 100);
        }
    }

    function adminPreview() {
        var root = document.querySelector('[data-nbz-cashback-admin]');
        if (!root || !root.querySelector('[data-nbz-cashback-settings-form]')) return;

        var tabs = Array.prototype.slice.call(root.querySelectorAll('[data-tab-target]'));
        var panels = Array.prototype.slice.call(root.querySelectorAll('[data-tab-panel]'));

        function activateTab(key, focus) {
            tabs.forEach(function (tab) {
                var active = tab.getAttribute('data-tab-target') === key;
                tab.classList.toggle('is-active', active);
                tab.setAttribute('aria-selected', active ? 'true' : 'false');
                tab.setAttribute('tabindex', active ? '0' : '-1');
                if (active && focus) tab.focus();
            });
            panels.forEach(function (panel) {
                var active = panel.getAttribute('data-tab-panel') === key;
                panel.classList.toggle('is-active', active);
                panel.hidden = !active;
            });
            root.setAttribute('data-active-tab', key);
        }

        activateTab(root.getAttribute('data-active-tab') || 'rules', false);
        tabs.forEach(function (tab, index) {
            tab.addEventListener('click', function () {
                activateTab(tab.getAttribute('data-tab-target'), false);
            });
            tab.addEventListener('keydown', function (event) {
                if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight' && event.key !== 'Home' && event.key !== 'End') return;
                event.preventDefault();
                var next = index;
                if (event.key === 'Home') next = 0;
                if (event.key === 'End') next = tabs.length - 1;
                if (event.key === 'ArrowLeft') next = (index + 1) % tabs.length;
                if (event.key === 'ArrowRight') next = (index - 1 + tabs.length) % tabs.length;
                activateTab(tabs[next].getAttribute('data-tab-target'), true);
            });
        });

        var cashbackToggle = root.querySelector('[name="cashback_enabled"]');
        var dependentSections = Array.prototype.slice.call(root.querySelectorAll('[data-nbz-cashback-dependent]:not([data-nbz-preview-dependent])'));
        var widgetCards = Array.prototype.slice.call(root.querySelectorAll('.nbz-cashback-admin__widget-card'));

        function syncSwitchLabels() {
            root.querySelectorAll('[data-nbz-cashback-switch-label]').forEach(function (label) {
                var input = label.parentNode ? label.parentNode.querySelector('input[type="checkbox"]') : null;
                if (!input) return;
                label.textContent = input.checked ? 'فعال' : 'غیرفعال';
            });
        }

        function syncCashbackDependencies() {
            var enabled = cashbackToggle ? cashbackToggle.checked : false;
            dependentSections.forEach(function (section) {
                section.disabled = !enabled;
                section.classList.toggle('is-disabled', !enabled);
                section.classList.toggle('is-locked', !enabled);
                section.setAttribute('aria-disabled', enabled ? 'false' : 'true');
                var content = section.querySelector('.nbz-cashback-admin__dependent-content');
                if (content) content.toggleAttribute('inert', !enabled);
                section.querySelectorAll('input, select, textarea, button').forEach(function (control) {
                    control.disabled = !enabled;
                });
                section.querySelectorAll('[data-nbz-cashback-dependency-note]').forEach(function (note) {
                    note.hidden = enabled;
                    note.setAttribute('aria-hidden', enabled ? 'true' : 'false');
                });
                section.querySelectorAll('[aria-disabled]').forEach(function (control) {
                    if (control === section) return;
                    control.setAttribute('aria-disabled', enabled ? 'false' : 'true');
                });
            });
            // Widget cards have their own disabled styling, so keep their
            // visual/ARIA state in lockstep with the master switch as well as
            // disabling the controls inside the dependent fieldset.
            widgetCards.forEach(function (card) {
                card.classList.toggle('is-disabled', !enabled);
                card.setAttribute('aria-disabled', enabled ? 'false' : 'true');
            });
            syncSwitchLabels();
        }

        if (cashbackToggle) {
            cashbackToggle.addEventListener('change', syncCashbackDependencies);
            syncCashbackDependencies();
        }

        var percentInput = root.querySelector('[data-nbz-cashback-percent]');
        var daysInput = root.querySelector('[data-nbz-cashback-days]');
        var copyInputs = Array.prototype.slice.call(root.querySelectorAll('[data-nbz-cashback-copy]'));
        var previewDialog = root.querySelector('#nbz-cashback-widget-preview');
        var previewOpener = null;

        if (previewDialog && typeof previewDialog.showModal === 'function') {
            var samples = previewDialog.querySelectorAll('[data-nbz-cashback-sample]');
            var previewTitle = previewDialog.querySelector('[data-nbz-cashback-preview-title]');
            root.querySelectorAll('[data-nbz-cashback-open-preview]').forEach(function (button) {
                button.addEventListener('click', function () {
                    var key = button.getAttribute('data-nbz-cashback-open-preview');
                    samples.forEach(function (sample) {
                        sample.hidden = sample.getAttribute('data-nbz-cashback-sample') !== key;
                    });
                    previewTitle.textContent = 'پیش‌نمایش ' + button.getAttribute('data-preview-title');
                    previewOpener = button;
                    previewDialog.showModal();
                });
            });
            previewDialog.querySelector('[data-nbz-cashback-preview-close]').addEventListener('click', function () {
                previewDialog.close();
            });
            previewDialog.addEventListener('click', function (event) {
                if (event.target === previewDialog) previewDialog.close();
            });
            previewDialog.addEventListener('close', function () {
                if (previewOpener) previewOpener.focus();
            });
        }

        function updatePreview() {
            var percent = Math.max(0, Math.min(100, Number(percentInput.value) || 0));
            var days = Math.max(0, Number(daysInput.value) || 0);
            var formattedPercent = faNumber(percent, 2);
            var expiry = days > 0 ? faNumber(days, 0) + ' روز' : 'بدون انقضا';
            var amount = faNumber(Math.round(1250000 * percent / 100), 0) + ' تومان';
            var tokens = { percent: formattedPercent, days: days > 0 ? faNumber(days, 0) : expiry, amount: amount, balance: '۲۴۰٬۰۰۰ تومان' };
            var statPercent = root.querySelector('[data-nbz-cashback-stat-percent]');
            var statExpiry = root.querySelector('[data-nbz-cashback-stat-expiry]');
            var calculation = root.querySelector('[data-nbz-cashback-calculation]');
            if (statPercent) statPercent.textContent = formattedPercent;
            if (statExpiry) statExpiry.textContent = expiry;
            if (calculation) calculation.textContent = amount;

            function substitute(value) {
                return value.replace(/\{(percent|days|amount|balance)\}/g, function (match, key) { return tokens[key]; });
            }

            copyInputs.forEach(function (input) {
                var key = input.getAttribute('data-nbz-cashback-copy');
                var value = input.value.trim() || input.defaultValue;
                var literal = key === 'account-title' || key === 'modal-button';
                root.querySelectorAll('[data-nbz-cashback-preview="' + key + '"]').forEach(function (preview) {
                    preview.textContent = literal ? value : substitute(value);
                });
            });
            root.querySelectorAll('[data-nbz-cashback-example]').forEach(function (preview) {
                preview.textContent = substitute(preview.getAttribute('data-nbz-cashback-example'));
            });
            var walletExpiry = root.querySelector('[data-nbz-cashback-preview-expiry]');
            if (walletExpiry) walletExpiry.textContent = days > 0 ? 'نزدیک‌ترین انقضا: ' + expiry + ' دیگر' : expiry;
        }

        root.addEventListener('input', function (event) {
            if (event.target.matches('[data-nbz-cashback-percent], [data-nbz-cashback-days], [data-nbz-cashback-copy]')) updatePreview();
        });
        root.addEventListener('change', function () { updatePreview(); });
        updatePreview();
    }

    function initModal() {
        var modal = document.querySelector('[data-nbz-cashback-modal]');
        if (!modal) return;
        var dialog = modal.querySelector('[role="dialog"]');
        var closeButtons = Array.prototype.slice.call(modal.querySelectorAll('[data-nbz-cashback-modal-close]'));
        var lastFocus = null;
        var closeTimer = 0;
        var storageKey = String(config.modalStorageKey || 'nabz_cashback_modal_seen_v1');

        function focusable() {
            return Array.prototype.slice.call(dialog.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'))
                .filter(function (node) { return node.offsetParent !== null; });
        }

        function alreadySeen() {
            if (!config.modalOnce) return false;
            try { return window.sessionStorage.getItem(storageKey) === '1'; } catch (ignore) { return false; }
        }

        function markSeen() {
            if (!config.modalOnce) return;
            try { window.sessionStorage.setItem(storageKey, '1'); } catch (ignore) {}
        }

        function openModal() {
            if (alreadySeen() || !modal.hidden) return;
            lastFocus = document.activeElement;
            markSeen();
            modal.hidden = false;
            modal.setAttribute('aria-hidden', 'false');
            document.documentElement.classList.add('nbz-cashback-modal-open');
            document.body.classList.add('nbz-cashback-modal-open');
            window.requestAnimationFrame(function () {
                modal.classList.add('is-open');
                var targets = focusable();
                try { (targets[0] || dialog).focus(); } catch (ignore) {}
            });
        }

        function closeModal() {
            if (modal.hidden) return;
            window.clearTimeout(closeTimer);
            modal.classList.remove('is-open');
            modal.setAttribute('aria-hidden', 'true');
            document.documentElement.classList.remove('nbz-cashback-modal-open');
            document.body.classList.remove('nbz-cashback-modal-open');
            closeTimer = window.setTimeout(function () {
                modal.hidden = true;
                if (lastFocus && document.contains(lastFocus) && typeof lastFocus.focus === 'function') {
                    try { lastFocus.focus(); } catch (ignore) {}
                }
            }, window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 210);
        }

        closeButtons.forEach(function (button) { button.addEventListener('click', closeModal); });
        modal.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                event.preventDefault();
                closeModal();
                return;
            }
            if (event.key !== 'Tab') return;
            var targets = focusable();
            if (!targets.length) {
                event.preventDefault();
                dialog.focus();
                return;
            }
            var first = targets[0];
            var last = targets[targets.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        });

        if (!alreadySeen()) {
            window.setTimeout(function () {
                if (document.visibilityState === 'visible') openModal();
                else document.addEventListener('visibilitychange', function onVisible() {
                    if (document.visibilityState !== 'visible') return;
                    document.removeEventListener('visibilitychange', onVisible);
                    openModal();
                });
            }, Math.max(0, Number(config.modalDelay || 0)) * 1000);
        }
    }

    function parseHtml(html) {
        var template = document.createElement('template');
        template.innerHTML = String(html || '').trim();
        return template.content.firstElementChild;
    }

    function initBlocks() {
        var context = String(config.blockContext || '');
        var html = String(config.blockWalletHtml || '');
        if (!context || !html) return;
        var rootSelector = context === 'cart'
            ? '.wp-block-woocommerce-cart, .wc-block-cart'
            : '.wp-block-woocommerce-checkout, .wc-block-checkout';
        var queued = false;
        var featureDisabled = false;

        function syncBlockFeatureState() {
            document.querySelectorAll('[data-nbz-cashback-block-slot], [data-nbz-cashback-wallet]').forEach(function (node) {
                node.hidden = featureDisabled;
                node.setAttribute('aria-hidden', featureDisabled ? 'true' : 'false');
            });
            document.querySelectorAll('[data-nbz-cashback-wallet-toggle]').forEach(function (button) {
                button.disabled = featureDisabled;
                button.setAttribute('aria-disabled', featureDisabled ? 'true' : 'false');
            });
        }

        function ensureSlot() {
            queued = false;
            var root = document.querySelector(rootSelector);
            if (!root) return;
            var existing = document.querySelector('[data-nbz-cashback-block-slot="' + context + '"]');
            if (existing && document.documentElement.contains(existing)) {
                // React may replace the slot's children without changing the
                // Store API extension. Re-apply the last known disabled state
                // even when no new slot needs to be inserted.
                syncBlockFeatureState();
                return;
            }
            var slot = document.createElement('div');
            slot.className = 'nbz-cashback-block-slot';
            slot.setAttribute('data-nbz-cashback-block-slot', context);
            var card = parseHtml(html);
            if (!card) return;
            slot.appendChild(card);
            root.parentNode.insertBefore(slot, root);
            lastExtension = '';
            liveStoreData();
            syncBlockFeatureState();
        }

        function scheduleEnsure() {
            if (queued) return;
            queued = true;
            window.requestAnimationFrame(ensureSlot);
        }

        ensureSlot();
        if (window.MutationObserver && document.body) {
            new MutationObserver(scheduleEnsure).observe(document.body, { childList: true, subtree: true });
        }

        var lastExtension = '';
        function liveStoreData() {
            if (!window.wp || !window.wp.data || typeof window.wp.data.select !== 'function') return;
            var data = null;
            try {
                var selector = window.wp.data.select('wc/store/cart');
                if (selector && typeof selector.getCartData === 'function') data = selector.getCartData();
                else if (selector && typeof selector.getCart === 'function') data = selector.getCart();
            } catch (ignore) {}
            if (!data || !data.extensions || !data.extensions[config.storeApiNamespace || 'nabz-cashback']) return;
            var extension = data.extensions[config.storeApiNamespace || 'nabz-cashback'];
            var serialized = '';
            try { serialized = JSON.stringify(extension); } catch (ignore) {}
            if (serialized && serialized === lastExtension) return;
            lastExtension = serialized;

            // A Blocks page can remain open while an administrator disables
            // cashback in another tab. Hide any stale wallet markup and stop
            // its controls from being used until the feature is enabled again.
            // Older Store API responses may omit `enabled`, so only an
            // explicit false value takes the disabled branch.
            featureDisabled = extension.enabled === false;
            syncBlockFeatureState();
            if (featureDisabled) return;

            document.querySelectorAll('[data-nbz-cashback-estimate]').forEach(function (node) {
                if (extension.estimate_formatted) node.textContent = extension.estimate_formatted;
            });
            document.querySelectorAll('[data-nbz-cashback-balance]').forEach(function (node) {
                if (extension.balance_formatted) node.textContent = extension.balance_formatted;
            });
            document.querySelectorAll('[data-nbz-cashback-wallet-toggle]').forEach(function (button) {
                var using = Boolean(extension.wallet_requested);
                button.setAttribute('form', using ? 'nbz-cashback-remove-form' : 'nbz-cashback-apply-form');
                button.textContent = using ? 'حذف اعتبار از سفارش' : 'استفاده از موجودی';
                button.classList.toggle('nbz-cashback-button--ghost', using);
            });
        }
        if (window.wp && window.wp.data && typeof window.wp.data.subscribe === 'function') {
            window.wp.data.subscribe(liveStoreData);
            liveStoreData();
        }
    }

    function priceForVariation(amount) {
        var decimals = Math.max(0, parseInt(config.priceDecimals || 0, 10));
        var formatted = faNumber(amount, decimals);
        var symbol = String(config.currencySymbol || '');
        var position = String(config.currencyPosition || 'right_space');
        if (!symbol) return formatted;
        if (position === 'left') return symbol + formatted;
        if (position === 'left_space') return symbol + ' ' + formatted;
        if (position === 'right') return formatted + symbol;
        return formatted + ' ' + symbol;
    }

    function initClassicCart() {
        if (!window.jQuery) return;
        // WooCommerce replaces only the cart form/totals. The inert snapshot
        // belongs to that same response, so no extra request or client-side
        // coupon/tax calculation can race ahead of the authoritative totals.
        function syncWallet() {
            var snapshot = document.querySelector('[data-nbz-cashback-cart-snapshot]');
            if (!snapshot) return;
            document.querySelectorAll('[data-nbz-cashback-wallet="cart"]').forEach(function (wallet) {
                var card = snapshot.content.firstElementChild;
                if (card) wallet.replaceWith(card.cloneNode(true));
                else wallet.remove();
            });
        }
        window.jQuery(document.body).on('updated_cart_totals updated_wc_div', syncWallet);
    }

    function initProductEstimates() {
        if (!window.jQuery) return;
        var units = new WeakMap();
        function update(form, variation, reset) {
            var product = form.closest('.product');
            if (!product) return;
            var productInput = form.querySelector('[name="add-to-cart"]');
            var productId = form.getAttribute('data-product_id') || (productInput && productInput.value);
            var input = form.querySelector('input.qty');
            var quantity = input ? Number(input.value) : 1;
            if (!Number.isFinite(quantity) || quantity < 0) return;
            product.querySelectorAll('[data-nbz-cashback-product-offer]').forEach(function (offer) {
                if (productId && offer.getAttribute('data-nbz-cashback-product-offer') !== String(productId)) return;
                if (!units.has(offer)) {
                    var base = Number(offer.getAttribute('data-nbz-cashback-unit-estimate'));
                    units.set(offer, { base: base, current: base });
                }
                var unit = units.get(offer);
                if (reset) unit.current = unit.base;
                if (variation && typeof variation.nabz_cashback_unit_estimate !== 'undefined') {
                    unit.current = Number(variation.nabz_cashback_unit_estimate);
                }
                if (!Number.isFinite(unit.current)) return;
                offer.querySelectorAll('[data-nbz-cashback-product-estimate]').forEach(function (node) {
                    node.textContent = priceForVariation(Math.max(0, unit.current * quantity));
                });
            });
        }
        window.jQuery(document).on('found_variation', 'form.variations_form', function (event, variation) {
            update(event.currentTarget, variation, false);
        }).on('reset_data', 'form.variations_form', function (event) {
            update(event.currentTarget, null, true);
        }).on('input change', 'form.cart input.qty', function (event) {
            update(event.currentTarget.closest('form.cart'), null, false);
        });
        document.querySelectorAll('.product form.cart').forEach(function (form) {
            update(form, null, false);
        });
    }

    function initToggleFeedback() {
        document.addEventListener('submit', function (event) {
            var form = event.target;
            if (!form || (form.id !== 'nbz-cashback-apply-form' && form.id !== 'nbz-cashback-remove-form')) return;
            document.querySelectorAll('[data-nbz-cashback-wallet-toggle]').forEach(function (button) {
                button.setAttribute('aria-busy', 'true');
                button.textContent = (config.i18n && config.i18n.working) || 'در حال به‌روزرسانی…';
            });
        });
    }

    // Cart/Checkout Blocks expose the raw virtual coupon code because their
    // Store API schema has no presentation label. Keep the real value in React
    // state and form attributes, but replace only customer-visible text/ARIA.
    function maskWalletCouponCode() {
        var code = String(config.walletCouponCode || '');
        var label = String(config.walletCouponLabel || 'اعتبار کش‌بک');
        if (!code || !document.body || !window.MutationObserver) return;
        var changing = false;
        var queued = false;

        function replaceVisibleCopies() {
            queued = false;
            changing = true;
            var walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
            var node;
            while ((node = walker.nextNode())) {
                var parent = node.parentElement;
                if (!parent || /^(SCRIPT|STYLE|TEXTAREA|OPTION)$/.test(parent.tagName)) continue;
                if (node.nodeValue && node.nodeValue.indexOf(code) !== -1) {
                    node.nodeValue = node.nodeValue.split(code).join(label);
                }
            }
            // Avoid CSS.escape so masking also works in older browsers used by
            // long-lived WooCommerce installations. The coupon never becomes
            // part of a selector; attribute values are inspected as strings.
            document.querySelectorAll('[aria-label], [title]').forEach(function (element) {
                ['aria-label', 'title'].forEach(function (attribute) {
                    var value = element.getAttribute(attribute);
                    if (value && value.indexOf(code) !== -1) element.setAttribute(attribute, value.split(code).join(label));
                });
            });
            changing = false;
        }

        function scheduleReplace() {
            if (changing || queued) return;
            queued = true;
            window.requestAnimationFrame(replaceVisibleCopies);
        }

        replaceVisibleCopies();
        new MutationObserver(scheduleReplace).observe(document.body, { childList: true, subtree: true, characterData: true });
    }

    ready(function () {
        adminPreview();
        initModal();
        initBlocks();
        initClassicCart();
        initProductEstimates();
        initToggleFeedback();
        maskWalletCouponCode();
    });
}());
