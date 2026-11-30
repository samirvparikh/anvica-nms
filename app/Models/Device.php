<?php

namespace App\Models;

use App\Support\ApplicationMasterHelper;
use App\Support\DeviceAssetMapper;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

class Device extends Asset
{
    public const STATUS_ACTIVE = 'Active';

    public const STATUS_INACTIVE = 'Inactive';

    public const HEALTH_UP = 'Up';

    public const HEALTH_WARNING = 'Warning';

    public const HEALTH_DOWN = 'Down';

    /** Device sends data to NMS (/api/device/*); NMS never polls it. */
    public const MODE_PUSH = 'push';

    /** NMS polls the device on schedule; pushed data is rejected. */
    public const MODE_PULL = 'pull';

    /** Both: NMS polls and also accepts pushed data. */
    public const MODE_HYBRID = 'hybrid';

    public const MONITORING_MODES = [
        self::MODE_PUSH => 'Push (device → NMS)',
        self::MODE_PULL => 'Pull (NMS polls device)',
        self::MODE_HYBRID => 'Hybrid (push + pull)',
    ];

    use HasFactory;

    protected $table = 'assets';

    /** @var array<string, string> */
    protected static array $legacyColumnMap = [
        'name' => 'asset_name',
        'ip_address' => 'management_ip',
        'user_id' => 'customer_id',
        'location' => 'site_location_id',
        'snmp_community' => 'snmp_community_user',
        'type' => 'asset_type_id',
        'device_type' => 'asset_type_id',
    ];

    public function qualifyColumn($column)
    {
        if (isset(static::$legacyColumnMap[$column])) {
            $column = static::$legacyColumnMap[$column];
        }

        return parent::qualifyColumn($column);
    }

    protected static function booted(): void
    {
        static::saving(function (Device $device): void {
            $device->stripLegacyAssetColumns();
            if (! $device->asset_name) {
                $device->asset_name = $device->attributes['asset_name'] ?? $device->attributes['name'] ?? 'Default Asset';
            }

            self::resolveMasterIdAttribute($device, 'asset_type_id', 'asset_type', [
                $device->attributes['asset_type'] ?? null,
                $device->attributes['type'] ?? null,
                $device->attributes['device_type'] ?? null,
                'Router',
            ]);

            self::resolveMasterIdAttribute($device, 'asset_category_id', 'asset_category', [
                $device->attributes['asset_category'] ?? null,
                'Network Infrastructure',
            ]);

            self::resolveMasterIdAttribute($device, 'status_id', 'asset_status', [
                $device->attributes['status'] ?? null,
                'Active',
            ]);

            if (! $device->exists && ! $device->asset_id_auto) {
                $year = date('Y');
                $count = Asset::whereYear('created_at', $year)->count() + 1;
                $device->asset_id_auto = sprintf('AST-%s-%04d', $year, $count);
            }

            self::resolveMasterIdAttribute($device, 'criticality_id', 'criticality', [
                $device->attributes['criticality'] ?? null,
                'Medium',
            ]);

            self::resolveMasterIdAttribute($device, 'manufacturer_id', 'manufacturer', [
                $device->attributes['manufacturer'] ?? null,
                'Cisco',
            ]);

            if (! $device->model_number) {
                $device->model_number = 'ISR 4331';
            }
            if (! $device->exists && ! $device->serial_number) {
                $device->serial_number = 'SN-'.uniqid();
            }
            if (! $device->customer_id) {
                $device->customer_id = $device->attributes['customer_id'] ?? $device->attributes['user_id'] ?? User::first()?->id ?? User::factory()->create()->id;
            }
            if (! $device->management_ip) {
                $device->management_ip = $device->attributes['management_ip'] ?? $device->attributes['ip_address'] ?? '127.0.0.1';
            }

            if (! $device->site_location_id && ! empty($device->attributes['location'])) {
                self::resolveMasterIdAttribute($device, 'site_location_id', 'site_location', [
                    $device->attributes['location'],
                ]);
            }
        });

        static::deleting(function (Device $device): void {
            foreach (['.rsc', '.src'] as $extension) {
                $scriptPath = public_path('scripts/device-'.$device->id.$extension);
                if (File::exists($scriptPath)) {
                    File::delete($scriptPath);
                }
            }
        });
    }

    protected $appends = [
        'name',
        'ip_address',
        'device_type',
        'type',
        'user_id',
        'location',
        'snmp_community',
    ];

    protected $hidden = [
        'api_password',
        'api_token',
    ];

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'api_password' => 'encrypted',
            'api_token' => 'encrypted',
        ]);
    }

    public function monitoringMode(): string
    {
        $mode = strtolower((string) ($this->attributes['monitoring_mode'] ?? ''));

        return array_key_exists($mode, self::MONITORING_MODES) ? $mode : self::MODE_HYBRID;
    }

    public function acceptsPush(): bool
    {
        return $this->monitoringMode() !== self::MODE_PULL;
    }

    public function acceptsPull(): bool
    {
        return $this->monitoringMode() !== self::MODE_PUSH;
    }

    /**
     * Polling / expected reporting interval in seconds, parsed from the
     * free-text polling_interval column ("1 Minute", "5 Minutes", "30 Seconds"…).
     */
    public function pollingIntervalSeconds(): int
    {
        return self::parseIntervalSeconds($this->attributes['polling_interval'] ?? null);
    }

    public static function parseIntervalSeconds(?string $value): int
    {
        $value = strtolower(trim((string) $value));

        if ($value === '' || ! preg_match('/(\d+)\s*(s|sec|second|m|min|minute|h|hr|hour)?/', $value, $m)) {
            return 300;
        }

        $amount = max(1, (int) $m[1]);
        $unit = $m[2] ?? 'm';

        $seconds = match (true) {
            str_starts_with($unit, 's') => $amount,
            str_starts_with($unit, 'h') => $amount * 3600,
            default => $amount * 60,
        };

        return max(30, $seconds);
    }

    public function isPollDue(?\Carbon\CarbonInterface $now = null): bool
    {
        if (! $this->acceptsPull()) {
            return false;
        }

        if (! $this->last_polled_at) {
            return true;
        }

        $now ??= now();

        // 10s grace so a 60s interval still fires on an every-minute scheduler tick.
        return $this->last_polled_at->copy()->addSeconds($this->pollingIntervalSeconds() - 10)->lte($now);
    }

    public function hasApiToken(): bool
    {
        return filled($this->attributes['api_token'] ?? null);
    }

    public function verifyApiToken(?string $token): bool
    {
        if (! $this->hasApiToken() || $token === null || $token === '') {
            return false;
        }

        return hash_equals((string) $this->api_token, $token);
    }

    public function regenerateApiToken(): string
    {
        $token = 'nms_'.\Illuminate\Support\Str::random(40);
        $this->forceFill(['api_token' => $token])->save();

        return $token;
    }

    public function zoneLabel(): ?string
    {
        return $this->masterLabel('zone_id');
    }

    public function clusterLabel(): ?string
    {
        return $this->masterLabel('cluster_id');
    }

    /** Pattern accepted for gps_coordinates: "lat, lng" (comma or space separated, decimal degrees). */
    public const GPS_PATTERN = '/^\s*(-?\d{1,2}(?:\.\d+)?)\s*[,;\s]\s*(-?\d{1,3}(?:\.\d+)?)\s*$/';

    /**
     * Installed location parsed from gps_coordinates.
     *
     * @return array{lat: float, lng: float}|null
     */
    public function coordinates(): ?array
    {
        return self::parseCoordinates($this->gps_coordinates);
    }

    /**
     * @return array{lat: float, lng: float}|null
     */
    public static function parseCoordinates(?string $value): ?array
    {
        if ($value === null || ! preg_match(self::GPS_PATTERN, $value, $m)) {
            return null;
        }

        $lat = (float) $m[1];
        $lng = (float) $m[2];

        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ($lat == 0.0 && $lng == 0.0)) {
            return null;
        }

        return ['lat' => $lat, 'lng' => $lng];
    }

    public static function formatCoordinates(float $lat, float $lng): string
    {
        return sprintf('%.6f, %.6f', $lat, $lng);
    }

    /**
     * Icon used on maps: router, switch, cctv, ap, ups, firewall, server, controller or other.
     */
    public function iconKey(): string
    {
        $rules = [
            'cctv' => '/cctv|camera|\bnvr\b|\bdvr\b|\bipc\b|surveillance/',
            'ups' => '/\bups\b|battery|inverter|power supply/',
            'firewall' => '/firewall|fortigate|sophos|\butm\b|sonicwall|pfsense|checkpoint/',
            'ap' => '/access ?point|\bap\b|wi-?fi|wireless|unifi|\bradio\b|\bcpe\b/',
            'controller' => '/controller/',
            'switch' => '/switch/',
            'router' => '/router|mikrotik|gateway|modem|\bont\b|\bolt\b|routerboard/',
            'server' => '/server|\bnas\b|storage|\bvm\b|hypervisor|esxi|\bhost\b/',
        ];

        // Asset type decides first; then category / name / manufacturer as a fallback.
        $sources = [
            (string) $this->type,
            implode(' ', array_filter([
                $this->masterLabel('asset_category_id'),
                $this->name,
                $this->manufacturer,
            ])),
        ];

        foreach ($sources as $source) {
            $haystack = strtolower($source);
            if (trim($haystack) === '') {
                continue;
            }
            foreach ($rules as $key => $pattern) {
                if (preg_match($pattern, $haystack)) {
                    return $key;
                }
            }
        }

        return 'other';
    }

    public function getAssetIdAttribute(): ?string
    {
        return $this->asset_id_auto;
    }

    public function getCustodianAttribute(): ?string
    {
        return $this->custodian_department;
    }

    public function getCustomerSlaPolicyAttribute(): ?string
    {
        return $this->masterLabel('sla_policy_id');
    }

    public function getWarrantyStatusAttribute(): ?string
    {
        return $this->masterLabel('warranty_status_id');
    }

    public function getManufacturerAttribute(): ?string
    {
        return $this->masterLabel('manufacturer_id');
    }

    protected function stripLegacyAssetColumns(): void
    {
        if (! DeviceAssetMapper::usesMasterIdColumns()) {
            return;
        }

        foreach ([
            'asset_id', 'asset_type', 'asset_category', 'status', 'criticality', 'manufacturer',
            'snmp_version', 'region', 'state', 'city', 'site_location', 'rack', 'rack_unit', 'zone',
            'warranty_status', 'amc_status', 'sla_policy', 'service_name', 'business_unit',
            'sla_availability', 'response_sla', 'resolution_sla', 'escalation_sla',
            'warranty_type', 'warranty_provider', 'warranty_support_level', 'warranty_duration_years',
            'warranty_onsite_support', 'warranty_parts_coverage', 'warranty_labor_coverage',
            'warranty_transferable', 'warranty_terms', 'amc_available', 'amc_type', 'amc_provider',
            'amc_support_level', 'amc_duration_years', 'amc_response_time', 'amc_resolution_time',
            'amc_escalation_time', 'amc_coverage', 'amc_terms', 'invoice_date', 'warranty_cost',
            'amc_cost', 'currency', 'tax', 'total_amc_cost', 'customer_sla_policy', 'availability_sla',
            'renewal_reminder', 'amc_renewal_reminder', 'warranty_expiry_alert', 'amc_expiry_alert',
            'notification_recipients', 'custodian', 'additional_notes', 'location',
        ] as $column) {
            unset($this->attributes[$column]);
        }
    }

    // Accessors and Mutators for backward compatibility
    public function getNameAttribute()
    {
        return $this->asset_name;
    }

    public function setNameAttribute($value)
    {
        $this->attributes['asset_name'] = $value;
    }

    public function getIpAddressAttribute()
    {
        return $this->management_ip;
    }

    public function setIpAddressAttribute($value)
    {
        $this->attributes['management_ip'] = $value;
    }

    public function getDeviceTypeAttribute()
    {
        return $this->masterLabel('asset_type_id');
    }

    public function setDeviceTypeAttribute($value)
    {
        $this->setAttribute('asset_type_id', $value);
    }

    public function getTypeAttribute()
    {
        return $this->masterLabel('asset_type_id');
    }

    public function setTypeAttribute($value)
    {
        $this->setAttribute('asset_type_id', $value);
    }

    public function getUserIdAttribute()
    {
        return $this->customer_id;
    }

    public function setUserIdAttribute($value)
    {
        $this->attributes['customer_id'] = $value;
    }

    public function getLocationAttribute()
    {
        return $this->masterLabel('site_location_id');
    }

    public function setLocationAttribute($value)
    {
        $this->setAttribute('site_location_id', $value);
    }

    public function getSnmpCommunityAttribute()
    {
        return $this->snmp_community_user;
    }

    public function setSnmpCommunityAttribute($value)
    {
        $this->attributes['snmp_community_user'] = $value;
    }

    // Relationships
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(DeviceVendor::class, 'vendor_id');
    }

    public function metrics(): HasMany
    {
        return $this->hasMany(DeviceMetric::class, 'device_id');
    }

    public function metricLogs(): HasMany
    {
        return $this->hasMany(DeviceMetricLog::class, 'device_id');
    }

    public function interfaces(): HasMany
    {
        return $this->hasMany(DeviceInterface::class, 'device_id');
    }

    public function interfaceLogs(): HasMany
    {
        return $this->hasMany(DeviceInterfaceLog::class, 'device_id');
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class, 'device_id');
    }

    public function downtimeEvents(): HasMany
    {
        return $this->hasMany(DeviceDowntimeEvent::class, 'device_id');
    }

    public function script(): HasOne
    {
        return $this->hasOne(DeviceScript::class, 'device_id');
    }

    public function resolvedDeviceVendor(): ?DeviceVendor
    {
        foreach (['deviceVendor', 'vendor'] as $relation) {
            if ($this->relationLoaded($relation)) {
                $vendor = $this->getRelation($relation);

                if ($vendor instanceof DeviceVendor) {
                    return $vendor;
                }
            }
        }

        return $this->vendor_id ? $this->deviceVendor : null;
    }

    public function vendorDisplayName(): ?string
    {
        return $this->resolvedDeviceVendor()?->name
            ?? (filled($this->attributes['vendor'] ?? null) ? (string) $this->attributes['vendor'] : null);
    }

    public function driverSlug(): ?string
    {
        return $this->resolvedDeviceVendor()?->slug;
    }

    public function healthScore(): int
    {
        if ($this->health_status === self::HEALTH_DOWN) {
            return 0;
        }

        $cpu = (float) $this->metrics()->where('metric_slug', 'cpu')->latest('recorded_at')->value('metric_value');
        $ram = (float) $this->metrics()->where('metric_slug', 'ram')->latest('recorded_at')->value('metric_value');

        if ($cpu === 0.0 && $ram === 0.0) {
            return $this->health_status === self::HEALTH_WARNING ? 60 : 100;
        }

        $score = 100;
        $score -= min(40, max(0, $cpu - 50) * 0.8);
        $score -= min(40, max(0, $ram - 60) * 0.8);

        return (int) max(0, min(100, round($score)));
    }

    public function newEloquentBuilder($query)
    {
        return new class($query) extends \Illuminate\Database\Eloquent\Builder {
            /** @var array<string, string> */
            protected array $legacyColumnMap = [
                'name' => 'asset_name',
                'ip_address' => 'management_ip',
                'user_id' => 'customer_id',
                'location' => 'site_location_id',
                'snmp_community' => 'snmp_community_user',
                'type' => 'asset_type_id',
                'device_type' => 'asset_type_id',
            ];

            protected function mapLegacyColumn(string $column): string
            {
                return $this->legacyColumnMap[$column] ?? $column;
            }

            public function where($column, $operator = null, $value = null, $boolean = 'and')
            {
                if (is_string($column)) {
                    $column = $this->mapLegacyColumn($column);
                }

                return parent::where($column, $operator, $value, $boolean);
            }

            public function orderBy($column, $direction = 'asc')
            {
                if (is_string($column)) {
                    $column = $this->mapLegacyColumn($column);
                }

                return parent::orderBy($column, $direction);
            }
        };
    }

    /**
     * @param  array<int, mixed>  $candidates
     */
    protected static function resolveMasterIdAttribute(Device $device, string $column, string $masterType, array $candidates): void
    {
        if (! empty($device->attributes[$column])) {
            return;
        }

        if (DeviceAssetMapper::usesMasterIdColumns()) {
            foreach ($candidates as $candidate) {
                if ($candidate === null || $candidate === '') {
                    continue;
                }

                $resolvedId = ApplicationMasterHelper::resolveId($masterType, (string) $candidate);

                if ($resolvedId) {
                    $device->attributes[$column] = $resolvedId;

                    return;
                }
            }

            return;
        }

        $legacyColumn = match ($column) {
            'asset_type_id' => 'asset_type',
            'asset_category_id' => 'asset_category',
            'status_id' => 'status',
            'criticality_id' => 'criticality',
            'manufacturer_id' => 'manufacturer',
            'site_location_id' => 'site_location',
            default => null,
        };

        if (! $legacyColumn || ! Schema::hasColumn('assets', $legacyColumn)) {
            return;
        }

        foreach ($candidates as $candidate) {
            if ($candidate !== null && $candidate !== '') {
                $device->attributes[$legacyColumn] = $candidate;

                return;
            }
        }
    }
}
