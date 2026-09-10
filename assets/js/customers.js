/* Customer-page interactions for Nabz Lite.
 * Calendar conversion functions are adapted from jalaali-js, MIT licensed;
 * see jalaali-js.LICENSE.txt in this directory.
 */
(function () {
    'use strict';

    var root = document;

    function openModal(id) {
        var modal = document.getElementById(id);
        if (modal) {
            modal.hidden = false;
            document.body.style.overflow = 'hidden';
        }
    }

    function closeModal(modal) {
        modal.hidden = true;
        document.body.style.overflow = '';
    }

    root.querySelectorAll('[data-nbz-modal]').forEach(function (button) {
        button.addEventListener('click', function () {
            openModal(button.getAttribute('data-nbz-modal'));
        });
    });
    root.querySelectorAll('.nbz-modal').forEach(function (modal) {
        modal.querySelectorAll('[data-nbz-modal-close]').forEach(function (control) {
            control.addEventListener('click', function () {
                closeModal(modal);
            });
        });
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            root.querySelectorAll('.nbz-modal:not([hidden])').forEach(closeModal);
        }
    });

    // Jalali/Gregorian conversion used by the customers date-range picker.
    function div(a, b) { return ~~(a / b); }
    function mod(a, b) { return a - ~~(a / b) * b; }
    function jalCal(jy, withoutLeap) {
        var breaks = [-61, 9, 38, 199, 426, 686, 756, 818, 1111, 1181, 1210, 1635, 2060, 2097, 2192, 2262, 2324, 2394, 2456, 3178];
        var bl = breaks.length;
        var gy = jy + 621;
        var leapJ = -14;
        var jp = breaks[0];
        var jm;
        var jump;
        var leap;
        var leapG;
        var march;
        var n;
        var i;
        for (i = 1; i < bl; i += 1) {
            jm = breaks[i];
            jump = jm - jp;
            if (jy < jm) break;
            leapJ = leapJ + div(jump, 33) * 8 + div(mod(jump, 33), 4);
            jp = jm;
        }
        n = jy - jp;
        leapJ = leapJ + div(n, 33) * 8 + div(mod(n, 33) + 3, 4);
        if (mod(jump, 33) === 4 && jump - n === 4) leapJ += 1;
        leapG = div(gy, 4) - div((div(gy, 100) + 1) * 3, 4) - 150;
        march = 20 + leapJ - leapG;
        if (!withoutLeap) {
            if (jump - n < 6) n = n - jump + div(jump + 4, 33) * 33;
            leap = mod(mod(n + 1, 33) - 1, 4);
            if (leap === -1) leap = 4;
        }
        return withoutLeap ? { gy: gy, march: march } : { leap: leap, gy: gy, march: march };
    }
    function g2d(gy, gm, gd) {
        var d = div((gy + div(gm - 8, 6) + 100100) * 1461, 4) + div(153 * mod(gm + 9, 12) + 2, 5) + gd - 34840408;
        d = d - div(div(gy + 100100 + div(gm - 8, 6), 100) * 3, 4) + 752;
        return d;
    }
    function d2g(jdn) {
        var j = 4 * jdn + 139361631;
        j = j + div(div(4 * jdn + 183187720, 146097) * 3, 4) * 4 - 3908;
        var i = div(mod(j, 1461), 4) * 5 + 308;
        var gd = div(mod(i, 153), 5) + 1;
        var gm = mod(div(i, 153), 12) + 1;
        var gy = div(j, 1461) - 100100 + div(8 - gm, 6);
        return { gy: gy, gm: gm, gd: gd };
    }
    function j2d(jy, jm, jd) {
        var result = jalCal(jy, true);
        return g2d(result.gy, 3, result.march) + (jm - 1) * 31 - div(jm, 7) * (jm - 7) + jd - 1;
    }
    function d2j(jdn) {
        var gy = d2g(jdn).gy;
        var jy = gy - 621;
        var result = jalCal(jy, false);
        var firstFarvardin = g2d(gy, 3, result.march);
        var jd;
        var jm;
        var k = jdn - firstFarvardin;
        if (k >= 0) {
            if (k <= 185) {
                jm = 1 + div(k, 31);
                jd = mod(k, 31) + 1;
                return { jy: jy, jm: jm, jd: jd };
            }
            k -= 186;
        } else {
            jy -= 1;
            k += 179;
            if (result.leap === 1) k += 1;
        }
        jm = 7 + div(k, 30);
        jd = mod(k, 30) + 1;
        return { jy: jy, jm: jm, jd: jd };
    }
    function toJalaali(gy, gm, gd) { return d2j(g2d(gy, gm, gd)); }
    function toGregorian(jy, jm, jd) { return d2g(j2d(jy, jm, jd)); }
    function jIsLeap(jy) { return jalCal(jy, false).leap === 0; }
    function jLen(jy, jm) { return jm <= 6 ? 31 : (jm <= 11 ? 30 : (jIsLeap(jy) ? 30 : 29)); }

    var months = ['فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];
    var weekdays = ['ش', 'ی', 'د', 'س', 'چ', 'پ', 'ج'];
    function fa(value) {
        return String(value).replace(/[0-9]/g, function (digit) {
            return '۰۱۲۳۴۵۶۷۸۹'[+digit];
        });
    }
    function pad(value) { return value < 10 ? '0' + value : '' + value; }
    function today() {
        var date = new Date();
        return toJalaali(date.getFullYear(), date.getMonth() + 1, date.getDate());
    }

    var pickers = [];
    function closeAllPickers() {
        pickers.forEach(function (close) { close(); });
    }

    root.querySelectorAll('.nbz-jdp').forEach(function (picker) {
        var display = picker.querySelector('.nbz-jdp__display');
        var hidden = picker.querySelector('input[type=hidden]');
        if (!display || !hidden) return;

        var current = today();
        var view = { jy: current.jy, jm: current.jm };
        var selected = null;
        var initial = /^(\d{4})-(\d{2})-(\d{2})$/.exec(hidden.value || '');
        if (initial) {
            selected = toJalaali(+initial[1], +initial[2], +initial[3]);
            display.value = fa(selected.jy + '/' + pad(selected.jm) + '/' + pad(selected.jd));
            view.jy = selected.jy;
            view.jm = selected.jm;
        }

        var popover = document.createElement('div');
        popover.className = 'nbz-jdp__pop';
        popover.hidden = true;
        picker.appendChild(popover);

        function render() {
            var firstGregorian = toGregorian(view.jy, view.jm, 1);
            var weekday = (new Date(firstGregorian.gy, firstGregorian.gm - 1, firstGregorian.gd).getDay() + 1) % 7;
            var days = jLen(view.jy, view.jm);
            var right = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 6 15 12 9 18"></polyline></svg>';
            var left = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 6 9 12 15 18"></polyline></svg>';
            var html = '<div class="nbz-jdp__head">'
                + '<button type="button" class="nbz-jdp__nav" data-nav="-1" aria-label="ماه قبل">' + right + '</button>'
                + '<span class="nbz-jdp__title">' + months[view.jm - 1] + ' ' + fa(view.jy) + '</span>'
                + '<button type="button" class="nbz-jdp__nav" data-nav="1" aria-label="ماه بعد">' + left + '</button>'
                + '</div><div class="nbz-jdp__grid">';
            var index;
            for (index = 0; index < 7; index += 1) {
                html += '<span class="nbz-jdp__wd">' + weekdays[index] + '</span>';
            }
            for (index = 0; index < weekday; index += 1) {
                html += '<span class="nbz-jdp__cell is-empty"></span>';
            }
            for (index = 1; index <= days; index += 1) {
                var className = 'nbz-jdp__cell';
                if (selected && selected.jy === view.jy && selected.jm === view.jm && selected.jd === index) {
                    className += ' is-sel';
                } else if (current.jy === view.jy && current.jm === view.jm && current.jd === index) {
                    className += ' is-today';
                }
                html += '<button type="button" class="' + className + '" data-d="' + index + '">' + fa(index) + '</button>';
            }
            html += '</div><div class="nbz-jdp__foot">'
                + '<button type="button" class="nbz-jdp__btn" data-today="1">امروز</button>'
                + '<button type="button" class="nbz-jdp__btn nbz-jdp__btn--clear" data-clear="1">پاک کردن</button>'
                + '</div>';
            popover.innerHTML = html;
        }

        function open() {
            closeAllPickers();
            render();
            popover.hidden = false;
            picker.classList.add('is-open');
        }
        function close() {
            popover.hidden = true;
            picker.classList.remove('is-open');
        }
        function pick(jy, jm, jd) {
            selected = { jy: jy, jm: jm, jd: jd };
            var gregorian = toGregorian(jy, jm, jd);
            hidden.value = gregorian.gy + '-' + pad(gregorian.gm) + '-' + pad(gregorian.gd);
            display.value = fa(jy + '/' + pad(jm) + '/' + pad(jd));
        }

        pickers.push(close);
        display.addEventListener('click', function (event) {
            event.stopPropagation();
            if (popover.hidden) open();
            else close();
        });
        popover.addEventListener('click', function (event) {
            event.stopPropagation();
            var target = event.target.closest('button');
            if (!target) return;
            if (target.dataset.nav) {
                view.jm += +target.dataset.nav;
                if (view.jm < 1) {
                    view.jm = 12;
                    view.jy -= 1;
                }
                if (view.jm > 12) {
                    view.jm = 1;
                    view.jy += 1;
                }
                render();
                return;
            }
            if (target.dataset.d) {
                pick(view.jy, view.jm, +target.dataset.d);
                close();
                return;
            }
            if (target.dataset.today) {
                var jalaliToday = today();
                view.jy = jalaliToday.jy;
                view.jm = jalaliToday.jm;
                pick(jalaliToday.jy, jalaliToday.jm, jalaliToday.jd);
                close();
                return;
            }
            if (target.dataset.clear) {
                selected = null;
                hidden.value = '';
                display.value = '';
                close();
            }
        });
        document.addEventListener('click', function (event) {
            if (!picker.contains(event.target)) close();
        });
    });
}());
