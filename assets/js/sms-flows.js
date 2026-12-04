(function () {
    'use strict';

    const dialog = document.getElementById('nbz-sms-flow-text');
    if (!dialog) return;

    const title = dialog.querySelector('h2');
    const status = dialog.querySelector('[data-flow-text-status]');
    const content = dialog.querySelector('[data-flow-text-content]');
    const unavailable = 'خواندن متن پیامک ممکن نشد. دوباره تلاش کنید.';
    let request;
    let opener;

    dialog.closest('.nbz-flows').addEventListener('click', async function (event) {
        const button = event.target.closest('[data-nbz-flow-text]');
        if (!button || dialog.open) return;

        opener = button;
        title.textContent = button.dataset.flowLabel;
        status.textContent = 'در حال خواندن متن پیامک…';
        content.hidden = true;
        content.textContent = '';
        dialog.showModal();

        request?.abort();
        const controller = new AbortController();
        request = controller;
        try {
            const body = new URLSearchParams({
                action: dialog.dataset.action,
                _ajax_nonce: dialog.dataset.nonce,
                flow: button.dataset.nbzFlowText
            });
            const response = await fetch(dialog.dataset.url, {
                method: 'POST',
                credentials: 'same-origin',
                signal: controller.signal,
                body
            });
            const result = await response.json();
            if (request !== controller || !dialog.open) return;
            if (!response.ok || !result.success) {
                status.textContent = result.data?.message || unavailable;
                return;
            }
            status.textContent = result.data.label;
            content.textContent = result.data.message;
            content.hidden = !result.data.message;
        } catch {
            if (request === controller && dialog.open && !controller.signal.aborted) {
                status.textContent = unavailable;
            }
        }
    });

    dialog.addEventListener('click', function (event) {
        if (event.target === dialog) dialog.close();
    });
    dialog.addEventListener('close', function () {
        if (dialog.open) return;
        request?.abort();
        request = null;
        content.textContent = '';
        opener?.focus({ preventScroll: true });
    });
}());
