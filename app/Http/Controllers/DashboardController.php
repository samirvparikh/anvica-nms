<?php

namespace App\Http\Controllers;

use App\Models\Alert;
use App\Repositories\AlertRepository;
use App\Models\Device;
use App\Models\DeviceMetric;
use App\Services\UserScopeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function __construct(
        protected UserScopeService $userScope,
        protected AlertRepository $alertRepository,
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $customerId = $request->query('user_id');
        if (!$user->isAdmin()) {
            $customerId = null;
        }

        $deviceQuery = $this->userScope->devicesQuery($user, $customerId);

        $totalDevices = (clone $deviceQuery)->count();
        $upDevices = (clone $deviceQuery)->where('health_status', Device::HEALTH_UP)->count();
        $downDevices = (clone $deviceQuery)->where('health_status', Device::HEALTH_DOWN)->count();
        $warningDevices = (clone $deviceQuery)->where('health_status', Device::HEALTH_WARNING)->count();
        $unknownDevices = max(0, $totalDevices - $upDevices - $downDevices - $warningDevices);

        $zoneSummary = $this->zoneSummary((clone $deviceQuery)->get());

        $deviceIds = $this->userScope->deviceIds($user, $customerId);

        $alertQuery = $this->userScope->alertsQuery($user, $customerId);
        $openAlerts = (clone $alertQuery)->where('status', Alert::STATUS_OPEN)->count();
        $totalAlarms = $openAlerts;
        $criticalAlarms = (clone $alertQuery)->where('status', Alert::STATUS_OPEN)->where('severity', Alert::SEVERITY_CRITICAL)->count();
        $warningAlarms = (clone $alertQuery)->where('status', Alert::STATUS_OPEN)->whereIn('severity', [Alert::SEVERITY_WARNING, Alert::SEVERITY_INFO])->count();

        $recentAlerts = (clone $alertQuery)
            ->with('device')
            ->latest()
            ->take(4)
            ->get();

        $cpuTrend = DeviceMetric::select('metric_value', 'recorded_at')
            ->whereIn('device_id', $deviceIds)
            ->where('metric_slug', 'cpu')
            ->latest('recorded_at')
            ->take(12)
            ->get()
            ->reverse()
            ->values();

        $ramTrend = DeviceMetric::select('metric_value', 'recorded_at')
            ->whereIn('device_id', $deviceIds)
            ->where('metric_slug', 'ram')
            ->latest('recorded_at')
            ->take(12)
            ->get()
            ->reverse()
            ->values();

        $timestamps = \App\Models\DeviceInterfaceLog::whereIn('device_id', $deviceIds)
            ->select('recorded_at')
            ->distinct()
            ->orderBy('recorded_at', 'desc')
            ->take(13)
            ->pluck('recorded_at')
            ->reverse()
            ->values();

        $bandwidthLabels = [];
        $bandwidthTimestamps = [];
        $bandwidthIn = [];
        $bandwidthOut = [];

        if ($timestamps->count() >= 2) {
            $allLogs = \App\Models\DeviceInterfaceLog::whereIn('device_id', $deviceIds)
                ->whereIn('recorded_at', $timestamps)
                ->get()
                ->groupBy(fn ($log) => $log->recorded_at->toDateTimeString());

            for ($i = 1; $i < $timestamps->count(); $i++) {
                $tPrev = $timestamps[$i - 1];
                $tCurr = $timestamps[$i];
                
                $seconds = max(1, $tPrev->diffInSeconds($tCurr));
                
                $logsPrev = collect($allLogs->get($tPrev->toDateTimeString()) ?? [])
                    ->keyBy(fn ($l) => $l->device_id . '|' . $l->interface_name);
                    
                $logsCurr = collect($allLogs->get($tCurr->toDateTimeString()) ?? []);
                    
                $totalRxMbps = 0;
                $totalTxMbps = 0;
                
                foreach ($logsCurr as $curr) {
                    $key = $curr->device_id . '|' . $curr->interface_name;
                    if (isset($logsPrev[$key])) {
                        $prev = $logsPrev[$key];
                        $rxDiff = max(0, $curr->rx - $prev->rx);
                        $txDiff = max(0, $curr->tx - $prev->tx);
                        
                        $totalRxMbps += ($rxDiff * 8) / ($seconds * 1_000_000);
                        $totalTxMbps += ($txDiff * 8) / ($seconds * 1_000_000);
                    }
                }
                
                $bandwidthLabels[] = $tCurr->format('H:i');
                $bandwidthTimestamps[] = $tCurr->format('Y-m-d H:i:s');
                $bandwidthIn[] = round($totalRxMbps, 2);
                $bandwidthOut[] = round($totalTxMbps, 2);
            }
        }

        if (count($bandwidthIn) === 0) {
            $bandwidthLabels = ['00:00', '04:00', '08:00', '12:00', '16:00', '20:00', '24:00'];
            $bandwidthIn = [35, 45, 78, 98, 92, 60, 48];
            $bandwidthOut = [20, 28, 60, 72, 68, 40, 30];
            $bandwidthTimestamps = []; // sample data: nothing to drill into
        }

        $temperatureTrend = DeviceMetric::select('metric_value', 'recorded_at')
            ->whereIn('device_id', $deviceIds)
            ->where('metric_slug', 'temperature')
            ->latest('recorded_at')
            ->take(12)
            ->get()
            ->reverse()
            ->values();

        $devices = (clone $deviceQuery)->with(['service', 'vendor'])->take(10)->get();
        $healthScores = $devices->map(fn (Device $device) => [
            'name' => $device->name,
            'score' => $device->healthScore(),
        ]);

        $topInterfaces = Device::with('interfaces')
            ->whereIn('id', $deviceIds)
            ->get()
            ->flatMap(fn (Device $device) => $device->interfaces->map(fn ($iface) => [
                'name' => $device->name . ' / ' . $iface->interface_name,
                'utilization' => min(100, (int) (($iface->rx + $iface->tx) / 50000)),
            ]))
            ->sortByDesc('utilization')
            ->take(4)
            ->values()
            ->all();

        if (empty($topInterfaces)) {
            $topInterfaces = [
                ['name' => 'Gig0/1', 'utilization' => 85],
                ['name' => 'Gig0/2', 'utilization' => 72],
                ['name' => 'Gig0/3', 'utilization' => 65],
                ['name' => 'Gig0/4', 'utilization' => 40],
            ];
        }

        return view('dashboard', compact(
            'totalDevices',
            'upDevices',
            'downDevices',
            'warningDevices',
            'totalAlarms',
            'criticalAlarms',
            'warningAlarms',
            'recentAlerts',
            'topInterfaces',
            'cpuTrend',
            'ramTrend',
            'bandwidthLabels',
            'bandwidthIn',
            'bandwidthOut',
            'bandwidthTimestamps',
            'unknownDevices',
            'zoneSummary',
            'temperatureTrend',
            'healthScores',
        ));
    }

    /**
     * Device counts by health status per zone (for the zone-wise stacked chart).
     *
     * @param  \Illuminate\Support\Collection<int, Device>  $devices
     * @return list<array{name: string, id: int|null, up: int, warning: int, down: int, unknown: int}>
     */
    protected function zoneSummary($devices): array
    {
        return $devices
            ->groupBy(fn (Device $d) => $d->zone_id ?: 0)
            ->map(function ($group, $zoneId) {
                $up = $group->where('health_status', Device::HEALTH_UP)->count();
                $warning = $group->where('health_status', Device::HEALTH_WARNING)->count();
                $down = $group->where('health_status', Device::HEALTH_DOWN)->count();

                return [
                    'name' => $zoneId ? ($group->first()->zoneLabel() ?? 'Zone #'.$zoneId) : 'Unassigned',
                    'id' => $zoneId ?: null,
                    'up' => $up,
                    'warning' => $warning,
                    'down' => $down,
                    'unknown' => $group->count() - $up - $warning - $down,
                ];
            })
            ->sortBy('name')
            ->values()
            ->all();
    }

    /**
     * JSON drill-down for clickable dashboard charts.
     *
     *  type=status&value=Up|Down|Warning|Unknown[&zone=<id>|none]
     *  type=bandwidth&value=<Y-m-d H:i:s>
     */
    public function drilldown(Request $request)
    {
        $request->validate([
            'type' => 'required|in:status,bandwidth',
            'value' => 'required|string|max:40',
            'zone' => 'nullable|string|max:20',
        ]);

        $user = $request->user();
        $customerId = $user->isAdmin() ? ($request->integer('user_id') ?: null) : null;
        $value = (string) $request->query('value');

        if ($request->query('type') === 'bandwidth') {
            $at = \Carbon\Carbon::parse($value);
            $deviceIds = $this->userScope->deviceIds($user, $customerId);

            $logs = \App\Models\DeviceInterfaceLog::query()
                ->with('device')
                ->whereIn('device_id', $deviceIds ?: [-1])
                ->where('recorded_at', $at)
                ->get();

            $previousAt = \App\Models\DeviceInterfaceLog::query()
                ->whereIn('device_id', $deviceIds ?: [-1])
                ->where('recorded_at', '<', $at)
                ->max('recorded_at');

            $previous = $previousAt
                ? \App\Models\DeviceInterfaceLog::query()
                    ->whereIn('device_id', $deviceIds ?: [-1])
                    ->where('recorded_at', $previousAt)
                    ->get()
                    ->keyBy(fn ($l) => $l->device_id.'|'.$l->interface_name)
                : collect();

            $seconds = $previousAt ? max(1, \Carbon\Carbon::parse($previousAt)->diffInSeconds($at)) : null;

            $rows = $logs->map(function ($log) use ($previous, $seconds) {
                $prev = $previous->get($log->device_id.'|'.$log->interface_name);
                $in = $prev && $seconds ? round(max(0, $log->rx - $prev->rx) * 8 / ($seconds * 1_000_000), 3) : null;
                $out = $prev && $seconds ? round(max(0, $log->tx - $prev->tx) * 8 / ($seconds * 1_000_000), 3) : null;

                return [
                    $log->device?->name ?? '—',
                    $log->interface_name,
                    $log->status ?? '—',
                    $in === null ? '—' : $in,
                    $out === null ? '—' : $out,
                    \App\Support\ByteFormatter::formatBytes($log->rx),
                    \App\Support\ByteFormatter::formatBytes($log->tx),
                    $log->recorded_at?->format('d M Y H:i:s'),
                ];
            })->sortByDesc(fn ($r) => is_numeric($r[3]) ? $r[3] : -1)->values();

            return response()->json([
                'title' => 'Bandwidth at '.$at->format('d M Y H:i'),
                'subtitle' => $rows->count().' interface sample(s)',
                'columns' => ['Device', 'Interface', 'Status', 'In (Mbps)', 'Out (Mbps)', 'RX Total', 'TX Total', 'Recorded'],
                'rows' => $rows,
                'link' => ['label' => 'Open performance report', 'url' => route('reports.performance-traffic', array_filter(['user_id' => $customerId]))],
            ]);
        }

        $query = $this->userScope->devicesQuery($user, $customerId)->with(['service', 'vendor']);

        if ($request->filled('zone')) {
            $zone = $request->query('zone');
            $zone === 'none' ? $query->whereNull('zone_id') : $query->where('zone_id', (int) $zone);
        }

        $known = [Device::HEALTH_UP, Device::HEALTH_DOWN, Device::HEALTH_WARNING];
        if (in_array($value, $known, true)) {
            $query->where('health_status', $value);
        } else {
            $query->where(fn ($q) => $q->whereNull('health_status')->orWhereNotIn('health_status', $known));
        }

        $devices = $query->orderBy('asset_name')->get();

        return response()->json([
            'title' => $value.' devices',
            'subtitle' => $devices->count().' device(s)',
            'columns' => ['Device', 'IP Address', 'Type', 'Zone', 'Cluster', 'Location', 'Mode', 'Last Seen'],
            'rows' => $devices->map(fn (Device $d) => [
                $d->name,
                $d->ip_address,
                $d->type ?? '—',
                $d->zoneLabel() ?? '—',
                $d->clusterLabel() ?? '—',
                $d->location ?? '—',
                ucfirst($d->monitoringMode()),
                $d->last_seen?->format('d M Y H:i:s') ?? 'Never',
            ]),
            'row_links' => $devices->map(fn (Device $d) => route('reports.device.show', $d->id))->values(),
            'row_links_navigate' => true,
        ]);
    }
}
