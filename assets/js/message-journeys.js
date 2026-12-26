(function () {
    'use strict';

    const dialog = document.getElementById('nbz-journey-industry-dialog');
    if (!dialog || typeof dialog.showModal !== 'function') return;

    const inline = document.getElementById('nbz-journey-industry-inline');
    const opener = document.getElementById('nbz-journey-industry-open');
    const form = inline.querySelector('form');
    const select = form.querySelector('select');
    const dismiss = form.querySelector('[data-nbz-industry-dismiss]');
    const prompt = dialog.hasAttribute('data-nbz-industry-prompt');
    const dismissalKey = 'nabz-industry-dismissed:' + window.location.pathname;
    let dismissed = false;
    try {
        dismissed = window.sessionStorage.getItem(dismissalKey) === '1';
    } catch {
        // The prompt still works when storage is unavailable.
    }

    dialog.append(form);
    inline.hidden = true;
    opener.hidden = false;
    dismiss.hidden = false;

    opener.addEventListener('click', () => dialog.showModal());
    dismiss.addEventListener('click', () => dialog.close());

    dialog.addEventListener('close', () => {
        form.reset();
        if (prompt) {
            try {
                window.sessionStorage.setItem(dismissalKey, '1');
            } catch {
                // This close still applies to the current page.
            }
        }
        opener.focus({ preventScroll: true });
    });

    form.addEventListener('submit', () => {
        if (select.value !== '') return;
        try {
            window.sessionStorage.removeItem(dismissalKey);
        } catch {
            // The next page opens the prompt by default.
        }
    });

    if (prompt && !dismissed) dialog.showModal();
}());
