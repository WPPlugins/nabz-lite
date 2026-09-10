/* Nabz admin — «نبضک», a draggable reporting companion backed by real store data. */
(function () {
    'use strict';

    if (!window.NabzPet || !NabzPet.payload || !document.body) return;

    var storagePrefix = 'nabz_pet_' + String(NabzPet.userId || 'admin') + '_';
    var payload = NabzPet.payload;
    var activeFilter = 'today';
    var refreshing = false;

    var mascotSvg = '' +
        '<svg class="nbz-pet__svg" viewBox="0 0 124 124" aria-hidden="true" focusable="false">' +
            '<ellipse class="nbz-pet__shadow" cx="62" cy="111" rx="37" ry="7"/>' +
            '<g class="nbz-pet__tail"><path d="M101 76c17 2 19-17 9-22-8-4-13 4-9 10 3 4 8 1 7-3"/></g>' +
            '<g class="nbz-pet__ear nbz-pet__ear--left"><path d="M36 31 25 9c-2-5 3-9 7-5l17 17"/><path class="nbz-pet__ear-inner" d="m34 22-5-11 12 12"/></g>' +
            '<g class="nbz-pet__ear nbz-pet__ear--right"><path d="m76 21 17-17c4-4 9 0 7 5L89 32"/><path class="nbz-pet__ear-inner" d="m84 23 12-12-5 12"/></g>' +
            '<path class="nbz-pet__body" d="M29 38c7-15 20-21 33-21s27 6 34 21c8 5 13 17 13 31 0 24-18 41-47 41S15 93 15 69c0-14 5-26 14-31Z"/>' +
            '<path class="nbz-pet__belly" d="M34 72c0-9 7-15 16-15h24c9 0 16 6 16 15v12c0 10-8 18-18 18H52c-10 0-18-8-18-18Z"/>' +
            '<g class="nbz-pet__face">' +
                '<g class="nbz-pet__eye"><ellipse cx="44" cy="48" rx="5" ry="7"/><circle cx="46" cy="45" r="1.5"/></g>' +
                '<g class="nbz-pet__eye"><ellipse cx="80" cy="48" rx="5" ry="7"/><circle cx="82" cy="45" r="1.5"/></g>' +
                '<ellipse class="nbz-pet__cheek" cx="31" cy="61" rx="6" ry="3"/><ellipse class="nbz-pet__cheek" cx="93" cy="61" rx="6" ry="3"/>' +
                '<path class="nbz-pet__mouth" d="M57 59c2 4 8 4 10 0"/>' +
            '</g>' +
            '<rect class="nbz-pet__screen" x="41" y="70" width="42" height="22" rx="9"/>' +
            '<path class="nbz-pet__pulse" d="M46 81h7l3-6 6 13 5-10 3 3h8"/>' +
            '<path class="nbz-pet__foot" d="M30 101c-7 4-6 11 3 11h13"/><path class="nbz-pet__foot" d="M94 101c7 4 6 11-3 11H78"/>' +
            '<g class="nbz-pet__sparkles"><path d="m106 25 2 5 5 2-5 2-2 5-2-5-5-2 5-2Z"/><path d="m15 35 1 3 3 1-3 1-1 3-1-3-3-1 3-1Z"/></g>' +
        '</svg>';

    var root = document.createElement('div');
    root.className = 'nbz-pet nbz-pet--' + String(payload.mood || 'calm');
    root.setAttribute('dir', 'rtl');
    root.innerHTML = '' +
        '<div class="nbz-pet__bubble" role="status" aria-live="polite">' +
            '<button type="button" class="nbz-pet__bubble-close" aria-label="بستن پیام نبضک">×</button>' +
            '<strong>نبضک می‌گه:</strong>' +
            '<p></p>' +
            '<span>برای دیدن همه گزارش‌ها روی من بزن</span>' +
        '</div>' +
        '<button type="button" class="nbz-pet__trigger" aria-label="باز کردن گزارش‌های نبضک" aria-haspopup="dialog" aria-expanded="false">' +
            '<span class="nbz-pet__badge" aria-label="گزارش تازه" hidden>۰</span>' +
            '<span class="nbz-pet__mascot">' + mascotSvg + '</span>' +
            '<span class="nbz-pet__name">نبضک</span>' +
        '</button>';

    var shell = document.createElement('div');
    shell.className = 'nbz-pet-panel';
    shell.hidden = true;
    shell.setAttribute('dir', 'rtl');
    shell.innerHTML = '' +
        '<div class="nbz-pet-panel__backdrop" data-nbz-pet-close></div>' +
        '<section class="nbz-pet-panel__drawer" role="dialog" aria-modal="true" aria-labelledby="nbz-pet-title" tabindex="-1">' +
            '<header class="nbz-pet-panel__header">' +
                '<div class="nbz-pet-panel__mini">' + mascotSvg + '</div>' +
                '<div><span class="nbz-pet-panel__eyebrow">دستیار گزارش‌گر نبض</span><h2 id="nbz-pet-title">گزارش‌های نبضک</h2><p data-nbz-pet-greeting></p></div>' +
                '<button type="button" class="nbz-pet-panel__close" data-nbz-pet-close aria-label="بستن گزارش‌ها">×</button>' +
            '</header>' +
            '<div class="nbz-pet-panel__body">' +
                '<div class="nbz-pet-panel__summary-head"><div><strong>خلاصه امروز</strong><span data-nbz-pet-date></span></div><button type="button" class="nbz-pet-panel__refresh" data-nbz-pet-refresh aria-label="به‌روزرسانی گزارش‌های نبضک"><svg class="nbz-pet-panel__refresh-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M21 12a9 9 0 0 0-15.3-6.3L3 8"/><path d="M3 3v5h5"/><path d="M3 12a9 9 0 0 0 15.3 6.3L21 16"/><path d="M16 16h5v5"/></svg><span>به‌روزرسانی</span></button></div>' +
                '<div class="nbz-pet-summary" data-nbz-pet-summary></div>' +
                '<div class="nbz-pet-tabs" role="tablist" aria-label="بازه گزارش‌ها">' +
                    '<button type="button" role="tab" data-filter="today" aria-selected="true">امروز</button>' +
                    '<button type="button" role="tab" data-filter="all" aria-selected="false">۷ روز اخیر</button>' +
                '</div>' +
                '<div class="nbz-pet-reports" data-nbz-pet-reports></div>' +
            '</div>' +
            '<footer class="nbz-pet-panel__footer"><span>گزارش‌ها از داده‌های واقعی ووکامرس و نبض ساخته می‌شوند.</span><a data-nbz-pet-all-link href="#">گزارش فنی پیامک‌ها</a></footer>' +
        '</section>';

    document.body.appendChild(root);
    document.body.appendChild(shell);

    var trigger = root.querySelector('.nbz-pet__trigger');
    var bubble = root.querySelector('.nbz-pet__bubble');
    var bubbleText = bubble.querySelector('p');
    var badge = root.querySelector('.nbz-pet__badge');
    var drawer = shell.querySelector('.nbz-pet-panel__drawer');
    var reportsNode = shell.querySelector('[data-nbz-pet-reports]');
    var summaryNode = shell.querySelector('[data-nbz-pet-summary]');
    var refreshButton = shell.querySelector('[data-nbz-pet-refresh]');
    var lastFocused = null;
    var bubbleTimer = null;

    function fa(value) {
        return String(value == null ? '' : value).replace(/[0-9]/g, function (digit) {
            return '۰۱۲۳۴۵۶۷۸۹'[Number(digit)];
        });
    }

    function safeText(value) {
        return String(value == null ? '' : value);
    }

    function icon(kind) {
        var paths = {
            sale: '<path d="M4 19V9m6 10V5m6 14v-7m4 7H2"/><path d="m3 7 5-4 5 3 7-5"/>',
            order: '<path d="M6 2h12l2 5-2 15H6L4 7Z"/><path d="M4 7h16M9 11v6m6-6v6"/>',
            cart: '<circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M2 3h3l2.4 11h10.7l2-7H6"/>',
            win: '<path d="M8 21h8m-4-4v4M7 4h10v4c0 5-2 9-5 9S7 13 7 8Z"/><path d="M7 6H3v2c0 3 2 5 5 5m9-7h4v2c0 3-2 5-5 5"/>',
            click: '<path d="m5 3 14 9-6 2-3 6Z"/><path d="m13 14 5 5"/>',
            message: '<path d="M4 5h16v12H8l-4 4Z"/><path d="M8 9h8m-8 4h5"/>',
            alert: '<path d="M12 3 2 21h20Z"/><path d="M12 9v5m0 3h.01"/>'
        };
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (paths[kind] || paths.order) + '</svg>';
    }

    function summaryCard(label, value, kind, note) {
        var card = document.createElement('div');
        card.className = 'nbz-pet-summary__item nbz-pet-summary__item--' + kind;
        var iconWrap = document.createElement('span');
        iconWrap.className = 'nbz-pet-summary__icon';
        iconWrap.innerHTML = icon(kind);
        var copy = document.createElement('div');
        var labelNode = document.createElement('span');
        labelNode.textContent = label;
        var valueNode = document.createElement('strong');
        valueNode.textContent = value;
        copy.appendChild(labelNode);
        copy.appendChild(valueNode);
        if (note) {
            var noteNode = document.createElement('small');
            noteNode.textContent = note;
            copy.appendChild(noteNode);
        }
        card.appendChild(iconWrap);
        card.appendChild(copy);
        return card;
    }

    function renderSummary() {
        var s = payload.summary || {};
        summaryNode.innerHTML = '';
        summaryNode.appendChild(summaryCard('فروش امروز', safeText(s.sales || '۰ تومان'), 'sale', fa(s.orders || 0) + ' سفارش'));
        summaryNode.appendChild(summaryCard('فروشی که نبض ساخت', safeText(s.attributedRevenue || '۰ تومان'), 'win', fa(s.attributedOrders || 0) + ' سفارش منتسب'));
        summaryNode.appendChild(summaryCard('سبد رهاشده', fa(s.abandonedCarts || 0), 'cart', safeText(s.abandonedCartValue || '۰ تومان')));
        summaryNode.appendChild(summaryCard('پیامک موفق', fa(s.smsSent || 0), 'message', fa(s.clickedLinks || 0) + ' لینک کلیک‌شده'));
    }

    function renderReports() {
        reportsNode.innerHTML = '';
        var rows = Array.isArray(payload.reports) ? payload.reports.filter(function (report) {
            return activeFilter === 'all' || !!report.today;
        }) : [];

        if (!rows.length) {
            var empty = document.createElement('div');
            empty.className = 'nbz-pet-reports__empty';
            empty.innerHTML = '<span>' + mascotSvg + '</span><strong>فعلاً خبری نیست</strong><p>نبضک فروشگاه را زیر نظر دارد و اتفاق بعدی را همین‌جا گزارش می‌کند.</p>';
            reportsNode.appendChild(empty);
            return;
        }

        rows.forEach(function (report) {
            var article = document.createElement('article');
            article.className = 'nbz-pet-report nbz-pet-report--' + safeText(report.kind || 'order');

            var iconWrap = document.createElement('span');
            iconWrap.className = 'nbz-pet-report__icon';
            iconWrap.innerHTML = icon(report.kind);

            var copy = document.createElement('div');
            copy.className = 'nbz-pet-report__copy';
            var head = document.createElement('div');
            head.className = 'nbz-pet-report__head';
            var title = document.createElement('strong');
            title.textContent = safeText(report.title);
            var time = document.createElement('time');
            time.textContent = safeText(report.time);
            time.title = safeText(report.dateTime);
            head.appendChild(title);
            head.appendChild(time);
            var message = document.createElement('p');
            message.textContent = safeText(report.message);
            copy.appendChild(head);
            copy.appendChild(message);

            if (report.link && report.linkLabel) {
                var link = document.createElement('a');
                link.href = safeText(report.link);
                link.textContent = safeText(report.linkLabel) + ' ←';
                copy.appendChild(link);
            }
            article.appendChild(iconWrap);
            article.appendChild(copy);
            reportsNode.appendChild(article);
        });
    }

    function unreadCount() {
        var seen = Number(localStorage.getItem(storagePrefix + 'seenAt') || 0);
        return (payload.reports || []).filter(function (report) {
            return Number(report.timestamp || 0) > seen;
        }).length;
    }

    function updateBadge() {
        var count = unreadCount();
        badge.hidden = count < 1;
        badge.textContent = fa(count > 9 ? '9+' : count);
        badge.setAttribute('aria-label', fa(count) + ' گزارش تازه');
    }

    function applyPayload(next) {
        if (!next || typeof next !== 'object') return;
        payload = next;
        root.className = 'nbz-pet nbz-pet--' + String(payload.mood || 'calm') + (root.classList.contains('is-dragging') ? ' is-dragging' : '');
        bubbleText.textContent = safeText(payload.bubble);
        shell.querySelector('[data-nbz-pet-greeting]').textContent = safeText(payload.greeting);
        shell.querySelector('[data-nbz-pet-date]').textContent = safeText(payload.date);
        shell.querySelector('[data-nbz-pet-all-link]').href = payload.links && payload.links.logs ? payload.links.logs : '#';
        renderSummary();
        renderReports();
        updateBadge();
    }

    function showBubble() {
        if (!shell.hidden) return;
        bubble.classList.add('is-visible');
        if (bubbleTimer) window.clearTimeout(bubbleTimer);
        bubbleTimer = window.setTimeout(function () {
            bubble.classList.remove('is-visible');
        }, 15000);
    }

    function openPanel() {
        lastFocused = document.activeElement;
        bubble.classList.remove('is-visible');
        shell.hidden = false;
        document.body.classList.add('nbz-pet-panel-open');
        trigger.setAttribute('aria-expanded', 'true');
        localStorage.setItem(storagePrefix + 'seenAt', String(Math.floor(Date.now() / 1000)));
        updateBadge();
        window.setTimeout(function () { drawer.focus(); }, 20);
    }

    function closePanel() {
        shell.hidden = true;
        document.body.classList.remove('nbz-pet-panel-open');
        trigger.setAttribute('aria-expanded', 'false');
        if (lastFocused && typeof lastFocused.focus === 'function') lastFocused.focus();
    }

    function refresh() {
        if (refreshing) return;
        refreshing = true;
        refreshButton.classList.add('is-loading');
        refreshButton.disabled = true;
        refreshButton.setAttribute('aria-busy', 'true');
        var body = new URLSearchParams();
        body.set('action', 'nabz_pet_reports');
        body.set('nonce', NabzPet.nonce || '');
        fetch(NabzPet.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
            body: body.toString()
        }).then(function (response) {
            if (!response.ok) throw new Error('request_failed');
            return response.json();
        }).then(function (response) {
            if (!response || !response.success || !response.data) throw new Error('invalid_response');
            applyPayload(response.data);
            showBubble();
        }).catch(function () {
            refreshButton.classList.add('has-error');
            window.setTimeout(function () { refreshButton.classList.remove('has-error'); }, 2200);
        }).finally(function () {
            refreshing = false;
            refreshButton.classList.remove('is-loading');
            refreshButton.disabled = false;
            refreshButton.removeAttribute('aria-busy');
        });
    }

    shell.querySelectorAll('[data-nbz-pet-close]').forEach(function (button) {
        button.addEventListener('click', closePanel);
    });
    shell.querySelectorAll('[data-filter]').forEach(function (button) {
        button.addEventListener('click', function () {
            activeFilter = button.getAttribute('data-filter') || 'today';
            shell.querySelectorAll('[data-filter]').forEach(function (item) {
                item.setAttribute('aria-selected', item === button ? 'true' : 'false');
            });
            renderReports();
        });
    });
    refreshButton.addEventListener('click', refresh);
    root.querySelector('.nbz-pet__bubble-close').addEventListener('click', function (event) {
        event.stopPropagation();
        bubble.classList.remove('is-visible');
    });
    bubble.addEventListener('click', openPanel);

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !shell.hidden) closePanel();
    });

    /* Drag the pet to a comfortable corner; a click without movement opens it. */
    var drag = null;
    trigger.addEventListener('pointerdown', function (event) {
        if (event.button !== 0) return;
        var rect = root.getBoundingClientRect();
        drag = {pointer: event.pointerId, x: event.clientX, y: event.clientY, left: rect.left, top: rect.top, moved: false};
        trigger.setPointerCapture(event.pointerId);
    });
    trigger.addEventListener('pointermove', function (event) {
        if (!drag || drag.pointer !== event.pointerId) return;
        var dx = event.clientX - drag.x;
        var dy = event.clientY - drag.y;
        if (!drag.moved && Math.hypot(dx, dy) < 7) return;
        drag.moved = true;
        root.classList.add('is-dragging');
        var left = Math.max(8, Math.min(window.innerWidth - 120, drag.left + dx));
        var top = Math.max(42, Math.min(window.innerHeight - 126, drag.top + dy));
        root.style.left = left + 'px';
        root.style.top = top + 'px';
        root.style.bottom = 'auto';
    });
    function finishDrag(event) {
        if (!drag || drag.pointer !== event.pointerId) return;
        var moved = drag.moved;
        if (moved) {
            localStorage.setItem(storagePrefix + 'position', JSON.stringify({left: root.offsetLeft, top: root.offsetTop}));
        }
        drag = null;
        root.classList.remove('is-dragging');
        if (!moved) openPanel();
    }
    trigger.addEventListener('pointerup', finishDrag);
    trigger.addEventListener('pointercancel', function () { drag = null; root.classList.remove('is-dragging'); });
    trigger.addEventListener('click', function (event) {
        /* Native keyboard activation emits click without pointer events. */
        if (event.detail === 0 && shell.hidden) openPanel();
    });
    trigger.addEventListener('keydown', function (event) {
        if ((event.key === 'Enter' || event.key === ' ') && shell.hidden) {
            event.preventDefault();
            openPanel();
        }
    });

    try {
        var savedPosition = JSON.parse(localStorage.getItem(storagePrefix + 'position') || 'null');
        if (savedPosition && Number.isFinite(savedPosition.left) && Number.isFinite(savedPosition.top)) {
            root.style.left = Math.max(8, Math.min(window.innerWidth - 120, savedPosition.left)) + 'px';
            root.style.top = Math.max(42, Math.min(window.innerHeight - 126, savedPosition.top)) + 'px';
            root.style.bottom = 'auto';
        }
    } catch (ignore) {}

    applyPayload(payload);
    window.setTimeout(showBubble, 650);

    /* Keep the report fresh while wp-admin is open, without hammering the store. */
    window.setInterval(function () {
        if (document.visibilityState === 'visible') refresh();
    }, 5 * 60 * 1000);
})();
