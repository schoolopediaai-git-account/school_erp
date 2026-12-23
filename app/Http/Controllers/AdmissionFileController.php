<?php

namespace App\Http\Controllers;

use App\Models\AdmissionApplication;
use App\Models\AdmissionDocument;
use App\Models\AdmissionScanPage;
use App\Services\AdmissionPdfService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Staff reading an application's files: its documents and scanned pages,
 * through short-lived signed links (the routes carry `signed` and
 * `can:admissions.applications`), and its acknowledgement. The school scope
 * on the binding makes another school's file a 404.
 */
class AdmissionFileController extends Controller
{
    /** A link that works for a few minutes - what the review screen hands out. */
    public static function documentUrl(AdmissionDocument $document): string
    {
        return URL::temporarySignedRoute('admissions.files.document', now()->addMinutes(30), ['document' => $document->id]);
    }

    public static function scanUrl(AdmissionScanPage $page): string
    {
        return URL::temporarySignedRoute('admissions.files.scan', now()->addMinutes(30), ['page' => $page->id]);
    }

    public function document(AdmissionDocument $document): Response
    {
        return $this->stream($document->disk, $document->path, $document->original_name, $document->mime);
    }

    public function scan(AdmissionScanPage $page): Response
    {
        return $this->stream($page->disk, $page->path, $page->original_name, $page->mime);
    }

    public function acknowledgement(AdmissionApplication $application, AdmissionPdfService $pdfs): Response
    {
        abort_if($application->isDraft(), 404);

        return response($pdfs->acknowledgement($application), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="acknowledgement-'.$application->application_no.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function stream(string $disk, string $path, string $name, string $mime): Response
    {
        $storage = Storage::disk($disk);
        abort_unless($storage->exists($path), 404);

        return $storage->response($path, $name, ['Content-Type' => $mime, 'Cache-Control' => 'private, no-store']);
    }
}
