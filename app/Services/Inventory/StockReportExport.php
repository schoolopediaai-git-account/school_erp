<?php

namespace App\Services\Inventory;

use App\Models\School;
use App\Support\Imports\Sheet;
use App\Support\Printing\Letterhead;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A store report as Excel or PDF (M19-13), rendered on the server (ADR-005)
 * from StockReportService::report() - the same rows the screen draws, so the
 * file and the screen never disagree. Whoever may not see money gets a table
 * that has none already; nothing is taken out here.
 *
 * Excel: quantities and amounts go in as numbers so the office can total a
 * column; a group's name sits on a row of its own; the title and dates close
 * the sheet. PDF: A4, landscape when the table is wide, with the letterhead.
 */
class StockReportExport
{
    /** @param array<string, mixed> $table */
    public function excel(array $table, string $fileName): StreamedResponse
    {
        $types = array_column($table['columns'], 'type');

        $rows = (function () use ($table, $types) {
            foreach ($table['rows'] as $row) {
                yield array_map(fn (?string $cell, int $i) => self::cell($cell, $types[$i] ?? 'text'), $row['cells'], array_keys($row['cells']));
            }

            yield [];
            yield [$table['title']];
            yield [$table['period']];
        })();

        return Sheet::download($fileName, mb_substr((string) $table['title'], 0, 31), array_column($table['columns'], 'label'), $rows, letterhead: true);
    }

    /** @param array<string, mixed> $table */
    public function pdf(array $table, ?School $school, string $fileName): string
    {
        $pdf = Pdf::loadView('pdf.inventory.reports.report', [
            'table' => $table,
            'school' => $school,
            'letterhead' => Letterhead::lines($school),
            'letterheadImage' => Letterhead::for($school)['image'],
            'pageWidth' => count($table['columns']) > 6 ? 277 : 190,
        ])->setPaper('a4', count($table['columns']) > 6 ? 'landscape' : 'portrait');

        // The printable view's address: paper, orientation, then Print or PDF.
        return $pdf->printLater($fileName);
    }

    /** "bought-2026-10-01-to-2026-10-09" */
    public static function baseName(string $report, string $from, string $to): string
    {
        $slug = str(StockReportService::REPORTS[$report][0] ?? 'store-report')->replace('\'', '')->slug()->toString();

        return match (true) {
            in_array($report, StockReportService::TODAY_ONLY, true) => $slug.'-'.now()->toDateString(),
            in_array($report, StockReportService::AS_ON, true) => $slug.'-as-on-'.$to,
            default => $slug.'-'.$from.'-to-'.$to,
        };
    }

    /** A number where the column holds one, so Excel can add it up. */
    private static function cell(?string $cell, string $type): string|int|float|null
    {
        if ($cell === null || $cell === '') {
            return null;
        }

        return match ($type) {
            'qty' => is_numeric($cell) ? (float) $cell : $cell,
            'money' => is_numeric($cell) ? round((float) $cell, 2) : $cell,
            'num' => is_numeric($cell) ? (int) $cell : $cell,
            default => $cell,
        };
    }
}
