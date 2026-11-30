@extends('layouts.app')

@php
    use App\Services\Sla\SlaCalculatorService as Calc;
    $availability = $summary['availability'];
    $target = $summary['target'];
    $meetsTarget = $availability !== null && $availability >= $target;
    $drillBase = ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'user_id' => $customerId];
@endphp

@section('content')
<div class="page-header">
    <div class="page-title">
        <h1>SLA Dashboard</h1>
        <p>Availability counted inside the SLA window <strong>{{ $settings->windowLabel() }}</strong>
            ({{ collect($settings->workingDays())->map(fn ($d) => \App\Models\SlaSetting::dayLabels()[$d])->join(', ') }}) ·
            {{ $from->format('d M Y') }} – {{ $to->format('d M Y') }}</p>
    </div>
    <div class="page-actions" style="display: flex; gap: 0.75rem;">
        @if($isAdmin)
        <a href="{{ route('sla.settings') }}" class="btn-secondary sla-btn-outline">
            <i class="fa-solid fa-clock"></i> Business Hours
        </a>
        @endif
        <a href="{{ route('sla.reports', request()->query()) }}" class="btn-add">
            <i class="fa-solid fa-file-invoice"></i> SLA Report
        </a>
    </div>
</div>

@include('sla._filters')

@if($summary['pending'] > 0)
<div class="sla-alert-banner">
    <div class="sla-alert-icon"><i class="fa-solid fa-moon"></i></div>
    <div style="flex: 1;">
        <strong>{{ $summary['pending'] }} outage(s) occurred outside the {{ $settings->windowLabel() }} window</strong>
        and are waiting for an admin decision. Until decided they are counted as
        <em>{{ \App\Models\SlaSetting::treatmentLabels()[$settings->pending_treatment] ?? $settings->pending_treatment }}</em>.
    </div>
    <a href="{{ route('sla.outside-window', array_merge(request()->query(), ['state' => 'pending'])) }}" class="btn-add">Review now</a>
</div>
@endif

<!-- KPI Grid -->
<div class="sla-kpi-grid">
    <div class="sla-kpi" style="border-left-color: var(--primary);">
        <span class="sla-kpi-label">Availability (SLA window)</span>
        <span class="sla-kpi-value">{{ $availability === null ? '—' : number_format($availability, 3).'%' }}</span>
        <span class="sla-kpi-sub {{ $availability === null ? '' : ($meetsTarget ? 'ok' : 'bad') }}">
            @if($availability === null) No business hours in period
            @elseif($meetsTarget) <i class="fa-solid fa-circle-check"></i> Meets target {{ $target }}%
            @else <i class="fa-solid fa-triangle-exclamation"></i> Below target {{ $target }}%
            @endif
        </span>
    </div>
    <div class="sla-kpi" style="border-left-color: #ef4444;">
        <span class="sla-kpi-label">Counted Downtime</span>
        <span class="sla-kpi-value">{{ Calc::formatDuration($summary['counted_seconds']) ?: '0m' }}</span>
        <span class="sla-kpi-sub">{{ $summary['failures'] }} outage(s) · window {{ Calc::formatDuration($summary['window_seconds']) }}</span>
    </div>
    <div class="sla-kpi" style="border-left-color: #8b5cf6;">
        <span class="sla-kpi-label">MTTR</span>
        <span class="sla-kpi-value">{{ Calc::formatDuration($summary['mttr_seconds']) }}</span>
        <span class="sla-kpi-sub">Mean time to restore</span>
    </div>
    <div class="sla-kpi" style="border-left-color: #06b6d4;">
        <span class="sla-kpi-label">MTBF</span>
        <span class="sla-kpi-value">{{ Calc::formatDuration($summary['mtbf_seconds']) }}</span>
        <span class="sla-kpi-sub">Mean time between failures (in window)</span>
    </div>
    <div class="sla-kpi" style="border-left-color: #3b82f6;">
        <span class="sla-kpi-label">Ticket SLA Compliance</span>
        <span class="sla-kpi-value">{{ $ticketCompliance === null ? '—' : $ticketCompliance.'%' }}</span>
        <span class="sla-kpi-sub">{{ $openTicketsCount }} open ticket(s)</span>
    </div>
    <div class="sla-kpi" style="border-left-color: var(--status-warning);">
        <span class="sla-kpi-label">Awaiting Decision</span>
        <span class="sla-kpi-value">{{ $summary['pending'] }}</span>
        <span class="sla-kpi-sub">Outside-window outages</span>
    </div>
</div>

<!-- Charts -->
<div class="sla-chart-grid">
    <div class="sla-card">
        <h3>Availability Trend (Last 12 Months)</h3>
        <div class="sla-chart-box" style="height: 300px;">
            <canvas id="slaComplianceChart"></canvas>
        </div>
    </div>
    <div class="sla-card">
        <h3>Ticket Target Health</h3>
        <div class="sla-chart-box" style="height: 220px;">
            <canvas id="slaHealthChart"></canvas>
        </div>
        @php $ticketTotal = array_sum($ticketHealth); @endphp
        <div class="sla-health-legend">
            @foreach(['within' => ['Within Target', 'var(--primary)'], 'risk' => ['At Risk', 'var(--status-warning)'], 'breached' => ['Breached', 'var(--status-down)']] as $key => [$label, $color])
                <div><span><i class="fa-solid fa-circle" style="color: {{ $color }};"></i> {{ $label }}</span>
                    <strong>{{ $ticketHealth[$key] }} <small>({{ $ticketTotal ? round($ticketHealth[$key] / $ticketTotal * 100, 1) : 0 }}%)</small></strong></div>
            @endforeach
        </div>
    </div>
</div>

<div class="sla-chart-grid">
    <div class="sla-card">
        <h3>Zone-wise Availability</h3>
        @if($zones->isEmpty())
            <p class="sla-empty">No devices in scope.</p>
        @else
        <div class="sla-chart-box" style="height: {{ max(200, $zones->count() * 38) }}px;">
            <canvas id="slaZoneChart"></canvas>
        </div>
        @endif
    </div>
    <div class="sla-card">
        <h3>Lowest Availability Devices</h3>
        <table class="data-table" data-export-title="Lowest Availability Devices">
            <thead><tr><th>Device</th><th>Zone</th><th>Outages</th><th>Availability</th></tr></thead>
            <tbody>
                @forelse($worstDevices as $row)
                <tr class="sla-click-row" data-drill="{{ route('sla.drilldown', array_merge($drillBase, ['type' => 'device', 'value' => $row['device_id']])) }}">
                    <td><strong>{{ $row['device'] }}</strong></td>
                    <td>{{ $row['zone'] }}</td>
                    <td>{{ $row['events'] }}</td>
                    <td><span class="status-badge {{ $row['status'] === 'Compliant' ? 'up' : 'down' }}">{{ number_format($row['availability'], 3) }}%</span></td>
                </tr>
                @empty
                <tr class="no-sort-row"><td colspan="4" class="sla-empty">No data.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="sla-chart-grid sla-chart-grid--even">
    <!-- Outside window queue preview -->
    <div class="sla-card">
        <div class="sla-card-head">
            <h3>Outside-Window Outages (pending)</h3>
            <a href="{{ route('sla.outside-window', request()->query()) }}">View all</a>
        </div>
        <table class="data-table" data-export-title="Outside-Window Outages (pending)">
            <thead><tr><th>Device</th><th>Down</th><th>Up</th><th>Duration</th><th>In-window</th><th>Window</th></tr></thead>
            <tbody>
                @forelse($pendingEvents as $event)
                <tr>
                    <td><strong>{{ $event->device?->name ?? '#'.$event->device_id }}</strong></td>
                    <td>{{ $event->down_at?->format('d M H:i') }}</td>
                    <td>{{ $event->up_at?->format('d M H:i') ?? 'Ongoing' }}</td>
                    <td>{{ Calc::formatDuration($event->effectiveDurationSeconds()) }}</td>
                    <td>{{ Calc::formatDuration((int) $event->in_window_seconds) ?: '0m' }}</td>
                    <td><span class="status-badge warning">{{ ucfirst($event->window_classification) }}</span></td>
                </tr>
                @empty
                <tr class="no-sort-row"><td colspan="6" class="sla-empty"><i class="fa-solid fa-circle-check" style="color: var(--status-up);"></i> Nothing waiting for a decision.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <!-- Recent breaches -->
    <div class="sla-card">
        <div class="sla-card-head">
            <h3>Recent Ticket SLA Breaches</h3>
        </div>
        <table class="data-table" data-export-title="Recent Ticket SLA Breaches">
            <thead><tr><th>Ticket No</th><th>Title</th><th>Breach Type</th><th>Breached At</th></tr></thead>
            <tbody>
                @forelse($breaches as $breach)
                <tr>
                    <td><strong>{{ $breach->ticket->ticket_number ?? '—' }}</strong></td>
                    <td>{{ Str::limit($breach->ticket->title ?? '—', 34) }}</td>
                    <td><span class="status-badge down">{{ ucfirst($breach->type) }} SLA</span></td>
                    <td>{{ $breach->breached_at?->format('d M Y H:i') }}</td>
                </tr>
                @empty
                <tr class="no-sort-row"><td colspan="4" class="sla-empty">No breaches in this period.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="sla-card" style="margin-top: 1.5rem;">
    <div class="sla-card-head">
        <h3>Active SLA Policy Deadlines</h3>
        <a href="{{ route('sla.targets') }}">View all</a>
    </div>
    <table class="data-table" data-export-title="SLA Policies">
        <thead><tr><th>SLA Policy Name</th><th>Response Target</th><th>Resolution Target</th><th>Escalation Time</th><th>Daily Max</th></tr></thead>
        <tbody>
            @forelse($policies as $policy)
            <tr>
                <td><strong>{{ $policy->name }}</strong></td>
                <td>{{ $policy->response_time_minutes }} mins</td>
                <td>{{ $policy->resolution_time_minutes }} mins</td>
                <td>{{ $policy->escalation_time_minutes }} mins</td>
                <td>{{ $policy->max_tickets_per_day }} tickets</td>
            </tr>
            @empty
            <tr class="no-sort-row"><td colspan="5" class="sla-empty">No SLA policies configured.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const drillUrl = @json(route('sla.drilldown'));
    const base = @json($drillBase);
    const trend = @json($trend);
    const zones = @json($zones);
    const target = @json($target);

    // Availability trend — click a month to see its outages
    const values = trend.map(t => t.availability);
    const numeric = values.filter(v => v !== null);
    const minY = numeric.length ? Math.max(0, Math.floor(Math.min(...numeric, target) - 0.5)) : 95;

    const trendChart = new Chart(document.getElementById('slaComplianceChart'), {
        type: 'bar',
        data: {
            labels: trend.map(t => t.label),
            datasets: [
                {
                    type: 'line',
                    label: 'Target',
                    data: trend.map(() => target),
                    borderColor: '#ef4444',
                    borderDash: [6, 4],
                    borderWidth: 1.5,
                    pointRadius: 0,
                    fill: false,
                },
                {
                    label: 'Availability %',
                    data: values,
                    backgroundColor: values.map(v => v === null ? '#e2e8f0' : (v >= target ? 'rgba(116,198,43,0.75)' : 'rgba(239,68,68,0.75)')),
                    borderRadius: 4,
                },
            ],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        afterLabel: (ctx) => ctx.datasetIndex === 1 ? trend[ctx.dataIndex].events + ' outage(s) — click for details' : '',
                    },
                },
            },
            scales: {
                y: { min: minY, max: 100, ticks: { callback: v => v + '%' }, grid: { color: '#f1f5f9' } },
                x: { grid: { display: false } },
            },
        },
    });
    NmsDrilldown.bindChart(trendChart, ctx => NmsDrilldown.url(drillUrl, Object.assign({}, base, { type: 'month', value: trend[ctx.index].key })));

    // Ticket health — click a slice to list those tickets
    const health = @json($ticketHealth);
    const buckets = ['within', 'risk', 'breached'];
    const healthChart = new Chart(document.getElementById('slaHealthChart'), {
        type: 'doughnut',
        data: {
            labels: ['Within Target', 'At Risk', 'Breached'],
            datasets: [{
                data: buckets.map(b => health[b]),
                backgroundColor: ['#74C62B', '#f97316', '#ef4444'],
                hoverOffset: 6,
                borderWidth: 0,
            }],
        },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, cutout: '72%' },
    });
    NmsDrilldown.bindChart(healthChart, ctx => NmsDrilldown.url(drillUrl, Object.assign({}, base, { type: 'ticket_health', value: buckets[ctx.index] })));

    // Zone availability — click a bar to see the zone's devices
    const zoneCanvas = document.getElementById('slaZoneChart');
    if (zoneCanvas) {
        const zoneChart = new Chart(zoneCanvas, {
            type: 'bar',
            data: {
                labels: zones.map(z => z.name + ' (' + z.devices + ')'),
                datasets: [{
                    label: 'Availability %',
                    data: zones.map(z => z.availability),
                    backgroundColor: zones.map(z => z.availability === null ? '#e2e8f0' : (z.availability >= target ? 'rgba(116,198,43,0.8)' : 'rgba(239,68,68,0.8)')),
                    borderRadius: 4,
                    barThickness: 20,
                }],
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: {
                    x: { min: Math.max(0, Math.floor(Math.min(target, ...zones.map(z => z.availability ?? 100)) - 1)), max: 100, ticks: { callback: v => v + '%' } },
                    y: { grid: { display: false } },
                },
            },
        });
        NmsDrilldown.bindChart(zoneChart, ctx => NmsDrilldown.url(drillUrl, Object.assign({}, base, { type: 'zone', value: zones[ctx.index].name })));
    }

    document.querySelectorAll('.sla-click-row[data-drill]').forEach(function (row) {
        row.addEventListener('click', function () { NmsDrilldown.open(row.dataset.drill); });
    });
});
</script>
@endsection
