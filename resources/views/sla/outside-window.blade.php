@extends('layouts.app')

@php use App\Services\Sla\SlaCalculatorService as Calc; @endphp

@section('content')
<div class="page-header">
    <div class="page-title">
        <h1>Outside-Window Outages</h1>
        <p>Network events that happened (fully or partly) outside the SLA window <strong>{{ $settings->windowLabel() }}</strong>.
            {{ $isAdmin ? 'Decide how each one counts toward SLA.' : 'An administrator decides how each one counts toward SLA.' }}</p>
    </div>
    @if($isAdmin)
    <div class="page-actions">
        <a href="{{ route('sla.settings') }}" class="btn-secondary sla-btn-outline"><i class="fa-solid fa-clock"></i> Business Hours</a>
    </div>
    @endif
</div>

@include('sla._filters', ['keep' => ['state' => $state]])

<div class="sla-tabs">
    @foreach(['pending' => 'Pending decision', 'decided' => 'Decided', 'all' => 'All'] as $key => $label)
        <a href="{{ request()->fullUrlWithQuery(['state' => $key]) }}" class="{{ $state === $key ? 'active' : '' }}">{{ $label }}</a>
    @endforeach
</div>

<div class="sla-info-row">
    <div><i class="fa-solid fa-circle-info"></i>
        <strong>Inside</strong> outages count automatically. <strong>Partial / Outside</strong> outages wait here.
        While pending they count as: <em>{{ $treatments[$settings->pending_treatment] ?? $settings->pending_treatment }}</em>.
    </div>
</div>

<form method="POST" action="{{ $isAdmin ? route('sla.outside-window.decide') : '#' }}" id="slaDecisionForm" class="sla-card">
    @csrf
    @if($isAdmin)
    <div class="sla-decision-bar">
        <span id="slaSelectedCount">0 selected</span>
        <select name="decision" class="form-control" required>
            @foreach($treatments as $value => $label)
                <option value="{{ $value }}">{{ $label }}</option>
            @endforeach
        </select>
        <input type="text" name="remarks" class="form-control" maxlength="500" placeholder="Remarks (e.g. planned power work, customer site closed)">
        <button type="submit" class="btn-add" id="slaDecideBtn" disabled><i class="fa-solid fa-gavel"></i> Apply to selected</button>
    </div>
    @endif

    <table class="data-table data-table-filterable" data-export-title="Outside-Window Outages" data-export-meta="{{ $from->format('d M Y') }} – {{ $to->format('d M Y') }} · window {{ $settings->windowLabel() }}">
        <thead>
            <tr>
                @if($isAdmin)<th class="col-actions" style="width: 36px;"><input type="checkbox" id="slaSelectAll" aria-label="Select all"></th>@endif
                <th class="sortable">Device</th>
                <th class="sortable">Zone</th>
                <th class="sortable">Down At</th>
                <th class="sortable">Up At</th>
                <th class="sortable">Total Duration</th>
                <th class="sortable">Inside Window</th>
                <th class="sortable">Outside Window</th>
                <th class="sortable">Type</th>
                <th class="sortable">Decision</th>
                <th class="sortable">Decided By</th>
                <th class="sortable">Remarks</th>
                <th class="sortable">Reason</th>
            </tr>
        </thead>
        <tbody>
            @forelse($events as $event)
                @php
                    $total = $event->effectiveDurationSeconds();
                    $inside = (int) $event->in_window_seconds;
                @endphp
                <tr>
                    @if($isAdmin)<td><input type="checkbox" name="event_ids[]" value="{{ $event->id }}" class="sla-event-check" aria-label="Select outage {{ $event->id }}"></td>@endif
                    <td><strong>{{ $event->device?->name ?? '#'.$event->device_id }}</strong></td>
                    <td>{{ $event->device?->zoneLabel() ?? '—' }}</td>
                    <td>{{ $event->down_at?->format('d M Y H:i') }}</td>
                    <td>{{ $event->up_at?->format('d M Y H:i') ?? 'Ongoing' }}</td>
                    <td>{{ Calc::formatDuration($total) }}</td>
                    <td>{{ Calc::formatDuration($inside) }}</td>
                    <td>{{ Calc::formatDuration(max(0, $total - $inside)) }}</td>
                    <td><span class="status-badge {{ $event->window_classification === 'outside' ? 'inactive' : 'warning' }}">{{ ucfirst($event->window_classification) }}</span></td>
                    <td><span class="status-badge {{ $event->needsAdminDecision() ? 'warning' : ($event->sla_decision === 'exclude' ? 'inactive' : 'up') }}">{{ $event->decisionLabel() }}</span></td>
                    <td>{{ $event->decidedBy?->name ?? '—' }}@if($event->sla_decided_at)<br><small class="sla-muted">{{ $event->sla_decided_at->format('d M H:i') }}</small>@endif</td>
                    <td>{{ $event->sla_remarks ?: '—' }}</td>
                    <td>{{ $event->reason ?: '—' }}</td>
                </tr>
            @empty
                <tr class="no-sort-row"><td colspan="{{ $isAdmin ? 13 : 12 }}" class="sla-empty"><i class="fa-solid fa-circle-check" style="color: var(--status-up);"></i> No outside-window outages for this filter.</td></tr>
            @endforelse
        </tbody>
    </table>
</form>

@if($isAdmin)
<script>
document.addEventListener('DOMContentLoaded', function () {
    const all = document.getElementById('slaSelectAll');
    const btn = document.getElementById('slaDecideBtn');
    const count = document.getElementById('slaSelectedCount');
    const checks = () => Array.from(document.querySelectorAll('.sla-event-check')).filter(c => c.closest('tr').style.display !== 'none');

    function refresh() {
        const n = checks().filter(c => c.checked).length;
        count.textContent = n + ' selected';
        btn.disabled = n === 0;
    }

    all && all.addEventListener('change', function () {
        checks().forEach(c => { c.checked = all.checked; });
        refresh();
    });
    document.querySelectorAll('.sla-event-check').forEach(c => c.addEventListener('change', refresh));
    refresh();
});
</script>
@endif
@endsection
