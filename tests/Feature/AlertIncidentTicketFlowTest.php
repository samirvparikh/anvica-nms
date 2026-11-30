<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AlertToIncidentConverter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AlertIncidentTicketFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_acknowledged_alert_is_not_converted_to_incident(): void
    {
        $user = User::factory()->create();
        $deviceId = $this->createTestAsset($user->id, 'Acked Device');
        $createdAt = now()->subMinutes(16);

        DB::table('alerts')->insert([
            'device_id' => $deviceId,
            'alarm_type' => Alert::ALARM_DEVICE_DOWN,
            'severity' => Alert::SEVERITY_CRITICAL,
            'message' => 'Device Down',
            'status' => Alert::STATUS_OPEN,
            'started_at' => $createdAt,
            'acknowledged_at' => $createdAt->copy()->addMinutes(2),
            'acknowledged_by' => $user->id,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        $converted = app(AlertToIncidentConverter::class)->convertExpiredAlerts();

        $this->assertSame(0, $converted);
        $this->assertDatabaseMissing('tickets', [
            'type' => 'incident',
            'source' => 'Alert',
        ]);
    }

    public function test_user_can_convert_incident_to_ticket_with_remarks(): void
    {
        $user = User::factory()->create();
        $deviceId = $this->createTestAsset($user->id, 'Incident Device');

        $incident = Ticket::create([
            'ticket_number' => 'INC-8123',
            'type' => 'incident',
            'title' => 'Alert: Incident Device — Device Down',
            'description' => 'Device Down',
            'status' => 'new',
            'priority' => 'critical',
            'source' => 'Alert',
            'customer_id' => $user->id,
            'device_id' => $deviceId,
        ]);

        $response = $this->actingAs($user)->post(
            '/incidents/'.$incident->id.'/convert-to-ticket',
            ['remarks' => 'Escalated to NOC']
        );

        $response->assertRedirect('/tickets');
        $response->assertSessionHas('success');

        $incident->refresh();
        $this->assertSame('ticket', $incident->type);
        $this->assertSame('TKT-8123', $incident->ticket_number);
        $this->assertSame('Escalated to NOC', $incident->remarks);
        $this->assertNotNull($incident->converted_to_ticket_at);

        $this->actingAs($user)
            ->get('/tickets')
            ->assertSee('TKT-8123')
            ->assertSee('Escalated to NOC');

        $this->actingAs($user)
            ->get('/incidents')
            ->assertDontSee('TKT-8123');
    }
}
