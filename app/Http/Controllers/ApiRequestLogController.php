<?php

namespace App\Http\Controllers;

use App\Models\ApiRequestLog;
use Illuminate\View\View;

class ApiRequestLogController extends Controller
{
    /**
     * Display a listing of the API request logs.
     */
    public function index(): View
    {
        $logs = ApiRequestLog::query()
            ->orderBy('id', 'desc')
            ->paginate(50);

        return view('api_request_logs.index', compact('logs'));
    }

    /**
     * Full export (not just the current page) of API request logs as PDF / Excel.
     */
    public function export(\Illuminate\Http\Request $request, \App\Services\TableExportService $exporter)
    {
        $format = $request->query('format') === 'pdf' ? 'pdf' : 'xlsx';
        $limit = 20000;

        $rows = ApiRequestLog::query()
            ->orderBy('id', 'desc')
            ->limit($limit)
            ->get()
            ->map(fn (ApiRequestLog $log) => [
                $log->id,
                $log->method,
                $log->url,
                $log->route_exists ? 'Yes' : 'No',
                $log->response_status,
                $log->ip_address,
                \Illuminate\Support\Str::limit((string) $log->user_agent, 120),
                \Illuminate\Support\Str::limit(json_encode($log->request_data) ?: '', $format === 'pdf' ? 200 : 4000),
                $log->created_at?->format('Y-m-d H:i:s'),
            ]);

        return $exporter->download(
            $format,
            'API Request Logs',
            ['ID', 'Method', 'URL', 'Route Exists', 'Status', 'IP Address', 'User Agent', 'Request Data', 'Timestamp'],
            $rows,
            ['Rows' => 'Latest '.number_format($rows->count()).' (max '.number_format($limit).')'],
        );
    }

    /**
     * Display the specified API request log.
     */
    public function show(ApiRequestLog $apiRequestLog): View
    {
        return view('api_request_logs.show', ['log' => $apiRequestLog]);
    }
}
