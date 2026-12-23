<?php

namespace App\Http\Controllers\Accounts;

use App\Http\Controllers\Controller;
use App\Models\Accounts\Voucher;
use App\Models\School;
use App\Support\Printing\Letterhead;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

/**
 * The printed voucher (M10-26).
 *
 * Rendered on the server (ADR-005) from the stored lines - a voucher never
 * changes, so a reprint reads exactly as the first print did. A cancelled or
 * pending voucher prints with that said across it, so a paper copy cannot
 * pass for a posted one.
 */
class VoucherPrintController extends Controller
{
    public function show(Voucher $voucher): Response
    {
        abort_unless(auth()->user()?->can('accounts.view'), 403);

        $voucher->load(['lines.ledger', 'creator:id,name', 'approver:id,name', 'party', 'reverses', 'reversal']);
        $school = School::query()->find($voucher->school_id);

        return Pdf::loadView('pdf.accounts.voucher', [
            'voucher' => $voucher,
            'school' => $school,
            'letterhead' => Letterhead::lines($school),
        ])->setPaper('a4')->stream('voucher-'.str_replace('/', '-', $voucher->number).'.pdf');
    }
}
