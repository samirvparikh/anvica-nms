<?php

namespace App\Services;

use App\Support\ApplicationMasterHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Global Zone / Cluster filter chosen in the app header and stored in the session.
 * Applied inside UserScopeService::devicesQuery(), so dashboard, monitoring, maps,
 * alerts, reports and SLA pages all respect it automatically.
 */
class ZoneScopeService
{
    public const SESSION_ZONE = 'scope.zone_id';

    public const SESSION_CLUSTER = 'scope.cluster_id';

    protected ?bool $columnsExist = null;

    /**
     * @return array{zone_id: int|null, cluster_id: int|null}
     */
    public function current(): array
    {
        $request = app()->bound('request') ? request() : null;

        if (! $request || ! $request->hasSession()) {
            return ['zone_id' => null, 'cluster_id' => null];
        }

        $session = $request->session();

        return [
            'zone_id' => ((int) $session->get(self::SESSION_ZONE)) ?: null,
            'cluster_id' => ((int) $session->get(self::SESSION_CLUSTER)) ?: null,
        ];
    }

    public function isActive(): bool
    {
        $current = $this->current();

        return $current['zone_id'] !== null || $current['cluster_id'] !== null;
    }

    public function set(?int $zoneId, ?int $clusterId): void
    {
        $session = request()->session();
        $zoneId ? $session->put(self::SESSION_ZONE, $zoneId) : $session->forget(self::SESSION_ZONE);
        $clusterId ? $session->put(self::SESSION_CLUSTER, $clusterId) : $session->forget(self::SESSION_CLUSTER);
    }

    public function apply(Builder $query): Builder
    {
        $current = $this->current();

        if (($current['zone_id'] || $current['cluster_id']) && $this->columnsExist()) {
            if ($current['zone_id']) {
                $query->where('zone_id', $current['zone_id']);
            }
            if ($current['cluster_id']) {
                $query->where('cluster_id', $current['cluster_id']);
            }
        }

        return $query;
    }

    public function label(): ?string
    {
        $current = $this->current();
        $parts = array_filter([
            $current['zone_id'] ? 'Zone: '.ApplicationMasterHelper::label($current['zone_id']) : null,
            $current['cluster_id'] ? 'Cluster: '.ApplicationMasterHelper::label($current['cluster_id']) : null,
        ]);

        return $parts ? implode(' · ', $parts) : null;
    }

    /**
     * @return array<int, string>
     */
    public function zoneOptions(): array
    {
        return ApplicationMasterHelper::options('zone', false);
    }

    /**
     * @return array<int, string>
     */
    public function clusterOptions(): array
    {
        return ApplicationMasterHelper::options('cluster', false);
    }

    protected function columnsExist(): bool
    {
        return $this->columnsExist ??= Schema::hasColumn('assets', 'zone_id') && Schema::hasColumn('assets', 'cluster_id');
    }
}
