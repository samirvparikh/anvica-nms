<?php

namespace App\Console\Commands;

use App\Models\CronLog;
use App\Services\AlertToIncidentConverter;
use Illuminate\Console\Command;
use Throwable;

class ConvertUnacknowledgedAlertsToAlarms extends Command
{
    protected $signature = 'alerts:convert-to-alarms';

    protected $description = 'Legacy alias — converts unacknowledged alerts into incidents';

    public function handle(AlertToIncidentConverter $converter): int
    {
        $this->warn('alerts:convert-to-alarms is deprecated. Use alerts:convert-to-incidents.');

        $log = CronLog::start($this->getName());

        try {
            $count = $converter->convertExpiredAlerts();
            $message = "Converted {$count} alert(s) to incident(s).";
            $this->info($message);
            $log->markSuccess($message, $count);

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            $log->markFailed($e->getMessage(), self::FAILURE);

            return self::FAILURE;
        }
    }
}
