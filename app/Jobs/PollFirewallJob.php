<?php

namespace App\Jobs;

use App\Models\Device;
use App\Services\MonitoringService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class PollFirewallJob implements ShouldQueue
{
    use Queueable;

    public function handle(MonitoringService $monitoringService): void
    {
        Device::with(['service', 'vendor'])
            ->whereHas('service', fn ($q) => $q->where('slug', 'firewall'))
            ->where(fn ($q) => $q->whereNull('monitoring_mode')->orWhere('monitoring_mode', '!=', Device::MODE_PUSH))
            ->each(fn (Device $device) => $monitoringService->pollIfDue($device));
    }
}
