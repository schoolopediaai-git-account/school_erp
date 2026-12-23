<?php

namespace App\Services;

use App\Models\FeeReceipt;
use App\Support\Fees\Money;
use App\Support\Imports\Sheet;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Fee transactions as an Excel file: one row a payment, with its transaction
 * number, bank and account (owner, 2026-12-02). Every line, filter and figure
 * is FeeCollectionReportService's, so this and Fee collection always agree.
 */
class FeeTransactionReportService
{
    private const CHUNK = 500;

    public function __construct(private readonly FeeCollectionReportService $reports) {}

    /** @param  array<string, mixed>  $filters */
    public function download(array $filters, string $fileName): StreamedResponse
    {
        return response()->streamDownload(
            fn () => Sheet::writeBook('php://output', [[
                'name' => __('Fee transactions'),
                'headings' => $this->headings(),
                'rows' => $this->rows($filters),
                'widths' => [3 => 26, 8 => 24, 10 => 26, 16 => 36],
            ]], letterhead: true),
            $fileName,
            ['Content-Type' => Sheet::MIME],
        );
    }

    /** @return list<string> */
    public function headings(): array
    {
        return [
            __('Date'), __('Receipt no'), __('Student'), __('Adm. no'), __('Board'), __('Class'), __('Mode'),
            __('Transaction no'), __('Bank'), __('Into account'),
            __('Fees'), __('Late fee'), __('Advance'), __('Amount'), __('Relief (not cash)'),
            __('Fee head'), __('Type'), __('Collected / given by'), __('Status'), __('Entered on'),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, list<string|float|null>>
     */
    public function rows(array $filters): \Generator
    {
        foreach ($this->reports->lines($filters)->lazy(self::CHUNK)->chunk(self::CHUNK) as $chunk) {
            foreach ($this->reports->linesFor($chunk, $filters) as $line) {
                yield [
                    $line['date']->format('d/m/Y'), $line['receipt_no'], $line['student'], $line['admission_no'], $line['board'], $line['class'], $line['mode'],
                    $line['txn_no'], $line['bank'], $line['account'],
                    $line['fees'], $line['fine'], $line['advance'], $line['total'], $line['relief_amount'],
                    $line['head'], $line['type_label'], $line['by'],
                    match ($line['status']) {
                        FeeReceipt::CANCELLED => __('Cancelled'),
                        FeeReceipt::ISSUED => __('Issued'),
                        default => '',
                    },
                    $line['at']?->format('d/m/Y h:i A'),
                ];
            }
        }

        $totals = $this->reports->listTotals($filters);
        $relief = $totals['kinds'] === [] ? null : $this->reports->reliefSummary($filters);

        yield [];

        // Cancelled receipts are listed on request, never counted.
        yield [
            __('Total'), null, null, null, null, null, null, null, null, null,
            $totals['receipts'] ? $totals['fees'] : null,
            $totals['receipts'] ? $totals['fine'] : null,
            $totals['receipts'] ? Money::paise($totals['total'] - $totals['fees'] - $totals['fine']) : null,
            $totals['receipts'] ? $totals['total'] : null,
            $relief['total'] ?? null,
            null, null, null, null, null,
        ];
    }
}
