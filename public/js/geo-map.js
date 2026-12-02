/**
 * Live geographic map: every device is pinned at its installed location
 * (asset "GPS Coordinates"), drawn with its device-type icon and coloured by live status.
 * Links between placed devices are drawn as coloured lines (same colours as the topology).
 *
 * Data comes from topology.js (event "nms:topology-data"), so both views refresh together.
 * Admins can drag pins ("Edit locations") or place devices that have no GPS yet.
 */
document.addEventListener('DOMContentLoaded', function () {
    'use strict';

    var cfg = window.NmsTopologyConfig || {};
    var wrap = document.getElementById('geoMapWrap');
    var mapEl = document.getElementById('geoMap');
    var topoWrap = document.getElementById('topoCanvasWrap');
    if (!wrap || !mapEl || !topoWrap) {
        return;
    }

    var STATUS_LABEL = { up: 'Up', warning: 'Warning', down: 'Down', unknown: 'No data', critical: 'Critical' };
    var STATUS_COLOR = { down: '#dc2626', warning: '#f59e0b', unknown: '#94a3b8', up: '#22c55e' };

    var el = {
        tabs: document.querySelectorAll('[data-map-view]'),
        unplaced: document.getElementById('geoUnplaced'),
        hint: document.getElementById('geoPlaceHint'),
        editToggle: document.getElementById('geoEditToggle'),
        saveLayout: document.getElementById('topoSaveLayout'),
        updated: document.getElementById('topoUpdated'),
    };

    var map = null;
    var markerLayer = null;
    var linkLayer = null;
    var markers = {};          // node id -> L.Marker
    var markerKeys = {};       // node id -> "icon|status|label" (to skip needless icon rebuilds)
    var data = { nodes: [], edges: [] };
    var fitted = false;
    var editMode = false;
    var placingId = null;
    var currentView = null;
    var unplacedOpen = true;

    function esc(v) {
        return String(v === null || v === undefined ? '' : v)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function placed(n) {
        return n.lat !== null && n.lat !== undefined && n.lng !== null && n.lng !== undefined;
    }

    function visible(n) {
        return window.NmsTopology ? window.NmsTopology.nodeVisible(n) : true;
    }

    function csrf() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    /* ---------------------------------------------------------------- map */

    function initMap() {
        if (map) {
            return true;
        }
        if (!window.L) {
            mapEl.innerHTML = '<div class="topo-empty"><i class="fa-solid fa-plug-circle-xmark"></i>'
                + '<p>Map library failed to load (check internet access to unpkg.com).</p></div>';
            return false;
        }

        var center = cfg.mapCenter || [22.5, 78.9];
        map = L.map(mapEl, { zoomControl: true, worldCopyJump: true }).setView(center, cfg.mapZoom || 5);

        var street = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; OpenStreetMap contributors',
        });
        var satellite = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
            maxZoom: 19,
            attribution: 'Imagery &copy; Esri',
        });
        var satelliteLabels = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}', {
            maxZoom: 19,
        });
        street.addTo(map);
        L.control.layers({ Street: street, Satellite: L.layerGroup([satellite, satelliteLabels]) }, null, { position: 'topright' }).addTo(map);
        L.control.scale({ imperial: false }).addTo(map);

        linkLayer = L.layerGroup().addTo(map);
        markerLayer = L.markerClusterGroup
            ? L.markerClusterGroup({
                maxClusterRadius: 45,
                spiderfyOnMaxZoom: true,
                showCoverageOnHover: false,
                iconCreateFunction: clusterIcon,
            })
            : L.layerGroup();
        markerLayer.addTo(map);

        map.on('zoomend', function () {
            mapEl.classList.toggle('geo-show-labels', map.getZoom() >= 13);
        });

        map.on('click', function (e) {
            if (placingId !== null) {
                savePosition(placingId, e.latlng.lat, e.latlng.lng);
                stopPlacing();
            }
        });

        return true;
    }

    /**
     * Cluster = donut split by status (each slice in its status colour), total in the centre,
     * and one coloured count bubble per status underneath.
     */
    function clusterIcon(cluster) {
        var counts = { down: 0, warning: 0, unknown: 0, up: 0 };
        cluster.getAllChildMarkers().forEach(function (m) {
            var s = m.options.nmsStatus;
            counts[counts.hasOwnProperty(s) ? s : 'unknown']++;
        });
        var total = cluster.getChildCount();
        var order = ['down', 'warning', 'unknown', 'up'];
        var present = order.filter(function (s) { return counts[s] > 0; });

        // Donut slices (stroke-dasharray on a circle, starting at 12 o'clock).
        var r = 18;
        var circ = 2 * Math.PI * r;
        var offset = 0;
        var slices = present.map(function (s) {
            var len = circ * counts[s] / total;
            var gap = present.length > 1 ? Math.min(1.5, len / 3) : 0;
            var seg = '<circle cx="24" cy="24" r="' + r + '" fill="none" stroke="' + STATUS_COLOR[s] + '" stroke-width="8"'
                + ' stroke-dasharray="' + Math.max(0, len - gap).toFixed(2) + ' ' + (circ - Math.max(0, len - gap)).toFixed(2) + '"'
                + ' stroke-dashoffset="' + (-offset).toFixed(2) + '" transform="rotate(-90 24 24)"/>';
            offset += len;
            return seg;
        }).join('');

        var donut = '<svg width="48" height="48" viewBox="0 0 48 48">'
            + '<circle cx="24" cy="24" r="23" fill="#fff"/>'
            + slices
            + '<text x="24" y="24" text-anchor="middle" dominant-baseline="central" font-family="Inter, Segoe UI, Arial, sans-serif" font-size="13" font-weight="700" fill="#0f172a">' + total + '</text>'
            + '</svg>';

        var chips = '<span class="geo-cluster-chips">' + present.map(function (s) {
            return '<b style="background:' + STATUS_COLOR[s] + '">' + counts[s] + '</b>';
        }).join('') + '</span>';

        var title = present.map(function (s) { return counts[s] + ' ' + STATUS_LABEL[s]; }).join(', ');
        var chipWidth = Math.max(48, present.length * 24);

        return L.divIcon({
            className: 'geo-cluster' + (counts.down ? ' has-down' : ''),
            html: '<span class="geo-cluster-inner" title="' + esc(title) + '">' + donut + chips + '</span>',
            iconSize: [chipWidth, 70],
            iconAnchor: [chipWidth / 2, 24],
        });
    }

    function markerIcon(n) {
        var pin = window.NmsDeviceIcons ? NmsDeviceIcons.pin(n.icon, n.color) : '';
        return L.divIcon({
            className: 'geo-marker geo-status-' + n.status,
            html: (n.status === 'down' ? '<span class="geo-pulse"></span>' : '')
                + pin
                + '<span class="geo-marker-label">' + esc(n.label) + '</span>',
            iconSize: [44, 56],
            iconAnchor: [22, 54],
            tooltipAnchor: [0, -50],
            popupAnchor: [0, -50],
        });
    }

    function tooltipHtml(n) {
        return '<strong>' + esc(n.label) + '</strong><br>'
            + esc(n.type || (window.NmsDeviceIcons ? NmsDeviceIcons.label(n.icon) : '')) + (n.ip ? ' · ' + esc(n.ip) : '') + '<br>'
            + 'Status: <b style="color:' + esc(n.color) + '">' + esc(STATUS_LABEL[n.status] || n.status) + '</b>'
            + (n.location ? '<br>' + esc(n.location) : '');
    }

    function buildMarker(n) {
        var marker = L.marker([n.lat, n.lng], {
            icon: markerIcon(n),
            nmsStatus: n.status,
            nmsId: n.id,
            draggable: false,
            riseOnHover: true,
            keyboard: false,
        });
        marker.bindTooltip(tooltipHtml(n), { direction: 'top', className: 'geo-tooltip' });
        marker.on('click', function () {
            if (window.NmsTopology) window.NmsTopology.selectNode(n.id);
            if (editMode && cfg.geoPositionUrl) {
                L.popup({ offset: [0, -48] })
                    .setLatLng(marker.getLatLng())
                    .setContent('<div class="geo-popup"><strong>' + esc(n.label) + '</strong><br><small>Drag the pin to move it.</small><br>'
                        + '<button type="button" class="geo-remove-btn" data-id="' + n.id + '"><i class="fa-solid fa-location-pin-lock"></i> Remove from map</button></div>')
                    .openOn(map);
            }
        });
        marker.on('dragend', function () {
            var ll = marker.getLatLng();
            savePosition(n.id, ll.lat, ll.lng);
        });
        return marker;
    }

    function render() {
        if (!map) {
            renderUnplaced();
            return;
        }

        var seen = {};
        data.nodes.forEach(function (n) {
            if (!placed(n) || !visible(n)) {
                return;
            }
            seen[n.id] = true;
            var key = [n.icon, n.status, n.label, n.color].join('|');
            var marker = markers[n.id];

            if (!marker) {
                marker = buildMarker(n);
                markers[n.id] = marker;
                markerKeys[n.id] = key;
                markerLayer.addLayer(marker);
            } else {
                if (!markerLayer.hasLayer(marker)) {
                    markerLayer.addLayer(marker);
                }
                var ll = marker.getLatLng();
                if (ll.lat !== n.lat || ll.lng !== n.lng) {
                    marker.setLatLng([n.lat, n.lng]);
                }
                if (markerKeys[n.id] !== key) {
                    marker.options.nmsStatus = n.status;
                    marker.setIcon(markerIcon(n));
                    markerKeys[n.id] = key;
                    if (markerLayer.refreshClusters) markerLayer.refreshClusters(marker);
                }
                marker.setTooltipContent(tooltipHtml(n));
            }
            if (marker.dragging) {
                editMode ? marker.dragging.enable() : marker.dragging.disable();
            }
        });

        Object.keys(markers).forEach(function (id) {
            if (!seen[id]) {
                markerLayer.removeLayer(markers[id]);
                if (!data.nodes.some(function (n) { return String(n.id) === id && placed(n); })) {
                    delete markers[id];
                    delete markerKeys[id];
                }
            }
        });

        renderLinks();
        renderUnplaced();

        if (!fitted && currentView === 'geo') {
            fit(false);
        }
    }

    function renderLinks() {
        linkLayer.clearLayers();
        var byId = {};
        data.nodes.forEach(function (n) { byId[n.id] = n; });

        (data.edges || []).forEach(function (e) {
            var a = byId[e.from];
            var b = byId[e.to];
            if (!a || !b || !placed(a) || !placed(b) || !visible(a) || !visible(b)) {
                return;
            }
            var line = L.polyline([[a.lat, a.lng], [b.lat, b.lng]], {
                color: e.color,
                weight: Math.max(3, e.width || 3),
                opacity: 0.9,
                dashArray: e.dashes ? '8 8' : null,
                className: 'geo-link geo-link-' + e.status,
            });
            line.bindTooltip(esc(e.source_name) + ' ↔ ' + esc(e.target_name) + '<br>'
                + esc(STATUS_LABEL[e.status] || e.status) + ' — ' + esc(e.reason)
                + (e.utilization !== null && e.utilization !== undefined ? '<br>Utilisation ' + e.utilization + '%' : ''), { sticky: true, className: 'geo-tooltip' });
            line.on('click', function () {
                if (window.NmsTopology) window.NmsTopology.selectEdge(e.id);
            });
            linkLayer.addLayer(line);
        });
    }

    function renderUnplaced() {
        if (!el.unplaced) return;
        var list = data.nodes.filter(function (n) { return !placed(n) && visible(n); });
        if (!list.length) {
            el.unplaced.hidden = true;
            return;
        }
        el.unplaced.hidden = false;
        var canPlace = !!cfg.geoPositionUrl;

        el.unplaced.innerHTML = ''
            + '<button type="button" class="geo-unplaced-head" data-toggle-unplaced>'
            + '<i class="fa-solid fa-location-crosshairs"></i> Not on map <span class="geo-count">' + list.length + '</span>'
            + '<i class="fa-solid fa-chevron-' + (unplacedOpen ? 'up' : 'down') + ' geo-caret"></i></button>'
            + (unplacedOpen ? '<div class="geo-unplaced-body">'
                + '<p class="geo-unplaced-note">' + (canPlace
                    ? 'Click <b>Place</b>, then click the installed location on the map. Or set <i>GPS Coordinates</i> in the asset form.'
                    : 'GPS coordinates not set for these devices.') + '</p>'
                + '<ul>' + list.map(function (n) {
                    return '<li class="' + (placingId === n.id ? 'is-placing' : '') + '" data-node-row="' + n.id + '">'
                        + '<span class="geo-mini-icon">' + (window.NmsDeviceIcons ? NmsDeviceIcons.badge(n.icon, n.color) : '') + '</span>'
                        + '<span class="geo-unplaced-name">' + esc(n.label) + '<small>' + esc(n.location || n.ip || '') + '</small></span>'
                        + (canPlace ? '<button type="button" class="geo-place-btn" data-place="' + n.id + '">' + (placingId === n.id ? 'Cancel' : 'Place') + '</button>' : '')
                        + '</li>';
                }).join('') + '</ul></div>' : '');
    }

    function fit(animate) {
        if (!map) return;
        var points = [];
        data.nodes.forEach(function (n) {
            if (placed(n) && visible(n)) points.push([n.lat, n.lng]);
        });
        if (!points.length) {
            return;
        }
        fitted = true;
        if (points.length === 1) {
            map.setView(points[0], 15, { animate: animate });
        } else {
            map.fitBounds(L.latLngBounds(points).pad(0.15), { maxZoom: 16, animate: animate });
        }
    }

    function focusNode(id) {
        var marker = markers[id];
        if (!map) return;
        if (!marker) {
            var row = el.unplaced && el.unplaced.querySelector('[data-node-row="' + id + '"]');
            if (row) {
                row.classList.add('is-flash');
                setTimeout(function () { row.classList.remove('is-flash'); }, 1500);
            }
            return;
        }
        var open = function () { marker.openTooltip(); };
        if (markerLayer.zoomToShowLayer) {
            markerLayer.zoomToShowLayer(marker, open);
        } else {
            map.setView(marker.getLatLng(), Math.max(map.getZoom(), 16));
            open();
        }
    }

    /* ---------------------------------------------------------- placement */

    function startPlacing(id) {
        if (!map) return;
        placingId = id;
        mapEl.classList.add('geo-placing');
        var n = data.nodes.find(function (x) { return x.id === id; });
        if (el.hint) {
            el.hint.hidden = false;
            el.hint.innerHTML = '<i class="fa-solid fa-hand-pointer"></i> Click on the map where <b>' + esc(n ? n.label : 'the device')
                + '</b> is installed. <button type="button" data-cancel-place>Cancel</button>';
        }
        renderUnplaced();
    }

    function stopPlacing() {
        placingId = null;
        mapEl.classList.remove('geo-placing');
        if (el.hint) el.hint.hidden = true;
        renderUnplaced();
    }

    function savePosition(id, lat, lng) {
        if (!cfg.geoPositionUrl) return;
        var body = lat === null ? { id: id, lat: null, lng: null } : { id: id, lat: Math.round(lat * 1e6) / 1e6, lng: Math.round(lng * 1e6) / 1e6 };

        fetch(cfg.geoPositionUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
            body: JSON.stringify(body),
        })
            .then(function (r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            })
            .then(function () {
                var n = data.nodes.find(function (x) { return x.id === id; });
                if (n) {
                    n.lat = body.lat;
                    n.lng = body.lng;
                }
                if (el.updated) el.updated.textContent = body.lat === null ? 'Location removed' : 'Location saved';
                render();
            })
            .catch(function (err) {
                window.alert('Could not save location (' + err.message + ').');
                render();
            });
    }

    /* --------------------------------------------------------------- view */

    function setView(view) {
        currentView = view;
        var geo = view === 'geo';
        wrap.hidden = !geo;
        topoWrap.hidden = geo;
        el.tabs.forEach(function (t) { t.classList.toggle('active', t.getAttribute('data-map-view') === view); });
        if (el.saveLayout) el.saveLayout.hidden = geo;
        if (el.editToggle) el.editToggle.hidden = !geo;
        try { localStorage.setItem('nmsMapView', view); } catch (e) { /* ignore */ }

        if (geo) {
            if (initMap()) {
                map.invalidateSize();
                render();
                if (!fitted) fit(false);
            }
        } else {
            if (placingId !== null) stopPlacing();
            if (window.NmsTopology) window.NmsTopology.shown();
        }
    }

    el.tabs.forEach(function (t) {
        t.addEventListener('click', function () { setView(t.getAttribute('data-map-view')); });
    });

    if (el.editToggle) {
        el.editToggle.addEventListener('click', function () {
            editMode = !editMode;
            el.editToggle.classList.toggle('is-on', editMode);
            el.editToggle.setAttribute('aria-pressed', editMode ? 'true' : 'false');
            mapEl.classList.toggle('geo-editing', editMode);
            if (!editMode && map) map.closePopup();
            render();
        });
    }

    document.addEventListener('click', function (e) {
        var place = e.target.closest('[data-place]');
        if (place) {
            var id = parseInt(place.getAttribute('data-place'), 10);
            placingId === id ? stopPlacing() : startPlacing(id);
            return;
        }
        if (e.target.closest('[data-cancel-place]')) {
            stopPlacing();
            return;
        }
        if (e.target.closest('[data-toggle-unplaced]')) {
            unplacedOpen = !unplacedOpen;
            renderUnplaced();
            return;
        }
        var remove = e.target.closest('.geo-remove-btn');
        if (remove && window.confirm('Remove this device from the map (clears its GPS coordinates)?')) {
            map.closePopup();
            savePosition(parseInt(remove.getAttribute('data-id'), 10), null, null);
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && placingId !== null) stopPlacing();
    });

    document.addEventListener('nms:topology-data', function (e) {
        data = e.detail || data;
        render();
    });
    document.addEventListener('nms:topology-filter', render);

    window.NmsGeoMap = {
        active: function () { return currentView === 'geo'; },
        fit: function () { fit(true); },
        focusNode: focusNode,
    };

    var saved = null;
    try { saved = localStorage.getItem('nmsMapView'); } catch (e) { /* ignore */ }
    setView(saved === 'topology' ? 'topology' : 'geo');
});
