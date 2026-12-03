/* LogiTrack — recherche instantanée, filtre et tri de la liste, impression. */
(function () {
    'use strict';

    function norm(value) {
        return String(value || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, ' ').trim();
    }

    function esc(value) {
        return String(value).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function initSearch(app) {
        var input = app.querySelector('[data-ltk-search-input]');
        var box = app.querySelector('[data-ltk-suggest]');
        if (!input || !box || !window.fetch) {
            return;
        }
        var timer = null;
        var active = -1;
        var last = '';
        var template = app.getAttribute('data-student-url') || '';

        function close() {
            box.hidden = true;
            box.innerHTML = '';
            active = -1;
            input.setAttribute('aria-expanded', 'false');
        }

        function highlight(index) {
            var links = box.querySelectorAll('a');
            links.forEach(function (a, i) { a.classList.toggle('is-active', i === index); });
            active = index;
        }

        function show(items) {
            if (!items.length) {
                box.innerHTML = '<p>Aucun élève trouvé.</p>';
            } else {
                box.innerHTML = items.map(function (item) {
                    var url = template.replace('__ID__', encodeURIComponent(item.id));
                    return '<a role="option" href="' + esc(url) + '"><span class="ltk-avatar" aria-hidden="true">' + esc(item.initials) + '</span><span><strong>' + esc(item.name) + '</strong><small>' + esc(item.groups || 'Aucun groupe') + '</small></span></a>';
                }).join('');
            }
            box.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            active = -1;
        }

        input.addEventListener('input', function () {
            var q = input.value.trim();
            clearTimeout(timer);
            if (norm(q).length < 2) {
                close();
                return;
            }
            timer = setTimeout(function () {
                if (q === last) {
                    return;
                }
                last = q;
                var url = app.getAttribute('data-ajax') + '?action=logitrack_search&nonce=' + encodeURIComponent(app.getAttribute('data-nonce')) + '&q=' + encodeURIComponent(q);
                fetch(url, { credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (json) {
                        if (input.value.trim() === q && json && json.success) {
                            show(json.data || []);
                        }
                    })
                    .catch(function () { close(); });
            }, 220);
        });

        input.addEventListener('keydown', function (e) {
            var links = box.querySelectorAll('a');
            if (box.hidden || !links.length) {
                return;
            }
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                highlight(Math.min(active + 1, links.length - 1));
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                highlight(Math.max(active - 1, 0));
            } else if (e.key === 'Enter' && active >= 0) {
                e.preventDefault();
                window.location.href = links[active].href;
            } else if (e.key === 'Escape') {
                close();
            }
        });

        document.addEventListener('click', function (e) {
            if (!box.contains(e.target) && e.target !== input) {
                close();
            }
        });
    }

    function initList(app) {
        var table = app.querySelector('.ltk-students');
        if (!table) {
            return;
        }
        var rows = Array.prototype.slice.call(table.querySelectorAll('a.ltk-tr'));
        var filter = app.querySelector('[data-ltk-filter]');
        var flagged = app.querySelector('[data-ltk-only-flagged]');
        var empty = app.querySelector('[data-ltk-no-match]');

        function apply() {
            var q = norm(filter ? filter.value : '');
            var only = flagged && flagged.checked;
            var shown = 0;
            rows.forEach(function (row) {
                var ok = (!q || row.getAttribute('data-search').indexOf(q) !== -1) && (!only || row.getAttribute('data-flagged') === '1');
                row.hidden = !ok;
                shown += ok ? 1 : 0;
            });
            if (empty) {
                empty.hidden = shown > 0;
            }
        }
        if (filter) {
            filter.addEventListener('input', apply);
        }
        if (flagged) {
            flagged.addEventListener('change', apply);
        }

        // Tri : nom (A→Z), sinon le plus « préoccupant » d'abord ; un second clic inverse.
        var defaults = { name: 1, activity: 1, progress: 1, average: 1, absence: -1, alerts: -1 };
        app.querySelectorAll('[data-ltk-sort]').forEach(function (button) {
            button.addEventListener('click', function () {
                var key = button.getAttribute('data-ltk-sort');
                var current = button.getAttribute('aria-sort');
                var dir = current ? (current === 'ascending' ? -1 : 1) : defaults[key];
                app.querySelectorAll('[data-ltk-sort]').forEach(function (b) { b.removeAttribute('aria-sort'); });
                button.setAttribute('aria-sort', dir === 1 ? 'ascending' : 'descending');
                rows.sort(function (a, b) {
                    var x = a.getAttribute('data-' + key);
                    var y = b.getAttribute('data-' + key);
                    var cmp = key === 'name' ? x.localeCompare(y) : parseFloat(x) - parseFloat(y);
                    if (cmp === 0) {
                        cmp = a.getAttribute('data-name').localeCompare(b.getAttribute('data-name'));
                        return cmp;
                    }
                    return cmp * dir;
                });
                rows.forEach(function (row) { table.appendChild(row); });
            });
        });
    }

    function initMisc(app) {
        app.querySelectorAll('[data-ltk-autosubmit]').forEach(function (select) {
            select.addEventListener('change', function () {
                if (select.value !== '0') {
                    select.form.submit();
                }
            });
        });
        var print = app.querySelector('[data-ltk-print]');
        if (print) {
            print.addEventListener('click', function () { window.print(); });
        }
        // À l'impression, toutes les sections dépliables sont ouvertes.
        var opened = [];
        window.addEventListener('beforeprint', function () {
            app.querySelectorAll('details:not([open])').forEach(function (d) { d.open = true; opened.push(d); });
        });
        window.addEventListener('afterprint', function () {
            opened.forEach(function (d) { d.open = false; });
            opened = [];
        });
    }

    function setWidth() {
        document.documentElement.style.setProperty('--ltk-vw', document.documentElement.clientWidth + 'px');
    }

    function boot() {
        setWidth();
        window.addEventListener('resize', setWidth);
        document.querySelectorAll('[data-ltk-app]').forEach(function (app) {
            initSearch(app);
            initList(app);
            initMisc(app);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
