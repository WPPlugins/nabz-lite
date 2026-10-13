/* Shared Lite settings: login, registration, branding and form interactions. */
/* Nabz admin heartbeat: pings the worker tick every minute while an admin
 * is on a Nabz settings page. Keeps the queue draining without waiting
 * for the next WP-Cron firing. */
(function () {
    if (!window.NabzAdmin || !NabzAdmin.tickUrl) { return; }
    function tick() {
        try {
            fetch(NabzAdmin.tickUrl, { method: 'POST', credentials: 'same-origin' })
                .catch(function () {});
        } catch (e) { /* ignore */ }
    }
    setTimeout(tick, 2000);
    setInterval(tick, 60 * 1000);
})();

/* Nabz admin — reflect the selected checkout login timing card immediately. */
(function () {
    function init() {
        var choices = document.querySelectorAll('.nbz-checkout-timing__choice');
        if (!choices.length) return;
        Array.prototype.forEach.call(choices, function (choice) {
            var radio = choice.querySelector('input[type="radio"]');
            if (!radio) return;
            radio.addEventListener('change', function () {
                Array.prototype.forEach.call(choices, function (item) {
                    var input = item.querySelector('input[type="radio"]');
                    item.classList.toggle('is-selected', !!(input && input.checked));
                });
            });
        });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();

/* Nabz admin — lock checkout overlay settings while the WooCommerce loader is visible. */
(function () {
    function init() {
        var loaderToggle = document.getElementById('checkout_otp_hide_blockui');
        var overlayCard = document.querySelector('[data-checkout-overlay-card]');
        if (!loaderToggle || !overlayCard) return;

        var content = overlayCard.querySelector('[data-checkout-overlay-content]');
        var lock = overlayCard.querySelector('.nbz-checkout-option__lock');

        function sync() {
            var locked = !loaderToggle.checked;
            overlayCard.classList.toggle('is-locked', locked);
            overlayCard.setAttribute('aria-disabled', locked ? 'true' : 'false');
            if (content) content.toggleAttribute('inert', locked);
            if (lock) lock.setAttribute('aria-hidden', locked ? 'false' : 'true');
        }

        loaderToggle.addEventListener('change', sync);
        sync();
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();

/* Nabz admin — sticky save bar: appears at the bottom of the screen as soon as
 * any setting on a settings form (action = nabz_save_*) is changed. */
(function () {
    function findSettingsForm() {
        var inputs = document.querySelectorAll('.nabz-wrap form input[name="action"]');
        for (var i = 0; i < inputs.length; i++) {
            if ((inputs[i].value || '').indexOf('nabz_save_') === 0) {
                return inputs[i].form;
            }
        }
        return null;
    }

    function serialize(form) {
        var parts = [];
        Array.prototype.forEach.call(form.elements, function (el) {
            if (!el.name || el.disabled) return;
            var t = el.type;
            if (t === 'submit' || t === 'button' || t === 'reset' || t === 'file') return;
            if (t === 'checkbox' || t === 'radio') {
                parts.push(el.name + '#' + el.value + '=' + (el.checked ? '1' : '0'));
            } else {
                parts.push(el.name + '=' + el.value);
            }
        });
        return parts.join('&');
    }

    function buildBar() {
        var bar = document.createElement('div');
        bar.className = 'nbz-savebar';
        bar.innerHTML =
            '<div class="nbz-savebar__inner">' +
                '<span class="nbz-savebar__msg"><span class="nbz-savebar__dot"></span>' +
                    'تغییرات ذخیره‌نشده دارید' +
                '</span>' +
                '<button type="button" class="nbz-savebar__btn nbz-savebar__btn--save">ذخیره تغییرات</button>' +
            '</div>';
        document.body.appendChild(bar);
        return bar;
    }

    function init() {
        var form = findSettingsForm();
        if (!form) return;

        var initial = serialize(form);
        var bar = buildBar();
        var saving = false;
        var dirty = false;

        function setDirty(next) {
            if (next === dirty) return;
            dirty = next;
            bar.classList.toggle('is-visible', dirty);
            document.body.classList.toggle('nbz-savebar-open', dirty);
        }

        function check() {
            setDirty(serialize(form) !== initial);
        }

        form.addEventListener('input', check);
        form.addEventListener('change', check);

        // Don't warn when the change is an intentional submit.
        form.addEventListener('submit', function () { saving = true; });

        bar.querySelector('.nbz-savebar__btn--save').addEventListener('click', function () {
            saving = true;
            if (form.requestSubmit) { form.requestSubmit(); } else { form.submit(); }
        });

        window.addEventListener('beforeunload', function (e) {
            if (dirty && !saving) {
                e.preventDefault();
                e.returnValue = '';
                return '';
            }
        });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();

/* Nabz admin — shared accordion behavior. */
(function () {
    // Global accordion: any `.nbz-acc__header` toggles its `.nbz-acc` card open/closed.
    // Delegated so it also covers content injected after load.
    document.addEventListener('click', function (e) {
        var h = e.target.closest('.nbz-acc__header');
        if (!h) return;
        if (e.target.closest('.nbz-help-link')) return;
        var card = h.closest('.nbz-acc');
        if (!card) return;
        var open = card.classList.toggle('is-open');
        h.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter' && e.key !== ' ') return;
        var h = e.target.closest && e.target.closest('.nbz-acc__header');
        if (!h) return;
        e.preventDefault();
        var card = h.closest('.nbz-acc');
        if (!card) return;
        var open = card.classList.toggle('is-open');
        h.setAttribute('aria-expanded', open ? 'true' : 'false');
    });

})();

/* Nabz admin — lockable cards: blur+lock a section whose prerequisite toggle
 * (e.g. the "enable SMS login" switch) is currently off, live as it changes.
 * Keep the lock server-enforced as well as visual: controls inside a locked
 * card leave the tab order and cannot be submitted as active settings. */
(function () {
    var master = document.querySelector('input[name="sms_login_enabled"]');
    var cards = document.querySelectorAll('[data-locked-by="sms_login"]');
    if (!master || !cards.length) return;

    var LOCK_OWNER = '__nbzSmsLoginLockOwner';
    var INERT_OWNER = '__nbzSmsLoginInertOwner';

    function setInert(node, inert) {
        if (!node) return;
        if (inert) {
            if (!node.hasAttribute('inert')) node[INERT_OWNER] = true;
            node.setAttribute('inert', '');
            // Keep native inert implementations and older attribute/polyfill
            // implementations in sync without assuming either is available.
            if ('inert' in node) node.inert = true;
        } else if (node[INERT_OWNER]) {
            if ('inert' in node) node.inert = false;
            node.removeAttribute('inert');
            delete node[INERT_OWNER];
        }
    }

    function syncCard(card, locked) {
        card.classList.toggle('is-locked', locked);
        card.setAttribute('aria-disabled', locked ? 'true' : 'false');

        // Leave the lock message itself outside the inert subtree so assistive
        // technology can announce why the controls are unavailable.
        var lock = card.querySelector('.ss-card__lock');
        if (lock) lock.setAttribute('aria-hidden', locked ? 'false' : 'true');

        card.querySelectorAll('.ss-card__header, .ss-card__body').forEach(function (part) {
            setInert(part, locked);
        });

        card.querySelectorAll('input, select, textarea, button').forEach(function (control) {
            // The master switch lives outside these cards, but keep this guard
            // so a future template cannot lock itself accidentally.
            if (control === master) return;
            if (locked) {
                // Preserve controls disabled by another dependency (for example
                // the CTA "all pages" choice); only restore what we own.
                if (!control.disabled) {
                    control[LOCK_OWNER] = true;
                    control.disabled = true;
                }
            } else if (control[LOCK_OWNER]) {
                control.disabled = false;
                delete control[LOCK_OWNER];
            }
        });
    }

    function sync() {
        var locked = !master.checked;
        cards.forEach(function (card) { syncCard(card, locked); });
    }

    master.addEventListener('change', sync);

    // Run after the other settings initialisers (notably the CTA "all pages"
    // switch) have established their own disabled states.  The CTA initializer
    // lives later in this file and also waits for DOMContentLoaded, so queue a
    // task from that event rather than racing its callback.
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { window.setTimeout(sync, 0); });
    } else {
        window.setTimeout(sync, 0);
    }
})();

/* Nabz admin — conditional cards: blur+lock when prerequisite radios are not
 * selected. A card may require a layout and/or a display mode; if any required
 * condition is unmet, it is locked. */
(function () {
    function checked(name) {
        var el = document.querySelector('input[name="' + name + '"]:checked');
        return el ? el.value : '';
    }
    function applyConditionalCards() {
        var cards = document.querySelectorAll('[data-show-when-layout],[data-show-when-display]');
        if (!cards.length) return;
        var curLayout  = checked('sms_login_layout');
        var curDisplay = checked('sms_login_display_mode');
        cards.forEach(function (card) {
            var wantLayout  = card.getAttribute('data-show-when-layout');
            var wantDisplay = card.getAttribute('data-show-when-display');
            var locked = false;
            if (wantLayout  && wantLayout  !== curLayout)  locked = true;
            if (wantDisplay && wantDisplay !== curDisplay) locked = true;
            card.classList.toggle('is-locked', locked);
        });
    }
    function init() {
        document.querySelectorAll('input[name="sms_login_layout"],input[name="sms_login_display_mode"]').forEach(function (r) {
            r.addEventListener('change', applyConditionalCards);
        });
        applyConditionalCards();
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();

/* Nabz admin — keep every switch label in sync with its checked state.
 *
 * Most switch labels are rendered by PHP so the first paint has the right
 * value.  The old implementation only listened to the one switch that had
 * explicit data attributes, which left the rest of the settings page showing
 * stale text after a click.  Use delegation so this covers all current and
 * dynamically-rendered `.ss-switch` controls.  The small fallback also keeps
 * older markup working while templates are migrated to explicit labels. */
(function () {
    var selector = '.ss-switch input[type="checkbox"]';

    function labelsFor(input, label) {
        var on = input.getAttribute('data-switch-label-on');
        var off = input.getAttribute('data-switch-label-off');
        var current = label.textContent;

        if (on && off) return { on: on, off: off };

        /* Infer the common labels used by older settings templates. This is
         * deliberately limited to known pairs so descriptive labels are not
         * rewritten unexpectedly. */
        if (/غیرفعال/.test(current)) {
            on = current.replace(/غیرفعال/g, 'فعال');
            off = current;
        } else if (/فعال/.test(current)) {
            on = current;
            off = current.replace(/فعال/g, 'غیرفعال');
        } else if (/الزامی/.test(current)) {
            on = current;
            off = current.replace(/الزامی/g, 'اختیاری');
        } else if (/اختیاری/.test(current)) {
            on = current.replace(/اختیاری/g, 'الزامی');
            off = current;
        }

        return on && off ? { on: on, off: off } : null;
    }

    function syncLabel(input) {
        if (!input || !input.matches(selector)) return;
        var wrap = input.closest('.ss-switch');
        var label = wrap ? wrap.querySelector('.ss-switch__label') : null;
        if (!label) return;

        var labels = labelsFor(input, label);
        if (!labels) return;
        label.textContent = input.checked ? labels.on : labels.off;
        label.setAttribute('aria-live', 'polite');
    }

    function syncAll() {
        document.querySelectorAll(selector).forEach(syncLabel);
    }

    document.addEventListener('change', function (event) {
        syncLabel(event.target);
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', syncAll);
    } else {
        syncAll();
    }
})();

/* Nabz admin — username source custom dropdown */
(function () {
    var FIELD_LABELS = { first_name: 'نام', last_name: 'نام خانوادگی', email: 'ایمیل', address: 'آدرس', password: 'رمز عبور' };

    function syncOptionalFieldLabel(cb) {
        if (cb.disabled) return;
        var wrap = cb.closest('.ss-switch');
        var label = wrap ? wrap.querySelector('.ss-switch__label') : null;
        if (label) label.textContent = cb.checked ? 'فعال' : 'غیرفعال';
    }

    function fieldActive(f) {
        var cb = document.querySelector('input[name="sms_login_register_fields[]"][value="' + f + '"]');
        return cb && cb.checked;
    }
    function itemLocked(item) {
        var req = item.getAttribute('data-requires-fields');
        if (!req) return false;
        return !req.split(' ').every(fieldActive);
    }

    function makeLockSvg() {
        var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('class', 'ss-cust-sel__item-lock-icon');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('fill', 'none');
        svg.setAttribute('stroke', 'currentColor');
        svg.setAttribute('stroke-width', '2');
        svg.setAttribute('stroke-linecap', 'round');
        svg.setAttribute('stroke-linejoin', 'round');
        svg.setAttribute('aria-hidden', 'true');
        var rect = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
        rect.setAttribute('x', '3'); rect.setAttribute('y', '11');
        rect.setAttribute('width', '18'); rect.setAttribute('height', '11'); rect.setAttribute('rx', '2');
        var path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
        path.setAttribute('d', 'M7 11V7a5 5 0 0 1 10 0v4');
        svg.appendChild(rect); svg.appendChild(path);
        return svg;
    }

    function syncLocked(picker) {
        var panel = document.getElementById('ss-cust-sel-portal') || picker.querySelector('.ss-cust-sel__panel');
        panel.querySelectorAll('.ss-cust-sel__item[data-requires-fields]').forEach(function (item) {
            var locked = itemLocked(item);
            item.classList.toggle('is-locked', locked);
            item.disabled = locked;

            /* sync lock icon in DOM */
            var existingLock = item.querySelector('.ss-cust-sel__item-lock');
            if (locked && !existingLock) {
                var wrap = document.createElement('span');
                wrap.className = 'ss-cust-sel__item-lock';
                wrap.setAttribute('aria-hidden', 'true');
                wrap.appendChild(makeLockSvg());
                item.appendChild(wrap);
            } else if (!locked && existingLock) {
                existingLock.remove();
            }

            /* tooltip text */
            if (locked) {
                var fields = item.getAttribute('data-requires-fields').split(' ');
                var names  = fields.filter(function (f) { return !fieldActive(f); })
                                   .map(function (f) { return '«' + (FIELD_LABELS[f] || f) + '»'; });
                item.setAttribute('data-lock-tip', 'برای استفاده از این گزینه، فیلد ' + names.join(' و ') + ' را فعال کنید.');
            } else {
                item.removeAttribute('data-lock-tip');
            }

            /* reset selected if now locked */
            if (locked) {
                var val   = item.getAttribute('data-value');
                var radio = picker.querySelector('input[name="sms_login_username_source"][value="' + val + '"]');
                if (radio && radio.checked) selectValue(picker, 'phone');
            }
        });
    }

    function selectValue(picker, value) {
        var panel = document.getElementById('ss-cust-sel-portal') || picker.querySelector('.ss-cust-sel__panel');

        var changedRadio = null;
        picker.querySelectorAll('input[name="sms_login_username_source"]').forEach(function (r) {
            r.checked = (r.value === value);
            r.disabled = false;
            if (r.value === value) changedRadio = r;
        });
        if (changedRadio) {
            changedRadio.dispatchEvent(new Event('change', { bubbles: true }));
        }
        panel.querySelectorAll('.ss-cust-sel__item[data-requires-fields]').forEach(function (item) {
            if (itemLocked(item)) {
                var r = picker.querySelector('input[name="sms_login_username_source"][value="' + item.getAttribute('data-value') + '"]');
                if (r) r.disabled = true;
            }
        });
        panel.querySelectorAll('.ss-cust-sel__item').forEach(function (item) {
            var sel = item.getAttribute('data-value') === value;
            item.classList.toggle('is-selected', sel);
            item.setAttribute('aria-selected', sel ? 'true' : 'false');
            var existing = item.querySelector('.ss-cust-sel__check');
            if (existing) existing.remove();
            if (sel && !item.classList.contains('is-locked')) {
                var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                svg.setAttribute('class', 'ss-cust-sel__check');
                svg.setAttribute('viewBox', '0 0 24 24');
                svg.setAttribute('fill', 'none');
                svg.setAttribute('stroke', 'currentColor');
                svg.setAttribute('stroke-width', '2.5');
                svg.setAttribute('stroke-linecap', 'round');
                svg.setAttribute('stroke-linejoin', 'round');
                svg.setAttribute('aria-hidden', 'true');
                var poly = document.createElementNS('http://www.w3.org/2000/svg', 'polyline');
                poly.setAttribute('points', '20 6 9 17 4 12');
                svg.appendChild(poly);
                item.appendChild(svg);
            }
        });
        var selItem = panel.querySelector('.ss-cust-sel__item[data-value="' + value + '"]');
        var triggerVal = picker.querySelector('.ss-cust-sel__trigger .ss-cust-sel__val');
        if (selItem && triggerVal) {
            var strong = selItem.querySelector('strong');
            var hint   = selItem.querySelector('.ss-cust-sel__item-hint');
            if (strong) triggerVal.querySelector('strong').textContent = strong.textContent;
            if (hint)   triggerVal.querySelector('.ss-cust-sel__hint').textContent = hint.textContent;
        }
    }

    function positionPanel(trigger, panel) {
        var r = trigger.getBoundingClientRect();
        panel.style.top   = (r.bottom + 4) + 'px';
        panel.style.right = (document.documentElement.clientWidth - r.right) + 'px';
        panel.style.width = r.width + 'px';
        panel.style.left  = 'auto';
    }

    function closeAll() {
        document.querySelectorAll('.ss-cust-sel.is-open').forEach(function (el) {
            el.classList.remove('is-open');
            var trigger = el.querySelector('.ss-cust-sel__trigger');
            if (trigger) trigger.setAttribute('aria-expanded', 'false');
        });
        var panel = document.getElementById('ss-cust-sel-portal');
        if (panel) panel.hidden = true;
    }

    function init() {
        var picker = document.getElementById('username-src-picker');
        if (!picker) return;

        var trigger = picker.querySelector('.ss-cust-sel__trigger');
        var panel   = picker.querySelector('.ss-cust-sel__panel');

        /* move panel to body to escape overflow:hidden on .ss-card */
        panel.id = 'ss-cust-sel-portal';
        panel.style.position = 'fixed';
        panel.style.zIndex   = '99999';
        document.body.appendChild(panel);

        trigger.addEventListener('click', function (e) {
            e.stopPropagation();
            var opening = !picker.classList.contains('is-open');
            closeAll();
            if (opening) {
                picker.classList.add('is-open');
                panel.hidden = false;
                positionPanel(trigger, panel);
                trigger.setAttribute('aria-expanded', 'true');
            }
        });

        window.addEventListener('scroll', function () {
            if (!panel.hidden) positionPanel(trigger, panel);
        }, { passive: true });
        window.addEventListener('resize', function () {
            if (!panel.hidden) positionPanel(trigger, panel);
        });

        /* tooltip */
        var tip = document.createElement('div');
        tip.id = 'ss-cust-sel-tip';
        tip.setAttribute('role', 'tooltip');
        tip.hidden = true;
        document.body.appendChild(tip);

        panel.querySelectorAll('.ss-cust-sel__item').forEach(function (item) {
            item.addEventListener('click', function () {
                if (item.classList.contains('is-locked')) return;
                selectValue(picker, item.getAttribute('data-value'));
                closeAll();
            });
            item.addEventListener('mouseenter', function () {
                var msg = item.getAttribute('data-lock-tip');
                if (!msg) return;
                tip.textContent = msg;
                tip.hidden = false;
                var r   = item.getBoundingClientRect();
                var th  = tip.offsetHeight;
                tip.style.top   = (r.top + window.scrollY - th - 8) + 'px';
                tip.style.left  = Math.max(4, r.left) + 'px';
                tip.style.right = 'auto';
            });
            item.addEventListener('mouseleave', function () { tip.hidden = true; });
        });

        document.addEventListener('click', function (e) {
            if (!picker.contains(e.target) && !panel.contains(e.target)) closeAll();
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') closeAll();
        });

        document.querySelectorAll('input[name="sms_login_register_fields[]"]').forEach(function (cb) {
            cb.addEventListener('change', function () {
                syncOptionalFieldLabel(cb);
                syncLocked(picker);
            });
            syncOptionalFieldLabel(cb);
        });
        syncLocked(picker);
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();

/* Nabz admin — modal editor for simple registration fields shared with Digits. */
(function () {
    var root = document.querySelector('[data-nbz-custom-fields]');
    if (!root) return;
    var list = root.querySelector('[data-nbz-custom-field-list]');
    var tpl = root.querySelector('[data-nbz-custom-field-template]');
    var add = root.querySelector('[data-nbz-custom-field-add]');
    var saved = root.querySelector('[data-nbz-custom-fields-saved]');
    var modal = root.querySelector('[data-nbz-custom-modal]');
    var modalTitle = root.querySelector('[data-nbz-custom-modal-title]');
    var labelInput = root.querySelector('[data-nbz-custom-modal-label]');
    var keyInput = root.querySelector('[data-nbz-custom-modal-key]');
    var requiredInputs = root.querySelectorAll('[data-nbz-custom-modal-required]');
    var optionInput = root.querySelector('[data-nbz-custom-option-input]');
    var optionAdd = root.querySelector('[data-nbz-custom-option-add]');
    var optionList = root.querySelector('[data-nbz-custom-options-list]');
    var optionEmpty = root.querySelector('[data-nbz-custom-options-empty]');
    var modalError = root.querySelector('[data-nbz-custom-modal-error]');
    var modalSave = root.querySelector('[data-nbz-custom-modal-save]');
    var metaRefresh = root.querySelector('[data-nbz-custom-meta-refresh]');
    var metaStatus = root.querySelector('[data-nbz-custom-meta-status]');
    var metaList = root.querySelector('[data-nbz-custom-meta-list]');
    var metaActions = root.querySelector('[data-nbz-custom-meta-actions]');
    var metaSelected = root.querySelector('[data-nbz-custom-meta-selected]');
    var metaImport = root.querySelector('button[data-nbz-custom-meta-import]');
    var metaUrl = window.NabzAdmin && window.NabzAdmin.customMetaUrl ? window.NabzAdmin.customMetaUrl : '';
    var nextIndex = Date.now();
    var editingRow = null;
    var editingOption = -1;
    var options = [];
    var lastTrigger = null;
    var metaValues = [];
    var loadedMetaKey = '';
    var metaLookupTimer = null;
    var metaRequestId = 0;

    if (!list || !tpl || !add || !modal) return;

    var editSvg = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.12 2.12 0 0 1 3 3L12 15l-4 1 1-4z"/></svg>';
    var trashSvg = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14H6L5 6"/><path d="M9 6V4h6v2"/><line x1="10" y1="10" x2="10" y2="16"/><line x1="14" y1="10" x2="14" y2="16"/></svg>';

    function uniqueOptions(values) {
        var seen = Object.create(null);
        return values.map(function (value) { return String(value || '').trim(); }).filter(function (value) {
            if (!value || seen[value]) return false;
            seen[value] = true;
            return true;
        }).slice(0, 30);
    }

    function valuesFromRow(row) {
        var label = row.querySelector('[data-nbz-custom-value="label"]');
        var key = row.querySelector('[data-nbz-custom-value="key"]');
        var required = row.querySelector('[data-nbz-custom-value="required"]');
        var optionValues = row.querySelector('[data-nbz-custom-value="options"]');
        return {
            label: label ? label.value : '',
            key: key ? key.value : '',
            required: !!required && required.value === '1',
            options: uniqueOptions(optionValues ? optionValues.value.split(/\r?\n/) : [])
        };
    }

    function showError(message) {
        if (!modalError) return;
        modalError.textContent = message || '';
        modalError.hidden = !message;
    }

    function setMetaStatus(message, state) {
        if (!metaStatus) return;
        metaStatus.textContent = message || '';
        metaStatus.classList.toggle('is-loading', state === 'loading');
        metaStatus.classList.toggle('is-error', state === 'error');
        metaStatus.classList.toggle('is-success', state === 'success');
    }

    function normalizeMetaKey(value) {
        return String(value || '').trim();
    }

    function isValidMetaKeyShape(key) {
        return /^[A-Za-z0-9_\u0600-\u06FF][A-Za-z0-9_. \-\u0600-\u06FF]{0,63}$/.test(key);
    }

    function resetMetaDiscovery() {
        window.clearTimeout(metaLookupTimer);
        metaRequestId++;
        metaValues = [];
        loadedMetaKey = '';
        if (metaList) {
            metaList.innerHTML = '';
            metaList.hidden = true;
        }
        if (metaActions) metaActions.hidden = true;
        if (metaRefresh) metaRefresh.disabled = true;
        setMetaStatus('ابتدا Meta Key را وارد کنید تا مقادیر ذخیره‌شده نمایش داده شوند.', '');
    }

    function selectedMetaValues() {
        if (!metaList) return [];
        return Array.prototype.map.call(
            metaList.querySelectorAll('input[type="checkbox"]:checked:not(:disabled)'),
            function (input) { return metaValues[parseInt(input.getAttribute('data-meta-index') || '-1', 10)]; }
        ).filter(function (item) { return item && item.value; });
    }

    function syncMetaImportActions() {
        if (!metaImport || !metaSelected) return;
        var selected = selectedMetaValues().length;
        var remaining = Math.max(0, 30 - options.length);
        if (selected) {
            metaSelected.textContent = selected.toLocaleString('fa-IR') + ' مورد انتخاب شده است.';
        } else if (!remaining) {
            metaSelected.textContent = 'حداکثر ۳۰ گزینه به این فیلد اضافه شده است.';
        } else {
            metaSelected.textContent = 'موردی انتخاب نشده است.';
        }
        metaImport.disabled = !selected || !remaining;
    }

    function renderMetaValues() {
        if (!metaList || !metaActions) return;
        metaList.innerHTML = '';
        if (!metaValues.length) {
            metaList.hidden = true;
            metaActions.hidden = true;
            return;
        }

        metaValues.forEach(function (item, index) {
            var value = String(item.value || '').trim();
            if (!value) return;
            var imported = optionExists(value, -1);
            var label = document.createElement('label');
            label.className = 'nbz-custom-meta-value' + (imported ? ' is-imported' : '');

            var checkbox = document.createElement('input');
            checkbox.type = 'checkbox';
            checkbox.checked = imported;
            checkbox.disabled = imported;
            checkbox.setAttribute('data-meta-index', String(index));
            checkbox.addEventListener('change', syncMetaImportActions);

            var copy = document.createElement('span');
            var title = document.createElement('strong');
            title.textContent = value;
            var count = document.createElement('small');
            count.textContent = imported
                ? 'قبلاً به گزینه‌ها اضافه شده'
                : (parseInt(item.count || '0', 10) || 0).toLocaleString('fa-IR') + ' کاربر';
            copy.appendChild(title);
            copy.appendChild(count);
            label.appendChild(checkbox);
            label.appendChild(copy);
            metaList.appendChild(label);
        });

        metaList.hidden = false;
        metaActions.hidden = false;
        syncMetaImportActions();
    }

    function requestMetaValues(key, requestId) {
        if (!metaUrl || !window.fetch) {
            setMetaStatus('جست‌وجوی مقادیر Meta در این مرورگر در دسترس نیست.', 'error');
            if (metaRefresh) metaRefresh.disabled = false;
            return;
        }

        var body = new URLSearchParams();
        body.set('meta_key', key);
        window.fetch(metaUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString()
        }).then(function (response) {
            return response.json().catch(function () { return null; }).then(function (payload) {
                if (!response.ok || !payload || !payload.success) {
                    var message = payload && payload.data && payload.data.message
                        ? payload.data.message
                        : 'خواندن مقادیر این Meta Key ناموفق بود.';
                    throw new Error(message);
                }
                return payload.data || {};
            });
        }).then(function (data) {
            if (requestId !== metaRequestId || modal.hidden || normalizeMetaKey(keyInput.value) !== key) return;
            metaValues = Array.isArray(data.values) ? data.values : [];
            loadedMetaKey = key;
            renderMetaValues();
            if (metaValues.length) {
                setMetaStatus(metaValues.length.toLocaleString('fa-IR') + ' مقدار یکتا پیدا شد؛ موارد دلخواه را انتخاب کنید.', 'success');
            } else {
                setMetaStatus('برای این Meta Key مقدار متنی قابل ایمپورتی پیدا نشد.', '');
            }
        }).catch(function (error) {
            if (requestId !== metaRequestId || modal.hidden) return;
            metaValues = [];
            loadedMetaKey = '';
            renderMetaValues();
            setMetaStatus(error && error.message ? error.message : 'خواندن مقادیر این Meta Key ناموفق بود.', 'error');
        }).then(function () {
            if (requestId === metaRequestId && metaRefresh) metaRefresh.disabled = false;
        });
    }

    function scheduleMetaDiscovery(immediate, force) {
        window.clearTimeout(metaLookupTimer);
        var key = normalizeMetaKey(keyInput.value);
        if (!isValidMetaKeyShape(key)) {
            resetMetaDiscovery();
            if (key) setMetaStatus('برای جست‌وجو یک Meta Key معتبر وارد کنید.', 'error');
            return;
        }
        if (!force && loadedMetaKey === key) {
            if (metaRefresh) metaRefresh.disabled = false;
            return;
        }

        metaRequestId++;
        var requestId = metaRequestId;
        metaValues = [];
        loadedMetaKey = '';
        renderMetaValues();
        setMetaStatus('در حال جست‌وجوی مقادیر ذخیره‌شده…', 'loading');
        if (metaRefresh) metaRefresh.disabled = true;
        metaLookupTimer = window.setTimeout(function () {
            requestMetaValues(key, requestId);
        }, immediate ? 0 : 550);
    }

    function importSelectedMetaValues() {
        var selected = selectedMetaValues();
        var remaining = Math.max(0, 30 - options.length);
        if (!selected.length || !remaining) {
            syncMetaImportActions();
            return;
        }

        var imported = selected.slice(0, remaining);
        options = uniqueOptions(options.concat(imported.map(function (item) { return item.value; })));
        editingOption = -1;
        optionInput.value = '';
        optionAdd.textContent = 'افزودن';
        renderOptions();
        if (selected.length > imported.length) {
            showError('فقط ' + imported.length.toLocaleString('fa-IR') + ' مورد ایمپورت شد؛ هر فیلد حداکثر ۳۰ گزینه دارد.');
        } else {
            showError('');
        }
    }

    function optionExists(value, exceptIndex) {
        return options.some(function (item, index) {
            return index !== exceptIndex && item === value;
        });
    }

    function startOptionEdit(index) {
        editingOption = index;
        optionInput.value = options[index] || '';
        optionAdd.textContent = 'ثبت ویرایش';
        optionInput.focus();
        optionInput.select();
        renderOptions();
    }

    function removeOption(index) {
        options.splice(index, 1);
        if (editingOption === index) {
            editingOption = -1;
            optionInput.value = '';
            optionAdd.textContent = 'افزودن';
        } else if (editingOption > index) {
            editingOption--;
        }
        showError('');
        renderOptions();
        var neighbor = optionList.children[Math.min(index, options.length - 1)];
        var focus = neighbor ? neighbor.querySelector('button') : optionInput;
        focus.focus();
    }

    function renderOptions() {
        optionList.innerHTML = '';
        options.forEach(function (value, index) {
            var item = document.createElement('div');
            item.className = 'nbz-custom-option-item' + (editingOption === index ? ' is-editing' : '');

            var text = document.createElement('span');
            text.textContent = value;

            var actions = document.createElement('div');
            actions.className = 'nbz-custom-option-item__actions';

            var edit = document.createElement('button');
            edit.type = 'button';
            edit.className = 'nbz-custom-option-action';
            edit.setAttribute('aria-label', 'ویرایش گزینه ' + value);
            edit.title = 'ویرایش';
            edit.innerHTML = editSvg;
            edit.addEventListener('click', function () { startOptionEdit(index); });

            var remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'nbz-custom-option-action nbz-custom-option-action--danger';
            remove.setAttribute('aria-label', 'حذف گزینه ' + value);
            remove.setAttribute('data-nbz-confirm', 'گزینهٔ «' + value + '» از این فیلد حذف شود؟');
            remove.setAttribute('data-nbz-confirm-title', 'حذف گزینه');
            remove.setAttribute('data-nbz-confirm-button', 'حذف گزینه');
            remove.setAttribute('data-nbz-confirm-danger', 'true');
            remove.title = 'حذف';
            remove.innerHTML = trashSvg;
            remove.addEventListener('click', function () { removeOption(index); });

            actions.appendChild(edit);
            actions.appendChild(remove);
            item.appendChild(text);
            item.appendChild(actions);
            optionList.appendChild(item);
        });
        if (optionEmpty) optionEmpty.hidden = options.length > 0;
        if (metaValues.length) renderMetaValues();
    }

    function commitOption() {
        var value = optionInput.value.trim();
        if (!value) {
            showError('ابتدا متن گزینه را وارد کنید.');
            optionInput.focus();
            return;
        }
        if (optionExists(value, editingOption)) {
            showError('این گزینه قبلاً ثبت شده است.');
            optionInput.focus();
            return;
        }
        if (editingOption < 0 && options.length >= 30) {
            showError('برای هر فیلد حداکثر ۳۰ گزینه می‌توانید بسازید.');
            return;
        }
        if (editingOption >= 0) options[editingOption] = value;
        else options.push(value);
        editingOption = -1;
        optionInput.value = '';
        optionAdd.textContent = 'افزودن';
        showError('');
        renderOptions();
        optionInput.focus();
    }

    function openModal(row, trigger) {
        editingRow = row || null;
        lastTrigger = trigger || add;
        editingOption = -1;
        resetMetaDiscovery();
        var values = row ? valuesFromRow(row) : { label: '', key: '', required: false, options: [] };
        options = values.options.slice();
        labelInput.value = values.label;
        keyInput.value = values.key;
        Array.prototype.forEach.call(requiredInputs, function (input) {
            input.checked = input.value === (values.required ? '1' : '0');
        });
        optionInput.value = '';
        optionAdd.textContent = 'افزودن';
        modalTitle.textContent = row ? 'ویرایش فیلد سفارشی' : 'ساخت فیلد سفارشی';
        modalSave.disabled = false;
        modalSave.textContent = row ? 'ذخیره تغییرات' : 'ذخیره فیلد';
        showError('');
        renderOptions();
        modal.hidden = false;
        document.body.classList.add('nbz-custom-modal-open');
        if (keyInput.value) scheduleMetaDiscovery(true, false);
        window.setTimeout(function () { labelInput.focus(); }, 40);
    }

    function closeModal() {
        modal.hidden = true;
        document.body.classList.remove('nbz-custom-modal-open');
        resetMetaDiscovery();
        editingRow = null;
        editingOption = -1;
        options = [];
        if (lastTrigger) lastTrigger.focus();
    }

    function updateRow(row, values) {
        row.querySelector('[data-nbz-custom-value="label"]').value = values.label;
        row.querySelector('[data-nbz-custom-value="key"]').value = values.key;
        row.querySelector('[data-nbz-custom-value="required"]').value = values.required ? '1' : '0';
        row.querySelector('[data-nbz-custom-value="options"]').value = values.options.join('\n');
        row.querySelector('[data-nbz-custom-summary-label]').textContent = values.label;
        row.querySelector('[data-nbz-custom-summary-key]').textContent = values.key;
        row.querySelector('[data-nbz-custom-summary-count]').textContent = values.options.length.toLocaleString('fa-IR');
        var requiredSummary = row.querySelector('[data-nbz-custom-summary-required]');
        if (requiredSummary) {
            requiredSummary.textContent = values.required ? 'اجباری' : 'اختیاری';
            requiredSummary.classList.toggle('is-required', values.required);
        }
    }

    function createRow() {
        var host = document.createElement('div');
        host.innerHTML = tpl.innerHTML.replace(/__INDEX__/g, String(nextIndex++));
        var row = host.firstElementChild;
        if (!row) return null;
        list.appendChild(row);
        bind(row);
        return row;
    }

    function saveField() {
        var label = labelInput.value.trim();
        var key = normalizeMetaKey(keyInput.value);
        var requiredInput = root.querySelector('[data-nbz-custom-modal-required]:checked');
        var required = !!requiredInput && requiredInput.value === '1';
        var settingsForm = root.closest('form');
        if (!label) {
            showError('عنوان فیلد را وارد کنید.');
            labelInput.focus();
            return;
        }
        if (!isValidMetaKeyShape(key)) {
            showError('کلید ذخیره‌سازی باید حداکثر ۶۴ نویسه و شامل حروف، عدد، فاصله، نقطه، خط تیره یا زیرخط باشد.');
            keyInput.focus();
            return;
        }
        if (!options.length) {
            showError('حداقل یک گزینه برای این فیلد ثبت کنید.');
            optionInput.focus();
            return;
        }
        var duplicate = Array.prototype.some.call(list.querySelectorAll('[data-nbz-custom-field-row]'), function (row) {
            if (row === editingRow) return false;
            var input = row.querySelector('[data-nbz-custom-value="key"]');
            return input && input.value === key;
        });
        if (duplicate) {
            showError('فیلدی با این کلید قبلاً ساخته شده است.');
            keyInput.focus();
            return;
        }
        if (!settingsForm) {
            showError('فرم تنظیمات پیدا نشد؛ صفحه را تازه‌سازی و دوباره تلاش کنید.');
            return;
        }
        var row = editingRow || createRow();
        if (!row) return;
        updateRow(row, { label: label, key: key, required: required, options: options });
        // The modal is part of the main login-settings form. Persist immediately
        // so «ذخیره تغییرات» does not merely update the hidden row in the DOM.
        list.dispatchEvent(new Event('change', { bubbles: true }));
        modalSave.disabled = true;
        modalSave.textContent = 'در حال ذخیره…';
        closeModal();
        sync();
        if (settingsForm.requestSubmit) settingsForm.requestSubmit();
        else settingsForm.submit();
    }

    function sync() {
        var count = list.querySelectorAll('[data-nbz-custom-field-row]').length;
        if (saved) saved.hidden = count === 0;
        if (add) add.disabled = count >= 10;
    }
    function bind(row) {
        var remove = row.querySelector('[data-nbz-custom-field-remove]');
        var edit = row.querySelector('[data-nbz-custom-field-edit]');
        if (edit) edit.addEventListener('click', function () { openModal(row, edit); });
        if (remove) remove.addEventListener('click', function () {
            var rows = Array.from(list.querySelectorAll('[data-nbz-custom-field-row]'));
            var index = rows.indexOf(row);
            var neighbor = rows[index + 1] || rows[index - 1];
            row.remove();
            sync();
            var focus = neighbor ? neighbor.querySelector('[data-nbz-custom-field-edit]') : add;
            focus.focus();
        });
    }
    list.querySelectorAll('[data-nbz-custom-field-row]').forEach(bind);
    add.addEventListener('click', function () {
        if (list.querySelectorAll('[data-nbz-custom-field-row]').length >= 10) return;
        openModal(null, add);
    });
    optionAdd.addEventListener('click', commitOption);
    optionInput.addEventListener('keydown', function (event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            commitOption();
        }
    });
    keyInput.addEventListener('input', function () { scheduleMetaDiscovery(false, false); });
    keyInput.addEventListener('blur', function () { scheduleMetaDiscovery(true, false); });
    if (metaRefresh) metaRefresh.addEventListener('click', function () { scheduleMetaDiscovery(true, true); });
    if (metaImport) metaImport.addEventListener('click', importSelectedMetaValues);
    modalSave.addEventListener('click', saveField);
    root.querySelectorAll('[data-nbz-custom-modal-close]').forEach(function (button) {
        button.addEventListener('click', closeModal);
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !modal.hidden) closeModal();
    });
    sync();
})();

/* Nabz admin — اسلاگ صفحه ورود فقط در حالت «صفحه اختصاصی» نمایش داده می‌شود */
(function () {
    var rows = document.querySelectorAll('.nbz-slug-row');
    if (!rows.length) return;
    function sync() {
        var d = document.querySelector('input[name="sms_login_display_mode"]:checked');
        var isPage = !!d && d.value === 'page';
        rows.forEach(function (r) { r.style.display = isPage ? '' : 'none'; });
    }
    document.querySelectorAll('input[name="sms_login_display_mode"]').forEach(function (r) {
        r.addEventListener('change', sync);
    });
    sync();
})();

/* Nabz admin — انتخاب «همه صفحات» بقیه گزینه‌های صفحات نمایش CTA را غیرفعال می‌کند */
(function () {
    var all = document.querySelector('input[data-cta-all]');
    var singles = document.querySelectorAll('input[data-cta-single]');
    if (!all || !singles.length) return;
    var master = document.querySelector('input[name="sms_login_enabled"]');
    function sync() {
        var masterLocked = master && !master.checked;
        singles.forEach(function (cb) {
            // Keep the page-level dependency authoritative.  Without this
            // guard, toggling "همه صفحات" (or the SMS master) can re-enable a
            // control that the lockable-card overlay intentionally disabled.
            cb.disabled = !!masterLocked || all.checked;
            var item = cb.closest('.ss-msg-item');
            if (item) { item.style.opacity = all.checked ? '.45' : ''; item.style.pointerEvents = all.checked ? 'none' : ''; }
        });
    }
    all.addEventListener('change', sync);
    if (master) master.addEventListener('change', sync);
    sync();
})();

/* Nabz admin — بخش‌های قفل‌شونده‌ی درون‌کارتی: هر عنصری با ویژگی
 * data-lock-when-off="<field>" وقتی آن چک‌باکس خاموش است blur/قفل می‌شود. */
(function () {
    var nodes = document.querySelectorAll('[data-lock-when-off]');
    if (!nodes.length) return;
    nodes.forEach(function (node) {
        var name  = node.getAttribute('data-lock-when-off');
        var input = document.querySelector('input[name="' + name + '"]');
        if (!input) return;
        function sync() { node.classList.toggle('is-locked', !input.checked); }
        input.addEventListener('change', sync);
        sync();
    });
})();

/* Nabz admin — سوآچ‌های رنگ، مقدار input رنگ هدف را تنظیم می‌کنند */
(function () {
    document.querySelectorAll('.nbz-swatch').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var color = btn.getAttribute('data-color');
            var target = btn.getAttribute('data-color-for');
            var input = document.querySelector('input[name="' + target + '"]');
            if (input && color) {
                input.value = color;
                input.dispatchEvent(new Event('input', { bubbles: true }));
                input.dispatchEvent(new Event('change', { bubbles: true }));
            }
        });
    });
})();

/* Nabz admin — انتخاب تصویر از Media Library برای برندینگ فرم ورود. */
(function () {
    var fields = Array.prototype.slice.call(document.querySelectorAll('[data-nbz-media-field]'));
    if (!fields.length) return;

    function filename(url, fallback) {
        if (!url) return fallback;
        try {
            var path = new URL(url, window.location.href).pathname;
            return decodeURIComponent(path.substring(path.lastIndexOf('/') + 1)) || fallback;
        } catch (error) {
            return fallback;
        }
    }

    function update(field, attachment) {
        var urlInput = field.querySelector('[data-nbz-media-url]');
        var idInput = field.querySelector('[data-nbz-media-id]');
        var image = field.querySelector('[data-nbz-media-image]');
        var name = field.querySelector('[data-nbz-media-name]');
        var remove = field.querySelector('[data-nbz-media-remove]');
        var url = attachment && attachment.url ? String(attachment.url) : '';
        var id = attachment && attachment.id ? String(attachment.id) : '';
        var defaultUrl = field.getAttribute('data-nbz-media-default-url') || '';
        var previewUrl = url || defaultUrl;

        urlInput.value = url;
        idInput.value = id;
        // Always preview the original attachment. WordPress thumbnails and some
        // custom intermediate sizes may be hard-cropped and hide part of the image.
        if (previewUrl) image.src = previewUrl;
        else image.removeAttribute('src');
        name.textContent = url ? (attachment.filename || filename(url, 'تصویر انتخاب‌شده')) :
            (defaultUrl ? field.getAttribute('data-nbz-media-default-label') : 'انتخاب از رسانه‌های وردپرس');
        remove.disabled = !url;
        field.classList.toggle('has-image', Boolean(previewUrl));

        urlInput.dispatchEvent(new Event('input', { bubbles: true }));
        urlInput.dispatchEvent(new Event('change', { bubbles: true }));
    }

    fields.forEach(function (field) {
        var select = field.querySelector('[data-nbz-media-select]');
        var remove = field.querySelector('[data-nbz-media-remove]');
        var frame = null;

        select.addEventListener('click', function () {
            if (!window.wp || !wp.media) return;

            if (!frame) {
                frame = wp.media({
                    title: field.getAttribute('data-media-title') || 'انتخاب تصویر',
                    button: { text: field.getAttribute('data-media-button') || 'انتخاب تصویر' },
                    library: { type: 'image' },
                    multiple: false
                });
                frame.on('select', function () {
                    var selected = frame.state().get('selection').first();
                    if (selected) update(field, selected.toJSON());
                });
            }

            // Some WordPress versions do not expose the frame state until the
            // modal is open. Reading selection here would abort the click before
            // the Media Library appears, so let WordPress initialize it first.
            frame.open();
        });

        remove.addEventListener('click', function () {
            update(field, null);
            select.focus();
        });
    });
})();

/* Nabz admin — راهنمای ظرفیت کیف پول: تولتیپ کوتاه و مدال توضیح کامل. */
(function () {
    var modal = document.getElementById('nbz-sms-capacity-help');
    var openers = Array.prototype.slice.call(document.querySelectorAll('[data-nbz-capacity-help]'));
    if (!modal || !openers.length) return;

    var dialog = modal.querySelector('[data-nbz-capacity-dialog]');
    var closers = Array.prototype.slice.call(modal.querySelectorAll('[data-nbz-capacity-close]'));
    var lastFocus = null;

    var tooltip = document.createElement('div');
    tooltip.className = 'nbz-capacity-tooltip';
    tooltip.id = 'nbz-capacity-tooltip';
    tooltip.setAttribute('role', 'tooltip');
    tooltip.hidden = true;
    document.body.appendChild(tooltip);

    function hideTooltip() {
        tooltip.hidden = true;
    }

    function showTooltip(button) {
        var text = button.getAttribute('data-tooltip');
        if (!text || !modal.hidden) return;
        tooltip.textContent = text;
        tooltip.hidden = false;
        var rect = button.getBoundingClientRect();
        var top = rect.top - tooltip.offsetHeight - 8;
        if (top < 6) top = rect.bottom + 8;
        tooltip.style.left = (rect.left + rect.width / 2) + 'px';
        tooltip.style.top = top + 'px';
    }

    function openModal(button) {
        hideTooltip();
        lastFocus = button;
        modal.hidden = false;
        document.body.classList.add('nbz-capacity-modal-open');
        openers.forEach(function (item) {
            item.setAttribute('aria-expanded', item === button ? 'true' : 'false');
        });
        if (dialog) dialog.focus();
    }

    function closeModal() {
        if (modal.hidden) return;
        modal.hidden = true;
        document.body.classList.remove('nbz-capacity-modal-open');
        openers.forEach(function (item) { item.setAttribute('aria-expanded', 'false'); });
        if (lastFocus && document.contains(lastFocus)) lastFocus.focus();
    }

    openers.forEach(function (button) {
        button.setAttribute('aria-describedby', tooltip.id);
        button.addEventListener('mouseenter', function () { showTooltip(button); });
        button.addEventListener('mouseleave', hideTooltip);
        button.addEventListener('focus', function () { showTooltip(button); });
        button.addEventListener('blur', hideTooltip);
        button.addEventListener('click', function () { openModal(button); });
    });

    closers.forEach(function (button) {
        button.addEventListener('click', closeModal);
    });

    document.addEventListener('keydown', function (event) {
        if (modal.hidden) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            closeModal();
            return;
        }
        if (event.key !== 'Tab' || !dialog) return;
        var focusable = Array.prototype.slice.call(
            dialog.querySelectorAll('button:not([disabled]), a[href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])')
        ).filter(function (item) { return item.offsetParent !== null; });
        if (!focusable.length) {
            event.preventDefault();
            dialog.focus();
            return;
        }
        var first = focusable[0];
        var last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    });

    window.addEventListener('scroll', hideTooltip, { passive: true });
    window.addEventListener('resize', hideTooltip);
})();

/* Nabz admin — تولتیپ‌های توضیحی عمومی. */
(function () {
    var triggers = Array.prototype.slice.call(document.querySelectorAll('[data-nbz-tooltip]'));
    if (!triggers.length) return;

    var tooltip = document.createElement('div');
    tooltip.className = 'nbz-capacity-tooltip nbz-inline-tooltip';
    tooltip.id = 'nbz-inline-tooltip';
    tooltip.setAttribute('role', 'tooltip');
    tooltip.hidden = true;
    document.body.appendChild(tooltip);

    function hideTooltip() {
        tooltip.hidden = true;
    }

    function showTooltip(button) {
        var text = button.getAttribute('data-tooltip');
        if (!text) return;

        tooltip.textContent = text;
        tooltip.hidden = false;

        var rect = button.getBoundingClientRect();
        var halfWidth = tooltip.offsetWidth / 2;
        var left = rect.left + rect.width / 2;
        left = Math.max(halfWidth + 8, Math.min(window.innerWidth - halfWidth - 8, left));

        var top = rect.top - tooltip.offsetHeight - 9;
        if (top < 8) top = rect.bottom + 9;

        tooltip.style.left = left + 'px';
        tooltip.style.top = top + 'px';
    }

    triggers.forEach(function (button) {
        button.setAttribute('aria-describedby', tooltip.id);
        button.addEventListener('mouseenter', function () { showTooltip(button); });
        button.addEventListener('mouseleave', hideTooltip);
        button.addEventListener('focus', function () { showTooltip(button); });
        button.addEventListener('blur', hideTooltip);
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') hideTooltip();
    });
    window.addEventListener('scroll', hideTooltip, { passive: true });
    window.addEventListener('resize', hideTooltip);
})();
