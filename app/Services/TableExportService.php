<?php

namespace App\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Turns any tabular data (headers + rows) into a PDF or Excel (.xlsx) download.
 * Used by every list page's "Export" button and by server-side full exports.
 */
class TableExportService
{
    public const FORMAT_PDF = 'pdf';

    public const FORMAT_XLSX = 'xlsx';

    /** PDF rendering gets slow and unreadable beyond this; Excel has no such cap. */
    public const PDF_MAX_ROWS = 5000;

    /**
     * @param  list<string>  $headers
     * @param  iterable<int, list<scalar|null>>  $rows
     * @param  array<string, string>  $meta  extra lines printed under the title (e.g. filters)
     */
    public function download(string $format, string $title, array $headers, iterable $rows, array $meta = []): Response
    {
        return $format === self::FORMAT_PDF
            ? $this->pdf($title, $headers, $rows, $meta)
            : $this->xlsx($title, $headers, $rows, $meta);
    }

    /**
     * @param  list<string>  $headers
     * @param  iterable<int, list<scalar|null>>  $rows
     * @param  array<string, string>  $meta
     */
    public function pdf(string $title, array $headers, iterable $rows, array $meta = []): Response
    {
        $rows = collect($rows)->map(fn ($row) => array_values((array) $row));
        $truncated = $rows->count() > self::PDF_MAX_ROWS;
        $rows = $rows->take(self::PDF_MAX_ROWS);

        $pdf = Pdf::loadView('exports.table-pdf', [
            'title' => $title,
            'headers' => $headers,
            'rows' => $rows,
            'meta' => $meta,
            'truncated' => $truncated,
            'generatedBy' => auth()->user()?->name,
            'generatedAt' => now()->format('d M Y H:i'),
        ])->setPaper('a4', count($headers) > 5 ? 'landscape' : 'portrait');

        return $pdf->download($this->filename($title, self::FORMAT_PDF));
    }

    /**
     * @param  list<string>  $headers
     * @param  iterable<int, list<scalar|null>>  $rows
     * @param  array<string, string>  $meta
     */
    public function xlsx(string $title, array $headers, iterable $rows, array $meta = []): StreamedResponse
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(Str::limit(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', $title) ?: 'Export', 28, ''));

        $line = 1;
        $sheet->setCellValue('A'.$line, $title);
        $sheet->getStyle('A'.$line)->getFont()->setBold(true)->setSize(14);
        $line++;

        $metaLines = array_merge($meta, [
            'Generated' => now()->format('d M Y H:i').(auth()->user() ? ' by '.auth()->user()->name : ''),
        ]);
        foreach ($metaLines as $label => $value) {
            $sheet->setCellValue('A'.$line, $label.': '.$value);
            $sheet->getStyle('A'.$line)->getFont()->setItalic(true)->getColor()->setRGB('64748B');
            $line++;
        }
        $line++;

        $headerRow = $line;
        foreach (array_values($headers) as $i => $header) {
            $sheet->setCellValue(Coordinate::stringFromColumnIndex($i + 1).$headerRow, $header);
        }

        $lastColumn = Coordinate::stringFromColumnIndex(max(1, count($headers)));
        $headerRange = 'A'.$headerRow.':'.$lastColumn.$headerRow;
        $sheet->getStyle($headerRange)->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('4D7C2A');

        $line = $headerRow + 1;
        foreach ($rows as $row) {
            foreach (array_values((array) $row) as $i => $value) {
                $cell = Coordinate::stringFromColumnIndex($i + 1).$line;
                if (is_int($value) || is_float($value)) {
                    $sheet->setCellValue($cell, $value);
                } else {
                    // Store as text so values like "00123" or "=cmd" are never interpreted.
                    $sheet->setCellValueExplicit($cell, (string) ($value ?? ''), DataType::TYPE_STRING);
                }
            }
            $line++;
        }

        foreach (range(1, max(1, count($headers))) as $i) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setAutoSize(true);
        }
        $sheet->freezePane('A'.($headerRow + 1));
        if ($line > $headerRow + 1) {
            $sheet->setAutoFilter('A'.$headerRow.':'.$lastColumn.($line - 1));
        }

        $writer = new Xlsx($spreadsheet);

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $this->filename($title, self::FORMAT_XLSX), [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0, no-cache, no-store',
        ]);
    }

    public function filename(string $title, string $format): string
    {
        $slug = Str::slug(Str::limit($title, 60, '')) ?: 'export';

        return $slug.'-'.now()->format('Ymd-His').'.'.$format;
    }
}
