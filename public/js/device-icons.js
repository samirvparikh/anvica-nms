/**
 * Device-type icons (router, switch, cctv, ap, ups, firewall, server, controller, other)
 * drawn as SVG and coloured by live status. Used by the live map and the topology view.
 *
 *   NmsDeviceIcons.badge(kind, color)    -> SVG string (round badge, 64x64)
 *   NmsDeviceIcons.pin(kind, color)      -> SVG string (map pin, 44x56)
 *   NmsDeviceIcons.dataUri(svgString)    -> data: URI (for vis-network image nodes)
 */
(function () {
    'use strict';

    // White line glyphs on a 24x24 grid.
    var GLYPHS = {
        router: ''
            + '<rect x="2.5" y="12.5" width="19" height="7.5" rx="2"/>'
            + '<path d="M12 12.5V8.6"/>'
            + '<path d="M8.4 6.6a5 5 0 0 1 7.2 0"/>'
            + '<path d="M5.9 4.2a8.6 8.6 0 0 1 12.2 0"/>'
            + '<path d="M6.3 16.3h.01M9.3 16.3h.01" stroke-width="2.6"/>'
            + '<path d="M13.5 16.3h4.5"/>',
        switch: ''
            + '<rect x="1.8" y="6.5" width="20.4" height="11" rx="2"/>'
            + '<rect x="4.4" y="10.2" width="2.4" height="2.4" rx=".4" fill="#fff" stroke="none"/>'
            + '<rect x="8" y="10.2" width="2.4" height="2.4" rx=".4" fill="#fff" stroke="none"/>'
            + '<rect x="11.6" y="10.2" width="2.4" height="2.4" rx=".4" fill="#fff" stroke="none"/>'
            + '<rect x="15.2" y="10.2" width="2.4" height="2.4" rx=".4" fill="#fff" stroke="none"/>'
            + '<path d="M4.6 14.8h14.8" stroke-width="1.2"/>',
        cctv: ''
            + '<g transform="rotate(-14 11 9)"><rect x="3" y="6" width="13.5" height="6.2" rx="1.6"/>'
            + '<path d="M16.5 7.6l4-1.6v6.2l-4-1.6"/></g>'
            + '<path d="M9.4 13.4v3.6H4.6"/>'
            + '<path d="M4.6 14.2v6"/>',
        ap: ''
            + '<path d="M3.6 9.6a11.8 11.8 0 0 1 16.8 0"/>'
            + '<path d="M6.8 12.9a7.3 7.3 0 0 1 10.4 0"/>'
            + '<path d="M10 16.2a2.8 2.8 0 0 1 4 0"/>'
            + '<circle cx="12" cy="19.4" r="1.3" fill="#fff" stroke="none"/>',
        ups: ''
            + '<rect x="5" y="4.5" width="14" height="16.5" rx="2"/>'
            + '<path d="M9 2.6h6"/>'
            + '<path d="M13.2 7.6l-3.6 5.1h3l-1 4.6 3.6-5.2h-3z" fill="#fff" stroke-width="1"/>',
        firewall: ''
            + '<rect x="2.8" y="4.5" width="18.4" height="15" rx="1.5"/>'
            + '<path d="M2.8 9.5h18.4M2.8 14.5h18.4"/>'
            + '<path d="M9 4.5v5M15 4.5v5M6 9.5v5M12 9.5v5M18 9.5v5M9 14.5v5M15 14.5v5" stroke-width="1.4"/>',
        server: ''
            + '<rect x="3.5" y="3.5" width="17" height="7" rx="1.6"/>'
            + '<rect x="3.5" y="13.5" width="17" height="7" rx="1.6"/>'
            + '<path d="M7 7h.01M7 17h.01" stroke-width="2.6"/>'
            + '<path d="M11 7h6M11 17h6"/>',
        controller: ''
            + '<rect x="6" y="6" width="12" height="12" rx="2"/>'
            + '<rect x="9.4" y="9.4" width="5.2" height="5.2" rx=".6"/>'
            + '<path d="M9.5 2.8V6M14.5 2.8V6M9.5 18v3.2M14.5 18v3.2M2.8 9.5H6M2.8 14.5H6M18 9.5h3.2M18 14.5h3.2" stroke-width="1.4"/>',
        other: ''
            + '<rect x="2.8" y="4" width="18.4" height="12.4" rx="1.6"/>'
            + '<path d="M8 20.4h8M12 16.4v4"/>',
    };

    var LABELS = {
        router: 'Router', switch: 'Switch', cctv: 'CCTV', ap: 'Access Point', ups: 'UPS',
        firewall: 'Firewall', server: 'Server', controller: 'Controller', other: 'Device',
    };

    function glyph(kind) {
        return GLYPHS[kind] || GLYPHS.other;
    }

    function strokeGroup(kind, transform) {
        return '<g transform="' + transform + '" fill="none" stroke="#fff" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">'
            + glyph(kind) + '</g>';
    }

    /** Round badge: status-coloured disc, white ring, white glyph. */
    function badge(kind, color, opts) {
        opts = opts || {};
        var ring = opts.ring || '#ffffff';
        return '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64">'
            + '<circle cx="32" cy="32" r="29" fill="' + color + '" stroke="' + ring + '" stroke-width="4"/>'
            + strokeGroup(kind, 'translate(16 16) scale(1.333)')
            + '</svg>';
    }

    /** Map pin: teardrop in status colour with the glyph in the head. */
    function pin(kind, color) {
        return '<svg xmlns="http://www.w3.org/2000/svg" width="44" height="56" viewBox="0 0 44 56">'
            + '<path d="M22 54.5C22 54.5 4 33.6 4 21.5a18 18 0 0 1 36 0C40 33.6 22 54.5 22 54.5z" fill="' + color + '" stroke="#fff" stroke-width="3"/>'
            + strokeGroup(kind, 'translate(10 9.5) scale(1)')
            + '</svg>';
    }

    function dataUri(svg) {
        return 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg);
    }

    window.NmsDeviceIcons = {
        kinds: Object.keys(GLYPHS),
        label: function (kind) { return LABELS[kind] || LABELS.other; },
        badge: badge,
        pin: pin,
        dataUri: dataUri,
    };
})();
