<?php

namespace App\Services;

use App\Models\FeeReceiptModeChange;
use App\Support\Imports\Sheet;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reports -> Receipt mode changes (owner, 2026-11-20): every "Change mode"
 * made on a receipt in Collect fees, between two dates, newest first.
 *
 * Read-only. The rows on screen and the Excel file both come from here, so
 * they never disagree.
 */
class ReceiptModeChangeReportService
{
    private const CHUNK = 500;

    /**
     * The changes made between two days (Y-m-d, both included), narrowed by
     * a receipt number, a student's name or admission number.
     *
     * @param  array{from: string, to: string, search: string}  $f
     * @return Builder<FeeReceiptModeChange>
     */
    public function query(array $f): Builder
    {
        $search = trim($f['search']);

        return FeeReceiptModeChange::query()
            ->with(['receipt.student', 'fromMode', 'toMode', 'fromAccount', 'toAccount', 'changedBy'])
            ->whereBetween('created_at', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->when($search !== '', fn (Builder $q) => $q->whereHas('receipt', fn (Builder $r) => $r
                ->where('receipt_no', 'like', "%{$search}%")
                ->orWhereHas('student', fn (Builder $s) => $s
                    ->where('admission_no', 'like', "%{$search}%")
                    ->orWhereRaw("CONCAT_WS(' ', first_name, middle_name, last_name) LIKE ?", ["%{$search}%"]))))
            ->latest('id');
    }

    /** @return list<string> */
    public function headings(): array
    {
        return [
            __('Receipt'), __('Receipt date'), __('Student'), __('Adm. no'), __('Amount'),
            __('Was'), __('Was: bank account'), __('Was: ref.'),
            __('Became'), __('Became: bank account'), __('Became: ref.'),
            __('Reason'), __('Changed by'), __('Changed on'),
        ];
    }

    /**
     * One line a change, in the order of headings(). The amount is a number,
     * so Excel can add it up.
     *
     * @return list<string|int|float|null>
     */
    public function line(FeeReceiptModeChange $change): array
    {
        $receipt = $change->receipt;
        $student = $receipt?->student;

        return [
            $receipt?->receipt_no,
            $receipt?->receipt_date->format('d/m/Y'),
            $student?->fullName(),
            $student?->admission_no,
            $receipt !== null ? round((float) $receipt->total_amount, 2) : null,
            $change->fromMode?->name,
            $change->fromAccount?->name,
            $change->from_instrument_no,
            $change->toMode?->name,
            $change->toAccount?->name,
            $change->to_instrument_no,
            $change->reason,
            $change->changedBy?->name,
            $change->created_at->format('d/m/Y h:i A'),
        ];
    }

    /**
     * @param  array{from: string, to: string, search: string}  $f
     * @return \Generator<int, list<string|int|float|null>>
     */
    public function lines(array $f): \Generator
    {
        foreach ($this->query($f)->lazy(self::CHUNK) as $change) {
            yield $this->line($change);
        }
    }

    /** @param  array{from: string, to: string, search: string}  $f */
    public function download(array $f, string $fileName): StreamedResponse
    {
        return response()->streamDownload(fn () => $this->writeWorkbook('php://output', $f), $fileName, ['Content-Type' => Sheet::MIME]);
    }

    /** @param  array{from: string, to: string, search: string}  $f */
    public function writeWorkbook(string $target, array $f): void
    {
        Sheet::writeBook($target, [
            ['name' => __('Mode changes'), 'headings' => $this->headings(), 'rows' => $this->lines($f), 'widths' => [3 => 26, 12 => 40]],
        ], letterhead: true);
    }
}
