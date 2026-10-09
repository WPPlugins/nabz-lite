/* Shared notifications for WordPress admin, login and checkout. */
(function () {
    'use strict';

    var region = null;
    var types = {
        success: { title: 'موفق', icon: '<path d="m5 12 4 4L19 6"/>' },
        error: { title: 'خطا', icon: '<path d="m8 8 8 8M16 8l-8 8"/><circle cx="12" cy="12" r="9"/>' },
        warning: { title: 'توجه', icon: '<path d="m12 3 10 18H2L12 3Z"/><path d="M12 9v4m0 4h.01"/>' },
        info: { title: 'اطلاع‌رسانی', icon: '<circle cx="12" cy="12" r="9"/><path d="M12 11v6m0-10h.01"/>' }
    };

    function svg(paths) {
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' + paths + '</svg>';
    }

    window.nbzToast = function (message, type) {
        if (!message || !String(message).trim()) return;
        type = Object.prototype.hasOwnProperty.call(types, type) ? type : 'info';
        if (!region) {
            region = document.createElement('div');
            region.className = 'nbz-toast-region';
            region.setAttribute('aria-label', 'اعلان‌های نبض');
            document.body.appendChild(region);
        }

        var toast = document.createElement('div');
        toast.className = 'nbz-toast nbz-toast--' + type;
        toast.setAttribute('role', type === 'error' ? 'alert' : 'status');
        toast.setAttribute('aria-live', type === 'error' ? 'assertive' : 'polite');
        toast.setAttribute('aria-atomic', 'true');

        var icon = document.createElement('span');
        icon.className = 'nbz-toast__icon';
        icon.setAttribute('aria-hidden', 'true');
        icon.innerHTML = svg(types[type].icon);
        var content = document.createElement('div');
        content.className = 'nbz-toast__content';
        var title = document.createElement('strong');
        title.className = 'nbz-toast__title';
        title.textContent = types[type].title;
        var text = document.createElement('span');
        text.className = 'nbz-toast__message';
        text.textContent = String(message);
        content.appendChild(title);
        content.appendChild(text);

        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'nbz-toast__close';
        close.setAttribute('aria-label', 'بستن اعلان');
        close.innerHTML = svg('<path d="m6 6 12 12M18 6 6 18"/>');
        toast.appendChild(icon);
        toast.appendChild(content);
        toast.appendChild(close);
        region.appendChild(toast);

        var timer = 0;
        var dismissed = false;
        function dismiss() {
            if (dismissed) return;
            dismissed = true;
            clearTimeout(timer);
            toast.classList.add('is-leaving');
            setTimeout(function () { toast.remove(); }, 200);
        }
        function pause() { clearTimeout(timer); }
        function resume() {
            clearTimeout(timer);
            if (!dismissed) timer = setTimeout(dismiss, type === 'error' || type === 'warning' ? 6500 : 5000);
        }
        close.addEventListener('click', dismiss);
        toast.addEventListener('mouseenter', pause);
        toast.addEventListener('mouseleave', resume);
        toast.addEventListener('focusin', pause);
        toast.addEventListener('focusout', resume);
        resume();
    };
}());
