/**
 * Adds an "Export" button (PDF / Excel) above every table.data-table.
 *
 * - Exports the rows currently visible (respects column filters and sorting).
 * - Tables with data-export-url export the full server-side dataset instead
 *   (used for paginated lists); current page query string is forwarded.
 * - Opt out per table with data-export="false"; skip a column with
 *   class "col-actions" or data-no-export on its <th>.
 * - Tables added later (AJAX reports, drill-down modals) are picked up automatically.
 */
(function () {
    'use strict';

    // Full route URL from the layout, so it works when the app runs in a sub-folder.
    var endpointMeta = document.querySelector('meta[name="export-table-url"]');
    var EXPORT_ENDPOINT = endpointMeta ? endpointMeta.getAttribute('content') : 'export/table';
    var SKIP_HEADER_TEXT = ['action', 'actions', ''];

    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    function cleanText(text) {
        return String(text || '').replace(/\s+/g, ' ').trim();
    }

    function cellText(cell) {
        var clone = cell.cloneNode(true);
        clone.querySelectorAll('button, form, script, style, .no-export, .export-ignore').forEach(function (el) {
            el.remove();
        });
        clone.querySelectorAll('input, select, textarea').forEach(function (el) {
            var original = cell.querySelector('[name="' + (el.getAttribute('name') || '') + '"]');
            var value = original ? original.value : el.value;
            el.replaceWith(document.createTextNode(el.type === 'checkbox' ? (el.checked ? 'Yes' : 'No') : (value || '')));
        });
        return cleanText(clone.textContent);
    }

    function exportableColumns(table) {
        var headerRow = table.tHead && table.tHead.rows[0];
        if (!headerRow) {
            return [];
        }

        var columns = [];
        var index = 0;
        Array.from(headerRow.cells).forEach(function (th) {
            var span = th.colSpan || 1;
            var label = cleanText(th.getAttribute('data-export-label') || th.textContent);
            var skip = th.classList.contains('col-actions')
                || th.hasAttribute('data-no-export')
                || SKIP_HEADER_TEXT.indexOf(label.toLowerCase()) !== -1;

            if (!skip) {
                columns.push({ index: index, label: label });
            }
            index += span;
        });

        return columns;
    }

    function collect(table) {
        var columns = exportableColumns(table);
        var rows = [];

        Array.from(table.tBodies).forEach(function (tbody) {
            Array.from(tbody.rows).forEach(function (row) {
                if (row.style.display === 'none' || row.hidden || row.classList.contains('no-sort-row') || row.classList.contains('no-export')) {
                    return;
                }
                if (row.cells.length === 1 && row.cells[0].colSpan > 1) {
                    return; // "No records" placeholder
                }

                rows.push(columns.map(function (col) {
                    var cell = row.cells[col.index];
                    return cell ? cellText(cell) : '';
                }));
            });
        });

        return { headers: columns.map(function (c) { return c.label; }), rows: rows };
    }

    function tableTitle(table) {
        if (table.dataset.exportTitle) {
            return table.dataset.exportTitle;
        }

        // Closest heading that precedes the table inside its card/section.
        var node = table.parentElement;
        for (var depth = 0; node && node !== document.body && depth < 6; depth++) {
            var preceding = Array.from(node.querySelectorAll('h2, h3, h4')).filter(function (h) {
                return !table.contains(h) && (h.compareDocumentPosition(table) & Node.DOCUMENT_POSITION_FOLLOWING);
            });
            if (preceding.length) {
                return cleanText(preceding[preceding.length - 1].textContent);
            }
            node = node.parentElement;
        }

        var h1 = document.querySelector('.page-title h1, h1');
        return h1 ? cleanText(h1.textContent) : (document.title || 'Export');
    }

    function tableMeta(table) {
        var meta = {};
        var page = document.querySelector('.page-title h1');
        if (page) {
            meta.Page = cleanText(page.textContent);
        }

        var scope = document.querySelector('[data-zone-scope-label]');
        if (scope && cleanText(scope.getAttribute('data-zone-scope-label'))) {
            meta.Scope = cleanText(scope.getAttribute('data-zone-scope-label'));
        }

        var filters = [];
        var filterRow = table.tHead && table.tHead.rows[1];
        if (filterRow) {
            var headers = table.tHead.rows[0].cells;
            Array.from(filterRow.cells).forEach(function (cell, i) {
                var input = cell.querySelector('input');
                if (input && input.value.trim() !== '' && headers[i]) {
                    filters.push(cleanText(headers[i].textContent) + ' contains "' + input.value.trim() + '"');
                }
            });
        }
        if (filters.length) {
            meta.Filters = filters.join('; ');
        }

        if (table.dataset.exportMeta) {
            meta.Info = table.dataset.exportMeta;
        }

        return meta;
    }

    function filenameFrom(response, fallback) {
        var disposition = response.headers.get('Content-Disposition') || '';
        var match = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(disposition);
        return match ? decodeURIComponent(match[1]) : fallback;
    }

    function setBusy(bar, busy) {
        var btn = bar.querySelector('.table-export-btn');
        if (!btn) {
            return;
        }
        btn.disabled = busy;
        btn.classList.toggle('is-busy', busy);
        btn.querySelector('.table-export-label').textContent = busy ? 'Exporting…' : 'Export';
    }

    function serverExport(table, format) {
        var url = new URL(table.dataset.exportUrl, window.location.origin);
        new URLSearchParams(window.location.search).forEach(function (value, key) {
            if (key !== 'page' && !url.searchParams.has(key)) {
                url.searchParams.set(key, value);
            }
        });
        url.searchParams.set('format', format);
        window.location.href = url.toString();
    }

    function clientExport(table, format, bar) {
        var data = collect(table);
        var title = tableTitle(table);

        setBusy(bar, true);

        fetch(EXPORT_ENDPOINT, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/octet-stream, application/json',
                'X-CSRF-TOKEN': csrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({
                format: format,
                title: title,
                headers: data.headers,
                rows: data.rows,
                meta: tableMeta(table),
            }),
        })
            .then(function (response) {
                if (!response.ok) {
                    return response.json().catch(function () { return {}; }).then(function (body) {
                        throw new Error(body.message || ('Export failed (' + response.status + ')'));
                    });
                }
                var name = filenameFrom(response, title + '.' + format);
                return response.blob().then(function (blob) { return { blob: blob, name: name }; });
            })
            .then(function (file) {
                var link = document.createElement('a');
                link.href = URL.createObjectURL(file.blob);
                link.download = file.name;
                document.body.appendChild(link);
                link.click();
                setTimeout(function () {
                    URL.revokeObjectURL(link.href);
                    link.remove();
                }, 1000);
            })
            .catch(function (err) {
                window.alert(err.message || 'Export failed.');
            })
            .finally(function () {
                setBusy(bar, false);
            });
    }

    function buildBar(table) {
        var bar = document.createElement('div');
        bar.className = 'table-export-bar';
        bar.innerHTML = ''
            + '<div class="table-export-menu">'
            + '<button type="button" class="table-export-btn" aria-haspopup="true" aria-expanded="false">'
            + '<i class="fa-solid fa-file-export"></i> <span class="table-export-label">Export</span> <i class="fa-solid fa-chevron-down table-export-caret"></i>'
            + '</button>'
            + '<div class="table-export-dropdown" role="menu">'
            + '<button type="button" role="menuitem" data-format="pdf"><i class="fa-solid fa-file-pdf" style="color:#dc2626"></i> PDF</button>'
            + '<button type="button" role="menuitem" data-format="xlsx"><i class="fa-solid fa-file-excel" style="color:#15803d"></i> Excel</button>'
            + '</div></div>';

        var menu = bar.querySelector('.table-export-menu');
        var trigger = bar.querySelector('.table-export-btn');

        trigger.addEventListener('click', function (e) {
            e.stopPropagation();
            var open = !menu.classList.contains('open');
            document.querySelectorAll('.table-export-menu.open').forEach(function (m) { m.classList.remove('open'); });
            menu.classList.toggle('open', open);
            trigger.setAttribute('aria-expanded', open ? 'true' : 'false');
        });

        bar.querySelectorAll('[data-format]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                menu.classList.remove('open');
                trigger.setAttribute('aria-expanded', 'false');
                var format = btn.getAttribute('data-format');
                if (table.dataset.exportUrl) {
                    serverExport(table, format);
                } else {
                    clientExport(table, format, bar);
                }
            });
        });

        return bar;
    }

    function initTable(table) {
        if (!table || table.dataset.exportInitialized === 'true' || table.dataset.export === 'false') {
            return;
        }
        if (table.classList.contains('data-table--nested') || table.closest('.no-table-export')) {
            return;
        }
        if (!table.tHead || !table.tHead.rows.length) {
            return;
        }

        table.dataset.exportInitialized = 'true';
        var bar = buildBar(table);

        var anchor = table;
        var parent = table.parentElement;
        if (parent && parent.children.length === 1 && parent !== document.body) {
            anchor = parent; // keep the button outside horizontal-scroll wrappers
        }
        anchor.parentNode.insertBefore(bar, anchor);
    }

    function initAll(root) {
        (root || document).querySelectorAll('table.data-table').forEach(initTable);
    }

    window.initDataTableExport = initTable;
    window.initAllDataTableExports = initAll;

    document.addEventListener('click', function () {
        document.querySelectorAll('.table-export-menu.open').forEach(function (m) { m.classList.remove('open'); });
    });

    document.addEventListener('DOMContentLoaded', function () {
        initAll(document);

        if (window.MutationObserver) {
            var pending = false;
            new MutationObserver(function () {
                if (pending) {
                    return;
                }
                pending = true;
                window.requestAnimationFrame(function () {
                    pending = false;
                    initAll(document);
                });
            }).observe(document.body, { childList: true, subtree: true });
        }
    });
})();
