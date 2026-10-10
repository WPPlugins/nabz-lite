(function () {
    'use strict';

    document.querySelectorAll('[data-admin-list]').forEach(function (list) {
        var form = list.closest('form');
        var template = form && form.querySelector('template[data-admin-tpl]');
        if (!template) return;
        var nextIndex = Number(list.getAttribute('data-admin-next')) || 0;

        function syncRows() {
            var rows = list.querySelectorAll('[data-admin-row]');
            var empty = list.querySelector('[data-admin-empty]');
            if (empty) empty.hidden = rows.length > 0;
            rows.forEach(function (row, index) {
                row.querySelector('[data-admin-add]').hidden = index !== rows.length - 1;
            });
        }

        function changed() {
            syncRows();
            list.dispatchEvent(new Event('change', { bubbles: true }));
        }

        list.addEventListener('click', function (event) {
            var add = event.target.closest('[data-admin-add]');
            if (add) {
                var fragment = template.content.cloneNode(true);
                var row = fragment.querySelector('[data-admin-row]');
                if (!row) return;
                row.querySelectorAll('input[name]').forEach(function (input) {
                    input.name = input.name.replace('__i__', String(nextIndex));
                });
                list.appendChild(row);
                list.setAttribute('data-admin-next', String(++nextIndex));
                changed();
                row.querySelector('input').focus();
                return;
            }

            var remove = event.target.closest('[data-admin-remove]');
            if (!remove) return;
            var removedRow = remove.closest('[data-admin-row]');
            if (!removedRow) return;
            var rows = Array.from(list.querySelectorAll('[data-admin-row]'));
            var index = rows.indexOf(removedRow);
            var neighbor = rows[index + 1] || rows[index - 1];
            removedRow.remove();
            changed();
            var focus = neighbor ? neighbor.querySelector('input') : list.querySelector('[data-admin-empty] [data-admin-add]');
            if (focus) focus.focus();
        });

        syncRows();
    });
}());
