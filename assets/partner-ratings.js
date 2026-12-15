/* ==========================================================================
   freedns.my — turn the five stars in a platform card into a rating control.

   The server renders the current average, the number of ratings and the
   visitor's own score. This script only handles the click: it posts to
   ajax/rate-partner.php and repaints the same card with the answer. Without
   JavaScript the "rating page" link next to the stars does the same job.
   ========================================================================== */
(function () {
    'use strict';

    var configEl = document.getElementById('partner-rating-config');
    if (!configEl) {
        return;
    }

    var cfg;
    try {
        cfg = JSON.parse(configEl.textContent || '{}');
    } catch (e) {
        return;
    }
    if (!cfg || !cfg.endpoint || !cfg.csrf) {
        return;
    }

    var i18n = cfg.i18n || {};

    function starsText(avg) {
        var full = Math.max(0, Math.min(5, Math.round(Number(avg) || 0)));
        return new Array(full + 1).join('★') + new Array(6 - full).join('☆');
    }

    function scoreText(avg) {
        return (Number(avg) || 0).toFixed(1);
    }

    function paint(box, avg, count, mine) {
        avg = Number(avg) || 0;
        count = parseInt(count, 10) || 0;
        mine = parseInt(mine, 10) || 0;

        box.setAttribute('data-avg', scoreText(avg));
        box.setAttribute('data-count', String(count));
        box.setAttribute('data-user', String(mine));

        var summary = box.querySelector('.partner-rate-summary');
        if (summary) {
            summary.setAttribute('aria-label', count > 0
                ? (avg.toFixed(1) + ' / 5 — ' + count)
                : (cfg.lang === 'zh' ? '暂无评分' : 'No ratings yet'));
            var stars = summary.querySelector('.partner-rate-stars');
            if (stars) {
                stars.textContent = count > 0 ? starsText(avg) : '☆☆☆☆☆';
            }
            var score = summary.querySelector('.partner-rate-score');
            var empty = summary.querySelector('.partner-rate-empty');
            if (count > 0) {
                if (!score) {
                    score = document.createElement('span');
                    score.className = 'partner-rate-score';
                    score.innerHTML = '<b></b><span class="partner-rate-count"></span>';
                    summary.appendChild(score);
                }
                score.querySelector('b').textContent = scoreText(avg);
                score.querySelector('.partner-rate-count').textContent = '(' + count + ')';
                if (empty) {
                    empty.remove();
                }
            } else {
                if (score) {
                    score.remove();
                }
                if (!empty) {
                    empty = document.createElement('span');
                    empty.className = 'partner-rate-empty';
                    empty.textContent = cfg.lang === 'zh' ? '暂无评分' : 'No ratings yet';
                    summary.appendChild(empty);
                }
            }
        }

        var buttons = box.querySelectorAll('.partner-rate-star');
        for (var i = 0; i < buttons.length; i++) {
            var n = parseInt(buttons[i].getAttribute('data-stars'), 10) || 0;
            buttons[i].classList.toggle('is-on', n > 0 && n <= mine);
            buttons[i].classList.remove('is-preview');
        }
    }

    function note(box, message, kind) {
        var el = box.querySelector('.partner-rate-note');
        if (!el) {
            return;
        }
        el.textContent = message || '';
        el.classList.remove('is-ok', 'is-err');
        if (kind) {
            el.classList.add(kind === 'ok' ? 'is-ok' : 'is-err');
        }
    }

    function preview(box, upto) {
        var buttons = box.querySelectorAll('.partner-rate-star');
        for (var i = 0; i < buttons.length; i++) {
            var n = parseInt(buttons[i].getAttribute('data-stars'), 10) || 0;
            buttons[i].classList.toggle('is-preview', upto > 0 && n <= upto);
        }
    }

    function send(box, stars) {
        if (box.getAttribute('data-busy') === '1') {
            return;
        }
        box.setAttribute('data-busy', '1');
        note(box, i18n.saving || '', '');

        fetch(cfg.endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify({
                key: box.getAttribute('data-key'),
                stars: stars,
                csrf: cfg.csrf,
                lang: cfg.lang
            })
        }).then(function (response) {
            return response.json().then(function (data) {
                return { status: response.status, data: data };
            });
        }).then(function (result) {
            var data = result.data || {};
            if (result.status === 401 || data.error === 'auth') {
                note(box, i18n.auth || '', 'err');
                window.location.href = cfg.ratePage + '?key=' + encodeURIComponent(box.getAttribute('data-key'));
                return;
            }
            if (!data.ok) {
                throw new Error(data.error || 'save');
            }
            paint(box, data.avg, data.count, data.stars);
            note(box, data.saved || i18n.saved || '', 'ok');
            window.setTimeout(function () {
                if (box.getAttribute('data-user') === String(data.stars)) {
                    note(box, '', '');
                }
            }, 2600);
        }).catch(function () {
            note(box, i18n.error || '', 'err');
        }).then(function () {
            box.removeAttribute('data-busy');
        });
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('.partner-rate-star') : null;
        if (!button) {
            return;
        }
        var box = button.closest('.partner-rate');
        if (!box || box.getAttribute('data-can-rate') !== '1') {
            return;
        }
        event.preventDefault();
        send(box, parseInt(button.getAttribute('data-stars'), 10) || 0);
    });

    document.addEventListener('pointerover', function (event) {
        var button = event.target.closest ? event.target.closest('.partner-rate-star') : null;
        if (!button) {
            return;
        }
        var box = button.closest('.partner-rate');
        if (box) {
            preview(box, parseInt(button.getAttribute('data-stars'), 10) || 0);
        }
    });

    document.addEventListener('pointerout', function (event) {
        var button = event.target.closest ? event.target.closest('.partner-rate-star') : null;
        if (!button) {
            return;
        }
        var box = button.closest('.partner-rate');
        if (box) {
            preview(box, 0);
        }
    });
}());
