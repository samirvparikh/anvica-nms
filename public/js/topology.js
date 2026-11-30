/**
 * Live topology window: vis-network graph polled every N seconds.
 * Node colour = device status, link colour = interface status / utilisation.
 */
document.addEventListener('DOMContentLoaded', function () {
    'use strict';

    var cfg = window.NmsTopologyConfig || {};
    var container = document.getElementById('topologyCanvas');
    if (!container || !cfg.dataUrl) {
        return;
    }

    var STATUS_LABEL = { up: 'Up', warning: 'Warning', down: 'Down', unknown: 'No data', critical: 'Critical' };
    var nodesDs = window.vis ? new vis.DataSet([]) : null;
    var edgesDs = window.vis ? new vis.DataSet([]) : null;
    var network = null;
    var latest = { nodes: [], edges: [] };
    var selected = null;
    var timer = null;
    var firstLoad = true;

    var el = {
        panel: document.getElementById('topoPanel'),
        updated: document.getElementById('topoUpdated'),
        empty: document.getElementById('topoEmpty'),
        search: document.getElementById('topoSearch'),
        nodeList: document.getElementById('topoNodeList'),
        statusFilter: document.getElementById('topoStatusFilter'),
        zoneFilter: document.getElementById('topoZoneFilter'),
        auto: document.getElementById('topoAutoRefresh'),
        tableBody: document.getElementById('nodeStatusBody'),
    };

    function esc(v) {
        return String(v === null || v === undefined ? '' : v)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function badge(status) {
        var cls = { up: 'up', warning: 'warning', down: 'down', critical: 'down', unknown: 'inactive' }[status] || 'inactive';
        return '<span class="status-badge ' + cls + '">' + esc(STATUS_LABEL[status] || status) + '</span>';
    }

    function nodeVisible(n) {
        var status = el.statusFilter ? el.statusFilter.value : '';
        var zone = el.zoneFilter ? el.zoneFilter.value : '';
        if (status && n.status !== status) return false;
        if (zone && String(n.zone || '__none') !== zone) return false;
        return true;
    }

    function toVisNode(n) {
        var item = {
            id: n.id,
            label: n.label,
            title: n.label + ' [' + (n.type || (window.NmsDeviceIcons ? NmsDeviceIcons.label(n.icon) : 'Device')) + ']' + '\n' + (n.ip || '') + '\nStatus: ' + (STATUS_LABEL[n.status] || n.status)
                + (n.cpu !== null && n.cpu !== undefined ? '\nCPU: ' + n.cpu + '%' : '')
                + (n.ram !== null && n.ram !== undefined ? '\nRAM: ' + n.ram + '%' : '')
                + (n.last_seen ? '\nLast seen: ' + n.last_seen : ''),
            font: { color: '#0f172a', size: 13, face: 'Inter', strokeWidth: 3, strokeColor: '#ffffff' },
            hidden: !nodeVisible(n),
        };
        if (window.NmsDeviceIcons) {
            // Device picture (router / switch / cctv / ap / ups ...) coloured by status.
            item.shape = 'image';
            item.image = NmsDeviceIcons.dataUri(NmsDeviceIcons.badge(n.icon, n.color, { ring: n.status === 'down' ? '#7f1d1d' : '#ffffff' }));
            item.size = n.status === 'down' ? 26 : 22;
            item.shapeProperties = { interpolation: true };
        } else {
            item.shape = 'dot';
            item.size = n.status === 'down' ? 20 : 16;
            item.color = { background: n.color, border: '#ffffff' };
            item.borderWidth = 3;
        }
        if (n.x !== null && n.y !== null && n.x !== undefined) {
            item.x = n.x;
            item.y = n.y;
        }
        return item;
    }

    function toVisEdge(e) {
        var util = e.utilization !== null && e.utilization !== undefined ? e.utilization + '%' : '';
        return {
            id: e.id,
            from: e.from,
            to: e.to,
            color: { color: e.color, highlight: e.color, hover: e.color },
            width: e.width,
            dashes: e.dashes,
            label: util,
            font: { size: 10, color: '#334155', strokeWidth: 3, strokeColor: '#ffffff', align: 'top' },
            title: (e.source_name || '') + (e.source_interface ? ' [' + e.source_interface + ']' : '')
                + ' ↔ ' + (e.target_name || '') + (e.target_interface ? ' [' + e.target_interface + ']' : '')
                + '\n' + e.link_type_label + (e.capacity_mbps ? ' · ' + e.capacity_mbps + ' Mbps' : '')
                + '\nStatus: ' + (STATUS_LABEL[e.status] || e.status) + ' — ' + e.reason
                + (e.throughput_mbps !== null ? '\nThroughput: ' + e.throughput_mbps + ' Mbps' : ''),
            smooth: { type: 'continuous' },
        };
    }

    function initNetwork() {
        if (network || !window.vis) {
            return;
        }

        network = new vis.Network(container, { nodes: nodesDs, edges: edgesDs }, {
            autoResize: true,
            interaction: { hover: true, tooltipDelay: 150, navigationButtons: false, keyboard: false },
            physics: {
                enabled: true,
                solver: 'forceAtlas2Based',
                forceAtlas2Based: { gravitationalConstant: -60, springLength: 140, avoidOverlap: 0.6 },
                stabilization: { iterations: 250 },
            },
            edges: { selectionWidth: 2 },
        });

        // After the initial layout, freeze it so live refreshes never move nodes around.
        network.once('stabilizationIterationsDone', function () {
            network.setOptions({ physics: false });
            network.fit({ animation: false });
        });

        network.on('click', function (params) {
            if (params.nodes.length) {
                selected = { kind: 'node', id: params.nodes[0] };
            } else if (params.edges.length) {
                selected = { kind: 'edge', id: params.edges[0] };
            } else {
                selected = null;
            }
            renderPanel();
        });

        network.on('doubleClick', function (params) {
            if (params.nodes.length) {
                var node = latest.nodes.find(function (n) { return n.id === params.nodes[0]; });
                if (node && node.report_url) {
                    window.location.href = node.report_url;
                }
            }
        });
    }

    function renderPanel() {
        if (!el.panel) return;

        if (!selected) {
            el.panel.innerHTML = '<div class="topo-panel-empty"><i class="fa-solid fa-hand-pointer"></i><p>Click a node or link to see its live status.</p></div>';
            return;
        }

        if (selected.kind === 'node') {
            var n = latest.nodes.find(function (x) { return x.id === selected.id; });
            if (!n) { selected = null; return renderPanel(); }
            var links = latest.edges.filter(function (e) { return e.from === n.id || e.to === n.id; });
            var headIcon = window.NmsDeviceIcons
                ? '<span class="topo-panel-icon">' + NmsDeviceIcons.badge(n.icon, n.color) + '</span>'
                : '<span class="topo-dot" style="background:' + esc(n.color) + '"></span>';
            el.panel.innerHTML = ''
                + '<div class="topo-panel-head">' + headIcon + '<h4>' + esc(n.label) + '</h4></div>'
                + '<dl class="topo-dl">'
                + '<dt>Status</dt><dd>' + badge(n.status) + ' <small>(' + esc(n.health) + ')</small></dd>'
                + '<dt>IP</dt><dd>' + esc(n.ip || '—') + '</dd>'
                + '<dt>Type</dt><dd>' + esc(n.type || '—') + '</dd>'
                + '<dt>Zone</dt><dd>' + esc(n.zone || '—') + '</dd>'
                + '<dt>Cluster</dt><dd>' + esc(n.cluster || '—') + '</dd>'
                + '<dt>Location</dt><dd>' + esc(n.location || '—') + '</dd>'
                + '<dt>GPS</dt><dd>' + (n.lat !== null && n.lat !== undefined
                    ? esc(n.lat.toFixed(6) + ', ' + n.lng.toFixed(6)) + ' <a href="https://www.google.com/maps?q=' + n.lat + ',' + n.lng + '" target="_blank" rel="noopener" title="Open in Google Maps"><i class="fa-solid fa-up-right-from-square"></i></a>'
                    : '<span class="topo-muted">Not set</span>') + '</dd>'
                + '<dt>API mode</dt><dd>' + esc(n.mode) + '</dd>'
                + '<dt>CPU / RAM</dt><dd>' + esc(n.cpu !== null ? n.cpu + '%' : '—') + ' / ' + esc(n.ram !== null ? n.ram + '%' : '—') + '</dd>'
                + '<dt>Last seen</dt><dd>' + esc(n.last_seen || 'Never') + (n.last_seen_ago ? ' <small>(' + esc(n.last_seen_ago) + ')</small>' : '') + '</dd>'
                + '</dl>'
                + '<h5 class="topo-panel-sub">Links (' + links.length + ')</h5>'
                + (links.length ? '<ul class="topo-link-list">' + links.map(function (e) {
                    var other = e.from === n.id ? e.target_name : e.source_name;
                    return '<li><span class="topo-dot" style="background:' + esc(e.color) + '"></span>' + esc(other)
                        + ' <small>' + esc(e.reason) + '</small></li>';
                }).join('') + '</ul>' : '<p class="topo-muted">No links.</p>')
                + '<a class="btn-add topo-panel-btn" href="' + esc(n.report_url) + '"><i class="fa-solid fa-chart-line"></i> Open device report</a>';
            return;
        }

        var e = latest.edges.find(function (x) { return x.id === selected.id; });
        if (!e) { selected = null; return renderPanel(); }
        el.panel.innerHTML = ''
            + '<div class="topo-panel-head"><span class="topo-dot" style="background:' + esc(e.color) + '"></span><h4>Link</h4></div>'
            + '<dl class="topo-dl">'
            + '<dt>Status</dt><dd>' + badge(e.status) + '</dd>'
            + '<dt>Reason</dt><dd>' + esc(e.reason) + '</dd>'
            + '<dt>From</dt><dd>' + esc(e.source_name) + (e.source_interface ? ' <small>[' + esc(e.source_interface) + ']</small>' : '') + '</dd>'
            + '<dt>To</dt><dd>' + esc(e.target_name) + (e.target_interface ? ' <small>[' + esc(e.target_interface) + ']</small>' : '') + '</dd>'
            + '<dt>Type</dt><dd>' + esc(e.link_type_label) + '</dd>'
            + '<dt>Capacity</dt><dd>' + esc(e.capacity_mbps ? e.capacity_mbps + ' Mbps' : '—') + '</dd>'
            + '<dt>Throughput</dt><dd>' + esc(e.throughput_mbps !== null ? e.throughput_mbps + ' Mbps' : '—') + '</dd>'
            + '<dt>Utilisation</dt><dd>' + esc(e.utilization !== null ? e.utilization + '%' : '—') + '</dd>'
            + (e.label ? '<dt>Label</dt><dd>' + esc(e.label) + '</dd>' : '')
            + '</dl>';
    }

    function renderTable(nodes) {
        if (!el.tableBody) return;
        var visible = nodes.filter(nodeVisible);
        if (!visible.length) {
            el.tableBody.innerHTML = '<tr class="no-sort-row"><td colspan="10" style="text-align:center;padding:1.5rem;color:var(--text-muted);">No nodes match.</td></tr>';
            return;
        }
        el.tableBody.innerHTML = visible.map(function (n) {
            var icon = window.NmsDeviceIcons ? '<span class="topo-row-icon">' + NmsDeviceIcons.badge(n.icon, n.color) + '</span>' : '';
            return '<tr data-node-id="' + n.id + '" class="topo-row">'
                + '<td>' + icon + '<strong>' + esc(n.label) + '</strong></td>'
                + '<td>' + esc(n.ip || '—') + '</td>'
                + '<td>' + badge(n.status) + '</td>'
                + '<td>' + esc(n.zone || '—') + '</td>'
                + '<td>' + esc(n.cluster || '—') + '</td>'
                + '<td>' + esc(n.location || '—') + '</td>'
                + '<td>' + esc(n.mode) + '</td>'
                + '<td>' + esc(n.cpu !== null ? n.cpu : '—') + '</td>'
                + '<td>' + esc(n.ram !== null ? n.ram : '—') + '</td>'
                + '<td>' + esc(n.last_seen || 'Never') + '</td>'
                + '</tr>';
        }).join('');

        var table = el.tableBody.closest('table');
        if (window.resetDataTableFilters && table && table.dataset.filterInitialized === 'true') {
            // keep user-typed column filters applied after a refresh
            table.querySelectorAll('input.data-table-filter-input').forEach(function (input) {
                input.dispatchEvent(new Event('input'));
            });
        }
    }

    function populateFilters(nodes) {
        if (el.zoneFilter) {
            var current = el.zoneFilter.value;
            var zones = Array.from(new Set(nodes.map(function (n) { return n.zone || '__none'; }))).sort();
            el.zoneFilter.innerHTML = '<option value="">All zones</option>' + zones.map(function (z) {
                return '<option value="' + esc(z) + '"' + (z === current ? ' selected' : '') + '>' + esc(z === '__none' ? 'Unassigned' : z) + '</option>';
            }).join('');
        }
        if (el.nodeList) {
            el.nodeList.innerHTML = nodes.map(function (n) {
                return '<option value="' + esc(n.label) + '">' + esc(n.ip || '') + '</option>';
            }).join('');
        }
    }

    function renderSummary(summary) {
        document.querySelectorAll('#topoSummary [data-k]').forEach(function (node) {
            var key = node.getAttribute('data-k');
            node.textContent = summary[key] !== undefined ? summary[key] : '0';
        });
    }

    function apply(data) {
        latest = data;
        initNetwork();

        if (nodesDs) {
            var nodeItems = data.nodes.map(toVisNode);
            var nodeIds = nodeItems.map(function (n) { return n.id; });
            nodesDs.remove(nodesDs.getIds().filter(function (id) { return nodeIds.indexOf(id) === -1; }));
            if (!firstLoad) {
                // Keep current on-screen positions; only refresh colour / tooltip / visibility.
                nodeItems.forEach(function (n) { delete n.x; delete n.y; });
            }
            nodesDs.update(nodeItems);

            var edgeItems = data.edges.map(toVisEdge);
            var edgeIds = edgeItems.map(function (e) { return e.id; });
            edgesDs.remove(edgesDs.getIds().filter(function (id) { return edgeIds.indexOf(id) === -1; }));
            edgesDs.update(edgeItems);

            if (firstLoad) {
                var allPlaced = data.nodes.length > 0 && data.nodes.every(function (n) { return n.x !== null && n.x !== undefined; });
                if (allPlaced && network) {
                    network.setOptions({ physics: false });
                    network.fit({ animation: false });
                }
            }
        }

        if (el.empty) el.empty.hidden = data.nodes.length > 0;
        renderSummary(data.summary || {});
        renderTable(data.nodes);
        renderPanel();
        if (firstLoad) populateFilters(data.nodes);
        if (el.updated) el.updated.textContent = 'Updated ' + new Date().toLocaleTimeString();
        firstLoad = false;
        document.dispatchEvent(new CustomEvent('nms:topology-data', { detail: data }));
    }

    function load() {
        return fetch(cfg.dataUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(function (r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            })
            .then(apply)
            .catch(function (err) {
                if (el.updated) el.updated.textContent = 'Update failed (' + err.message + ')';
            });
    }

    function schedule() {
        clearInterval(timer);
        if (el.auto && el.auto.checked) {
            timer = setInterval(function () {
                if (!document.hidden) load();
            }, cfg.refreshMs || 15000);
        }
    }

    function refilter() {
        if (nodesDs) {
            nodesDs.update(latest.nodes.map(function (n) { return { id: n.id, hidden: !nodeVisible(n) }; }));
        }
        renderTable(latest.nodes);
        document.dispatchEvent(new CustomEvent('nms:topology-filter'));
    }

    function geoActive() {
        return window.NmsGeoMap && window.NmsGeoMap.active();
    }

    function selectNode(id, focus) {
        selected = { kind: 'node', id: id };
        renderPanel();
        if (geoActive()) {
            window.NmsGeoMap.focusNode(id);
        } else if (network && focus) {
            network.selectNodes([id]);
            network.focus(id, { scale: 1.3, animation: { duration: 500 } });
        }
    }

    // Shared with the live geographic map (geo-map.js).
    window.NmsTopology = {
        nodeVisible: nodeVisible,
        data: function () { return latest; },
        selectNode: function (id) { selected = { kind: 'node', id: id }; renderPanel(); },
        selectEdge: function (id) { selected = { kind: 'edge', id: id }; renderPanel(); },
        reload: load,
        shown: function () {
            if (!network) return;
            network.redraw();
            network.fit({ animation: false });
        },
    };

    if (el.statusFilter) el.statusFilter.addEventListener('change', refilter);
    if (el.zoneFilter) el.zoneFilter.addEventListener('change', refilter);
    if (el.auto) el.auto.addEventListener('change', schedule);

    document.getElementById('topoRefresh')?.addEventListener('click', load);
    document.getElementById('topoFit')?.addEventListener('click', function () {
        if (geoActive()) {
            window.NmsGeoMap.fit();
        } else if (network) {
            network.fit({ animation: true });
        }
    });

    if (el.search) {
        el.search.addEventListener('change', function () {
            var q = el.search.value.trim().toLowerCase();
            if (!q) return;
            var match = latest.nodes.find(function (n) {
                return String(n.label).toLowerCase() === q || String(n.ip || '').toLowerCase() === q;
            }) || latest.nodes.find(function (n) {
                return String(n.label).toLowerCase().indexOf(q) !== -1 || String(n.ip || '').indexOf(q) !== -1;
            });
            if (match) {
                selectNode(match.id, true);
            }
        });
    }

    if (el.tableBody) {
        el.tableBody.addEventListener('click', function (e) {
            var row = e.target.closest('tr[data-node-id]');
            if (!row) return;
            selectNode(parseInt(row.getAttribute('data-node-id'), 10), true);
            (document.querySelector('.topo-main') || container).scrollIntoView({ behavior: 'smooth', block: 'center' });
        });
    }

    var saveBtn = document.getElementById('topoSaveLayout');
    if (saveBtn && cfg.savePositionsUrl) {
        saveBtn.addEventListener('click', function () {
            if (!network) return;
            var positions = network.getPositions();
            var payload = Object.keys(positions).map(function (id) {
                return { id: parseInt(id, 10), x: Math.round(positions[id].x * 100) / 100, y: Math.round(positions[id].y * 100) / 100 };
            });
            saveBtn.disabled = true;
            fetch(cfg.savePositionsUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
                },
                body: JSON.stringify({ positions: payload }),
            })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (el.updated) el.updated.textContent = 'Layout saved (' + (res.saved || 0) + ' nodes)';
                })
                .catch(function () { window.alert('Could not save layout.'); })
                .finally(function () { saveBtn.disabled = false; });
        });
    }

    // Interface suggestions in the "Add link" form.
    function bindIfaceSuggest(selectId, listId) {
        var select = document.getElementById(selectId);
        var list = document.getElementById(listId);
        if (!select || !list) return;
        function fill() {
            var items = (cfg.interfaces || {})[select.value] || [];
            list.innerHTML = items.map(function (name) { return '<option value="' + esc(name) + '">'; }).join('');
        }
        select.addEventListener('change', fill);
        fill();
    }
    bindIfaceSuggest('source_device_id', 'srcIfaceList');
    bindIfaceSuggest('target_device_id', 'dstIfaceList');

    if (!window.vis) {
        container.innerHTML = '<div class="topo-empty"><i class="fa-solid fa-plug-circle-xmark"></i><p>Topology library failed to load (check internet access to unpkg.com). Node status table below still updates live.</p></div>';
    }

    load().then(schedule);
});
