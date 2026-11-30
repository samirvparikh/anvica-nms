<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\DeviceDowntimeEvent;
use App\Models\MaintenanceWindow;
use App\Models\SlaBreach;
use App\Models\SlaPolicy;
use App\Models\SlaSetting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Sla\SlaCalculatorService;
use App\Services\UserScopeService;
use App\Services\ZoneScopeService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class SlaController extends Controller
{
    public function __construct(
        protected UserScopeService $userScope,
        protected SlaCalculatorService $sla,
        protected ZoneScopeService $zoneScope,
    ) {}

    public function dashboard(Request $request)
    {
        $filters = $this->filters($request);
        $devices = $this->scopedDevices($request, $filters['customerId']);
        $summary = $this->sla->summary($devices, $filters['from'], $filters['to']);
        $settings = $this->sla->settings();

        $trend = $this->sla->monthlyTrend($devices, 12);
        $zones = $this->sla->groupAvailability($summary['rows'], 'zone');
        $clusters = $this->sla->groupAvailability($summary['rows'], 'cluster');

        $tickets = $this->scopedTickets($request, $filters['customerId'], $devices)
            ->where('created_at', '>=', $filters['from'])
            ->where('created_at', '<=', $filters['to'])
            ->withCount('breaches')
            ->get();
        $ticketHealth = $this->ticketHealthCounts($tickets);
        $ticketTotal = array_sum($ticketHealth);
        $ticketCompliance = $ticketTotal > 0
            ? round((($ticketHealth['within'] + $ticketHealth['risk']) / $ticketTotal) * 100, 2)
            : null;

        $openTicketsCount = $this->scopedTickets($request, $filters['customerId'], $devices)
            ->whereIn('status', ['new', 'assigned', 'in_progress'])->count();

        $pendingEvents = DeviceDowntimeEvent::query()
            ->with('device')
            ->whereIn('device_id', $devices->pluck('id')->all() ?: [-1])
            ->where('sla_decision', DeviceDowntimeEvent::DECISION_PENDING)
            ->whereNotNull('up_at')
            ->latest('down_at')
            ->take(8)
            ->get();

        $policies = SlaPolicy::all();
        $breaches = SlaBreach::with('ticket')
            ->whereIn('ticket_id', $tickets->pluck('id')->all() ?: [-1])
            ->latest('breached_at')
            ->take(5)
            ->get();

        $worstDevices = $summary['rows']
            ->filter(fn ($row) => $row['availability'] !== null)
            ->sortBy('availability')
            ->take(6)
            ->values();

        return view('sla.dashboard', array_merge($filters, compact(
            'summary',
            'settings',
            'trend',
            'zones',
            'clusters',
            'ticketHealth',
            'ticketCompliance',
            'openTicketsCount',
            'pendingEvents',
            'policies',
            'breaches',
            'worstDevices',
        )));
    }

    public function reports(Request $request)
    {
        $filters = $this->filters($request);
        $devices = $this->scopedDevices($request, $filters['customerId']);
        $summary = $this->sla->summary($devices, $filters['from'], $filters['to']);
        $settings = $this->sla->settings();

        $tickets = $this->scopedTickets($request, $filters['customerId'], $devices)
            ->with(['customer', 'assignedTo', 'slaPolicy'])
            ->withCount('breaches')
            ->where('created_at', '>=', $filters['from'])
            ->where('created_at', '<=', $filters['to'])
            ->latest()
            ->get();

        $ticketHealth = $this->ticketHealthCounts($tickets);
        $zones = $this->sla->groupAvailability($summary['rows'], 'zone');

        return view('sla.reports', array_merge($filters, compact('summary', 'settings', 'tickets', 'ticketHealth', 'zones')));
    }

    public function targets(Request $request)
    {
        $policies = SlaPolicy::all();
        $settings = $this->sla->settings();

        return view('sla.targets', compact('policies', 'settings'));
    }

    public function maintenance(Request $request)
    {
        $maintenanceWindows = MaintenanceWindow::with('device')->latest()->get();

        return view('sla.maintenance', compact('maintenanceWindows'));
    }

    /**
     * Outages that touched time outside the SLA business window — admin decides how to count them.
     */
    public function outsideWindow(Request $request)
    {
        $filters = $this->filters($request);
        $devices = $this->scopedDevices($request, $filters['customerId']);
        $state = $request->query('state', 'pending');

        // Make sure older events have been classified before listing them.
        $this->sla->eventsOverlapping($devices->pluck('id')->all(), $filters['from'], $filters['to']);

        $events = DeviceDowntimeEvent::query()
            ->with(['device', 'decidedBy'])
            ->whereIn('device_id', $devices->pluck('id')->all() ?: [-1])
            ->whereIn('window_classification', [DeviceDowntimeEvent::WINDOW_OUTSIDE, DeviceDowntimeEvent::WINDOW_PARTIAL])
            ->where('down_at', '<=', $filters['to'])
            ->where(fn ($q) => $q->whereNull('up_at')->orWhere('up_at', '>=', $filters['from']))
            ->when($state === 'pending', fn ($q) => $q->where('sla_decision', DeviceDowntimeEvent::DECISION_PENDING))
            ->when($state === 'decided', fn ($q) => $q->where('sla_decision', '!=', DeviceDowntimeEvent::DECISION_PENDING))
            ->latest('down_at')
            ->get();

        $settings = $this->sla->settings();
        $treatments = SlaSetting::treatmentLabels();

        return view('sla.outside-window', array_merge($filters, compact('events', 'settings', 'treatments', 'state')));
    }

    public function decide(Request $request): \Illuminate\Http\RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'event_ids' => 'required|array|min:1|max:500',
            'event_ids.*' => 'integer',
            'decision' => ['required', Rule::in(array_keys(SlaSetting::treatmentLabels()))],
            'remarks' => 'nullable|string|max:500',
        ]);

        $allowedDeviceIds = $this->userScope->deviceIds($request->user());

        $updated = DeviceDowntimeEvent::query()
            ->whereIn('id', $validated['event_ids'])
            ->whereIn('device_id', $allowedDeviceIds ?: [-1])
            ->update([
                'sla_decision' => $validated['decision'],
                'sla_remarks' => $validated['remarks'] ?? null,
                'sla_decided_by' => $request->user()->id,
                'sla_decided_at' => now(),
            ]);

        $message = $updated.' outage(s) marked as "'.SlaSetting::treatmentLabels()[$validated['decision']].'".';

        if ($request->expectsJson()) {
            return response()->json(['updated' => $updated, 'message' => $message]);
        }

        return back()->with('success', $message);
    }

    public function settings()
    {
        $settings = $this->sla->settings();

        return view('sla.settings', [
            'settings' => $settings,
            'days' => SlaSetting::dayLabels(),
            'treatments' => SlaSetting::treatmentLabels(),
        ]);
    }

    public function updateSettings(Request $request)
    {
        $validated = $request->validate([
            'business_start_time' => 'required|date_format:H:i',
            'business_end_time' => 'required|date_format:H:i|different:business_start_time',
            'working_days' => 'required|array|min:1',
            'working_days.*' => 'integer|between:1,7',
            'holidays' => 'nullable|string|max:5000',
            'timezone' => 'required|timezone:all',
            'pending_treatment' => ['required', Rule::in(array_keys(SlaSetting::treatmentLabels()))],
            'availability_target' => 'required|numeric|min:0|max:100',
            'reclassify' => 'nullable|boolean',
        ]);

        $holidays = collect(preg_split('/[\s,]+/', (string) ($validated['holidays'] ?? '')))
            ->map(fn ($d) => trim($d))
            ->filter(fn ($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d))
            ->unique()->sort()->values()->all();

        $settings = SlaSetting::instance();
        $settings->fill([
            'business_start_time' => $validated['business_start_time'],
            'business_end_time' => $validated['business_end_time'],
            'working_days' => array_map('intval', $validated['working_days']),
            'holidays' => $holidays,
            'timezone' => $validated['timezone'],
            'pending_treatment' => $validated['pending_treatment'],
            'availability_target' => $validated['availability_target'],
        ])->save();

        $message = 'SLA business-hours settings saved.';

        if ($request->boolean('reclassify')) {
            // Re-evaluate undecided events against the new window; admin decisions are kept.
            $calculator = new SlaCalculatorService(new \App\Services\Sla\SlaWindowService($settings));
            $count = 0;
            DeviceDowntimeEvent::query()
                ->whereNull('sla_decided_by')
                ->whereNotNull('up_at')
                ->chunkById(500, function ($events) use ($calculator, &$count) {
                    foreach ($events as $event) {
                        $calculator->classify($event);
                        $count++;
                    }
                });
            $message .= ' '.$count.' outage(s) re-classified.';
        }

        return redirect()->route('sla.settings')->with('success', $message);
    }

    /**
     * JSON drill-down for clickable SLA charts.
     */
    public function drilldown(Request $request): JsonResponse
    {
        $request->validate([
            'type' => 'required|in:month,ticket_health,zone,cluster,device,breach_device',
            'value' => 'nullable|string|max:100',
        ]);

        $filters = $this->filters($request);
        $devices = $this->scopedDevices($request, $filters['customerId']);
        $type = $request->query('type');
        $value = (string) $request->query('value', '');

        return match ($type) {
            'month' => $this->drillMonth($devices, $value),
            'ticket_health' => $this->drillTicketHealth($request, $filters, $devices, $value),
            'zone', 'cluster' => $this->drillGroup($devices, $filters, $type, $value),
            default => $this->drillDevice($devices, $filters, (int) $value),
        };
    }

    protected function drillMonth(Collection $devices, string $month): JsonResponse
    {
        abort_unless(preg_match('/^\d{4}-\d{2}$/', $month), 422, 'Invalid month.');

        $from = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfMonth();
        $to = $from->copy()->endOfMonth();
        $rows = $this->eventRows($devices, $from, $to);

        return response()->json([
            'title' => 'Outages in '.$from->format('F Y'),
            'subtitle' => count($rows).' outage(s) · SLA window '.$this->sla->settings()->windowLabel(),
            'columns' => ['Device', 'Zone', 'Down At', 'Up At', 'Duration', 'Window', 'Counted', 'Decision', 'Reason'],
            'rows' => $rows,
            'link' => ['label' => 'Open outside-window queue', 'url' => route('sla.outside-window', ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'state' => 'all'])],
        ]);
    }

    protected function drillTicketHealth(Request $request, array $filters, Collection $devices, string $bucket): JsonResponse
    {
        abort_unless(in_array($bucket, ['within', 'risk', 'breached'], true), 422, 'Invalid bucket.');

        $tickets = $this->scopedTickets($request, $filters['customerId'], $devices)
            ->with('customer')
            ->withCount('breaches')
            ->where('created_at', '>=', $filters['from'])
            ->where('created_at', '<=', $filters['to'])
            ->latest()
            ->get()
            ->filter(fn (Ticket $t) => $this->ticketBucket($t) === $bucket);

        $labels = ['within' => 'Within Target', 'risk' => 'At Risk', 'breached' => 'Breached'];

        return response()->json([
            'title' => 'Tickets · '.$labels[$bucket],
            'subtitle' => $tickets->count().' ticket(s) created '.$filters['from']->format('d M Y').' – '.$filters['to']->format('d M Y'),
            'columns' => ['Ticket', 'Title', 'Customer', 'Priority', 'Status', 'Created', 'Resolution Deadline', 'Resolved At'],
            'rows' => $tickets->map(fn (Ticket $t) => [
                $t->ticket_number,
                $t->title,
                $t->customer?->name ?? '—',
                ucfirst((string) $t->priority),
                ucwords(str_replace('_', ' ', (string) $t->status)),
                $t->created_at?->format('d M Y H:i'),
                $t->resolution_sla_deadline?->format('d M Y H:i') ?? '—',
                $t->resolved_at?->format('d M Y H:i') ?? '—',
            ])->values(),
        ]);
    }

    protected function drillGroup(Collection $devices, array $filters, string $key, string $name): JsonResponse
    {
        $rows = $this->sla->deviceAvailability($devices, $filters['from'], $filters['to'])
            ->filter(fn ($row) => (string) $row[$key] === $name)
            ->values();

        return response()->json([
            'title' => ucfirst($key).' · '.$name,
            'subtitle' => $rows->count().' device(s) · '.$filters['from']->format('d M Y').' – '.$filters['to']->format('d M Y'),
            'columns' => ['Device', 'IP', 'Zone', 'Cluster', 'Health', 'Outages', 'Counted Downtime', 'Availability', 'Status'],
            'rows' => $rows->map(fn ($r) => [
                $r['device'], $r['ip'], $r['zone'], $r['cluster'], $r['health'], $r['events'],
                SlaCalculatorService::formatDuration($r['counted_seconds']),
                $r['availability'] === null ? '—' : $r['availability'].'%',
                $r['status'],
            ]),
            'row_links' => $rows->map(fn ($r) => route('sla.drilldown', ['type' => 'device', 'value' => $r['device_id'], 'from' => $filters['from']->toDateString(), 'to' => $filters['to']->toDateString()]))->values(),
        ]);
    }

    protected function drillDevice(Collection $devices, array $filters, int $deviceId): JsonResponse
    {
        $device = $devices->firstWhere('id', $deviceId);
        abort_unless($device, 404);

        $rows = $this->eventRows(collect([$device]), $filters['from'], $filters['to']);

        return response()->json([
            'title' => 'Outages · '.$device->name,
            'subtitle' => count($rows).' outage(s) · '.$filters['from']->format('d M Y').' – '.$filters['to']->format('d M Y'),
            'columns' => ['Device', 'Zone', 'Down At', 'Up At', 'Duration', 'Window', 'Counted', 'Decision', 'Reason'],
            'rows' => $rows,
            'link' => ['label' => 'Open device report', 'url' => route('reports.device.show', $device->id)],
        ]);
    }

    /**
     * @param  Collection<int, Device>  $devices
     * @return list<list<string>>
     */
    protected function eventRows(Collection $devices, Carbon $from, Carbon $to): array
    {
        $byId = $devices->keyBy('id');
        $maintenance = $this->sla->maintenanceExclusions($devices->pluck('id')->all(), $from, $to);

        return $this->sla->eventsOverlapping($devices->pluck('id')->all(), $from, $to)
            ->map(function (DeviceDowntimeEvent $event) use ($byId, $from, $to, $maintenance) {
                $device = $byId->get($event->device_id);
                $seconds = $this->sla->countedSeconds($event, $from, $to, $maintenance[$event->device_id] ?? []);

                return [
                    $device?->name ?? '#'.$event->device_id,
                    $device?->zoneLabel() ?? '—',
                    $event->down_at?->format('d M Y H:i'),
                    $event->up_at?->format('d M Y H:i') ?? 'Ongoing',
                    SlaCalculatorService::formatDuration($event->effectiveDurationSeconds()),
                    ucfirst((string) $event->window_classification),
                    SlaCalculatorService::formatDuration($seconds['counted']),
                    $event->decisionLabel(),
                    (string) $event->reason,
                ];
            })->values()->all();
    }

    /**
     * @return array{isAdmin: bool, customerId: int|null, customers: Collection, from: Carbon, to: Carbon}
     */
    protected function filters(Request $request): array
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();
        $customerId = $isAdmin ? ($request->integer('user_id') ?: null) : null;
        $customers = $isAdmin ? User::query()->customers()->orderBy('name')->get() : collect();

        $from = $request->date('from')?->startOfDay() ?? now()->startOfMonth();
        $to = $request->date('to')?->endOfDay() ?? now();

        if ($from->greaterThan($to)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }

        return compact('isAdmin', 'customerId', 'customers', 'from', 'to');
    }

    /**
     * @return Collection<int, Device>
     */
    protected function scopedDevices(Request $request, ?int $customerId): Collection
    {
        return $this->userScope->devicesQuery($request->user(), $customerId)->orderBy('asset_name')->get();
    }

    protected function scopedTickets(Request $request, ?int $customerId, Collection $devices): \Illuminate\Database\Eloquent\Builder
    {
        $user = $request->user();
        $query = Ticket::query();

        if (! $user->isAdmin()) {
            $query->where('customer_id', $user->id);
        } elseif ($customerId) {
            $query->where('customer_id', $customerId);
        }

        if ($this->zoneScope->isActive()) {
            $query->whereIn('device_id', $devices->pluck('id')->all() ?: [-1]);
        }

        return $query;
    }

    /**
     * @param  Collection<int, Ticket>  $tickets
     * @return array{within: int, risk: int, breached: int}
     */
    protected function ticketHealthCounts(Collection $tickets): array
    {
        $counts = ['within' => 0, 'risk' => 0, 'breached' => 0];
        foreach ($tickets as $ticket) {
            $counts[$this->ticketBucket($ticket)]++;
        }

        return $counts;
    }

    protected function ticketBucket(Ticket $ticket): string
    {
        $now = now();
        $deadline = $ticket->resolution_sla_deadline;
        $open = in_array($ticket->status, ['new', 'assigned', 'in_progress', 'open', 'pending'], true) && ! $ticket->resolved_at;

        if (($ticket->breaches_count ?? 0) > 0) {
            return 'breached';
        }

        if ($deadline && $ticket->resolved_at && $ticket->resolved_at->gt($deadline)) {
            return 'breached';
        }

        if ($deadline && $open && $now->gt($deadline)) {
            return 'breached';
        }

        if ($open && (($deadline && $now->diffInMinutes($deadline, false) <= 60)
            || ($ticket->response_sla_deadline && ! $ticket->responded_at && $now->gt($ticket->response_sla_deadline)))) {
            return 'risk';
        }

        return 'within';
    }
}
