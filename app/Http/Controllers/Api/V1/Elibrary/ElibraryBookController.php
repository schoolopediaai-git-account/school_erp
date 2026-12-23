<?php

namespace App\Http\Controllers\Api\V1\Elibrary;

use App\Http\Controllers\Api\V1\Elibrary\Concerns\ReadsElibrary;
use App\Http\Controllers\Api\V1\Elibrary\Support\ElibraryBookShelf;
use App\Http\Controllers\Controller;
use App\Http\Resources\Elibrary\ElibraryBookResource;
use App\Models\SmartClass\DocumentOpen;
use App\Services\SmartClass\ElibraryOpens;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * A flip book on the app (docs/design/elibrary-flipbook-plan.md 4, 8, 14.4),
 * by Bearer token, with the same checks as the PDF file route
 * (ReadsElibrary, then ElibraryCatalogue::openableDocument): a book the
 * person may not open - or a PDF, or a book not ready yet - is 404.
 *
 * The manifest logs the open, once per person per book in 30 minutes
 * (ElibraryOpens, via=app); the pages do not, so turning pages writes
 * nothing.
 */
class ElibraryBookController extends Controller
{
    use ReadsElibrary;

    public function __construct(
        private readonly ElibraryBookShelf $shelf,
        private readonly ElibraryOpens $opens,
    ) {}

    /** GET /elibrary/documents/{document}/book - the manifest: received pages and checked contents. */
    public function book(Request $request, int $document): ElibraryBookResource
    {
        $user = $this->reader($request);
        $book = $this->shelf->readyBook($user, $document);

        $pages = $this->shelf->pages($book);
        $contents = $this->shelf->contents($book, $pages->pluck('page_no')->map(fn ($n) => (int) $n)->values()->all());

        $this->opens->record($book, $user, DocumentOpen::APP);

        return new ElibraryBookResource($book, $pages, $contents);
    }

    /** GET /elibrary/documents/{document}/pages/{page} - one page, image/webp. */
    public function page(Request $request, int $document, int $page): BinaryFileResponse
    {
        $user = $this->reader($request);
        $book = $this->shelf->readyBook($user, $document);

        $response = new BinaryFileResponse($this->shelf->pagePath($book, $page), 200, ['Content-Type' => 'image/webp'], false);
        $response->headers->set('Cache-Control', 'private, max-age=86400');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
