<?php

namespace App\Services\Accounts;

use App\Models\School;
use App\Support\Imports\Sheet;
use App\Support\Printing\Letterhead;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * An account report as Excel or PDF (M10-07), rendered on the server
 * (ADR-005) from AccountReportService::table() - the same rows the screen
 * draws, so the file and the screen can never disagree.
 *
 * Excel: amounts go in as numbers so the office can total a column; the
 * report's title and period close the sheet. PDF: A4, landscape for the
 * twelve-month comparison and the books, with the school's letterhead.
 */
class AccountReportExport
{
    /**
     * A balance column (Tally's "12,500.00 Dr") goes in as a signed number,
     * debit positive, so the sheet can still add it up; a note under the
     * table says so. A row inside a group is indented by its depth.
     *
     * @param  array<string, mixed>  $table  AccountReportService::table()
     * @param  ?string  $sheetName  for a report not in AccountReportService::REPORTS (the Day Book)
     */
    public function excel(string $report, array $table, string $fileName, ?string $sheetName = null): StreamedResponse
    {
        $numeric = array_map(fn (array $c) => (bool) ($c['money'] ?? false) || (bool) ($c['balance'] ?? false), $table['columns']);
        $hasBalance = in_array(true, array_map(fn (array $c) => (bool) ($c['balance'] ?? false), $table['columns']), true);

        $rows = (function () use ($table, $numeric, $hasBalance) {
            foreach ($table['rows'] as $row) {
                $cells = $row['cells'];
                if (($row['depth'] ?? 0) > 0 && is_string($cells[0] ?? null)) {
                    $cells[0] = str_repeat('    ', (int) $row['depth']).$cells[0];
                }

                yield array_map(
                    fn (?string $cell, int $i) => ($numeric[$i] ?? false) && $cell !== null && is_numeric($cell) ? round((float) $cell, 2) : $cell,
                    $cells,
                    array_keys($cells),
                );
            }

            yield [];
            yield [$table['title']];
            yield [$table['period']];
            if ($hasBalance) {
                yield [__('Opening, closing and balance columns: debit positive, credit negative.')];
            }
        })();

        return Sheet::download($fileName, mb_substr($sheetName ?? __(AccountReportService::REPORTS[$report]), 0, 31), array_column($table['columns'], 'label'), $rows, letterhead: true);
    }

    /** Reports that need the page on its side: the books and the month columns. */
    public const LANDSCAPE = ['monthly', 'columnar', 'cashflow', 'payables', 'receivables'];

    /**
     * @param  array<string, mixed>  $table
     * @param  ?bool  $landscape  null: by the report (the consolidated reports pass it by their column count)
     */
    public function pdf(string $report, array $table, ?School $school, string $fileName, ?bool $landscape = null): \Symfony\Component\HttpFoundation\Response
    {
        $landscape ??= in_array($report, self::LANDSCAPE, true) || in_array($report, AccountReportService::LINE_REPORTS, true);

        return Pdf::loadView('pdf.accounts.report', [
            'table' => $table,
            'school' => $school,
            'letterhead' => Letterhead::lines($school),
            'pageWidth' => $landscape ? 277 : 190,
            'small' => in_array($report, ['monthly', 'columnar', 'cashflow'], true),
        ])->setPaper('a4', $landscape ? 'landscape' : 'portrait')->printView($fileName);
    }

    /**
     * The table with every row inside a group left out - Tally's condensed
     * view, top groups and totals only. A report that does not fold is
     * returned as it is.
     *
     * @param  array<string, mixed>  $table
     * @return array<string, mixed>
     */
    public static function folded(array $table): array
    {
        $top = fn (array $rows) => array_values(array_filter($rows, fn (array $r) => ($r['depth'] ?? 0) === 0));

        $table['rows'] = $top($table['rows']);

        foreach ($table['tform'] ?? [] as $p => $part) {
            foreach (['left', 'right'] as $side) {
                $table['tform'][$p][$side]['rows'] = $top($part[$side]['rows']);
            }
        }

        return $table;
    }

    /** "trial-balance-2026-04-01-to-2026-09-30" */
    public static function baseName(string $report, string $from, string $to): string
    {
        $slug = str((string) AccountReportService::REPORTS[$report])->replace('&', 'and')->slug()->toString();

        return in_array($report, AccountReportService::AS_OF, true) ? $slug.'-as-of-'.$to : $slug.'-'.$from.'-to-'.$to;
    }
}
