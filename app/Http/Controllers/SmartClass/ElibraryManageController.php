<?php

namespace App\Http\Controllers\SmartClass;

use App\Http\Controllers\Controller;
use App\Models\SmartClass\Document;
use App\Services\SmartClass\ElibraryFiles;
use App\Services\SmartClass\ElibraryManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Manage E-library's own look at a PDF and its cover - for whoever may
 * manage that PDF (ElibraryScope::canManageDocument), whether or not it is
 * switched on or ticked for them, so they can check what they uploaded. Not
 * counted in the open log: that is for readers. Streamed inline from the
 * private disk.
 */
class ElibraryManageController extends Controller
{
    public function file(Request $request, int $document, ElibraryManager $manager, ElibraryFiles $files): BinaryFileResponse
    {
        $doc = Document::query()->findOrFail($document);
        $manager->assertManagesDocument($request->user(), $doc);
        // A book made from a zip has no PDF; its pages come through ElibraryBookController::page().
        abort_if($doc->isBook(), 404);

        $path = $files->absolutePath($doc);
        abort_unless(is_file($path), 404, __('This PDF’s file is missing. Use Replace file to upload it again.'));

        return response()->file($path, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.addcslashes($doc->original_name, '"\\').'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function cover(Request $request, int $document, ElibraryManager $manager, ElibraryFiles $files): BinaryFileResponse
    {
        $doc = Document::query()->findOrFail($document);
        $manager->assertManagesDocument($request->user(), $doc);

        $path = $files->coverPath($doc);
        abort_if($path === null, 404);

        return response()->file($path, [
            'Content-Type' => 'image/webp',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
