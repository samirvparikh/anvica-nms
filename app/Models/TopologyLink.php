<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TopologyLink extends Model
{
    public const TYPES = [
        'ethernet' => 'Ethernet',
        'fiber' => 'Fiber',
        'wireless' => 'Wireless',
        'vpn' => 'VPN / Tunnel',
        'mpls' => 'MPLS',
        'lte' => '4G / LTE',
    ];

    protected $fillable = [
        'source_device_id',
        'source_interface',
        'target_device_id',
        'target_interface',
        'link_type',
        'capacity_mbps',
        'label',
    ];

    protected function casts(): array
    {
        return [
            'capacity_mbps' => 'integer',
        ];
    }

    public function sourceDevice(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'source_device_id');
    }

    public function targetDevice(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'target_device_id');
    }
}
