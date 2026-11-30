<?php

namespace App\Http\Controllers;

use App\Services\TableExportService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Generic PDF / Excel export for any table list.
 *
 * The browser sends exactly the rows the user is looking at (already scoped,
 * filtered and sorted on the page), so no extra data is exposed by exporting.
 */
class ExportController extends Controller
{
    public function table(Request $request, TableExportService $exporter): Response
    {
        $validated = $request->validate([
            'format' => 'required|in:pdf,xlsx',
            'title' => 'nullable|string|max:150',
            'headers' => 'required|array|min:1|max:80',
            'headers.*' => 'nullable|string|max:200',
            'rows' => 'present|array|max:50000',
            'rows.*' => 'array|max:80',
            'meta' => 'nullable|array|max:10',
            'meta.*' => 'nullable|string|max:500',
        ]);

        $headers = array_map(fn ($h) => (string) $h, $validated['headers']);
        $width = count($headers);

        $rows = array_map(function ($row) use ($width) {
            $row = array_slice(array_values($row), 0, $width);
            $row = array_map(fn ($cell) => is_scalar($cell) ? mb_substr((string) $cell, 0, 5000) : '', $row);

            return array_pad($row, $width, '');
        }, $validated['rows']);

        $meta = collect($validated['meta'] ?? [])
            ->filter(fn ($value, $key) => is_string($key) && filled($value))
            ->mapWithKeys(fn ($value, $key) => [mb_substr($key, 0, 40) => $value])
            ->all();

        return $exporter->download(
            $validated['format'],
            $validated['title'] ?: 'Export',
            $headers,
            $rows,
            $meta,
        );
    }
}
