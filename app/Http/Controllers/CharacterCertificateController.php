<?php

namespace App\Http\Controllers;

use App\Exceptions\DomainRefusal;
use App\Models\CharacterCertificate;
use App\Services\CharacterCertificateService;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * A character certificate as PDF (M14-04). Each print is counted. The route's
 * `can:students.character` guards it, the school scope on the binding makes
 * another school's certificate a 404, and the service's visibleTo keeps a
 * teacher to their own class-sections and a parent out.
 */
class CharacterCertificateController extends Controller
{
    public function show(CharacterCertificate $certificate, CharacterCertificateService $certificates): Response
    {
        abort_unless($certificates->allows(auth()->user(), $certificate), 403);

        try {
            $bytes = $certificates->printFor($certificate, auth()->user());
        } catch (DomainRefusal $refusal) {
            abort(409, $refusal->getMessage());
        }

        return $this->pdf($bytes, 'character-certificate-'.$certificate->number.'-'.Str::slug((string) $certificate->student?->fullName()));
    }

    private function pdf(string $bytes, string $name): Response
    {
        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$name.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
