<?php

namespace App\Http\Controllers\SmartClass;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\Controller;
use App\Http\Requests\SmartClass\ElibraryBookRequest;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\DocumentPage;
use App\Models\User;
use App\Services\SmartClass\ElibraryBooks;
use App\Services\SmartClass\ElibraryFiles;
use App\Services\SmartClass\ElibraryManager;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The Manage page's book zip upload (docs/design/elibrary-flipbook-plan.md
 * 5.2, 14.3). The browser opens and checks the zip, then:
 *
 *  - start():  book.json and the details -> 201 {document_id, page_count, missing};
 *  - pages():  up to 10 pages -> {received, missing, status};
 *  - status(): {status, page_count, missing} - for Continue upload;
 *  - parts():  part 2 of a big book -> {first_page, missing};
 *  - page():   one page's WebP, for the Check contents thumbnails.
 *
 * Thin: the checks and the saving are ElibraryBooks'. A refusal is
 * 422 {message, errors}; `message` is the plain reason the page shows in its
 * centred modal. Who may is whoever may manage the book (ElibraryScope through
 * ElibraryManager): 403 otherwise; a removed book is 404.
 */
class ElibraryBookController extends Controller
{
    public function __construct(private readonly ElibraryBooks $books) {}

    public function start(ElibraryBookRequest $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            $cover = $request->file('cover');

            $book = $this->books->start(
                $this->user($request),
                [
                    'subject_id' => $request->integer('subject_id'),
                    'chapter_id' => $request->filled('chapter_id') ? $request->integer('chapter_id') : null,
                    'topic_id' => $request->filled('topic_id') ? $request->integer('topic_id') : null,
                ],
                [
                    'title' => $request->string('title')->toString(),
                    'author' => $request->string('author')->toString(),
                    'language' => $request->string('language')->toString(),
                    'for_staff' => $request->boolean('for_staff'),
                    'for_parents' => $request->boolean('for_parents'),
                    'for_students' => $request->boolean('for_students'),
                ],
                ElibraryBooks::decodeBookJson($request->string('book')->toString()),
                $request->integer('page_count'),
                $cover instanceof UploadedFile ? $cover : null,
            );

            return response()->json([
                'document_id' => $book->id,
                'page_count' => (int) $book->page_count,
                'missing' => $this->books->missingPages($book),
            ], 201);
        });
    }

    public function pages(ElibraryBookRequest $request, int $document): JsonResponse
    {
        $book = $this->book($document);

        return $this->answer(function () use ($request, $book) {
            /** @var array<int|string, UploadedFile> $pages */
            $pages = array_filter((array) $request->file('pages', []), fn ($f) => $f instanceof UploadedFile);

            return response()->json($this->books->addPages($this->user($request), $book, $pages));
        });
    }

    public function status(Request $request, int $document, ElibraryManager $manager): JsonResponse
    {
        $book = $this->book($document);
        $manager->assertManagesDocument($this->user($request), $book);

        return response()->json([
            'status' => (string) $book->book_status,
            'page_count' => (int) $book->page_count,
            'missing' => $this->books->missingPages($book),
        ])->header('Cache-Control', 'no-store');
    }

    public function parts(ElibraryBookRequest $request, int $document): JsonResponse
    {
        $book = $this->book($document);

        return $this->answer(fn () => response()->json($this->books->addPart(
            $this->user($request),
            $book,
            ElibraryBooks::decodeBookJson($request->string('book')->toString()),
            $request->integer('page_count'),
        )));
    }

    public function page(Request $request, int $document, int $n, ElibraryManager $manager, ElibraryFiles $files): BinaryFileResponse
    {
        $book = $this->book($document);
        $manager->assertManagesDocument($this->user($request), $book);

        $page = DocumentPage::query()->where('document_id', $book->id)->where('page_no', $n)->first();
        $path = $page !== null ? $files->pagePath($page) : null;

        abort_if($path === null, 404);

        $response = response()->file($path, [
            'Content-Type' => 'image/webp',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        // Set after: a file response is made "public" by default, over any header given.
        $response->headers->set('Cache-Control', 'private, max-age=86400');

        return $response;
    }

    /** A book that is still there; a removed one, or a PDF, is 404. */
    private function book(int $id): Document
    {
        $book = Document::query()->find($id);
        abort_if($book === null || ! $book->isBook(), 404);

        return $book;
    }

    /** @param  Closure(): JsonResponse  $work */
    private function answer(Closure $work): JsonResponse
    {
        try {
            return $work();
        } catch (DomainRefusal $refusal) {
            return response()->json([
                'message' => $refusal->getMessage(),
                'errors' => [$refusal->field ?? 'book' => [$refusal->getMessage()]],
            ], 422);
        }
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
