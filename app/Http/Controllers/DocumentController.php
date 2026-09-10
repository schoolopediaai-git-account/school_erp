<?php

namespace App\Http\Controllers;

use App\Models\StaffDocument;
use App\Models\StudentDocument;
use App\Support\Context\SchoolContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The only way a stored document reaches a browser.
 *
 * Documents live on a private disk, so there is no URL to guess. This route
 * checks the session and the school scope on every request, then streams the
 * bytes. Nothing is ever copied into public/ (8.7).
 */
class DocumentController extends Controller
{
    public function show(Request $request, StudentDocument $document): StreamedResponse
    {
        // The global school scope already filters the binding, so a document
        // from another school resolves to a 404 rather than a leak.
        abort_unless($request->user() !== null, 403);

        $disk = Storage::disk($document->disk);

        abort_unless($disk->exists($document->path), 404);

        return $disk->response(
            $document->path,
            $document->original_name,
            ['Content-Type' => $document->mime, 'Cache-Control' => 'private, no-store'],
        );
    }

    public function staffDocument(Request $request, StaffDocument $document): StreamedResponse
    {
        abort_unless($request->user() !== null, 403);

        $disk = Storage::disk($document->disk);

        abort_unless($disk->exists($document->path), 404);

        return $disk->response(
            $document->path,
            $document->original_name,
            ['Content-Type' => $document->mime, 'Cache-Control' => 'private, no-store'],
        );
    }

    /**
     * The school logo. It lives on the private disk and is streamed by the app
     * like everything else, but it is readable without signing in: it is public
     * branding, and the sign-in screen is a guest page.
     */
    public function logo(SchoolContext $context): StreamedResponse
    {
        $school = $context->school();

        abort_unless($school?->logo_path !== null, 404);

        $disk = Storage::disk($school->logo_disk);

        abort_unless($disk->exists($school->logo_path), 404);

        return $disk->response($school->logo_path, 'logo', [
            'Content-Type' => 'image/webp',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
