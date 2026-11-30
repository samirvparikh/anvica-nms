<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Alert extends Model
{
    /** @use HasFactory<\Database\Factories\AlertFactory> */
    use HasFactory;
    public const SEVERITY_CRITICAL = 'critical';

    public const SEVERITY_WARNING = 'warning';

    public const SEVERITY_INFO = 'info';

    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    public const ALARM_DEVICE_DOWN = 'Device Down';

    public const ALARM_HIGH_CPU = 'High CPU';

    public const ALARM_HIGH_RAM = 'High RAM';

    public const ALARM_DISK_USAGE = 'Disk Usage';

    public const ALARM_TEMPERATURE = 'Temperature';

    public const ALARM_INTERFACE_DOWN = 'Interface Down';

    public const ALARM_THRESHOLD = 'Threshold Violation';

    protected $fillable = [
        'device_id',
        'service_point_id',
        'alarm_type',
        'severity',
        'message',
        'status',
        'started_at',
        'resolved_at',
        'duration_seconds',
        'acknowledged_at',
        'acknowledged_by',
        'converted_to_alarm_at',
        'converted_to_incident_at',
        'incident_ticket_id',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'resolved_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'converted_to_alarm_at' => 'datetime',
            'converted_to_incident_at' => 'datetime',
        ];
    }

    public function isConvertedToIncident(): bool
    {
        return $this->converted_to_incident_at !== null
            || $this->incident_ticket_id !== null
            || $this->converted_to_alarm_at !== null;
    }

    public function incidentTicket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'incident_ticket_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function servicePoint(): BelongsTo
    {
        return $this->belongsTo(ServicePoint::class);
    }

    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    public function activities(): HasMany
    {
        return $this->hasMany(AlertActivity::class)->orderByDesc('id');
    }
}
