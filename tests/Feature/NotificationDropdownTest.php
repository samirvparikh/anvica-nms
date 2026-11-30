<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AlertToIncidentConverter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NotificationDropdownTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_see_alert_and_incident_notification_widgets(): void
    {
        $user = User::factory()->create();
        $deviceId = $this->createTestAsset($user->id, 'Alert Device');
        $this->createAlert($deviceId, 'Custom Test Alert Message', 'critical');

        Ticket::create([
            'ticket_number' => 'INC-9001',
            'type' => 'incident',
            'title' => 'Custom Test Incident Message',
            'status' => 'new',
            'priority' => 'critical',
            'source' => 'Alert',
            'customer_id' => $user->id,
            'device_id' => $deviceId,
        ]);

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertStatus(200);
        $response->assertSee('id="alertNotificationWidget"', false);
        $response->assertSee('id="incidentNotificationWidget"', false);
        $response->assertSee('Custom Test Alert Message');
        $response->assertSee('Custom Test Incident Message');
        $response->assertSee('View All Alerts');
        $response->assertSee('View All Incidents');
        $response->assertDontSee('View All Alarms');
    }

    public function test_unacknowledged_alert_converts_to_incident_after_15_minutes(): void
    {
        $user = User::factory()->create();
        $deviceId = $this->createTestAsset($user->id, 'Convert Device');
        $alertId = $this->createAlert(
            $deviceId,
            'Unacked alert converts',
            'warning',
            now()->subMinutes(16)
        );

        $converted = app(AlertToIncidentConverter::class)->convertExpiredAlerts();

        $this->assertSame(1, $converted);
        $this->assertDatabaseHas('tickets', [
            'alarm_alert_id' => (string) $alertId,
            'type' => 'incident',
            'source' => 'Alert',
        ]);

        $alert = Alert::find($alertId);
        $this->assertNotNull($alert?->converted_to_incident_at);
        $this->assertSame(Alert::STATUS_CLOSED, $alert->status);
    }

    protected function createAlert(int $deviceId, string $message, string $severity, $createdAt = null): int
    {
        $createdAt = $createdAt ?? now();

        return (int) DB::table('alerts')->insertGetId([
            'device_id' => $deviceId,
            'alarm_type' => 'Threshold Violation',
            'severity' => $severity,
            'message' => $message,
            'status' => Alert::STATUS_OPEN,
            'started_at' => $createdAt,
            'acknowledged_at' => null,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }
}
