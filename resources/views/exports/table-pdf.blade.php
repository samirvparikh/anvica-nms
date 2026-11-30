<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>{{ $title }}</title>
    <style>
        @page { margin: 22px 22px 34px 22px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #0f172a; }
        .header { border-bottom: 2px solid #4d7c2a; padding-bottom: 6px; margin-bottom: 10px; }
        .brand { color: #4d7c2a; font-weight: bold; font-size: 10px; letter-spacing: 1px; text-transform: uppercase; }
        h1 { font-size: 15px; margin: 2px 0 4px; }
        .meta { color: #64748b; font-size: 8.5px; }
        .meta span { margin-right: 14px; }
        table { width: 100%; border-collapse: collapse; }
        thead th { background: #4d7c2a; color: #fff; text-align: left; padding: 5px 4px; font-size: 8.5px; }
        tbody td { padding: 4px; border-bottom: 1px solid #e2e8f0; vertical-align: top; word-wrap: break-word; }
        tbody tr:nth-child(even) td { background: #f8fafc; }
        .empty { text-align: center; color: #64748b; padding: 18px; }
        .note { margin-top: 8px; color: #b45309; font-size: 8.5px; }
        .footer { position: fixed; bottom: -22px; left: 0; right: 0; font-size: 8px; color: #94a3b8; text-align: right; }
    </style>
</head>
<body>
    <div class="header">
        <div class="brand">{{ config('app.name', 'Anvica NMS') }}</div>
        <h1>{{ $title }}</h1>
        <div class="meta">
            @foreach($meta as $label => $value)
                <span><strong>{{ $label }}:</strong> {{ $value }}</span>
            @endforeach
            <span><strong>Generated:</strong> {{ $generatedAt }}@if($generatedBy) by {{ $generatedBy }}@endif</span>
            <span><strong>Rows:</strong> {{ $rows->count() }}</span>
        </div>
    </div>

    <table>
        <thead>
            <tr>
                @foreach($headers as $header)
                    <th>{{ $header }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $row)
                <tr>
                    @foreach($headers as $i => $header)
                        <td>{{ $row[$i] ?? '' }}</td>
                    @endforeach
                </tr>
            @empty
                <tr><td class="empty" colspan="{{ max(1, count($headers)) }}">No records found.</td></tr>
            @endforelse
        </tbody>
    </table>

    @if($truncated)
        <p class="note">PDF limited to the first {{ \App\Services\TableExportService::PDF_MAX_ROWS }} rows. Use Excel export for the full dataset.</p>
    @endif

    <div class="footer">{{ config('app.name', 'Anvica NMS') }} · {{ $title }}</div>
</body>
</html>
