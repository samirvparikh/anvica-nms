<?php

namespace Tests;

use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if ($this->app->runningUnitTests()) {
            $this->seed(RoleSeeder::class);
        }
    }

    protected function createTestAsset(int $customerId, string $name): int
    {
        $now = now();

        $id = (int) DB::table('assets')->insertGetId([
            'asset_name' => $name,
            'hostname' => $name,
            'management_ip' => '10.0.0.'.random_int(1, 200),
            'model_number' => 'Generic',
            'serial_number' => 'SN-'.uniqid(),
            'asset_id_auto' => 'AST-TEST-'.uniqid(),
            'customer_id' => $customerId,
            'health_status' => 'Up',
            'snmp_port' => 161,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if (DB::connection()->getDriverName() === 'sqlite' && ! Schema::hasTable('devices')) {
            Schema::create('devices', function ($table) {
                $table->id();
            });
        }

        if (Schema::hasTable('devices') && ! DB::table('devices')->where('id', $id)->exists()) {
            DB::table('devices')->insert(['id' => $id]);
        }

        return $id;
    }
}
