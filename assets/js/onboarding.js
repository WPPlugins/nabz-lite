/* Nabz — onboarding tour shown once after activation.
 * Pure vanilla; steps live in the DOM (printed by Onboarding::render). */
(function () {
    'use strict';

    var CFG = window.NabzOnboarding || {};
    var root = document.getElementById('nbz-onb');
    if (!root) return;

    var steps   = Array.prototype.slice.call(root.querySelectorAll('[data-onb-step]'));
    var dots    = Array.prototype.slice.call(root.querySelectorAll('[data-onb-dot]'));
    var barFill = root.querySelector('.nbz-onb__bar-fill');
    var elPrev  = root.querySelector('[data-onb-prev]');
    var elNext  = root.querySelector('[data-onb-next]');
    var elDone  = root.querySelector('[data-onb-finish]');
    var elCur   = root.querySelector('[data-onb-current]');
    var total   = steps.length;
    var index   = 0;
    var closing = false;

    function complete() {
        if (!CFG.ajaxUrl || !CFG.nonce) return;
        var body = new URLSearchParams();
        body.append('action', 'nabz_onboarding_complete');
        body.append('_wpnonce', CFG.nonce);
        // Fire-and-forget; the flag just needs clearing so it never shows again.
        try {
            fetch(CFG.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body }).catch(function () {});
        } catch (e) { /* ignore */ }
    }

    function close(done) {
        if (closing) return;
        closing = true;
        if (done) complete();
        root.classList.add('is-leaving');
        document.body.style.overflow = '';
        setTimeout(function () { root.remove(); }, 360);
    }

    function show(next) {
        next = Math.max(0, Math.min(total - 1, next));
        if (next === index && steps[index].classList.contains('is-active')) {
            // still sync chrome on first paint
        }
        var dir = next >= index ? 'fwd' : 'back';

        steps.forEach(function (s, i) {
            s.classList.remove('is-active', 'is-fwd', 'is-back');
            if (i === next) {
                s.hidden = false;
                // force reflow so the enter animation re-triggers
                void s.offsetWidth;
                s.classList.add('is-active', dir === 'fwd' ? 'is-fwd' : 'is-back');
            } else {
                s.hidden = true;
            }
        });

        index = next;

        dots.forEach(function (d, i) { d.classList.toggle('is-active', i === index); });
        if (elCur) elCur.textContent = String(index + 1);
        if (barFill) barFill.style.width = ((index) / (total - 1) * 100) + '%';

        var isLast = index === total - 1;
        if (elPrev) elPrev.hidden = index === 0;
        if (elNext) elNext.hidden = isLast;
        if (elDone) elDone.hidden = !isLast;
    }

    /* ── events ── */
    root.addEventListener('click', function (e) {
        if (e.target.closest('[data-onb-skip]'))   { e.preventDefault(); close(true);  return; }
        if (e.target.closest('[data-onb-next]'))   { show(index + 1); return; }
        if (e.target.closest('[data-onb-prev]'))   { show(index - 1); return; }
        if (e.target.closest('[data-onb-finish]')) { close(true); return; }
        var dot = e.target.closest('[data-onb-dot]');
        if (dot) { show(parseInt(dot.getAttribute('data-onb-dot'), 10) || 0); return; }
        // Final CTA navigates in the same tab → end the tour. Section links open a
        // new tab (target=_blank) so the tour stays open behind them.
        var cta = e.target.closest('[data-onb-finish-link]');
        if (cta) { complete(); return; }
    });

    document.addEventListener('keydown', function (e) {
        if (closing || root.hidden) return;
        if (e.key === 'Escape')      { close(true); }
        else if (e.key === 'ArrowLeft')  { show(index + 1); } // RTL: left = next
        else if (e.key === 'ArrowRight') { show(index - 1); }
    });

    /* ── reveal ── */
    function open() {
        root.hidden = false;
        document.body.style.overflow = 'hidden';
        // next frame so the CSS entrance transition runs
        requestAnimationFrame(function () {
            root.classList.add('is-open');
            show(0);
        });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', open);
    else open();
})();
