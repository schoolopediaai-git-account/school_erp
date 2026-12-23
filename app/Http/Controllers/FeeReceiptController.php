<?php

namespace App\Http\Controllers;

use App\Models\FeeDemand;
use App\Models\FeeReceipt;
use App\Models\FeeReceiptLine;
use App\Models\School;
use App\Services\FeeCalculationService;
use App\Services\FeeCounterConcessionService;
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

        return $this->pdf($receipt);
    }

    /**
     * One instalment on one page (owner, 2026-11-17): what it is for, what
     * was charged, given off and paid on it, every payment with its receipt,
     * and what is still owed today. Cancelled receipts are left out.
     */
    public function instalment(FeeDemand $demand): Response
    {
        abort_unless(auth()->user()?->can('fees.collect'), 403);

        $demand->loadMissing(['student.father', 'student.mother', 'head']);
        abort_if($demand->student === null, 404);

        $line = collect(app(FeeCalculationService::class)->sheet($demand->student, null, $demand->academic_session_id)['lines'])
            ->first(fn (array $l) => (int) $l['demand']->id === (int) $demand->id);
        abort_if($line === null, 404);

        $payments = FeeReceiptLine::query()
            ->where('fee_demand_id', $demand->id)
            ->whereHas('receipt', fn ($q) => $q->issued())
            ->with('receipt.mode')
            ->get()
            ->sortBy(fn (FeeReceiptLine $l) => [$l->receipt->receipt_date->format('Y-m-d'), $l->fee_receipt_id])
            ->values();

        $school = $demand->school_id ? School::query()->find($demand->school_id) : null;
        $heading = Letterhead::forStudent($school, (int) $demand->student_id);

        return Pdf::loadView('pdf.fee-instalment', [
            'demand' => $demand,
            'line' => $line,
            'payments' => $payments,
            'school' => $school,
            'letterhead' => $heading['lines'],
            'letterheadName' => $heading['name'],
            'letterheadLogo' => $heading['logo'],
            'letterheadImage' => $heading['image'],
        ])->setPaper('a4')->stream('instalment-'.$demand->id.'.pdf');
    }

    /**
     * The PDF itself, with no question asked about who wants it - the caller
     * has decided that. The counter above, and the parent app's own child's
     * receipt (Api\V1\StudentFeeController).
     */
    public function pdf(FeeReceipt $receipt): Response
    {
        $receipt->load(['lines', 'student.father', 'student.mother', 'mode', 'bank', 'depositAccount']);
        // The company the receipt's money went into (multi-company plan §5.2).
        $heading = Letterhead::forFeeReceipt($receipt->school, (int) $receipt->id, $receipt->student_id !== null ? (int) $receipt->student_id : null);

        return Pdf::loadView('pdf.fee-receipt', [
            'receipt' => $receipt,
            'school' => $receipt->school,
            'letterhead' => $heading['lines'],
            'letterheadName' => $heading['name'],
            'letterheadLogo' => $heading['logo'],
            'letterheadImage' => $heading['image'],
            // The concession on the fees it paid, as it stood when it was issued.
            'concession' => app(FeeCounterConcessionService::class)->onReceipt($receipt),
        ])->setPaper('a4')->stream('receipt-'.str_replace('/', '-', $receipt->receipt_no).'.pdf');
    }
}
