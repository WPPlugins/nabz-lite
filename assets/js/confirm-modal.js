/* Promise-based confirmations shared by Nabz interfaces. Never replaces window.confirm. */
(function () {
    'use strict';
    if (window.NabzConfirm) return;

    var dialog, title, message, accept, cancel;
    var active = null;
    var approvedForms = new WeakSet();
    var pendingForms = new WeakSet();

    function ensureDialog() {
        if (dialog) return;
        dialog = document.createElement('dialog');
        dialog.className = 'nbz-confirm-modal';
        dialog.setAttribute('role', 'dialog');
        dialog.setAttribute('aria-modal', 'true');
        dialog.setAttribute('dir', 'rtl');
        dialog.setAttribute('aria-labelledby', 'nbz-confirm-title');
        dialog.setAttribute('aria-describedby', 'nbz-confirm-message');
        dialog.innerHTML = '<div class="nbz-confirm-modal__content"><div class="nbz-confirm-modal__icon" aria-hidden="true">' +
            '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v6m0 4h.01"/></svg></div>' +
            '<div class="nbz-confirm-modal__text"><h2 id="nbz-confirm-title"></h2><p id="nbz-confirm-message"></p></div></div>' +
            '<div class="nbz-confirm-modal__actions"><button type="button" data-confirm-cancel></button>' +
            '<button type="button" data-confirm-accept></button></div>';
        title = dialog.querySelector('h2');
        message = dialog.querySelector('p');
        accept = dialog.querySelector('[data-confirm-accept]');
        cancel = dialog.querySelector('[data-confirm-cancel]');
        accept.addEventListener('click', function () { active.accepted = true; dialog.close(); });
        cancel.addEventListener('click', function () { dialog.close(); });
        dialog.addEventListener('click', function (event) {
            // Dialog padding is not the backdrop; dismiss only an outside click.
            var rect = dialog.getBoundingClientRect();
            if (event.target === dialog && (event.clientX < rect.left || event.clientX > rect.right ||
                event.clientY < rect.top || event.clientY > rect.bottom)) dialog.close();
        });
        dialog.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') event.stopPropagation();
        });
        dialog.addEventListener('close', function () {
            var request = active;
            active = null;
            document.body.classList.remove('nbz-confirm-open');
            if (!request) return;
            if (request.opener && request.opener.isConnected) request.opener.focus({ preventScroll: true });
            request.resolve(request.accepted);
        });
        document.body.appendChild(dialog);
    }

    window.NabzConfirm = function (text, options) {
        // A second click must not queue another mutation behind the same modal.
        if (active) return Promise.resolve(false);
        ensureDialog();
        options = options || {};
        title.textContent = options.title || 'تأیید عملیات';
        message.textContent = String(text || 'این عملیات انجام شود؟');
        accept.textContent = options.confirmText || 'تأیید';
        cancel.textContent = options.cancelText || 'انصراف';
        dialog.classList.toggle('is-danger', Boolean(options.danger));
        return new Promise(function (resolve) {
            active = { resolve: resolve, accepted: false, opener: document.activeElement };
            document.body.classList.add('nbz-confirm-open');
            dialog.showModal();
            cancel.focus();
        });
    };

    // Capture before the AJAX/form handlers. Re-submit through the ordinary
    // validation/submit path only after consent, preserving the clicked button.
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form.matches('form[data-nbz-confirm]')) return;
        if (approvedForms.has(form)) { approvedForms.delete(form); return; }
        event.preventDefault();
        event.stopImmediatePropagation();
        if (pendingForms.has(form)) return;
        pendingForms.add(form);
        var submitter = event.submitter;
        window.NabzConfirm(form.getAttribute('data-nbz-confirm'), {
            title: form.getAttribute('data-nbz-confirm-title'),
            confirmText: form.getAttribute('data-nbz-confirm-button'),
            danger: form.getAttribute('data-nbz-confirm-danger') === 'true'
        }).then(function (accepted) {
            if (!accepted || !form.isConnected) return;
            approvedForms.add(form);
            try {
                form.requestSubmit(submitter && submitter.form === form ? submitter : undefined);
            } finally {
                approvedForms.delete(form);
            }
        }).finally(function () { pendingForms.delete(form); });
    }, true);
}());
