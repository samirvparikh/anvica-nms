@extends('layouts.app')

@php
    use App\Services\Sla\SlaCalculatorService as Calc;
    $availability = $summary['availability'];
    $drillBase = ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'user_id' => $customerId];
@endphp

@section('content')
<div class="page-header">
    <div class="page-title">
        <h1>SLA &amp; Availability Reports</h1>
        <p>Uptime counted inside the SLA window {{ $settings->windowLabel() }} · {{ $from->format('d M Y') }} – {{ $to->format('d M Y') }}</p>
    </div>
</div>

@include('sla._filters')

<div class="sla-chart-grid" style="grid-template-columns: 1fr 2fr;">
    <div class="sla-card">
        <h3>Availability Metric</h3>
        <div style="text-align: center; margin: 1.25rem 0;">
            <span class="sla-big-number {{ $availability !== null && $availability < $summary['target'] ? 'bad' : '' }}">{{ $availability === null ? '—' : number_format($availability, 3).'%' }}</span>
            <p class="sla-muted">Overall availability within business hours</p>
        </div>
        <div class="sla-split">
            <span>Counted downtime: <strong>{{ Calc::formatDuration($summary['counted_seconds']) }}</strong></span>
            <span>Target: <strong>{{ $summary['target'] }}%</strong></span>
        </div>
    </div>

    <div class="sla-card">
        <h3>Compliance Stats</h3>
        <div class="sla-stat-grid">
            <div class="up"><strong>{{ $tickets->where('status', 'resolved')->count() }}</strong><span>Resolved Tickets</span></div>
            <div class="warning"><strong>{{ $tickets->whereIn('status', ['new', 'assigned', 'in_progress'])->count() }}</strong><span>Active Tickets</span></div>
            <div class="down"><strong>{{ $ticketHealth['breached'] }}</strong><span>Ticket SLA Breaches</span></div>
            <div class="up"><strong>{{ $summary['rows']->where('status', 'Compliant')->count() }}</strong><span>Devices meeting target</span></div>
            <div class="down"><strong>{{ $summary['rows']->where('status', 'Breach')->count() }}</strong><span>Devices below target</span></div>
            <div class="warning"><strong>{{ $summary['pending'] }}</strong><span>Outside-window, undecided</span></div>
        </div>
    </div>
</div>

<div class="sla-card" style="margin-bottom: 1.5rem;">
    <h3>Zone-wise SLA</h3>
    <table class="data-table" data-export-title="Zone-wise SLA" data-export-meta="{{ $from->format('d M Y') }} – {{ $to->format('d M Y') }}">
        <thead>
            <tr><th class="sortable">Zone</th><th class="sortable">Devices</th><th class="sortable">Up</th><th class="sortable">Down</th><th class="sortable">Outages</th><th class="sortable">Counted Downtime</th><th class="sortable">Availability</th><th class="sortable">Status</th></tr>
        </thead>
        <tbody>
            @forelse($zones as $zone)
            <tr class="sla-click-row" data-drill="{{ route('sla.drilldown', array_merge($drillBase, ['type' => 'zone', 'value' => $zone['name']])) }}">
                <td><strong>{{ $zone['name'] }}</strong></td>
                <td>{{ $zone['devices'] }}</td>
                <td>{{ $zone['up'] }}</td>
                <td>{{ $zone['down'] }}</td>
                <td>{{ $zone['events'] }}</td>
                <td>{{ Calc::formatDuration($zone['counted_seconds']) }}</td>
                <td>{{ $zone['availability'] === null ? '—' : number_format($zone['availability'], 3).'%' }}</td>
                <td><span class="status-badge {{ $zone['status'] === 'Compliant' ? 'up' : ($zone['status'] === 'Breach' ? 'down' : 'inactive') }}">{{ $zone['status'] }}</span></td>
            </tr>
            @empty
            <tr class="no-sort-row"><td colspan="8" class="sla-empty">No devices.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<div class="sla-card" style="margin-bottom: 1.5rem;">
    <h3>Device SLA Metrics</h3>
    <table class="data-table data-table-filterable" data-export-title="Device SLA Metrics" data-export-meta="{{ $from->format('d M Y') }} – {{ $to->format('d M Y') }} · window {{ $settings->windowLabel() }}">
        <thead>
            <tr>
                <th class="sortable">Asset Name</th>
                <th class="sortable">IP Address</th>
                <th class="sortable">Zone</th>
                <th class="sortable">Cluster</th>
                <th class="sortable">Outages</th>
                <th class="sortable">Raw Downtime</th>
                <th class="sortable">Counted Downtime</th>
                <th class="sortable">Availability</th>
                <th class="sortable">Target</th>
                <th class="sortable">Status</th>
            </tr>
        </thead>
        <tbody>
            @forelse($summary['rows'] as $row)
            <tr class="sla-click-row" data-drill="{{ route('sla.drilldown', array_merge($drillBase, ['type' => 'device', 'value' => $row['device_id']])) }}">
                <td><strong>{{ $row['device'] }}</strong></td>
                <td>{{ $row['ip'] }}</td>
                <td>{{ $row['zone'] }}</td>
                <td>{{ $row['cluster'] }}</td>
                <td>{{ $row['events'] }}@if($row['pending']) <span class="status-badge warning" title="Outside-window outages awaiting decision">{{ $row['pending'] }} pending</span>@endif</td>
                <td>{{ Calc::formatDuration($row['downtime_seconds']) }}</td>
                <td>{{ Calc::formatDuration($row['counted_seconds']) }}</td>
                <td><strong>{{ $row['availability'] === null ? '—' : number_format($row['availability'], 3).'%' }}</strong></td>
                <td>{{ $row['target'] }}%</td>
                <td><span class="status-badge {{ $row['status'] === 'Compliant' ? 'up' : ($row['status'] === 'Breach' ? 'down' : 'inactive') }}">{{ $row['status'] }}</span></td>
            </tr>
            @empty
            <tr class="no-sort-row"><td colspan="10" class="sla-empty">No devices configured.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<div class="sla-card">
    <h3>SLA Ticketing History</h3>
    <table class="data-table data-table-filterable" data-export-title="SLA Ticketing History">
        <thead>
            <tr>
                <th class="sortable">Ticket ID</th>
                <th class="sortable">Title</th>
                <th class="sortable">Customer</th>
                <th class="sortable">Priority</th>
                <th class="sortable">Deadline</th>
                <th class="sortable">SLA Status</th>
            </tr>
        </thead>
        <tbody>
            @forelse($tickets as $ticket)
            @php
                $breached = $ticket->breaches_count > 0
                    || ($ticket->resolution_sla_deadline && (($ticket->resolved_at && $ticket->resolved_at->gt($ticket->resolution_sla_deadline)) || (! $ticket->resolved_at && now()->gt($ticket->resolution_sla_deadline))));
            @endphp
            <tr>
                <td><strong style="color: var(--primary);">{{ $ticket->ticket_number }}</strong></td>
                <td>{{ $ticket->title }}</td>
                <td>{{ $ticket->customer->name ?? '—' }}</td>
                <td><span class="status-badge {{ $ticket->priority === 'critical' ? 'down' : 'warning' }}">{{ ucfirst($ticket->priority) }}</span></td>
                <td>{{ $ticket->resolution_sla_deadline?->format('d M Y H:i') ?? '—' }}</td>
                <td>
                    @if($breached)
                        <span class="status-badge down">Breached</span>
                    @elseif($ticket->resolved_at)
                        <span class="status-badge up">Met SLA</span>
                    @else
                        <span class="status-badge warning">Open</span>
                    @endif
                </td>
            </tr>
            @empty
            <tr class="no-sort-row"><td colspan="6" class="sla-empty">No tickets in this period.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.sla-click-row[data-drill]').forEach(function (row) {
        row.title = 'Click for outage details';
        row.addEventListener('click', function () { NmsDrilldown.open(row.dataset.drill); });
    });
});
</script>
@endsection
