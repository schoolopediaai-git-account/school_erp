<?php

namespace App\Services;

use App\Support\Fees\Money;
use App\Support\Imports\HasSheetColumns;
use App\Support\Imports\Sheet;
use App\Support\Imports\SheetExport;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Fee setup → Who pays what, as an Excel workbook: one row per student, with
 * their fee groups, every head and its amount, and what is billed, paid and
 * due now this session.
 *
 * The rows are FeeOverviewService::rows() as the screen filtered and sorted
 * them, so the sheet is exactly the list on screen - every page of it.
 * Amounts go in as numbers, so the office can total a column in Excel.
 */
class FeeOverviewExportService implements SheetExport
{
    use HasSheetColumns;

    /** @param  iterable<array<string, mixed>>  $rows  FeeOverviewService rows, in the screen's order */
    public function download(iterable $rows, string $fileName): StreamedResponse
    {
        return Sheet::download($fileName, __('Who pays what'), $this->headings(), $this->rows($rows), letterhead: true);
    }

    /**
     * @param  iterable<array<string, mixed>>  $rows
     * @return \Generator<int, list<string|int|float|null>>
     */
    public function rows(iterable $rows): \Generator
    {
        foreach ($rows as $row) {
            yield array_map(fn (callable $cell) => $cell($row), array_values($this->columns()));
        }
    }

    /**
     * Heading => how to read it off a row. One list, so the header and the
     * cells can never drift apart.
     *
     * @return array<string, callable(array<string, mixed>): (string|int|float|null)>
     */
    protected function columns(): array
    {
        $amount = fn (mixed $value) => Money::paise((float) $value);

        return [
            __('Admission no') => fn (array $r) => $r['student']->admission_no,
            __('Student') => fn (array $r) => $r['student']->fullName(),
            __('Class') => fn (array $r) => $r['enrollment']?->schoolClass?->name,
            __('Section') => fn (array $r) => $r['enrollment']?->section?->name,
            __('Roll no') => fn (array $r) => $r['enrollment']?->roll_no,
            __('Fee groups') => fn (array $r) => collect($r['groups'] ?? [])->pluck('name')->implode(', ') ?: null,
            // "Tuition 30,000; Computer 2,400" - lakh grouping, no rupee sign.
            __('Heads') => fn (array $r) => collect($r['heads'] ?? [])
                ->map(fn (array $h) => $h['head'].' '.Money::group((float) $h['amount'], round((float) $h['amount'], 2) != floor((float) $h['amount'])))
                ->implode('; ') ?: null,
            __('Payable') => fn (array $r) => $amount($r['payable'] ?? 0),
            __('Paid') => fn (array $r) => $amount($r['paid'] ?? 0),
            __('Due now') => fn (array $r) => $amount($r['due'] ?? 0),
        ];
    }
}
