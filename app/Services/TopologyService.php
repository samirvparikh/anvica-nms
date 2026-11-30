<?php

namespace App\Services;

use App\Models\Device;
use App\Models\DeviceInterface;
use App\Models\DeviceInterfaceLog;
use App\Models\DeviceMetric;
use App\Models\TopologyLink;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Live topology graph: nodes (devices) and links coloured by live status.
 *
 * Link colours:
 *   up        green   interface up, utilisation < 70 %
 *   warning   amber   utilisation 70–90 %, or an endpoint device in Warning
 *   critical  red     utilisation >= 90 %
 *   down      red     interface down or an endpoint device down (dashed)
 *   unknown   grey    no recent data from an endpoint
 */
class TopologyService
{
    public const COLORS = [
        'up' => '#22c55e',
        'warning' => '#f59e0b',
        'critical' => '#ef4444',
        'down' => '#dc2626',
        'unknown' => '#94a3b8',
    ];

    public function __construct(
        protected UserScopeService $userScope,
    ) {}

    /**
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>, summary: array<string, int>, generated_at: string}
     */
    public function graph(User $user, ?int $customerId = null): array
    {
        $devices = $this->userScope->devicesQuery($user, $customerId)->orderBy('asset_name')->get();
        $deviceIds = $devices->pluck('id')->all();
        $metrics = $this->latestMetrics($deviceIds);

        $nodes = $devices->map(fn (Device $device) => $this->node($device, $metrics[$device->id] ?? []))->keyBy('id');

        $links = $deviceIds === [] ? collect() : TopologyLink::query()
            ->whereIn('source_device_id', $deviceIds)
            ->whereIn('target_device_id', $deviceIds)
            ->get();

        $interfaces = $this->interfaceStatuses($links);
        $utilization = $this->interfaceUtilization($links);

        $edges = $links->map(fn (TopologyLink $link) => $this->edge($link, $nodes, $interfaces, $utilization))->values();

        $summary = ['nodes' => $nodes->count(), 'links' => $edges->count()];
        foreach (array_keys(self::COLORS) as $status) {
            $summary['links_'.$status] = $edges->where('status', $status)->count();
        }
        foreach (['up', 'warning', 'down', 'unknown'] as $status) {
            $summary['nodes_'.$status] = $nodes->where('status', $status)->count();
        }

        return [
            'nodes' => $nodes->values()->all(),
            'edges' => $edges->all(),
            'summary' => $summary,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, float|string|null>  $metrics
     * @return array<string, mixed>
     */
    protected function node(Device $device, array $metrics): array
    {
        $status = $this->nodeStatus($device);
        $coords = $device->coordinates();

        return [
            'id' => $device->id,
            'label' => $device->name,
            'ip' => $device->ip_address,
            'type' => $device->type,
            'icon' => $device->iconKey(),
            'lat' => $coords['lat'] ?? null,
            'lng' => $coords['lng'] ?? null,
            'address' => $device->address,
            'health' => $device->health_status ?? 'Unknown',
            'status' => $status,
            'color' => self::COLORS[$status === 'down' ? 'down' : $status],
            'zone' => $device->zoneLabel(),
            'zone_id' => $device->zone_id,
            'cluster' => $device->clusterLabel(),
            'cluster_id' => $device->cluster_id,
            'location' => $device->location,
            'mode' => $device->monitoringMode(),
            'last_seen' => $device->last_seen?->format('d M Y H:i:s'),
            'last_seen_ago' => $device->last_seen?->diffForHumans(),
            'cpu' => $metrics['cpu'] ?? null,
            'ram' => $metrics['ram'] ?? null,
            'x' => $device->topology_x,
            'y' => $device->topology_y,
            'report_url' => route('reports.device.show', $device->id),
        ];
    }

    public function nodeStatus(Device $device): string
    {
        $health = strtolower((string) $device->health_status);

        if ($health === 'down') {
            return 'down';
        }

        $staleAfter = max((int) config('monitoring.stale_after_minutes', 5) * 60, $device->pollingIntervalSeconds() * 2);
        if (! $device->last_seen || $device->last_seen->lt(now()->subSeconds($staleAfter))) {
            return 'unknown';
        }

        return $health === 'warning' ? 'warning' : 'up';
    }

    /**
     * @param  Collection<int|string, array<string, mixed>>  $nodes
     * @param  array<string, string|null>  $interfaces
     * @param  array<string, float|null>  $utilization
     * @return array<string, mixed>
     */
    protected function edge(TopologyLink $link, Collection $nodes, array $interfaces, array $utilization): array
    {
        $source = $nodes->get($link->source_device_id);
        $target = $nodes->get($link->target_device_id);
        $srcKey = $link->source_device_id.'|'.$link->source_interface;
        $dstKey = $link->target_device_id.'|'.$link->target_interface;

        $ifaceDown = ($link->source_interface && $this->isInterfaceDown($interfaces[$srcKey] ?? null))
            || ($link->target_interface && $this->isInterfaceDown($interfaces[$dstKey] ?? null));

        $mbps = $utilization[$srcKey] ?? $utilization[$dstKey] ?? null;
        $percent = ($mbps !== null && $link->capacity_mbps) ? round(min(100, $mbps / $link->capacity_mbps * 100), 1) : null;

        $endpointStatuses = [$source['status'] ?? 'unknown', $target['status'] ?? 'unknown'];

        $status = match (true) {
            in_array('down', $endpointStatuses, true) || $ifaceDown => 'down',
            in_array('unknown', $endpointStatuses, true) => 'unknown',
            $percent !== null && $percent >= 90 => 'critical',
            ($percent !== null && $percent >= 70) || in_array('warning', $endpointStatuses, true) => 'warning',
            default => 'up',
        };

        $reason = match ($status) {
            'down' => $ifaceDown ? 'Interface down' : 'Endpoint device down',
            'unknown' => 'No recent data from an endpoint',
            'critical' => 'Utilisation '.$percent.'%',
            'warning' => $percent !== null && $percent >= 70 ? 'Utilisation '.$percent.'%' : 'Endpoint in warning state',
            default => 'Healthy',
        };

        return [
            'id' => $link->id,
            'from' => $link->source_device_id,
            'to' => $link->target_device_id,
            'source_interface' => $link->source_interface,
            'target_interface' => $link->target_interface,
            'source_name' => $source['label'] ?? null,
            'target_name' => $target['label'] ?? null,
            'link_type' => $link->link_type,
            'link_type_label' => TopologyLink::TYPES[$link->link_type] ?? ucfirst((string) $link->link_type),
            'capacity_mbps' => $link->capacity_mbps,
            'label' => $link->label,
            'throughput_mbps' => $mbps !== null ? round($mbps, 2) : null,
            'utilization' => $percent,
            'status' => $status,
            'reason' => $reason,
            'color' => self::COLORS[$status],
            'dashes' => in_array($status, ['down', 'unknown'], true),
            'width' => $percent !== null ? 2 + round($percent / 20) : 3,
        ];
    }

    /**
     * @param  Collection<int, TopologyLink>  $links
     * @return array<string, string|null> "deviceId|interface" => status
     */
    protected function interfaceStatuses(Collection $links): array
    {
        $deviceIds = $links->pluck('source_device_id')->merge($links->pluck('target_device_id'))->unique()->values()->all();

        if ($deviceIds === []) {
            return [];
        }

        return DeviceInterface::query()
            ->whereIn('device_id', $deviceIds)
            ->get(['device_id', 'interface_name', 'status'])
            ->mapWithKeys(fn ($i) => [$i->device_id.'|'.$i->interface_name => $i->status])
            ->all();
    }

    /**
     * Throughput (Mbps) per link interface from the two most recent interface log samples.
     *
     * @param  Collection<int, TopologyLink>  $links
     * @return array<string, float|null>
     */
    protected function interfaceUtilization(Collection $links): array
    {
        $wanted = [];
        foreach ($links as $link) {
            if ($link->source_interface) {
                $wanted[$link->source_device_id][] = $link->source_interface;
            }
            if ($link->target_interface) {
                $wanted[$link->target_device_id][] = $link->target_interface;
            }
        }

        if ($wanted === []) {
            return [];
        }

        $logs = DeviceInterfaceLog::query()
            ->whereIn('device_id', array_keys($wanted))
            ->whereIn('interface_name', array_unique(array_merge(...array_values($wanted))))
            ->where('recorded_at', '>=', now()->subMinutes(30))
            ->orderByDesc('recorded_at')
            ->get(['device_id', 'interface_name', 'rx', 'tx', 'recorded_at'])
            ->groupBy(fn ($log) => $log->device_id.'|'.$log->interface_name);

        $result = [];
        foreach ($logs as $key => $samples) {
            if ($samples->count() < 2) {
                continue;
            }

            [$current, $previous] = [$samples[0], $samples[1]];
            $seconds = max(1, $previous->recorded_at->diffInSeconds($current->recorded_at));
            $rx = max(0, (float) $current->rx - (float) $previous->rx);
            $tx = max(0, (float) $current->tx - (float) $previous->tx);
            $result[$key] = (max($rx, $tx) * 8) / ($seconds * 1_000_000);
        }

        return $result;
    }

    /**
     * @param  list<int>  $deviceIds
     * @return array<int, array<string, float|null>>
     */
    protected function latestMetrics(array $deviceIds): array
    {
        if ($deviceIds === []) {
            return [];
        }

        $map = ['cpu' => 'cpu', 'cpu_usage' => 'cpu', 'cpu_load' => 'cpu', 'ram' => 'ram', 'ram_usage' => 'ram', 'memory' => 'ram'];
        $result = [];

        DeviceMetric::query()
            ->whereIn('device_id', $deviceIds)
            ->get(['device_id', 'metric_slug', 'metric_value'])
            ->each(function ($metric) use ($map, &$result) {
                $key = $map[strtolower((string) $metric->metric_slug)] ?? null;
                $value = (float) $metric->metric_value;
                if ($key && $value >= 0 && $value <= 100) {
                    $result[$metric->device_id][$key] = round($value, 1);
                }
            });

        return $result;
    }

    protected function isInterfaceDown(?string $status): bool
    {
        if ($status === null) {
            return false;
        }

        $value = strtolower(trim($status));

        return in_array($value, ['down', '0', '2', 'false', 'offline', 'no', 'disabled'], true);
    }
}
