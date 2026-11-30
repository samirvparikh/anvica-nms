<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('alerts')) {
            Schema::table('alerts', function (Blueprint $table) {
                if (! Schema::hasColumn('alerts', 'converted_to_incident_at')) {
                    $table->timestamp('converted_to_incident_at')->nullable()->after('converted_to_alarm_at');
                }
                if (! Schema::hasColumn('alerts', 'incident_ticket_id')) {
                    $table->unsignedBigInteger('incident_ticket_id')->nullable()->after('converted_to_incident_at');
                }
            });
        }

        if (Schema::hasTable('tickets') && ! Schema::hasColumn('tickets', 'converted_to_ticket_at')) {
            Schema::table('tickets', function (Blueprint $table) {
                $table->timestamp('converted_to_ticket_at')->nullable()->after('remarks');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('alerts')) {
            Schema::table('alerts', function (Blueprint $table) {
                $columns = array_filter(
                    ['converted_to_incident_at', 'incident_ticket_id'],
                    fn (string $column) => Schema::hasColumn('alerts', $column)
                );
                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }

        if (Schema::hasTable('tickets') && Schema::hasColumn('tickets', 'converted_to_ticket_at')) {
            Schema::table('tickets', function (Blueprint $table) {
                $table->dropColumn('converted_to_ticket_at');
            });
        }
    }
};
