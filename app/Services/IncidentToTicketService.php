<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Str;
use InvalidArgumentException;

class IncidentToTicketService
{
    public function convert(Ticket $incident, User $user, ?string $remarks = null): string
    {
        if ($incident->type !== 'incident') {
            throw new InvalidArgumentException('Only incidents can be converted to tickets.');
        }

        if ($incident->converted_to_ticket_at !== null) {
            return 'Incident is already converted to a ticket.';
        }

        $combinedRemarks = collect([$incident->remarks, $remarks])
            ->filter(fn ($value) => filled($value))
            ->implode("\n");

        $incident->update([
            'type' => 'ticket',
            'source' => $incident->source ?: 'Incident',
            'remarks' => $combinedRemarks !== '' ? $combinedRemarks : $remarks,
            'converted_to_ticket_at' => now(),
            'assigned_to' => $incident->assigned_to ?: $user->id,
            'ticket_number' => $this->ticketNumberFromIncident($incident),
        ]);

        return 'Incident converted to ticket '.$incident->fresh()->ticket_number.' successfully.';
    }

    protected function ticketNumberFromIncident(Ticket $incident): string
    {
        $suffix = Str::after($incident->ticket_number, 'INC-');
        if ($suffix === '' || $suffix === $incident->ticket_number) {
            $suffix = (string) mt_rand(1000, 9999);
        }

        $number = 'TKT-'.$suffix;
        if (! Ticket::query()->where('ticket_number', $number)->where('id', '!=', $incident->id)->exists()) {
            return $number;
        }

        do {
            $number = 'TKT-'.mt_rand(1000, 9999);
        } while (Ticket::query()->where('ticket_number', $number)->exists());

        return $number;
    }
}
