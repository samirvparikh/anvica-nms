<?php

namespace Tests\Feature;

use App\Models\ApplicationMaster;
use App\Models\Device;
use App\Models\DeviceDowntimeEvent;
use App\Models\DeviceInterface;
use App\Models\SlaSetting;
use App\Models\TopologyLink;
use App\Models\User;
use App\Services\MonitoringService;
use App\Services\TopologyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Covers: API push/pull mode, PDF/Excel export, Zone/Cluster scope,
 * live topology status, chart drill-downs, outside-window decisions and page rendering.
 */
class NmsFeatureUpdatesTest extends TestCase
{
    use RefreshDatabase;

    private function device(int $customerId, string $name, array $attributes = []): Device
    {
        $id = $this->createTestAsset($customerId, $name);

        if ($attributes !== []) {
            DB::table('assets')->where('id', $id)->update($attributes);
        }

        return Device::find($id);
    }

    // ---- 4. API mode (push vs pull) -------------------------------------------------

    public function test_pull_mode_device_rejects_pushed_data(): void
    {
        $user = User::factory()->create();
        $this->device($user->id, 'Pull-01', ['management_ip' => '10.10.0.1', 'monitoring_mode' => Device::MODE_PULL]);

        $this->postJson('/api/device/heartbeat', ['ip_address' => '10.10.0.1'])
            ->assertStatus(403);
    }

    public function test_device_with_api_token_requires_matching_key(): void
    {
        $user = User::factory()->create();
        $device = $this->device($user->id, 'Push-01', ['management_ip' => '10.10.0.2', 'monitoring_mode' => Device::MODE_PUSH]);
        $token = $device->regenerateApiToken();

        $this->postJson('/api/device/heartbeat', ['ip_address' => '10.10.0.2'])->assertStatus(401);
        $this->postJson('/api/device/heartbeat', ['ip_address' => '10.10.0.2'], ['X-Api-Key' => 'wrong'])->assertStatus(401);
        $this->postJson('/api/device/heartbeat', ['ip_address' => '10.10.0.2'], ['X-Api-Key' => $token])->assertOk();
    }

    public function test_hybrid_device_without_token_keeps_legacy_behaviour(): void
    {
        $user = User::factory()->create();
        $this->device($user->id, 'Legacy-01', ['management_ip' => '10.10.0.3']);

        $this->postJson('/api/device/heartbeat', ['ip_address' => '10.10.0.3'])->assertOk();
    }

    public function test_poll_scheduler_skips_push_devices_and_respects_interval(): void
    {
        $user = User::factory()->create();
        $push = $this->device($user->id, 'P-1', ['monitoring_mode' => Device::MODE_PUSH]);
        $pull = $this->device($user->id, 'P-2', ['monitoring_mode' => Device::MODE_PULL, 'polling_interval' => '5 Minutes', 'last_polled_at' => now()->subMinutes(2)]);
        $due = $this->device($user->id, 'P-3', ['monitoring_mode' => Device::MODE_HYBRID, 'polling_interval' => '1 Minute', 'last_polled_at' => now()->subMinutes(2)]);

        $this->assertFalse($push->isPollDue());
        $this->assertFalse($pull->isPollDue());
        $this->assertTrue($due->isPollDue());
        $this->assertFalse(app(MonitoringService::class)->pollIfDue($push));
        $this->assertSame(900, Device::parseIntervalSeconds('15 Minutes'));
        $this->assertSame(30, Device::parseIntervalSeconds('30 Seconds'));
    }

    // ---- 5. Export ----------------------------------------------------------------

    public function test_table_export_returns_excel_and_pdf_files(): void
    {
        $this->actingAs(User::factory()->create());

        $payload = [
            'title' => 'Devices',
            'headers' => ['Name', 'IP', 'Status'],
            'rows' => [['Core-01', '10.0.0.1', 'Up'], ['=cmd|evil', '10.0.0.2', 'Down']],
            'meta' => ['Filters' => 'Status contains "U"'],
        ];

        $xlsx = $this->postJson('/export/table', $payload + ['format' => 'xlsx']);
        $xlsx->assertOk();
        $this->assertStringContainsString('spreadsheetml', $xlsx->headers->get('Content-Type'));
        $this->assertStringStartsWith('PK', $xlsx->streamedContent());

        $pdf = $this->postJson('/export/table', $payload + ['format' => 'pdf']);
        $pdf->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_table_export_validates_input(): void
    {
        $this->actingAs(User::factory()->create());

        $this->postJson('/export/table', ['format' => 'docx', 'headers' => ['A'], 'rows' => []])->assertStatus(422);
    }

    // ---- 6. Zone / Cluster --------------------------------------------------------

    public function test_zone_scope_filters_devices_everywhere(): void
    {
        $admin = User::factory()->admin()->create();
        $north = ApplicationMaster::create(['type' => 'zone', 'name' => 'North', 'value' => 'North', 'status' => 'Active']);
        $south = ApplicationMaster::create(['type' => 'zone', 'name' => 'South', 'value' => 'South', 'status' => 'Active']);

        $this->device($admin->id, 'North-Router', ['zone_id' => $north->id]);
        $this->device($admin->id, 'South-Router', ['zone_id' => $south->id]);

        $this->actingAs($admin)
            ->from('/zones')
            ->post('/scope/zone', ['zone_id' => $north->id])
            ->assertRedirect('/zones');

        $this->get('/zones')
            ->assertOk()
            ->assertSee('North-Router')
            ->assertDontSee('South-Router');

        $this->post('/scope/zone', ['clear' => 1]);
        $this->get('/zones')->assertSee('South-Router');
    }

    // ---- 3. Topology --------------------------------------------------------------

    public function test_topology_link_colour_follows_device_and_interface_status(): void
    {
        $admin = User::factory()->admin()->create();
        $a = $this->device($admin->id, 'Topo-A', ['health_status' => 'Up', 'last_seen' => now()]);
        $b = $this->device($admin->id, 'Topo-B', ['health_status' => 'Up', 'last_seen' => now()]);
        $c = $this->device($admin->id, 'Topo-C', ['health_status' => 'Down', 'last_seen' => now()->subHour()]);

        DeviceInterface::create(['device_id' => $a->id, 'interface_name' => 'ether2', 'status' => 'down', 'rx' => 0, 'tx' => 0, 'rx_packets' => 0, 'tx_packets' => 0]);

        $healthy = TopologyLink::create(['source_device_id' => $a->id, 'target_device_id' => $b->id, 'link_type' => 'fiber']);
        $toDown = TopologyLink::create(['source_device_id' => $b->id, 'target_device_id' => $c->id, 'link_type' => 'ethernet']);
        $ifaceDown = TopologyLink::create(['source_device_id' => $a->id, 'source_interface' => 'ether2', 'target_device_id' => $b->id, 'link_type' => 'ethernet']);

        $graph = app(TopologyService::class)->graph($admin);
        $edges = collect($graph['edges'])->keyBy('id');

        $this->assertSame('up', $edges[$healthy->id]['status']);
        $this->assertSame('down', $edges[$toDown->id]['status']);
        $this->assertSame('down', $edges[$ifaceDown->id]['status']);
        $this->assertSame('Interface down', $edges[$ifaceDown->id]['reason']);
        $this->assertSame(TopologyService::COLORS['down'], $edges[$toDown->id]['color']);

        $this->actingAs($admin)->getJson('/maps/topology')->assertOk()->assertJsonCount(3, 'nodes')->assertJsonCount(3, 'edges');
    }

    public function test_gps_coordinates_are_parsed_for_the_live_map(): void
    {
        $this->assertSame(['lat' => 23.0225, 'lng' => 72.5714], Device::parseCoordinates('23.0225, 72.5714'));
        $this->assertSame(['lat' => 23.0225, 'lng' => 72.5714], Device::parseCoordinates(' 23.0225 72.5714 '));
        $this->assertSame(['lat' => -33.9, 'lng' => 151.2], Device::parseCoordinates('-33.9,151.2'));
        $this->assertNull(Device::parseCoordinates('95, 72'));
        $this->assertNull(Device::parseCoordinates('0, 0'));
        $this->assertNull(Device::parseCoordinates('Ahmedabad'));
        $this->assertNull(Device::parseCoordinates(null));

        $admin = User::factory()->admin()->create();
        $this->device($admin->id, 'Geo-A', ['gps_coordinates' => '23.0225, 72.5714']);
        $this->device($admin->id, 'Geo-B');

        $nodes = collect(app(TopologyService::class)->graph($admin)['nodes'])->keyBy('label');
        $this->assertSame(23.0225, $nodes['Geo-A']['lat']);
        $this->assertSame(72.5714, $nodes['Geo-A']['lng']);
        $this->assertNull($nodes['Geo-B']['lat']);
    }

    public function test_device_icon_follows_asset_type_then_name(): void
    {
        $admin = User::factory()->admin()->create();
        $types = [];
        foreach (['Router', 'Switch', 'Access Point', 'Firewall', 'Server', 'Controller'] as $label) {
            $types[$label] = ApplicationMaster::create(['type' => 'asset_type', 'name' => $label, 'value' => $label, 'status' => 1])->id;
        }

        $expect = [
            ['Core-1', 'Router', 'router'],
            ['Dist-1', 'Switch', 'switch'],
            ['Lobby AP', 'Access Point', 'ap'],
            ['Edge FW', 'Firewall', 'firewall'],
            ['DB-01', 'Server', 'server'],
            ['WLC', 'Controller', 'controller'],
            ['Gate CCTV Camera', null, 'cctv'],
            ['Rack UPS 3kVA', null, 'ups'],
            ['Unknown box', null, 'other'],
        ];

        foreach ($expect as [$name, $type, $icon]) {
            $device = $this->device($admin->id, $name, ['asset_type_id' => $type ? $types[$type] : null]);
            $this->assertSame($icon, $device->iconKey(), $name);
        }
    }

    public function test_admin_can_set_and_clear_device_location_from_map(): void
    {
        $admin = User::factory()->admin()->create();
        $device = $this->device($admin->id, 'Geo-Place');

        $this->actingAs($admin)
            ->postJson('/maps/geo/position', ['id' => $device->id, 'lat' => 23.0225123, 'lng' => 72.5714456])
            ->assertOk()
            ->assertJson(['gps_coordinates' => '23.022512, 72.571446']);
        $this->assertSame('23.022512, 72.571446', DB::table('assets')->where('id', $device->id)->value('gps_coordinates'));

        $this->postJson('/maps/geo/position', ['id' => $device->id, 'lat' => 123, 'lng' => 72])->assertUnprocessable();

        $this->postJson('/maps/geo/position', ['id' => $device->id])->assertOk();
        $this->assertNull(DB::table('assets')->where('id', $device->id)->value('gps_coordinates'));

        $this->actingAs(User::factory()->create())
            ->postJson('/maps/geo/position', ['id' => $device->id, 'lat' => 1, 'lng' => 1])
            ->assertForbidden();
    }

    // ---- 1 & 2. SLA window, decisions, drill-downs --------------------------------

    public function test_admin_can_decide_how_outside_window_outage_counts(): void
    {
        $admin = User::factory()->admin()->create();
        $device = $this->device($admin->id, 'Night-Router');
        $event = DeviceDowntimeEvent::create([
            'device_id' => $device->id,
            'down_at' => now()->subDays(3)->setTime(22, 0),
            'up_at' => now()->subDays(3)->setTime(23, 0),
            'duration_seconds' => 3600,
            'source' => 'poll',
            'window_classification' => DeviceDowntimeEvent::WINDOW_OUTSIDE,
            'in_window_seconds' => 0,
            'sla_decision' => DeviceDowntimeEvent::DECISION_PENDING,
        ]);

        $this->actingAs($admin)
            ->get('/sla/outside-window?from='.now()->subDays(7)->toDateString())
            ->assertOk()
            ->assertSee('Night-Router');

        $this->post('/sla/outside-window/decide', [
            'event_ids' => [$event->id],
            'decision' => SlaSetting::TREAT_EXCLUDE,
            'remarks' => 'Planned power shutdown',
        ])->assertRedirect();

        $event->refresh();
        $this->assertSame(SlaSetting::TREAT_EXCLUDE, $event->sla_decision);
        $this->assertSame($admin->id, (int) $event->sla_decided_by);
        $this->assertSame('Planned power shutdown', $event->sla_remarks);
    }

    public function test_non_admin_cannot_decide_or_change_sla_settings(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/sla/outside-window/decide', ['event_ids' => [1], 'decision' => 'exclude'])->assertForbidden();
        $this->get('/sla/settings')->assertForbidden();
    }

    public function test_sla_settings_can_be_updated(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->put('/sla/settings', [
            'business_start_time' => '09:30',
            'business_end_time' => '18:30',
            'working_days' => [1, 2, 3, 4, 5],
            'holidays' => "2026-12-25, bad-date\n2026-01-26",
            'timezone' => 'Asia/Kolkata',
            'pending_treatment' => SlaSetting::TREAT_COUNT,
            'availability_target' => 99.9,
            'reclassify' => 1,
        ])->assertRedirect('/sla/settings');

        $settings = SlaSetting::instance();
        $this->assertSame('09:30', $settings->business_start_time);
        $this->assertSame([1, 2, 3, 4, 5], $settings->workingDays());
        $this->assertSame(['2026-01-26', '2026-12-25'], $settings->holidayDates());
        $this->assertSame(SlaSetting::TREAT_COUNT, $settings->pending_treatment);
    }

    public function test_chart_drilldowns_return_rows(): void
    {
        $admin = User::factory()->admin()->create();
        $device = $this->device($admin->id, 'Drill-Router', ['health_status' => 'Down']);
        DeviceDowntimeEvent::create([
            'device_id' => $device->id,
            'down_at' => now()->startOfMonth()->addDays(1)->setTime(12, 0),
            'up_at' => now()->startOfMonth()->addDays(1)->setTime(13, 0),
            'duration_seconds' => 3600,
            'source' => 'poll',
        ]);

        $this->actingAs($admin);

        $this->getJson('/sla/drilldown?type=month&value='.now()->format('Y-m'))
            ->assertOk()
            ->assertJsonPath('rows.0.0', 'Drill-Router');

        $this->getJson('/dashboard/drilldown?type=status&value=Down')
            ->assertOk()
            ->assertJsonPath('rows.0.0', 'Drill-Router');

        $this->getJson('/sla/drilldown?type=ticket_health&value=breached')->assertOk()->assertJsonStructure(['title', 'columns', 'rows']);
        $this->getJson('/reports/drilldown?report=performance&metric=cpu&day='.now()->toDateString())->assertOk()->assertJsonStructure(['title', 'columns', 'rows']);
        $this->getJson('/reports/drilldown?report=fault&severity=Critical')->assertOk()->assertJsonStructure(['title', 'columns', 'rows']);
        $this->getJson('/sla/drilldown?type=month&value=bad')->assertStatus(422);
    }

    public function test_new_and_updated_pages_render(): void
    {
        $admin = User::factory()->admin()->create();
        $zone = ApplicationMaster::create(['type' => 'zone', 'name' => 'West', 'value' => 'West', 'status' => 'Active']);
        $a = $this->device($admin->id, 'Render-A', ['zone_id' => $zone->id, 'health_status' => 'Up', 'last_seen' => now()]);
        $b = $this->device($admin->id, 'Render-B', ['health_status' => 'Down']);
        TopologyLink::create(['source_device_id' => $a->id, 'target_device_id' => $b->id, 'link_type' => 'fiber', 'capacity_mbps' => 1000]);

        $this->actingAs($admin);

        foreach (['/sla/dashboard', '/sla/reports', '/sla/targets', '/sla/outside-window', '/sla/settings', '/zones', '/zones?group=cluster', '/maps', '/'] as $url) {
            $this->get($url)->assertOk();
        }

        $this->get('/inventory/assets/'.$a->id.'/edit')->assertOk()->assertSee('API Mode');
        $this->post('/inventory/assets/'.$a->id.'/api-token')->assertRedirect();
        $this->assertTrue(Device::find($a->id)->hasApiToken());
    }
}
