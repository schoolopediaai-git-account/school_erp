<?php

namespace App\Http\Controllers\Accounts;

use App\Http\Controllers\Controller;
use App\Models\Accounts\Donation;
use App\Models\School;
use App\Support\Printing\Letterhead;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

/**
 * The printed donation receipt (M10-27), with the 80G statement when the
 * donation was given one. Read from the stored rows only, so a reprint is
 * the original; a cancelled donation prints with that said across it.
 */
class DonationReceiptController extends Controller
{
    public function show(Donation $donation): Response
    {
        abort_unless(auth()->user()?->can('accounts.donations'), 403);

        $donation->load(['voucher.lines.ledger', 'creator:id,name']);
        $school = School::query()->find($donation->school_id);

        return Pdf::loadView('pdf.accounts.donation-receipt', [
            'donation' => $donation,
            'voucher' => $donation->voucher,
            'school' => $school,
            'letterhead' => Letterhead::lines($school),
        ])->setPaper('a4')->stream('donation-'.str_replace('/', '-', $donation->receipt_no).'.pdf');
    }
}
