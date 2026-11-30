@extends('layouts.app')

@section('content')
<div class="page-header">
    <div class="page-title">
        <h1>Zone / Cluster Overview</h1>
        <p>Devices, health, open alerts and SLA availability grouped by {{ $groupBy }} · {{ $from->format('d M Y') }} – {{ $to->format('d M Y') }}
            @if($scopeLabel) · <strong>{{ $scopeLabel }}</strong>@endif</p>
    </div>
    <div class="page-actions">
        <div class="sla-tabs" style="margin: 0;">
            <a href="{{ request()->fullUrlWithQuery(['group' => 'zone']) }}" class="{{ $groupBy === 'zone' ? 'active' : '' }}">By Zone</a>
            <a href="{{ request()->fullUrlWithQuery(['group' => 'cluster']) }}" class="{{ $groupBy === 'cluster' ? 'active' : '' }}">By Cluster</a>
        </div>
    </div>
</div>

@include('sla._filters', ['keep' => ['group' => $groupBy]])

@if($groups->isEmpty())
    <div class="sla-card sla-empty">No devices in scope. Assign Zone / Cluster on each asset (Inventory → Assets → Location).</div>
@else
<div class="zone-card-grid">
    @foreach($groups as $group)
        @php $pct = $group['devices'] ? round($group['up'] / $group['devices'] * 100) : 0; @endphp
        <div class="zone-card">
            <div class="zone-card-head">
                <h3>{{ $group['name'] }}</h3>
                <span class="status-badge {{ $group['down'] > 0 ? 'down' : ($group['warning'] > 0 ? 'warning' : 'up') }}">{{ $group['down'] > 0 ? $group['down'].' down' : ($group['warning'] > 0 ? $group['warning'].' warning' : 'Healthy') }}</span>
            </div>
            <div class="zone-card-stats">
                <div><strong>{{ $group['devices'] }}</strong><span>Devices</span></div>
                <div class="up"><strong>{{ $group['up'] }}</strong><span>Up</span></div>
                <div class="down"><strong>{{ $group['down'] }}</strong><span>Down</span></div>
                <div class="warning"><strong>{{ $group['open_alerts'] }}</strong><span>Open alerts</span></div>
            </div>
            <div class="zone-card-bar" title="{{ $pct }}% devices up"><div style="width: {{ $pct }}%;"></div></div>
            <div class="zone-card-foot">
                <span>SLA availability</span>
                <strong class="{{ $group['availability'] !== null && $group['availability'] < $target ? 'bad' : 'ok' }}">{{ $group['availability'] === null ? '—' : number_format($group['availability'], 3).'%' }}</strong>
            </div>
            @if($group['sub']->count() > 1 || ($group['sub']->keys()->first() ?? 'Unassigned') !== 'Unassigned')
            <div class="zone-card-sub">
                <span>{{ $groupBy === 'zone' ? 'Clusters' : 'Zones' }}:</span>
                @foreach($group['sub'] as $subName => $subCount)
                    <span class="zone-chip">{{ $subName }} <b>{{ $subCount }}</b></span>
                @endforeach
            </div>
            @endif
        </div>
    @endforeach
</div>
@endif

<div class="sla-card" style="margin-top: 1.5rem;">
    <h3>Devices by {{ ucfirst($groupBy) }}</h3>
    <table class="data-table data-table-filterable" data-export-title="Zone / Cluster Device List">
        <thead>
            <tr>
                <th class="sortable">Zone</th>
                <th class="sortable">Cluster</th>
                <th class="sortable">Device</th>
                <th class="sortable">IP Address</th>
                <th class="sortable">Type</th>
                <th class="sortable">Location</th>
                <th class="sortable">Health</th>
                <th class="sortable">API Mode</th>
                <th class="sortable">Open Alerts</th>
                <th class="sortable">Availability</th>
                <th class="sortable">Last Seen</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows->sortBy([[$groupBy, 'asc'], ['device', 'asc']]) as $row)
            <tr>
                <td>{{ $row['zone'] }}</td>
                <td>{{ $row['cluster'] }}</td>
                <td><a href="{{ route('reports.device.show', $row['device_id']) }}" style="font-weight: 700; color: var(--text-dark);">{{ $row['device'] }}</a></td>
                <td>{{ $row['ip'] }}</td>
                <td>{{ $row['type'] ?? '—' }}</td>
                <td>{{ $row['location'] }}</td>
                <td><span class="status-badge {{ strtolower($row['health']) === 'up' ? 'up' : (strtolower($row['health']) === 'down' ? 'down' : 'warning') }}">{{ $row['health'] }}</span></td>
                <td>{{ ucfirst($row['mode']) }}</td>
                <td>{{ $row['open_alerts'] }}</td>
                <td>{{ $row['availability'] === null ? '—' : number_format($row['availability'], 3).'%' }}</td>
                <td>{{ $row['last_seen'] ?? 'Never' }}</td>
            </tr>
            @empty
            <tr class="no-sort-row"><td colspan="11" class="sla-empty">No devices.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
@endsection
