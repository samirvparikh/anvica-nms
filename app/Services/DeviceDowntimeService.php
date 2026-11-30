<?php

namespace App\Services;

use App\Models\Device;
use App\Models\DeviceDowntimeEvent;
use App\Services\Sla\SlaCalculatorService;
use Carbon\Carbon;

class DeviceDowntimeService
{
    public function syncFromHealthChange(
        Device $device,
        ?string $previousStatus,
        string $newStatus,
        string $source = DeviceDowntimeEvent::SOURCE_POLL,
    ): void {
        $previousStatus = $previousStatus ?? Device::HEALTH_UP;
        $wasDown = $this->isDownStatus($previousStatus);
        $isDown = $this->isDownStatus($newStatus);

        if (! $wasDown && $isDown) {
            $this->openEvent($device, $source);
        }

        if ($wasDown && ! $isDown) {
            $this->closeOpenEvent($device);
        }
    }

    public function openEvent(Device $device, string $source, ?string $reason = null, ?Carbon $downAt = null): DeviceDowntimeEvent
    {
        $existing = DeviceDowntimeEvent::query()
            ->where('device_id', $device->id)
            ->whereNull('up_at')
            ->latest('down_at')
            ->first();

        if ($existing) {
            return $existing;
        }

        return DeviceDowntimeEvent::create([
            'device_id' => $device->id,
            'down_at' => $downAt ?? now(),
            'reason' => $reason ?? $this->inferReason($device),
            'source' => $source,
        ]);
    }

    public function closeOpenEvent(Device $device, ?Carbon $upAt = null): ?DeviceDowntimeEvent
    {
        $event = DeviceDowntimeEvent::query()
            ->where('device_id', $device->id)
            ->whereNull('up_at')
            ->latest('down_at')
            ->first();

        if (! $event) {
            return null;
        }

        $upAt = $upAt ?? now();
        $event->update([
            'up_at' => $upAt,
            'duration_seconds' => (int) $event->down_at->diffInSeconds($upAt),
        ]);

        $event = $event->fresh();
        $this->classifyForSla($event);

        return $event;
    }

    /**
     * Mark the closed outage as inside / outside / partial of the SLA business window.
     * Outside or partial outages are queued for an admin decision on the SLA dashboard.
     */
    protected function classifyForSla(DeviceDowntimeEvent $event): void
    {
        try {
            app(SlaCalculatorService::class)->classify($event);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    protected function isDownStatus(string $status): bool
    {
        return strcasecmp($status, Device::HEALTH_DOWN) === 0;
    }

    protected function inferReason(Device $device): string
    {
        if ($device->health_status === Device::HEALTH_DOWN) {
            return 'Device Not Responding';
        }

        return 'Health Status Degraded';
    }
}
