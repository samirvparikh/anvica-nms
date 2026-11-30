<?php

namespace App\Console\Commands;

use App\Models\CronLog;
use App\Services\AlertToIncidentConverter;
use Illuminate\Console\Command;
use Throwable;

class ConvertUnacknowledgedAlertsToIncidents extends Command
{
    protected $signature = 'alerts:convert-to-incidents';

    protected $description = 'Convert open alerts not acknowledged within 15 minutes into incidents';

    public function handle(AlertToIncidentConverter $converter): int
    {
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
