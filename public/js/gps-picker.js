/**
 * GPS picker for the asset form: adds "Pick on map" / "Use my location" under #gps_coordinates.
 * Leaflet is loaded on demand, so the form stays fast when the picker is not used.
 */
(function () {
    'use strict';

    var LEAFLET_CSS = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css';
    var LEAFLET_JS = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js';
    var PATTERN = /^\s*(-?\d{1,2}(?:\.\d+)?)\s*[,;\s]\s*(-?\d{1,3}(?:\.\d+)?)\s*$/;

    function parse(value) {
        var m = PATTERN.exec(value || '');
        if (!m) return null;
        var lat = parseFloat(m[1]);
        var lng = parseFloat(m[2]);
        if (lat < -90 || lat > 90 || lng < -180 || lng > 180) return null;
        return { lat: lat, lng: lng };
    }

    function format(lat, lng) {
        return lat.toFixed(6) + ', ' + lng.toFixed(6);
    }

    function esc(v) {
        return String(v || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    var leafletPromise = null;
    function loadLeaflet() {
        if (window.L) return Promise.resolve();
        if (leafletPromise) return leafletPromise;
        leafletPromise = new Promise(function (resolve, reject) {
            var css = document.createElement('link');
            css.rel = 'stylesheet';
            css.href = LEAFLET_CSS;
            document.head.appendChild(css);
            var js = document.createElement('script');
            js.src = LEAFLET_JS;
            js.onload = function () { resolve(); };
            js.onerror = function () { leafletPromise = null; reject(new Error('Map library failed to load (check internet access).')); };
            document.head.appendChild(js);
        });
        return leafletPromise;
    }

    document.addEventListener('DOMContentLoaded', function () {
        var input = document.getElementById('gps_coordinates');
        if (!input) return;

        var actions = document.createElement('div');
        actions.className = 'gps-picker-actions';
        actions.innerHTML = '<button type="button" data-gps-pick><i class="fa-solid fa-map-location-dot"></i> Pick on map</button>'
            + (navigator.geolocation ? '<button type="button" data-gps-here><i class="fa-solid fa-location-crosshairs"></i> Use my location</button>' : '');
        input.insertAdjacentElement('afterend', actions);

        var modal = document.createElement('div');
        modal.className = 'gps-modal';
        modal.hidden = true;
        modal.innerHTML = ''
            + '<div class="gps-modal-card" role="dialog" aria-modal="true" aria-label="Pick installed location">'
            + '<div class="gps-modal-head"><h4><i class="fa-solid fa-location-dot" style="color:#dc2626"></i> Pick installed location</h4>'
            + '<button type="button" class="gps-modal-close" data-gps-close aria-label="Close">&times;</button></div>'
            + '<form class="gps-modal-search" data-gps-search>'
            + '<input type="search" placeholder="Search address, area or city…" aria-label="Search location">'
            + '<button type="submit" class="btn-secondary"><i class="fa-solid fa-magnifying-glass"></i> Search</button>'
            + '</form>'
            + '<ul class="gps-modal-results"></ul>'
            + '<div class="gps-modal-map"></div>'
            + '<div class="gps-modal-foot"><span class="gps-value">Click on the map to drop the pin.</span>'
            + '<button type="button" class="btn-secondary" data-gps-close>Cancel</button>'
            + '<button type="button" class="btn-add" data-gps-apply disabled><i class="fa-solid fa-check"></i> Use this location</button></div>'
            + '</div>';
        document.body.appendChild(modal);

        var mapEl = modal.querySelector('.gps-modal-map');
        var valueEl = modal.querySelector('.gps-value');
        var applyBtn = modal.querySelector('[data-gps-apply]');
        var results = modal.querySelector('.gps-modal-results');
        var searchForm = modal.querySelector('[data-gps-search]');
        var map = null;
        var marker = null;
        var picked = null;

        function setPicked(lat, lng, pan) {
            picked = { lat: lat, lng: lng };
            valueEl.textContent = format(lat, lng);
            applyBtn.disabled = false;
            if (!marker) {
                marker = L.marker([lat, lng], { draggable: true }).addTo(map);
                marker.on('dragend', function () {
                    var ll = marker.getLatLng();
                    setPicked(ll.lat, ll.lng, false);
                });
            } else {
                marker.setLatLng([lat, lng]);
            }
            if (pan) map.setView([lat, lng], Math.max(map.getZoom(), 16));
        }

        function open() {
            modal.hidden = false;
            valueEl.textContent = 'Loading map…';
            loadLeaflet().then(function () {
                var current = parse(input.value);
                if (!map) {
                    map = L.map(mapEl).setView(current ? [current.lat, current.lng] : [22.5, 72.0], current ? 16 : 7);
                    var street = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' });
                    var satellite = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19, attribution: 'Imagery &copy; Esri' });
                    street.addTo(map);
                    L.control.layers({ Street: street, Satellite: satellite }).addTo(map);
                    map.on('click', function (e) { setPicked(e.latlng.lat, e.latlng.lng, false); });
                }
                setTimeout(function () { map.invalidateSize(); }, 50);
                if (current) {
                    setPicked(current.lat, current.lng, true);
                } else {
                    valueEl.textContent = 'Click on the map to drop the pin.';
                }
            }).catch(function (err) {
                valueEl.textContent = err.message;
            });
        }

        function close() {
            modal.hidden = true;
            results.innerHTML = '';
        }

        actions.addEventListener('click', function (e) {
            if (e.target.closest('[data-gps-pick]')) {
                open();
            } else if (e.target.closest('[data-gps-here]')) {
                var btn = e.target.closest('[data-gps-here]');
                btn.disabled = true;
                navigator.geolocation.getCurrentPosition(function (pos) {
                    input.value = format(pos.coords.latitude, pos.coords.longitude);
                    input.dispatchEvent(new Event('change', { bubbles: true }));
                    btn.disabled = false;
                }, function (err) {
                    window.alert('Could not get your location: ' + err.message);
                    btn.disabled = false;
                }, { enableHighAccuracy: true, timeout: 15000 });
            }
        });

        modal.addEventListener('click', function (e) {
            if (e.target === modal || e.target.closest('[data-gps-close]')) {
                close();
            } else if (e.target.closest('[data-gps-apply]') && picked) {
                input.value = format(picked.lat, picked.lng);
                input.dispatchEvent(new Event('change', { bubbles: true }));
                close();
            } else if (e.target.closest('[data-lat]')) {
                var li = e.target.closest('[data-lat]');
                setPicked(parseFloat(li.getAttribute('data-lat')), parseFloat(li.getAttribute('data-lng')), true);
                results.innerHTML = '';
            }
        });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !modal.hidden) close();
        });

        // Address search (OpenStreetMap Nominatim) — only runs when the user presses Search.
        searchForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var q = searchForm.querySelector('input').value.trim();
            if (!q || !map) return;
            var direct = parse(q);
            if (direct) {
                setPicked(direct.lat, direct.lng, true);
                return;
            }
            results.innerHTML = '<li>Searching…</li>';
            fetch('https://nominatim.openstreetmap.org/search?format=json&limit=6&q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' } })
                .then(function (r) { return r.json(); })
                .then(function (list) {
                    if (!list.length) {
                        results.innerHTML = '<li>No places found.</li>';
                        return;
                    }
                    results.innerHTML = list.map(function (p) {
                        return '<li data-lat="' + esc(p.lat) + '" data-lng="' + esc(p.lon) + '">' + esc(p.display_name) + '</li>';
                    }).join('');
                })
                .catch(function () { results.innerHTML = '<li>Search failed.</li>'; });
        });
    });
})();
