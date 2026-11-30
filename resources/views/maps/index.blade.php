@extends('layouts.app')

@section('content')
<div class="page-header">
    <div class="page-title">
        <h1>Live Map, Topology &amp; Node Status</h1>
        <p>Devices shown at their installed location — pins and links change colour live with device and interface status.</p>
    </div>
    @if($isAdmin && $customers->isNotEmpty())
    <div class="page-actions">
        <form method="GET" action="{{ route('maps.index') }}" class="topo-page-filter">
            <select name="user_id" class="form-control" onchange="this.form.submit()">
                <option value="">All customers</option>
                @foreach($customers as $customer)
                    <option value="{{ $customer->id }}" {{ (int) $customerId === $customer->id ? 'selected' : '' }}>{{ $customer->name }}</option>
                @endforeach
            </select>
        </form>
    </div>
    @endif
</div>

<!-- Topology summary -->
<div class="topo-summary" id="topoSummary">
    <div class="topo-stat"><span class="topo-stat-label">Nodes</span><span class="topo-stat-value" data-k="nodes">–</span></div>
    <div class="topo-stat up"><span class="topo-stat-label">Up</span><span class="topo-stat-value" data-k="nodes_up">–</span></div>
    <div class="topo-stat warning"><span class="topo-stat-label">Warning</span><span class="topo-stat-value" data-k="nodes_warning">–</span></div>
    <div class="topo-stat down"><span class="topo-stat-label">Down</span><span class="topo-stat-value" data-k="nodes_down">–</span></div>
    <div class="topo-stat unknown"><span class="topo-stat-label">No data</span><span class="topo-stat-value" data-k="nodes_unknown">–</span></div>
    <div class="topo-stat"><span class="topo-stat-label">Links</span><span class="topo-stat-value" data-k="links">–</span></div>
    <div class="topo-stat down"><span class="topo-stat-label">Links down</span><span class="topo-stat-value" data-k="links_down">–</span></div>
</div>

<!-- Topology window -->
<div class="topo-card">
    <div class="topo-toolbar">
        <div class="topo-toolbar-group">
            <div class="topo-view-switch" role="tablist" aria-label="Map view">
                <button type="button" class="topo-view-btn" data-map-view="geo" role="tab"><i class="fa-solid fa-map-location-dot"></i> Live Map</button>
                <button type="button" class="topo-view-btn" data-map-view="topology" role="tab"><i class="fa-solid fa-diagram-project"></i> Topology</button>
            </div>
            <div class="topo-search">
                <i class="fa-solid fa-magnifying-glass"></i>
                <input type="search" id="topoSearch" list="topoNodeList" placeholder="Find node by name or IP…" autocomplete="off">
                <datalist id="topoNodeList"></datalist>
            </div>
            <select id="topoStatusFilter" class="form-control topo-select" aria-label="Node status filter">
                <option value="">All statuses</option>
                <option value="up">Up</option>
                <option value="warning">Warning</option>
                <option value="down">Down</option>
                <option value="unknown">No data</option>
            </select>
            <select id="topoZoneFilter" class="form-control topo-select" aria-label="Zone filter">
                <option value="">All zones</option>
            </select>
        </div>
        <div class="topo-toolbar-group">
            <label class="topo-toggle"><input type="checkbox" id="topoAutoRefresh" checked> Live (15s)</label>
            <span class="topo-updated" id="topoUpdated">Loading…</span>
            <button type="button" class="btn-secondary topo-btn" id="topoFit" title="Fit to screen"><i class="fa-solid fa-expand"></i></button>
            <button type="button" class="btn-secondary topo-btn" id="topoRefresh" title="Refresh now"><i class="fa-solid fa-rotate"></i></button>
            @if($isAdmin)
                <button type="button" class="btn-secondary topo-btn geo-edit-toggle" id="geoEditToggle" aria-pressed="false" title="Drag pins to the installed location" hidden><i class="fa-solid fa-location-dot"></i> Edit locations</button>
                <button type="button" class="btn-add topo-btn" id="topoSaveLayout" title="Save node positions"><i class="fa-solid fa-floppy-disk"></i> Save layout</button>
            @endif
        </div>
    </div>

    <div class="topo-main">
        <div class="topo-canvas-wrap geo-map-wrap" id="geoMapWrap" hidden>
            <div id="geoMap" class="topo-canvas geo-map"></div>
            <div class="geo-place-hint" id="geoPlaceHint" hidden></div>
            <div class="geo-unplaced" id="geoUnplaced" hidden></div>
            <div class="topo-legend geo-legend">
                <span><i style="background:#22c55e"></i> Up</span>
                <span><i style="background:#f59e0b"></i> Warning</span>
                <span><i style="background:#dc2626"></i> Down</span>
                <span><i style="background:#94a3b8"></i> No data</span>
                <span class="geo-legend-sep"></span>
                <span><i class="dashed" style="border-color:#dc2626"></i> Link down</span>
            </div>
        </div>
        <div class="topo-canvas-wrap" id="topoCanvasWrap">
            <div id="topologyCanvas" class="topo-canvas"></div>
            <div class="topo-empty" id="topoEmpty" hidden>
                <i class="fa-solid fa-diagram-project"></i>
                <p>No devices in scope yet.</p>
            </div>
            <div class="topo-legend">
                <span><i style="background:#22c55e"></i> Up &lt;70%</span>
                <span><i style="background:#f59e0b"></i> 70–90% / warning</span>
                <span><i style="background:#ef4444"></i> ≥90%</span>
                <span><i class="dashed" style="border-color:#dc2626"></i> Down</span>
                <span><i class="dashed" style="border-color:#94a3b8"></i> No data</span>
            </div>
        </div>
        <aside class="topo-panel" id="topoPanel">
            <div class="topo-panel-empty">
                <i class="fa-solid fa-hand-pointer"></i>
                <p>Click a node or link to see its live status.</p>
            </div>
        </aside>
    </div>
</div>

<!-- Node status query -->
<div class="card-table-container topo-table-card">
    <h3>Node Status</h3>
    <table class="data-table data-table-filterable" id="nodeStatusTable" data-export-title="Node Status">
        <thead>
            <tr>
                <th class="sortable">Device</th>
                <th class="sortable">IP Address</th>
                <th class="sortable">Status</th>
                <th class="sortable">Zone</th>
                <th class="sortable">Cluster</th>
                <th class="sortable">Location</th>
                <th class="sortable">API Mode</th>
                <th class="sortable">CPU %</th>
                <th class="sortable">RAM %</th>
                <th class="sortable">Last Seen</th>
            </tr>
        </thead>
        <tbody id="nodeStatusBody">
            <tr class="no-sort-row"><td colspan="10" style="text-align:center;padding:1.5rem;color:var(--text-muted);">Loading…</td></tr>
        </tbody>
    </table>
</div>

<!-- Links manager -->
<div class="card-table-container topo-table-card">
    <h3>Topology Links</h3>
    @if($isAdmin)
    <form method="POST" action="{{ route('maps.links.store') }}" class="topo-link-form">
        @csrf
        <div class="form-group">
            <label for="source_device_id">From device</label>
            <select name="source_device_id" id="source_device_id" class="form-control" required>
                <option value="">Select…</option>
                @foreach($devices as $device)
                    <option value="{{ $device->id }}" {{ old('source_device_id') == $device->id ? 'selected' : '' }}>{{ $device->name }} ({{ $device->ip_address }})</option>
                @endforeach
            </select>
        </div>
        <div class="form-group">
            <label for="source_interface">From interface</label>
            <input type="text" name="source_interface" id="source_interface" class="form-control" list="srcIfaceList" value="{{ old('source_interface') }}" placeholder="e.g. ether1">
            <datalist id="srcIfaceList"></datalist>
        </div>
        <div class="form-group">
            <label for="target_device_id">To device</label>
            <select name="target_device_id" id="target_device_id" class="form-control" required>
                <option value="">Select…</option>
                @foreach($devices as $device)
                    <option value="{{ $device->id }}" {{ old('target_device_id') == $device->id ? 'selected' : '' }}>{{ $device->name }} ({{ $device->ip_address }})</option>
                @endforeach
            </select>
        </div>
        <div class="form-group">
            <label for="target_interface">To interface</label>
            <input type="text" name="target_interface" id="target_interface" class="form-control" list="dstIfaceList" value="{{ old('target_interface') }}" placeholder="e.g. Gi0/1">
            <datalist id="dstIfaceList"></datalist>
        </div>
        <div class="form-group">
            <label for="link_type">Type</label>
            <select name="link_type" id="link_type" class="form-control">
                @foreach($linkTypes as $value => $label)
                    <option value="{{ $value }}" {{ old('link_type', 'ethernet') === $value ? 'selected' : '' }}>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="form-group">
            <label for="capacity_mbps">Capacity (Mbps)</label>
            <input type="number" name="capacity_mbps" id="capacity_mbps" class="form-control" min="1" value="{{ old('capacity_mbps', 1000) }}">
        </div>
        <div class="form-group">
            <label for="label">Label</label>
            <input type="text" name="label" id="label" class="form-control" value="{{ old('label') }}" placeholder="Optional">
        </div>
        <div class="form-group topo-link-submit">
            <button type="submit" class="btn-add"><i class="fa-solid fa-link"></i> Add link</button>
        </div>
    </form>
    @endif

    <table class="data-table" id="topologyLinksTable" data-export-title="Topology Links">
        <thead>
            <tr>
                <th class="sortable">From</th>
                <th class="sortable">Interface</th>
                <th class="sortable">To</th>
                <th class="sortable">Interface</th>
                <th class="sortable">Type</th>
                <th class="sortable">Capacity</th>
                <th class="sortable">Label</th>
                @if($isAdmin)<th class="col-actions" style="width:70px;text-align:center;">Actions</th>@endif
            </tr>
        </thead>
        <tbody>
            @forelse($links as $link)
                <tr>
                    <td>{{ $link->sourceDevice?->name ?? '#'.$link->source_device_id }}</td>
                    <td>{{ $link->source_interface ?: '—' }}</td>
                    <td>{{ $link->targetDevice?->name ?? '#'.$link->target_device_id }}</td>
                    <td>{{ $link->target_interface ?: '—' }}</td>
                    <td>{{ $linkTypes[$link->link_type] ?? $link->link_type }}</td>
                    <td>{{ $link->capacity_mbps ? number_format($link->capacity_mbps).' Mbps' : '—' }}</td>
                    <td>{{ $link->label ?: '—' }}</td>
                    @if($isAdmin)
                    <td style="text-align:center;">
                        <form method="POST" action="{{ route('maps.links.destroy', $link) }}" onsubmit="return confirm('Remove this link?');">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn-icon-danger" title="Remove link"><i class="fa-solid fa-trash"></i></button>
                        </form>
                    </td>
                    @endif
                </tr>
            @empty
                <tr class="no-sort-row"><td colspan="{{ $isAdmin ? 8 : 7 }}" style="text-align:center;padding:1.5rem;color:var(--text-muted);">
                    No links yet. {{ $isAdmin ? 'Add links above to draw the topology.' : '' }}
                </td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<!-- Sites List Card -->
<div class="sites-list-card">
    <div class="sites-list-header">
        <h3>Sites</h3>
    </div>

    <div class="sites-list-body">
        @forelse($sites as $site)
        <div class="site-item-row">
            <div class="site-name-wrapper">
                <span class="site-icon" style="{{ $site->down_devices > 0 ? 'color: var(--status-down);' : '' }}">
                    <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path d="M12 2a8 8 0 0 0-8 8c0 5.25 8 12 8 12s8-6.75 8-12a8 8 0 0 0-8-8z"/>
                        <circle cx="12" cy="10" r="3"/>
                    </svg>
                </span>
                <span>{{ $site->name }}</span>
            </div>
            <div class="site-stats-count">
                <span class="bold">{{ $site->up_devices }}</span>/{{ $site->total_devices }} devices up
            </div>
        </div>
        @empty
        <p style="text-align: center; color: var(--text-muted); font-size: 0.9rem; padding: 2rem 0;">No devices with locations found.</p>
        @endforelse
    </div>
</div>

<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
<link rel="stylesheet" href="https://unpkg.com/leaflet.markercluster@1.5.3/dist/MarkerCluster.css" crossorigin="">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
<script src="https://unpkg.com/leaflet.markercluster@1.5.3/dist/leaflet.markercluster.js" crossorigin=""></script>
<script src="https://unpkg.com/vis-network@9.1.9/standalone/umd/vis-network.min.js"></script>
<script>
window.NmsTopologyConfig = {
    dataUrl: @json(route('maps.topology', array_filter(['user_id' => $customerId]))),
    savePositionsUrl: @json($isAdmin ? route('maps.topology.positions') : null),
    geoPositionUrl: @json($isAdmin ? route('maps.geo.position') : null),
    mapCenter: @json(config('monitoring.map_center')),
    mapZoom: @json(config('monitoring.map_zoom')),
    interfaces: @json($interfacesByDevice),
    refreshMs: 15000,
};
</script>
<script src="{{ asset('js/device-icons.js') }}"></script>
<script src="{{ asset('js/topology.js') }}"></script>
<script src="{{ asset('js/geo-map.js') }}"></script>
@endsection
