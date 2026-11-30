<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Schema for:
 *  1. SLA business-hours window + admin decisions on outages outside it
 *  3. Topology links + saved node positions
 *  4. Per-device API mode (push / pull / hybrid) + API token
 *  6. Cluster grouping (zone already exists as zone_id)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sla_settings')) {
            Schema::create('sla_settings', function (Blueprint $table) {
                $table->id();
                $table->string('business_start_time', 5)->default('10:00');
                $table->string('business_end_time', 5)->default('19:00');
                $table->json('working_days')->nullable();
                $table->json('holidays')->nullable();
                $table->string('timezone', 64)->nullable();
                $table->string('pending_treatment', 20)->default('in_window_only');
                $table->decimal('availability_target', 6, 3)->default(99.5);
                $table->timestamps();
            });
        }

        if (Schema::hasTable('device_downtime_events')) {
            Schema::table('device_downtime_events', function (Blueprint $table) {
                if (! Schema::hasColumn('device_downtime_events', 'window_classification')) {
                    $table->string('window_classification', 20)->nullable()->after('source');
                }
                if (! Schema::hasColumn('device_downtime_events', 'in_window_seconds')) {
                    $table->unsignedInteger('in_window_seconds')->nullable()->after('window_classification');
                }
                if (! Schema::hasColumn('device_downtime_events', 'sla_decision')) {
                    $table->string('sla_decision', 20)->nullable()->after('in_window_seconds');
                }
                if (! Schema::hasColumn('device_downtime_events', 'sla_decided_by')) {
                    $table->unsignedBigInteger('sla_decided_by')->nullable()->after('sla_decision');
                }
                if (! Schema::hasColumn('device_downtime_events', 'sla_decided_at')) {
                    $table->timestamp('sla_decided_at')->nullable()->after('sla_decided_by');
                }
                if (! Schema::hasColumn('device_downtime_events', 'sla_remarks')) {
                    $table->string('sla_remarks', 500)->nullable()->after('sla_decided_at');
                }
            });
        }

        if (Schema::hasTable('assets')) {
            Schema::table('assets', function (Blueprint $table) {
                if (! Schema::hasColumn('assets', 'cluster_id')) {
                    $table->unsignedBigInteger('cluster_id')->nullable()->index();
                }
                if (! Schema::hasColumn('assets', 'monitoring_mode')) {
                    $table->string('monitoring_mode', 10)->default('hybrid');
                }
                if (! Schema::hasColumn('assets', 'api_token')) {
                    $table->text('api_token')->nullable();
                }
                if (! Schema::hasColumn('assets', 'last_polled_at')) {
                    $table->timestamp('last_polled_at')->nullable();
                }
                if (! Schema::hasColumn('assets', 'topology_x')) {
                    $table->decimal('topology_x', 10, 2)->nullable();
                }
                if (! Schema::hasColumn('assets', 'topology_y')) {
                    $table->decimal('topology_y', 10, 2)->nullable();
                }
            });
        }

        if (! Schema::hasTable('topology_links')) {
            Schema::create('topology_links', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('source_device_id')->index();
                $table->string('source_interface')->nullable();
                $table->unsignedBigInteger('target_device_id')->index();
                $table->string('target_interface')->nullable();
                $table->string('link_type', 30)->default('ethernet');
                $table->unsignedInteger('capacity_mbps')->nullable();
                $table->string('label')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('topology_links');

        if (Schema::hasTable('assets')) {
            Schema::table('assets', function (Blueprint $table) {
                foreach (['cluster_id', 'monitoring_mode', 'api_token', 'last_polled_at', 'topology_x', 'topology_y'] as $column) {
                    if (Schema::hasColumn('assets', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('device_downtime_events')) {
            Schema::table('device_downtime_events', function (Blueprint $table) {
                foreach (['window_classification', 'in_window_seconds', 'sla_decision', 'sla_decided_by', 'sla_decided_at', 'sla_remarks'] as $column) {
                    if (Schema::hasColumn('device_downtime_events', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        Schema::dropIfExists('sla_settings');
    }
};
