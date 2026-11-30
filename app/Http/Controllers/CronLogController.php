<?php

namespace App\Http\Controllers;

use App\Models\CronLog;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class CronLogController extends Controller
{
    /**
     * Display a listing of cron/scheduler run logs (superadmin only).
     */
    public function index(Request $request): View
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);

        $date = $this->resolveDate($request->query('date'));

        $logs = CronLog::query()
            ->whereDate('started_at', $date->toDateString())
            ->orderBy('id', 'desc')
            ->paginate(50)
            ->withQueryString();

        return view('cron_logs.index', [
            'logs' => $logs,
            'date' => $date->toDateString(),
        ]);
    }

    /**
     * Full export for the selected day (all pages) as PDF / Excel.
     */
    public function export(Request $request, \App\Services\TableExportService $exporter)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);

        $date = $this->resolveDate($request->query('date'));
        $format = $request->query('format') === 'pdf' ? 'pdf' : 'xlsx';

        $rows = CronLog::query()
            ->whereDate('started_at', $date->toDateString())
            ->orderBy('id', 'desc')
            ->get()
            ->map(fn (CronLog $log) => [
                $log->id,
                $log->command,
                ucfirst((string) $log->status),
                (string) $log->message,
                $log->affected,
                $log->exit_code ?? '—',
                $log->started_at?->format('Y-m-d H:i:s') ?? '—',
                $log->finished_at?->format('Y-m-d H:i:s') ?? '—',
                $log->duration_ms !== null ? $log->duration_ms.' ms' : '—',
            ]);

        return $exporter->download(
            $format,
            'Cron Logs '.$date->toDateString(),
            ['ID', 'Command', 'Status', 'Message', 'Affected', 'Exit Code', 'Started At', 'Finished At', 'Duration'],
            $rows,
            ['Date' => $date->toDateString()],
        );
    }

    private function resolveDate(?string $value): Carbon
    {
        if ($value) {
            try {
                return Carbon::createFromFormat('Y-m-d', $value)->startOfDay();
            } catch (\Throwable $e) {
                // Fall back to today on invalid input.
            }
        }

        return Carbon::today();
    }
}
