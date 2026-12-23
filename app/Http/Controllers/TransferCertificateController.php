<?php

namespace App\Http\Controllers;

use App\Exceptions\DomainRefusal;
use App\Models\TransferCertificate;
use App\Services\TransferCertificateService;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * A transfer certificate as PDF (M14-02). An issued TC hands over the file
 * made when it was issued, byte for byte, and the print is counted; a draft
 * is a preview marked as one. The route's `can:students.tc` guards it, the
 * school scope on the binding makes another school's TC a 404.
 */
class TransferCertificateController extends Controller
{
    public function show(TransferCertificate $tc, TransferCertificateService $tcs): Response
    {
        // A teacher given the page: only their own class-sections' TCs.
        abort_unless($tcs->allows(auth()->user(), $tc), 403);

        try {
            $bytes = $tcs->printFor($tc, auth()->user());
        } catch (DomainRefusal $refusal) {
            abort(409, $refusal->getMessage());
        }

        $name = $tc->isDraft()
            ? 'tc-draft-'.Str::slug((string) $tc->student?->fullName())
            : 'tc-'.$tc->number.'-'.Str::slug((string) $tc->student?->fullName());

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$name.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
