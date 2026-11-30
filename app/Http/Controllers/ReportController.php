<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\User;
use App\Support\ByteFormatter;
use App\Services\FaultManagementReportService;
use App\Services\PerformanceTrafficReportService;
use App\Services\TableExportService;
use App\Services\UserScopeService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function __construct(
        protected UserScopeService $userScope,
    ) {}

    public function index()
    {
        return view('reports.index');
    }

    public function deviceManagement(Request $request)
    {
        $user = $request->user();
        $isAdmin = (bool) $user->is_admin;
        $customerId = null;
        $selectedCustomer = null;
        $customers = collect();

        if ($isAdmin) {
            $customerId = $request->integer('user_id') ?: null;

            if ($customerId) {
                $selectedCustomer = User::query()
                    ->customers()
                    ->find($customerId);

                if (! $selectedCustomer) {
                    $customerId = null;
                }
            }

            $customers = User::query()
                ->customers()
                ->orderBy('name')
                ->get();
        }

        $devices = $this->userScope
            ->devicesQuery($user, $isAdmin ? $customerId : null)
            ->with(['user', 'service', 'vendor'])
            ->orderBy('name')
            ->get();

        $scopedInterfaces = $this->userScope
            ->interfacesQuery($user, $isAdmin ? $customerId : null)
            ->orderBy('interface_name')
            ->get()
            ->groupBy('device_id');

        $latestMetrics = $this->userScope->latestMetricsByDevice($user, $isAdmin ? $customerId : null);
        $deviceHealth = $this->userScope->deviceHealthByRecentMetrics($user, $isAdmin ? $customerId : null);

        return view('reports.device-management', compact(
            'devices',
            'scopedInterfaces',
            'latestMetrics',
            'deviceHealth',
            'customers',
            'customerId',
            'selectedCustomer',
            'isAdmin',
        ));
    }

    public function faultManagement(Request $request)
    {
        $filters = $this->resolveReportFilters($request);

        return view('reports.fault-management', $filters);
    }

    public function faultManagementData(Request $request, FaultManagementReportService $reportService): JsonResponse
    {
        $filters = $this->resolveReportFilters($request);

        return response()->json(
            $reportService->build(
                $request->user(),
                $filters['customerId'],
                $filters['from'],
                $filters['to'],
            )
        );
    }

    public function performanceTraffic(Request $request)
    {
        $filters = $this->resolveReportFilters($request);

        return view('reports.performance-traffic', $filters);
    }

    public function performanceTrafficData(Request $request, PerformanceTrafficReportService $reportService): JsonResponse
    {
        $filters = $this->resolveReportFilters($request);

        return response()->json(
            $reportService->build(
                $request->user(),
                $filters['customerId'],
                $filters['from'],
                $filters['to'],
            )
        );
    }

    public function inventorySla()
    {
        return view('reports.inventory-sla');
    }

    public function slaTicketing()
    {
        return view('reports.sla-ticketing');
    }

    public function show(Request $request, Device $device)
    {
        $context = $this->resolveDeviceReportContext($request, $device);
        $device->load(['user', 'service', 'vendor']);
        $logs = $this->getDeviceReportLogs($request, $device, $context);
        $period = $this->resolveReportPeriod($request);

        return view('reports.show', [
            'device' => $device,
            'logs' => $logs,
            'customerId' => $context['customerId'],
            'isAdmin' => $context['isAdmin'],
            'period' => $period,
            'periodOptions' => $this->reportPeriodOptions(),
        ]);
    }

    /**
     * JSON drill-down for clickable Performance / Fault report charts.
     *
     *  report=performance&metric=cpu|memory|latency|packet_loss|bandwidth&day=Y-m-d
     *  report=fault&severity=Critical[&day=Y-m-d]
     */
    public function drilldown(
        Request $request,
        PerformanceTrafficReportService $performance,
        FaultManagementReportService $faults,
    ): JsonResponse {
        $request->validate([
            'report' => 'required|in:performance,fault',
            'metric' => 'nullable|in:cpu,memory,latency,packet_loss,bandwidth',
            'severity' => 'nullable|string|max:20',
            'day' => 'nullable|date_format:Y-m-d',
        ]);

        $filters = $this->resolveReportFilters($request);
        $from = $filters['from'];
        $to = $filters['to'];

        if ($request->filled('day')) {
            $from = Carbon::createFromFormat('Y-m-d', $request->query('day'))->startOfDay();
            $to = $from->copy()->endOfDay();
        }

        $period = $from->isSameDay($to) ? $from->format('d M Y') : $from->format('d M Y').' – '.$to->format('d M Y');

        if ($request->query('report') === 'fault') {
            $severity = $request->query('severity') ?: null;
            $rows = $faults->faultRowsForDrilldown($request->user(), $filters['customerId'], $from, $to, $severity)->take(2000);

            return response()->json([
                'title' => 'Fault events'.($severity ? ' · '.$severity : ''),
                'subtitle' => $rows->count().' event(s) · '.$period,
                'columns' => ['Event', 'Device', 'IP', 'Type', 'Severity', 'Metric', 'Value', 'Recorded'],
                'rows' => $rows->map(fn ($r) => [$r['id'], $r['device'], $r['ip'], $r['type'], $r['severity'], $r['metric'], $r['value'], $r['start']]),
            ]);
        }

        $metric = $request->query('metric', 'cpu');
        $labels = ['cpu' => 'CPU', 'memory' => 'Memory', 'latency' => 'Latency', 'packet_loss' => 'Packet Loss', 'bandwidth' => 'Bandwidth'];

        if ($metric === 'bandwidth') {
            $logs = $this->userScope->interfaceLogsQuery($request->user(), $filters['customerId'])
                ->with('device')
                ->whereBetween('recorded_at', [$from, $to])
                ->orderByDesc('recorded_at')
                ->limit(2000)
                ->get();

            return response()->json([
                'title' => 'Interface traffic logs',
                'subtitle' => $logs->count().' sample(s) · '.$period,
                'columns' => ['Device', 'Interface', 'Status', 'RX', 'TX', 'RX Packets', 'TX Packets', 'Recorded'],
                'rows' => $logs->map(fn ($log) => [
                    $log->device?->name ?? '—',
                    $log->interface_name,
                    $log->status ?? '—',
                    ByteFormatter::formatBytes($log->rx),
                    ByteFormatter::formatBytes($log->tx),
                    $log->rx_packets,
                    $log->tx_packets,
                    $log->recorded_at?->format('d M Y H:i:s'),
                ]),
            ]);
        }

        $logs = $this->userScope->metricLogsQuery($request->user(), $filters['customerId'])
            ->with('device')
            ->whereBetween('recorded_at', [$from, $to])
            ->orderByDesc('recorded_at')
            ->limit(20000)
            ->get()
            ->filter(fn ($log) => $performance->metricCategory((string) $log->metric_slug) === $metric)
            ->take(2000)
            ->values();

        return response()->json([
            'title' => $labels[$metric].' metric logs',
            'subtitle' => $logs->count().' sample(s) · '.$period,
            'columns' => ['Device', 'IP', 'Metric', 'Value', 'Text', 'Recorded'],
            'rows' => $logs->map(fn ($log) => [
                $log->device?->name ?? '—',
                $log->device?->ip_address ?? '—',
                $log->metric_slug,
                $log->metric_value,
                $log->metric_text ?? '',
                $log->recorded_at?->format('d M Y H:i:s'),
            ]),
        ]);
    }

    public function deviceLogs(Request $request, Device $device): JsonResponse
    {
        $context = $this->resolveDeviceReportContext($request, $device);
        $logs = $this->getDeviceReportLogs($request, $device, $context);

        return response()->json([
            'device' => [
                'id' => $device->id,
                'name' => $device->name,
            ],
            'logs' => $logs->map(fn ($log) => $this->formatLogRow($log)),
        ]);
    }

    public function interfaceLogs(Request $request, Device $device): JsonResponse
    {
        $context = $this->resolveDeviceReportContext($request, $device);
        $interfaceName = trim((string) $request->query('interface_name', ''));

        abort_unless($interfaceName !== '', 422, 'interface_name is required.');

        $logs = $this->getDeviceInterfaceLogs($request, $device, $context, $interfaceName);

        return response()->json([
            'device' => [
                'id' => $device->id,
                'name' => $device->name,
            ],
            'interface_name' => $interfaceName,
            'logs' => $logs->map(fn ($log) => $this->formatInterfaceLogRow($log)),
        ]);
    }

    public function showInterfaceLog(Request $request, Device $device)
    {
        $context = $this->resolveDeviceReportContext($request, $device);
        $interfaceName = trim((string) $request->query('interface_name', ''));

        abort_unless($interfaceName !== '', 422, 'interface_name is required.');

        $device->load(['user', 'service', 'vendor']);
        $logs = $this->getDeviceInterfaceLogs($request, $device, $context, $interfaceName);
        $period = $this->resolveReportPeriod($request);

        return view('reports.interface-log', [
            'device' => $device,
            'interfaceName' => $interfaceName,
            'logs' => $logs,
            'customerId' => $context['customerId'],
            'isAdmin' => $context['isAdmin'],
            'period' => $period,
            'periodOptions' => $this->reportPeriodOptions(),
        ]);
    }

    public function exportExcel(Request $request, Device $device, TableExportService $exporter): StreamedResponse
    {
        $context = $this->resolveDeviceReportContext($request, $device);
        $logs = $this->getDeviceReportLogs($request, $device, $context);

        $rows = collect($logs)->map(fn ($log) => [
            $log->id,
            $log->recorded_at->format('Y-m-d H:i:s'),
            $log->metric_slug,
            is_numeric($log->metric_value) ? (float) $log->metric_value : $log->metric_value,
            $log->metric_text ?? '',
        ]);

        return $exporter->xlsx(
            'Device Report '.$device->name,
            ['ID', 'Recorded At', 'Metric', 'Value', 'Text'],
            $rows,
            ['Device' => $device->name.' ('.$device->ip_address.')'],
        );
    }

    public function exportPdf(Request $request, Device $device)
    {
        $context = $this->resolveDeviceReportContext($request, $device);
        $device->load(['user', 'service', 'vendor']);
        $logs = $this->getDeviceReportLogs($request, $device, $context);

        $pdf = Pdf::loadView('reports.pdf', [
            'device' => $device,
            'logs' => $logs,
            'generatedAt' => now(),
        ])->setPaper('a4', 'landscape');

        return $pdf->download($this->reportFilename($device, 'pdf'));
    }

    /**
     * @return array{isAdmin: bool, customerId: ?int}
     */
    protected function resolveDeviceReportContext(Request $request, Device $device): array
    {
        $user = $request->user();
        $isAdmin = (bool) $user->is_admin;

        if (! $this->userScope->canAccessDevice($user, $device)) {
            abort(403);
        }

        $customerId = $isAdmin ? ($request->integer('user_id') ?: null) : null;

        if ($isAdmin && $customerId && $device->user_id !== $customerId) {
            abort(403);
        }

        return [
            'isAdmin' => $isAdmin,
            'customerId' => $customerId,
        ];
    }

    /**
     * @param  array{isAdmin: bool, customerId: ?int}  $context
     */
    protected function getDeviceReportLogs(Request $request, Device $device, array $context)
    {
        $since = $this->periodStartDate($this->resolveReportPeriod($request));

        return $this->userScope
            ->metricLogsQuery($request->user(), $context['isAdmin'] ? $context['customerId'] : null)
            ->where('device_id', $device->id)
            ->where('recorded_at', '>=', $since)
            ->orderByDesc('recorded_at')
            ->orderBy('metric_slug')
            ->limit(2000)
            ->get();
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    protected function reportPeriodOptions(): array
    {
        return [
            ['value' => '1d', 'label' => '1 Day'],
            ['value' => '1w', 'label' => '1 Week'],
            ['value' => '1m', 'label' => '1 Month'],
            ['value' => '6m', 'label' => '6 Month'],
            ['value' => '1y', 'label' => '1 Year'],
        ];
    }

    protected function resolveReportPeriod(Request $request): string
    {
        $period = (string) $request->query('period', '1d');
        $allowed = array_column($this->reportPeriodOptions(), 'value');

        return in_array($period, $allowed, true) ? $period : '1d';
    }

    protected function periodStartDate(string $period): Carbon
    {
        return match ($period) {
            '1w' => now()->subWeek(),
            '1m' => now()->subMonth(),
            '6m' => now()->subMonths(6),
            '1y' => now()->subYear(),
            default => now()->subDay(),
        };
    }

    /**
     * @param  array{isAdmin: bool, customerId: ?int}  $context
     */
    protected function getDeviceInterfaceLogs(Request $request, Device $device, array $context, string $interfaceName)
    {
        $since = $this->periodStartDate($this->resolveReportPeriod($request));

        return $this->userScope
            ->interfaceLogsQuery($request->user(), $context['isAdmin'] ? $context['customerId'] : null)
            ->where('device_id', $device->id)
            ->where('interface_name', $interfaceName)
            ->where('recorded_at', '>=', $since)
            ->orderByDesc('recorded_at')
            ->limit(2000)
            ->get();
    }

    protected function formatLogRow($log): array
    {
        return [
            'id' => $log->id,
            'metric_slug' => $log->metric_slug,
            'metric_value' => $log->metric_value,
            'metric_text' => $log->metric_text,
            'recorded_at' => $log->recorded_at->format('M d, Y H:i:s'),
        ];
    }

    protected function formatInterfaceLogRow($log): array
    {
        return [
            'id' => $log->id,
            'interface_name' => $log->interface_name,
            'if_index' => $log->if_index ?? '—',
            'status' => ucfirst($log->status),
            'status_class' => strtolower($log->status),
            'rx' => $log->rx,
            'rx_fmt' => ByteFormatter::formatBytes($log->rx),
            'tx' => $log->tx,
            'tx_fmt' => ByteFormatter::formatBytes($log->tx),
            'rx_packets' => $log->rx_packets,
            'rx_packets_fmt' => ByteFormatter::formatPackets($log->rx_packets),
            'tx_packets' => $log->tx_packets,
            'tx_packets_fmt' => ByteFormatter::formatPackets($log->tx_packets),
            'recorded_at' => $log->recorded_at->format('M d, Y H:i:s'),
        ];
    }

    protected function reportFilename(Device $device, string $extension): string
    {
        $slug = preg_replace('/[^a-z0-9_-]+/i', '-', $device->name) ?: 'device';
        $slug = trim($slug, '-');

        return sprintf('%s-report-%s.%s', strtolower($slug), now()->format('Y-m-d'), $extension);
    }

    /**
     * @return array{
     *     isAdmin: bool,
     *     customerId: ?int,
     *     selectedCustomer: ?User,
     *     customers: \Illuminate\Support\Collection,
     *     from: Carbon,
     *     to: Carbon
     * }
     */
    protected function resolveReportFilters(Request $request): array
    {
        $user = $request->user();
        $isAdmin = (bool) $user->is_admin;
        $customerId = null;
        $selectedCustomer = null;
        $customers = collect();

        if ($isAdmin) {
            $customerId = $request->integer('user_id') ?: null;

            if ($customerId) {
                $selectedCustomer = User::query()
                    ->customers()
                    ->find($customerId);

                if (! $selectedCustomer) {
                    $customerId = null;
                }
            }

            $customers = User::query()
                ->customers()
                ->orderBy('name')
                ->get();
        }

        $from = $request->date('from')?->startOfDay() ?? now()->subDays(7)->startOfDay();
        $to = $request->date('to')?->endOfDay() ?? now()->endOfDay();

        if ($from->greaterThan($to)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }

        return compact('isAdmin', 'customerId', 'selectedCustomer', 'customers', 'from', 'to');
    }
}
