<?php

namespace App\Http\Controllers;

use App\Models\FeeReceipt;
use App\Support\Printing\Letterhead;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

/**
 * The printed receipt (M08-10).
 *
 * Rendered on the server (ADR-005) from what was stored when the money was
 * taken - never recomputed. A reprint in March of a receipt issued in April
 * must show April's figures, whatever the price list says by then, and that is
 * only true because the lines carry their own frozen head names and amounts.
 *
 * Two copies on one page: the school's and the parent's. Every counter in the
 * country wants both, and a school that has to print twice will print once.
 */
class FeeReceiptController extends Controller
{
    public function show(FeeReceipt $receipt): Response
    {
        abort_unless(auth()->user()?->can('fees.collect'), 403);

        $receipt->load(['lines', 'student', 'mode', 'collectedBy']);

        return Pdf::loadView('pdf.fee-receipt', [
            'receipt' => $receipt,
            'school' => $receipt->school,
            'letterhead' => Letterhead::lines($receipt->school),
        ])->setPaper('a4')->stream('receipt-'.str_replace('/', '-', $receipt->receipt_no).'.pdf');
    }
}
