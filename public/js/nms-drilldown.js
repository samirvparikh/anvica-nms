/**
 * Chart drill-down: click a bar / point / slice to open the underlying logs in a modal.
 *
 *   NmsDrilldown.bindChart(chart, function (ctx) { return url or null; });
 *     ctx = { label, value, index, datasetIndex, datasetLabel }
 *
 *   NmsDrilldown.open(url)  // url returns {title, subtitle, columns, rows, row_links?, link?}
 *
 * The modal table is a .data-table, so the shared Export (PDF / Excel) button
 * and column sorting attach to it automatically.
 */
(function (window, document) {
    'use strict';

    var modal = null;
    var history = [];

    function escapeHtml(value) {
        return String(value === null || value === undefined ? '' : value)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function ensureModal() {
        if (modal) {
            return modal;
        }

        modal = document.createElement('div');
        modal.className = 'nms-drill-overlay';
        modal.hidden = true;
        modal.innerHTML = ''
            + '<div class="nms-drill-dialog" role="dialog" aria-modal="true" aria-labelledby="nmsDrillTitle">'
            + '  <div class="nms-drill-header">'
            + '    <button type="button" class="nms-drill-back" title="Back" hidden><i class="fa-solid fa-arrow-left"></i></button>'
            + '    <div class="nms-drill-heading"><h3 id="nmsDrillTitle">Details</h3><p class="nms-drill-subtitle"></p></div>'
            + '    <button type="button" class="nms-drill-close" title="Close" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>'
            + '  </div>'
            + '  <div class="nms-drill-body"></div>'
            + '  <div class="nms-drill-footer"></div>'
            + '</div>';
        document.body.appendChild(modal);

        modal.addEventListener('click', function (e) {
            if (e.target === modal) {
                close();
            }
        });
        modal.querySelector('.nms-drill-close').addEventListener('click', close);
        modal.querySelector('.nms-drill-back').addEventListener('click', function () {
            history.pop();
            var previous = history.pop();
            if (previous) {
                open(previous);
            }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && modal && !modal.hidden) {
                close();
            }
        });

        return modal;
    }

    function close() {
        if (modal) {
            modal.hidden = true;
            document.body.classList.remove('nms-drill-open');
        }
        history = [];
    }

    function render(data) {
        var m = ensureModal();
        m.querySelector('#nmsDrillTitle').textContent = data.title || 'Details';
        m.querySelector('.nms-drill-subtitle').textContent = data.subtitle || '';
        m.querySelector('.nms-drill-back').hidden = history.length < 2;

        var columns = data.columns || [];
        var rows = data.rows || [];
        var rowLinks = data.row_links || [];
        var body = m.querySelector('.nms-drill-body');

        if (!rows.length) {
            body.innerHTML = '<div class="nms-drill-empty"><i class="fa-regular fa-folder-open"></i><p>No records for this selection.</p></div>';
        } else {
            var html = '<div class="nms-drill-table-wrap"><table class="data-table nms-drill-table" data-export-title="' + escapeHtml(data.title || 'Details') + '"><thead><tr>';
            columns.forEach(function (c) {
                html += '<th class="sortable">' + escapeHtml(c) + '</th>';
            });
            html += '</tr></thead><tbody>';
            rows.forEach(function (row, i) {
                var link = rowLinks[i];
                html += '<tr' + (link ? ' class="nms-drill-row-link" data-href="' + escapeHtml(link) + '" title="Click for details"' : '') + '>';
                (Array.isArray(row) ? row : Object.values(row)).forEach(function (cell) {
                    html += '<td>' + escapeHtml(cell) + '</td>';
                });
                html += '</tr>';
            });
            html += '</tbody></table></div>';
            body.innerHTML = html;

            body.querySelectorAll('.nms-drill-row-link').forEach(function (tr) {
                tr.addEventListener('click', function () {
                    if (data.row_links_navigate) {
                        window.location.href = tr.getAttribute('data-href');
                    } else {
                        open(tr.getAttribute('data-href'));
                    }
                });
            });

            var table = body.querySelector('table');
            if (window.initDataTableSort) {
                window.initDataTableSort(table);
            }
            if (window.initDataTableExport) {
                window.initDataTableExport(table);
            }
        }

        var footer = m.querySelector('.nms-drill-footer');
        footer.innerHTML = data.link
            ? '<a class="btn-add nms-drill-link" href="' + escapeHtml(data.link.url) + '">' + escapeHtml(data.link.label) + ' <i class="fa-solid fa-arrow-right"></i></a>'
            : '';
        footer.hidden = !data.link;
    }

    function open(url) {
        var m = ensureModal();
        history.push(url);
        m.hidden = false;
        document.body.classList.add('nms-drill-open');
        m.querySelector('#nmsDrillTitle').textContent = 'Loading…';
        m.querySelector('.nms-drill-subtitle').textContent = '';
        m.querySelector('.nms-drill-body').innerHTML = '<div class="nms-drill-empty"><i class="fa-solid fa-spinner fa-spin"></i><p>Loading details…</p></div>';
        m.querySelector('.nms-drill-footer').innerHTML = '';

        fetch(url, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('Unable to load details (' + response.status + ')');
                }
                return response.json();
            })
            .then(render)
            .catch(function (err) {
                m.querySelector('#nmsDrillTitle').textContent = 'Error';
                m.querySelector('.nms-drill-body').innerHTML = '<div class="nms-drill-empty"><i class="fa-solid fa-triangle-exclamation"></i><p>' + escapeHtml(err.message) + '</p></div>';
            });
    }

    /**
     * Make a Chart.js chart clickable. resolver(ctx) returns a drill-down URL (or null to ignore).
     */
    function bindChart(chart, resolver) {
        if (!chart || typeof resolver !== 'function') {
            return chart;
        }

        chart.options.onClick = function (evt, elements) {
            // Prefer the element directly under the pointer (correct series on multi-line charts),
            // then whatever Chart.js reported, then the nearest point.
            var points = chart.getElementsAtEventForMode(evt, 'nearest', { intersect: true }, true);
            if (!points || !points.length) {
                points = elements && elements.length
                    ? elements
                    : chart.getElementsAtEventForMode(evt, 'nearest', { intersect: false }, true);
            }
            if (!points || !points.length) {
                return;
            }

            var p = points[0];
            var dataset = chart.data.datasets[p.datasetIndex] || {};
            var url = resolver({
                index: p.index,
                datasetIndex: p.datasetIndex,
                datasetLabel: dataset.label,
                label: chart.data.labels ? chart.data.labels[p.index] : null,
                value: dataset.data ? dataset.data[p.index] : null,
            });

            if (url) {
                open(url);
            }
        };

        chart.options.onHover = function (evt, elements) {
            var target = evt.native ? evt.native.target : null;
            if (target) {
                target.style.cursor = elements && elements.length ? 'pointer' : 'default';
            }
        };

        chart.update('none');

        var canvas = chart.canvas;
        if (canvas && canvas.parentElement && !canvas.parentElement.querySelector('.nms-drill-hint')) {
            var hint = document.createElement('span');
            hint.className = 'nms-drill-hint';
            hint.innerHTML = '<i class="fa-solid fa-hand-pointer"></i> Click chart for details';
            canvas.parentElement.appendChild(hint);
        }

        return chart;
    }

    function withQuery(base, params) {
        var url = new URL(base, window.location.origin);
        Object.keys(params || {}).forEach(function (key) {
            if (params[key] !== null && params[key] !== undefined && params[key] !== '') {
                url.searchParams.set(key, params[key]);
            }
        });
        return url.toString();
    }

    window.NmsDrilldown = { open: open, close: close, bindChart: bindChart, url: withQuery };
})(window, document);
