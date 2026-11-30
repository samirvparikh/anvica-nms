<?php

namespace App\Http\Controllers;

use App\Models\Alert;
use App\Models\Device;
use App\Models\User;
use App\Services\Sla\SlaCalculatorService;
use App\Services\UserScopeService;
use App\Services\ZoneScopeService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Zone / Cluster wise view of devices, health, alerts and SLA availability.
 */
class ZoneController extends Controller
{
    public function __construct(
        protected UserScopeService $userScope,
        protected ZoneScopeService $zoneScope,
        protected SlaCalculatorService $sla,
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();
        $customerId = $isAdmin ? ($request->integer('user_id') ?: null) : null;
        $customers = $isAdmin ? User::query()->customers()->orderBy('name')->get() : collect();
        $groupBy = $request->query('group', 'zone') === 'cluster' ? 'cluster' : 'zone';

        $from = $request->date('from')?->startOfDay() ?? now()->startOfMonth();
        $to = $request->date('to')?->endOfDay() ?? now();

        $devices = $this->userScope->devicesQuery($user, $customerId)->orderBy('asset_name')->get();
        $availability = $this->sla->deviceAvailability($devices, $from, $to)->keyBy('device_id');

        $openAlerts = $this->userScope->alertsQuery($user, $customerId)
            ->where('status', Alert::STATUS_OPEN)
            ->selectRaw('device_id, count(*) as aggregate')
            ->groupBy('device_id')
            ->pluck('aggregate', 'device_id');

        $rows = $devices->map(function (Device $device) use ($availability, $openAlerts) {
            $sla = $availability->get($device->id, []);

            return [
                'device_id' => $device->id,
                'device' => $device->name,
                'ip' => $device->ip_address,
                'type' => $device->type,
                'zone' => $device->zoneLabel() ?? 'Unassigned',
                'cluster' => $device->clusterLabel() ?? 'Unassigned',
                'location' => $device->location ?? '—',
                'health' => $device->health_status ?? 'Unknown',
                'mode' => $device->monitoringMode(),
                'last_seen' => $device->last_seen?->format('d M Y H:i'),
                'open_alerts' => (int) ($openAlerts[$device->id] ?? 0),
                'availability' => $sla['availability'] ?? null,
                'window_seconds' => $sla['window_seconds'] ?? 0,
                'counted_seconds' => $sla['counted_seconds'] ?? 0,
            ];
        });

        $groups = $this->groups($rows, $groupBy);

        return view('zones.index', [
            'rows' => $rows,
            'groups' => $groups,
            'groupBy' => $groupBy,
            'isAdmin' => $isAdmin,
            'customers' => $customers,
            'customerId' => $customerId,
            'from' => $from,
            'to' => $to,
            'target' => (float) $this->sla->settings()->availability_target,
            'scopeLabel' => $this->zoneScope->label(),
        ]);
    }

    public function setScope(Request $request)
    {
        if ($request->boolean('clear')) {
            $this->zoneScope->set(null, null);

            return back()->with('success', 'Zone / Cluster filter cleared.');
        }

        $zones = $this->zoneScope->zoneOptions();
        $clusters = $this->zoneScope->clusterOptions();

        $zoneId = $request->integer('zone_id') ?: null;
        $clusterId = $request->integer('cluster_id') ?: null;

        $this->zoneScope->set(
            $zoneId && isset($zones[$zoneId]) ? $zoneId : null,
            $clusterId && isset($clusters[$clusterId]) ? $clusterId : null,
        );

        return back();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    protected function groups(Collection $rows, string $key): Collection
    {
        return $rows->groupBy($key)->map(function (Collection $group, $name) {
            $window = (int) $group->sum('window_seconds');
            $counted = (int) $group->sum('counted_seconds');

            return [
                'name' => (string) $name,
                'devices' => $group->count(),
                'up' => $group->where('health', Device::HEALTH_UP)->count(),
                'warning' => $group->where('health', Device::HEALTH_WARNING)->count(),
                'down' => $group->where('health', Device::HEALTH_DOWN)->count(),
                'open_alerts' => (int) $group->sum('open_alerts'),
                'availability' => $this->sla->availabilityPercent($window, $counted),
                'sub' => $group->groupBy(fn ($r) => $r['zone'] === $name ? $r['cluster'] : $r['zone'])->map->count()->sortKeys(),
            ];
        })->sortBy('name')->values();
    }
}
