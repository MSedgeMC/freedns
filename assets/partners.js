/* ==========================================================================
   freedns.my — the client-side search and status filter for /partners.php.

   Everything is rendered by PHP; this file only hides cards that do not match
   the search box and the three filter buttons. With JavaScript off, the full
   directory is still readable.
   ========================================================================== */
(function () {
    'use strict';

    var grid = document.getElementById('pd-grid');
    var input = document.getElementById('pd-search');
    if (!grid || !input) {
        return;
    }

    var cards = Array.prototype.slice.call(grid.querySelectorAll('.pd-card'));
    var buttons = Array.prototype.slice.call(document.querySelectorAll('[data-filter]'));
    var countEl = document.getElementById('pd-count');
    var noneEl = document.getElementById('pd-none');
    var zh = (document.documentElement.lang || '').toLowerCase().indexOf('zh') === 0;
    var filter = 'all';

    function matches(card) {
        if (filter === 'open' && card.getAttribute('data-open') !== '1') {
            return false;
        }
        if (filter === 'github' && card.getAttribute('data-github') !== '1') {
            return false;
        }
        var needle = input.value.trim().toLowerCase();
        if (needle === '') {
            return true;
        }
        return (card.getAttribute('data-name') || '').indexOf(needle) !== -1;
    }

    function apply() {
        var shown = 0;
        cards.forEach(function (card) {
            var ok = matches(card);
            card.hidden = !ok;
            if (ok) {
                shown++;
            }
        });
        if (countEl) {
            countEl.textContent = zh
                ? '显示 ' + shown + ' / ' + cards.length + ' 个平台'
                : 'Showing ' + shown + ' of ' + cards.length + ' platform' + (cards.length === 1 ? '' : 's');
        }
        if (noneEl) {
            noneEl.hidden = shown !== 0;
        }
    }

    input.addEventListener('input', apply);

    buttons.forEach(function (button) {
        button.addEventListener('click', function () {
            filter = button.getAttribute('data-filter') || 'all';
            buttons.forEach(function (other) {
                other.classList.toggle('is-active', other === button);
            });
            apply();
        });
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== '/' || event.target === input) {
            return;
        }
        var tag = (event.target.tagName || '').toLowerCase();
        if (tag === 'input' || tag === 'textarea' || tag === 'select') {
            return;
        }
        event.preventDefault();
        input.focus();
    });

    apply();
}());
