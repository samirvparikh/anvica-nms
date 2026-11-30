<?php

namespace App\Services\Sla;

use App\Models\Device;
use App\Models\DeviceDowntimeEvent;
use App\Models\MaintenanceWindow;
use App\Models\SlaSetting;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Availability / MTTR / MTBF based on device downtime events, counted against the
 * SLA business-hours window. Outages that touch time outside the window are left
 * for an admin to decide (count full / count in-window part / exclude).
 */
class SlaCalculatorService
{
    public function __construct(
        protected SlaWindowService $window,
    ) {}

    public function settings(): SlaSetting
    {
        return $this->window->settings();
    }

    /**
     * Classify an event against the window and set its default decision.
     * Fully in-window outages are counted automatically; anything touching
     * time outside the window waits for an admin decision.
     */
    public function classify(DeviceDowntimeEvent $event, bool $save = true): DeviceDowntimeEvent
    {
        if (! $event->down_at) {
            return $event;
        }

        $end = $event->up_at ?? now();
        $total = max(0, $end->getTimestamp() - $event->down_at->getTimestamp());
        $inWindow = $this->window->businessSecondsBetween($event->down_at, $end);

        $classification = match (true) {
            $total === 0 || $inWindow >= $total => DeviceDowntimeEvent::WINDOW_INSIDE,
            $inWindow === 0 => DeviceDowntimeEvent::WINDOW_OUTSIDE,
            default => DeviceDowntimeEvent::WINDOW_PARTIAL,
        };

        $event->window_classification = $classification;
        $event->in_window_seconds = $inWindow;

        $decided = $event->sla_decided_by !== null
            || ! in_array($event->sla_decision, [null, DeviceDowntimeEvent::DECISION_AUTO, DeviceDowntimeEvent::DECISION_PENDING], true);

        if (! $decided) {
            $event->sla_decision = $classification === DeviceDowntimeEvent::WINDOW_INSIDE
                ? DeviceDowntimeEvent::DECISION_AUTO
                : DeviceDowntimeEvent::DECISION_PENDING;
        }

        if ($save && $event->exists && $event->isDirty()) {
            $event->saveQuietly();
        }

        return $event;
    }

    /**
     * Seconds of this event (clipped to [$from, $to]) that count against SLA.
     *
     * @param  list<array{0: int, 1: int}>  $exclusions  maintenance windows for the device
     * @return array{total: int, in_window: int, counted: int}
     */
    public function countedSeconds(DeviceDowntimeEvent $event, CarbonInterface $from, CarbonInterface $to, array $exclusions = []): array
    {
        $start = $event->down_at->greaterThan($from) ? $event->down_at : $from;
        $eventEnd = $event->up_at ?? now();
        $end = $eventEnd->lessThan($to) ? $eventEnd : $to;

        if ($end->lessThanOrEqualTo($start)) {
            return ['total' => 0, 'in_window' => 0, 'counted' => 0];
        }

        $total = $this->window->wallSecondsBetween($start, $end, $exclusions);
        $inWindow = $this->window->businessSecondsBetween($start, $end, $exclusions);

        $decision = $event->sla_decision;
        if ($decision === null || $decision === DeviceDowntimeEvent::DECISION_PENDING) {
            $decision = $inWindow >= $total ? DeviceDowntimeEvent::DECISION_AUTO : $this->settings()->pending_treatment;
        }

        $counted = match ($decision) {
            SlaSetting::TREAT_COUNT => $total,
            SlaSetting::TREAT_EXCLUDE => 0,
            default => $inWindow,
        };

        return ['total' => $total, 'in_window' => $inWindow, 'counted' => $counted];
    }

    /**
     * Per-device availability over the business window.
     *
     * @param  Collection<int, Device>  $devices
     * @return Collection<int, array<string, mixed>>
     */
    public function deviceAvailability(Collection $devices, CarbonInterface $from, CarbonInterface $to): Collection
    {
        $to = $this->capToNow($to);
        $deviceIds = $devices->pluck('id')->all();
        $events = $this->eventsOverlapping($deviceIds, $from, $to)->groupBy('device_id');
        $maintenance = $this->maintenanceExclusions($deviceIds, $from, $to);
        $target = (float) $this->settings()->availability_target;
        $baseWindow = $this->window->businessSecondsBetween($from, $to);

        return $devices->map(function (Device $device) use ($events, $maintenance, $from, $to, $target, $baseWindow) {
            $exclusions = $maintenance[$device->id] ?? [];
            $windowSeconds = $exclusions === [] ? $baseWindow : $this->window->businessSecondsBetween($from, $to, $exclusions);
            $deviceEvents = $events->get($device->id, collect());

            $counted = 0;
            $rawDowntime = 0;
            $pending = 0;

            foreach ($deviceEvents as $event) {
                $seconds = $this->countedSeconds($event, $from, $to, $exclusions);
                $counted += $seconds['counted'];
                $rawDowntime += $seconds['total'];
                if ($event->needsAdminDecision()) {
                    $pending++;
                }
            }

            $availability = $this->availabilityPercent($windowSeconds, $counted);

            return [
                'device_id' => $device->id,
                'device' => $device->name,
                'ip' => $device->ip_address,
                'zone_id' => $device->zone_id,
                'zone' => $device->zoneLabel() ?? 'Unassigned',
                'cluster_id' => $device->cluster_id,
                'cluster' => $device->clusterLabel() ?? 'Unassigned',
                'health' => $device->health_status,
                'window_seconds' => $windowSeconds,
                'downtime_seconds' => $rawDowntime,
                'counted_seconds' => $counted,
                'events' => $deviceEvents->count(),
                'pending' => $pending,
                'availability' => $availability,
                'target' => $target,
                'status' => $availability === null ? 'No data' : ($availability >= $target ? 'Compliant' : 'Breach'),
            ];
        })->values();
    }

    /**
     * Aggregate rows (from deviceAvailability) into groups, e.g. by zone or cluster.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    public function groupAvailability(Collection $rows, string $key): Collection
    {
        $target = (float) $this->settings()->availability_target;

        return $rows->groupBy($key)->map(function (Collection $group, $name) use ($target, $key) {
            $window = (int) $group->sum('window_seconds');
            $counted = (int) $group->sum('counted_seconds');
            $availability = $this->availabilityPercent($window, $counted);

            return [
                'name' => (string) $name,
                'id' => $group->first()[$key.'_id'] ?? null,
                'devices' => $group->count(),
                'up' => $group->where('health', Device::HEALTH_UP)->count(),
                'down' => $group->where('health', Device::HEALTH_DOWN)->count(),
                'events' => (int) $group->sum('events'),
                'pending' => (int) $group->sum('pending'),
                'counted_seconds' => $counted,
                'availability' => $availability,
                'status' => $availability === null ? 'No data' : ($availability >= $target ? 'Compliant' : 'Breach'),
            ];
        })->sortBy('name')->values();
    }

    /**
     * @param  Collection<int, Device>  $devices
     * @return array<string, mixed>
     */
    public function summary(Collection $devices, CarbonInterface $from, CarbonInterface $to): array
    {
        $to = $this->capToNow($to);
        $rows = $this->deviceAvailability($devices, $from, $to);
        $window = (int) $rows->sum('window_seconds');
        $counted = (int) $rows->sum('counted_seconds');

        $events = $this->eventsOverlapping($devices->pluck('id')->all(), $from, $to);
        $closed = $events->filter(fn (DeviceDowntimeEvent $e) => $e->up_at !== null);
        $failures = $events->count();

        $mttrSeconds = $closed->isEmpty() ? null : (int) round($closed->avg(fn ($e) => $e->effectiveDurationSeconds()));
        $mtbfSeconds = $failures > 0 ? (int) round(max(0, $window - $counted) / $failures) : null;

        return [
            'rows' => $rows,
            'availability' => $this->availabilityPercent($window, $counted),
            'target' => (float) $this->settings()->availability_target,
            'window_seconds' => $window,
            'counted_seconds' => $counted,
            'failures' => $failures,
            'pending' => $events->where('sla_decision', DeviceDowntimeEvent::DECISION_PENDING)->count(),
            'mttr_seconds' => $mttrSeconds,
            'mtbf_seconds' => $mtbfSeconds,
        ];
    }

    /**
     * Availability per calendar month for the last $months months (oldest first).
     *
     * @param  Collection<int, Device>  $devices
     * @return list<array{key: string, label: string, availability: float|null, events: int}>
     */
    public function monthlyTrend(Collection $devices, int $months = 12): array
    {
        $deviceIds = $devices->pluck('id')->all();
        $rangeStart = now()->startOfMonth()->subMonths($months - 1);
        $rangeEnd = now();
        $events = $this->eventsOverlapping($deviceIds, $rangeStart, $rangeEnd);
        $maintenance = $this->maintenanceExclusions($deviceIds, $rangeStart, $rangeEnd);
        $trend = [];

        for ($i = 0; $i < $months; $i++) {
            $monthStart = $rangeStart->copy()->addMonths($i)->startOfMonth();
            $monthEnd = $this->capToNow($monthStart->copy()->endOfMonth());
            $window = 0;
            $counted = 0;
            $eventCount = 0;

            if ($monthEnd->lessThanOrEqualTo($monthStart)) {
                continue;
            }

            $base = $this->window->businessSecondsBetween($monthStart, $monthEnd);
            foreach ($deviceIds as $deviceId) {
                $window += isset($maintenance[$deviceId])
                    ? $this->window->businessSecondsBetween($monthStart, $monthEnd, $maintenance[$deviceId])
                    : $base;
            }

            foreach ($events as $event) {
                $seconds = $this->countedSeconds($event, $monthStart, $monthEnd, $maintenance[$event->device_id] ?? []);
                if ($seconds['total'] > 0) {
                    $eventCount++;
                }
                $counted += $seconds['counted'];
            }

            $trend[] = [
                'key' => $monthStart->format('Y-m'),
                'label' => $monthStart->format('M Y'),
                'availability' => $this->availabilityPercent($window, $counted),
                'events' => $eventCount,
            ];
        }

        return $trend;
    }

    /**
     * @param  list<int>  $deviceIds
     * @return Collection<int, DeviceDowntimeEvent>
     */
    public function eventsOverlapping(array $deviceIds, CarbonInterface $from, CarbonInterface $to): Collection
    {
        if ($deviceIds === []) {
            return collect();
        }

        return DeviceDowntimeEvent::query()
            ->whereIn('device_id', $deviceIds)
            ->where('down_at', '<=', $to)
            ->where(fn ($q) => $q->whereNull('up_at')->orWhere('up_at', '>=', $from))
            ->orderBy('down_at')
            ->get()
            ->each(function (DeviceDowntimeEvent $event) {
                // Ongoing outages are re-evaluated every time (not persisted) until they close.
                if ($event->up_at === null) {
                    $this->classify($event, false);
                } elseif ($event->window_classification === null) {
                    $this->classify($event);
                }
            });
    }

    /**
     * Approved maintenance windows flagged "exclude from SLA", per device.
     *
     * @param  list<int>  $deviceIds
     * @return array<int, list<array{0: int, 1: int}>>
     */
    public function maintenanceExclusions(array $deviceIds, CarbonInterface $from, CarbonInterface $to): array
    {
        if ($deviceIds === [] || ! Schema::hasTable('maintenance_windows')) {
            return [];
        }

        $result = [];

        MaintenanceWindow::query()
            ->whereIn('primary_device_id', $deviceIds)
            ->where('exclude_sla', true)
            ->whereNotIn('status', ['cancelled', 'rejected', 'draft'])
            ->where('start_time', '<=', $to)
            ->where('end_time', '>=', $from)
            ->get(['primary_device_id', 'start_time', 'end_time'])
            ->each(function (MaintenanceWindow $mw) use (&$result) {
                if ($mw->start_time && $mw->end_time) {
                    $result[$mw->primary_device_id][] = [$mw->start_time->getTimestamp(), $mw->end_time->getTimestamp()];
                }
            });

        return $result;
    }

    public function availabilityPercent(int $windowSeconds, int $countedSeconds): ?float
    {
        if ($windowSeconds <= 0) {
            return null;
        }

        return round(max(0, ($windowSeconds - $countedSeconds) / $windowSeconds) * 100, 3);
    }

    public static function formatDuration(?int $seconds): string
    {
        if ($seconds === null) {
            return '—';
        }

        if ($seconds < 60) {
            return $seconds.'s';
        }

        $d = intdiv($seconds, 86400);
        $h = intdiv($seconds % 86400, 3600);
        $m = intdiv($seconds % 3600, 60);

        return trim(($d ? $d.'d ' : '').($h ? $h.'h ' : '').($m ? $m.'m' : ''));
    }

    protected function capToNow(CarbonInterface $moment): CarbonInterface
    {
        return $moment->greaterThan(now()) ? Carbon::now() : $moment;
    }
}
