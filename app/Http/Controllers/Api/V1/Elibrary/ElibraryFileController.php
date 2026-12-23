<?php

namespace App\Http\Controllers\Api\V1\Elibrary;

use App\Http\Controllers\Api\V1\Elibrary\Concerns\ReadsElibrary;
use App\Http\Controllers\Controller;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\DocumentOpen;
use App\Services\SmartClass\ElibraryCatalogue;
use App\Services\SmartClass\ElibraryFiles;
use App\Services\SmartClass\ElibraryOpens;
use App\Services\SmartClass\SubjectIcons;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * An E-library PDF and its cover for the app (docs/design/smart-class-
 * elibrary-plan.md 7, 10B), by Bearer token - the same checks as the web
 * file route (ElibraryScope): a PDF the person may not open is 404, the same
 * as one that never existed. Opening the PDF is logged with via=app
 * (ElibraryOpens; once per person per PDF in 30 minutes).
 */
class ElibraryFileController extends Controller
{
    use ReadsElibrary;

    public function __construct(
        private readonly ElibraryCatalogue $catalogue,
        private readonly ElibraryFiles $files,
        private readonly ElibraryOpens $opens,
    ) {}

    /** GET /elibrary/documents/{document}/file - application/pdf, inline. */
    public function file(Request $request, int $document): BinaryFileResponse
    {
        $user = $this->reader($request);
        $found = $this->catalogue->openableDocument($user, $document);

        // A flip book has no PDF: its pages come from /book and /pages/{n}.
        if ($found->isBook()) {
            throw (new ModelNotFoundException)->setModel(Document::class, [$document]);
        }

        $path = $this->files->absolutePath($found);

        if (! is_file($path)) {
            throw (new ModelNotFoundException)->setModel(Document::class, [$document]);
        }

        $this->opens->record($found, $user, DocumentOpen::APP);

        $response = new BinaryFileResponse($path, 200, ['Content-Type' => 'application/pdf'], false);
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_INLINE,
            (Str::slug($found->title) ?: 'document').'.pdf',
            'document.pdf',
        );
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /** GET /elibrary/documents/{document}/cover - the image, or 404 when it has none. */
    public function cover(Request $request, int $document): BinaryFileResponse
    {
        $user = $this->reader($request);
        $found = $this->catalogue->openableDocument($user, $document);
        $path = $this->files->coverPath($found);

        if ($path === null || ! is_file($path)) {
            throw (new ModelNotFoundException)->setModel(Document::class, [$document]);
        }

        $response = new BinaryFileResponse($path, 200, [], false);
        $response->headers->set('Cache-Control', 'private, max-age=3600');

        return $response;
    }

    /**
     * GET /elibrary/subjects/{subject}/icon - always a picture for a subject
     * the reader may open (E14.1): the school's logo (WebP), or the flat
     * book drawn in the subject's colour (PNG, 256 x 256, see-through). The
     * subject's icon_url carries ?v=<changed at>, so a new logo or colour
     * is a new address; within one address the app may keep the picture
     * for a day, and an If-None-Match with the ETag answers 304.
     */
    public function subjectIcon(Request $request, int $subject, SubjectIcons $icons): BinaryFileResponse
    {
        $this->reader($request);
        $image = $icons->imageFor($this->catalogue->subject($subject));

        $response = new BinaryFileResponse($image['path'], 200, ['Content-Type' => $image['type']], false, null, true);
        $response->headers->set('Cache-Control', 'private, max-age=86400');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->isNotModified($request);

        return $response;
    }
}
