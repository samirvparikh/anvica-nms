<?php

namespace App\Services;

use App\Models\Alert;
use App\Models\AlertActivity;
use App\Models\SlaPolicy;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AlertToIncidentConverter
{
    public const UNACKNOWLEDGED_MINUTES = 15;

    /**
     * Convert open, unacknowledged alerts older than 15 minutes into incidents.
     */
    public function convertExpiredAlerts(?Carbon $now = null): int
    {
        $now = $now ?? now();
        $cutoff = $now->copy()->subMinutes(self::UNACKNOWLEDGED_MINUTES);
        $converted = 0;

        Alert::query()
            ->with('device')
            ->where('status', Alert::STATUS_OPEN)
            ->whereNull('acknowledged_at')
            ->whereNull('resolved_at')
            ->whereNull('converted_to_incident_at')
            ->whereNull('converted_to_alarm_at')
            ->where('created_at', '<=', $cutoff)
            ->orderBy('id')
            ->each(function (Alert $alert) use (&$converted, $now) {
                if ($this->convertAlert($alert, null, 'Auto-converted after 15 minutes without acknowledgement.', $now)) {
                    $converted++;
                }
            });

        return $converted;
    }

    public function convertAlert(
        Alert $alert,
        ?User $user = null,
        ?string $remarks = null,
        ?Carbon $now = null
    ): bool {
        $now = $now ?? now();

        if ($alert->isConvertedToIncident()) {
            return false;
        }

        return DB::transaction(function () use ($alert, $user, $remarks, $now) {
            $alert->loadMissing('device');

            $existing = Ticket::query()
                ->where('type', 'incident')
                ->where('alarm_alert_id', (string) $alert->id)
                ->first();

            $incident = $existing ?? $this->createIncidentFromAlert($alert, $user, $remarks, $now);

            $updates = [
                'converted_to_incident_at' => $now,
                'incident_ticket_id' => $incident->id,
                'status' => Alert::STATUS_CLOSED,
                'resolved_at' => $now,
                'duration_seconds' => (int) ($alert->started_at ?? $alert->created_at)->diffInSeconds($now),
            ];

            if ($alert->acknowledged_at === null) {
                $updates['acknowledged_at'] = $now;
                $updates['acknowledged_by'] = $user?->id;
            }

            $alert->update($updates);

            AlertActivity::create([
                'alert_id' => $alert->id,
                'user_id' => $user?->id,
                'action' => AlertActivity::ACTION_CONVERTED_TO_INCIDENT,
                'status' => 'incident',
                'remarks' => $remarks,
            ]);

            return true;
        });
    }

    protected function createIncidentFromAlert(Alert $alert, ?User $user, ?string $remarks, Carbon $now): Ticket
    {
        $device = $alert->device;
        $policy = SlaPolicy::query()->orderBy('id')->first()
            ?? SlaPolicy::create([
                'name' => 'Standard Incident SLA',
                'response_time_minutes' => 15,
                'resolution_time_minutes' => 120,
            ]);

        $description = $alert->message;
        if (filled($remarks)) {
            $description .= "\n\nRemarks: ".$remarks;
        }

        $priority = strtolower((string) $alert->severity) === 'critical' ? 'critical' : 'high';

        $incident = new Ticket([
            'ticket_number' => $this->uniqueTicketNumber('INC-'),
            'type' => 'incident',
            'title' => 'Alert: '.($device?->name ?? 'Unknown').' — '.Str::limit($alert->message, 80),
            'description' => $description,
            'remarks' => $remarks,
            'status' => 'new',
            'priority' => $priority,
            'impact' => $priority,
            'urgency' => $priority,
            'source' => 'Alert',
            'customer_id' => $device?->customer_id ?? $user?->id,
            'assigned_to' => $user?->id,
            'device_id' => $device?->id,
            'sla_policy_id' => $policy->id,
            'alarm_alert_id' => (string) $alert->id,
            'detected_time' => $alert->started_at ?? $alert->created_at,
            'incident_start_time' => $now,
            'business_impact' => $alert->message,
        ]);
        $incident->setRelation('slaPolicy', $policy);
        $incident->calculateSlaDeadlines();
        $incident->save();

        return $incident;
    }

    protected function uniqueTicketNumber(string $prefix): string
    {
        do {
            $number = $prefix.mt_rand(1000, 9999);
        } while (Ticket::query()->where('ticket_number', $number)->exists());

        return $number;
    }
}
