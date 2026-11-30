<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceDowntimeEvent extends Model
{
    public const SOURCE_POLL = 'poll';

    public const SOURCE_PUSH = 'push';

    public const SOURCE_MANUAL = 'manual';

    /** Outage fully inside the SLA business-hours window. */
    public const WINDOW_INSIDE = 'inside';

    /** Outage fully outside the SLA business-hours window. */
    public const WINDOW_OUTSIDE = 'outside';

    /** Outage partly inside and partly outside the window. */
    public const WINDOW_PARTIAL = 'partial';

    /** Fully in-window outages are counted automatically. */
    public const DECISION_AUTO = 'auto';

    /** Waiting for an admin to decide how to treat the outside-window part. */
    public const DECISION_PENDING = 'pending';

    protected $fillable = [
        'device_id',
        'down_at',
        'up_at',
        'duration_seconds',
        'reason',
        'source',
        'window_classification',
        'in_window_seconds',
        'sla_decision',
        'sla_decided_by',
        'sla_decided_at',
        'sla_remarks',
    ];

    protected function casts(): array
    {
        return [
            'down_at' => 'datetime',
            'up_at' => 'datetime',
            'sla_decided_at' => 'datetime',
            'in_window_seconds' => 'integer',
            'duration_seconds' => 'integer',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sla_decided_by');
    }

    public function isOngoing(): bool
    {
        return $this->up_at === null;
    }

    public function needsAdminDecision(): bool
    {
        return $this->sla_decision === self::DECISION_PENDING;
    }

    public function effectiveDurationSeconds(): int
    {
        if ($this->duration_seconds !== null) {
            return $this->duration_seconds;
        }

        if ($this->down_at === null) {
            return 0;
        }

        return (int) $this->down_at->diffInSeconds($this->up_at ?? now());
    }

    public function decisionLabel(): string
    {
        return match ($this->sla_decision) {
            self::DECISION_AUTO => 'Auto (in window)',
            self::DECISION_PENDING => 'Pending decision',
            null => '—',
            default => SlaSetting::treatmentLabels()[$this->sla_decision] ?? ucfirst((string) $this->sla_decision),
        };
    }
}
