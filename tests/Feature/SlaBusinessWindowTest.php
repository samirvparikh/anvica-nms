<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceDowntimeEvent;
use App\Models\SlaSetting;
use App\Models\User;
use App\Services\DeviceDowntimeService;
use App\Services\Sla\SlaCalculatorService;
use App\Services\Sla\SlaWindowService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SlaBusinessWindowTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Asia/Kolkata';

    protected function setUp(): void
    {
        parent::setUp();

        // Monday 30 Nov 2026, 20:00 IST — every scenario below is in the past.
        Carbon::setTestNow(Carbon::parse('2026-11-30 20:00', self::TZ));

        SlaSetting::instance()->fill([
            'business_start_time' => '10:00',
            'business_end_time' => '19:00',
            'working_days' => [1, 2, 3, 4, 5, 6],
            'holidays' => ['2026-11-24'],
            'timezone' => self::TZ,
            'pending_treatment' => SlaSetting::TREAT_IN_WINDOW_ONLY,
            'availability_target' => 99.5,
        ])->save();

        $this->app->forgetInstance(SlaWindowService::class);
        $this->app->forgetInstance(SlaCalculatorService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): Carbon
    {
        // Same instant, expressed in the app timezone (how Eloquent stores datetimes).
        return Carbon::parse($time, self::TZ)->setTimezone(config('app.timezone'));
    }

    private function window(?SlaSetting $settings = null): SlaWindowService
    {
        return new SlaWindowService($settings ?? SlaSetting::instance());
    }

    public function test_business_seconds_inside_outside_and_partial(): void
    {
        $w = $this->window();

        // Mon 23 Nov: fully inside 12:00–13:00
        $this->assertSame(3600, $w->businessSecondsBetween($this->at('2026-11-23 12:00'), $this->at('2026-11-23 13:00')));
        // Fully outside (night)
        $this->assertSame(0, $w->businessSecondsBetween($this->at('2026-11-23 20:00'), $this->at('2026-11-23 23:00')));
        // Partial: 09:00–11:00 → only 10:00–11:00 counts
        $this->assertSame(3600, $w->businessSecondsBetween($this->at('2026-11-23 09:00'), $this->at('2026-11-23 11:00')));
        // Spans two days: Mon 18:00 → Wed 11:00, Tue is a holiday → 1h (Mon) + 1h (Wed)
        $this->assertSame(7200, $w->businessSecondsBetween($this->at('2026-11-23 18:00'), $this->at('2026-11-25 11:00')));
    }

    public function test_weekend_and_holidays_are_not_counted(): void
    {
        $w = $this->window();

        // Saturday is a working day by default, Sunday is not.
        $this->assertSame(3600, $w->businessSecondsBetween($this->at('2026-11-28 12:00'), $this->at('2026-11-28 13:00')));
        $this->assertSame(0, $w->businessSecondsBetween($this->at('2026-11-29 12:00'), $this->at('2026-11-29 13:00')));
        // Holiday (Tue 24 Nov)
        $this->assertSame(0, $w->businessSecondsBetween($this->at('2026-11-24 12:00'), $this->at('2026-11-24 13:00')));
    }

    public function test_overnight_window_and_exclusions(): void
    {
        $overnight = SlaSetting::defaults()->fill([
            'business_start_time' => '22:00',
            'business_end_time' => '06:00',
            'working_days' => [1, 2, 3, 4, 5, 6, 7],
            'timezone' => self::TZ,
        ]);

        $this->assertSame(7200, $this->window($overnight)->businessSecondsBetween($this->at('2026-11-23 23:00'), $this->at('2026-11-24 01:00')));

        $exclusion = [[$this->at('2026-11-23 12:30')->getTimestamp(), $this->at('2026-11-23 13:00')->getTimestamp()]];
        $this->assertSame(5400, $this->window()->businessSecondsBetween($this->at('2026-11-23 12:00'), $this->at('2026-11-23 14:00'), $exclusion));
    }

    public function test_closed_outage_is_classified_and_queued_for_admin_decision(): void
    {
        $device = Device::find($this->createTestAsset(User::factory()->create()->id, 'Edge-01'));

        $service = app(DeviceDowntimeService::class);
        $service->openEvent($device, DeviceDowntimeEvent::SOURCE_POLL, 'Test', $this->at('2026-11-23 09:00'));
        $event = $service->closeOpenEvent($device, $this->at('2026-11-23 11:00'));

        $this->assertSame(DeviceDowntimeEvent::WINDOW_PARTIAL, $event->window_classification);
        $this->assertSame(3600, $event->in_window_seconds);
        $this->assertSame(DeviceDowntimeEvent::DECISION_PENDING, $event->sla_decision);

        $inside = $service->openEvent($device, DeviceDowntimeEvent::SOURCE_POLL, 'Test', $this->at('2026-11-23 14:00'));
        $inside = $service->closeOpenEvent($device, $this->at('2026-11-23 14:30'));
        $this->assertSame(DeviceDowntimeEvent::WINDOW_INSIDE, $inside->window_classification);
        $this->assertSame(DeviceDowntimeEvent::DECISION_AUTO, $inside->sla_decision);
    }

    public function test_admin_decision_controls_counted_seconds(): void
    {
        $deviceId = $this->createTestAsset(User::factory()->create()->id, 'Edge-02');
        $event = DeviceDowntimeEvent::create([
            'device_id' => $deviceId,
            'down_at' => $this->at('2026-11-23 09:00'),
            'up_at' => $this->at('2026-11-23 11:00'),
            'duration_seconds' => 7200,
            'source' => 'poll',
        ]);

        $calc = app(SlaCalculatorService::class);
        $calc->classify($event);
        $from = $this->at('2026-11-23 00:00');
        $to = $this->at('2026-11-23 23:59:59');

        // Pending → falls back to settings default (in-window only)
        $this->assertSame(3600, $calc->countedSeconds($event, $from, $to)['counted']);

        $event->sla_decision = SlaSetting::TREAT_COUNT;
        $this->assertSame(7200, $calc->countedSeconds($event, $from, $to)['counted']);

        $event->sla_decision = SlaSetting::TREAT_EXCLUDE;
        $this->assertSame(0, $calc->countedSeconds($event, $from, $to)['counted']);

        $event->sla_decision = SlaSetting::TREAT_IN_WINDOW_ONLY;
        $this->assertSame(3600, $calc->countedSeconds($event, $from, $to)['counted']);
    }

    public function test_availability_uses_business_window_and_maintenance_exclusions(): void
    {
        $deviceId = $this->createTestAsset(User::factory()->create()->id, 'Core-01');
        $device = Device::find($deviceId);

        // One 1h outage fully inside the Mon window (9h) → 88.889 %
        DeviceDowntimeEvent::create([
            'device_id' => $deviceId,
            'down_at' => $this->at('2026-11-23 12:00'),
            'up_at' => $this->at('2026-11-23 13:00'),
            'duration_seconds' => 3600,
            'source' => 'poll',
        ]);

        $calc = app(SlaCalculatorService::class);
        $from = $this->at('2026-11-23 00:00');
        $to = $this->at('2026-11-23 23:59:59');

        $row = $calc->deviceAvailability(collect([$device]), $from, $to)->first();
        $this->assertSame(32400, $row['window_seconds']);
        $this->assertSame(3600, $row['counted_seconds']);
        $this->assertSame(88.889, $row['availability']);
        $this->assertSame('Breach', $row['status']);

        // Approved maintenance window flagged "exclude SLA" covering the outage removes it.
        DB::table('maintenance_windows')->insert([
            'title' => 'Planned',
            'maintenance_id' => 'PM-1',
            'primary_device_id' => $deviceId,
            'start_time' => $this->at('2026-11-23 11:30'),
            'end_time' => $this->at('2026-11-23 13:30'),
            'exclude_sla' => true,
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $row = $calc->deviceAvailability(collect([$device->fresh()]), $from, $to)->first();
        $this->assertSame(32400 - 7200, $row['window_seconds']);
        $this->assertSame(0, $row['counted_seconds']);
        $this->assertSame(100.0, (float) $row['availability']);
    }
}
