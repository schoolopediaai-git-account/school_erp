<?php

namespace App\Http\Controllers\Api\V1\Elibrary;

use App\Http\Controllers\Api\V1\Elibrary\Concerns\ReadsElibrary;
use App\Http\Controllers\Api\V1\Elibrary\Support\ElibraryBookShelf;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Elibrary\ElibraryClassRequest;
use App\Http\Requests\Api\Elibrary\ElibrarySearchRequest;
use App\Http\Resources\Elibrary\ElibraryChapterResource;
use App\Http\Resources\Elibrary\ElibraryDocumentResource;
use App\Http\Resources\Elibrary\ElibrarySubjectResource;
use App\Models\SmartClass\Subject;
use App\Services\SmartClass\ElibraryCatalogue;
use App\Support\SmartClass\ElibrarySettings;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

/**
 * The E-library on the app (docs/design/smart-class-elibrary-plan.md 3.3,
 * 10B): read only. The home with every word the screen shows, the class
 * picker and the tabs; then subjects, chapters with topics, and the PDFs -
 * each only what this person may open (ElibraryCatalogue over ElibraryScope,
 * as the web read screen).
 *
 * Classes are the E-library's own (sc_classes) and the same list for
 * everybody - staff, parents and students: class_id is an E-library class id.
 * General subjects take no class, and may have chapters and topics too. A
 * class, subject, chapter or topic that is unknown, switched off or removed
 * is 404, as if it never existed.
 */
class ElibraryController extends Controller
{
    use ReadsElibrary;

    public function __construct(
        private readonly ElibraryCatalogue $catalogue,
        private readonly ElibraryBookShelf $books,
    ) {}

    /** GET /elibrary/home - labels, tabs, picker, can_download. */
    public function home(Request $request): JsonResponse
    {
        $user = $this->reader($request);

        $tabs = [];

        if ($this->catalogue->hasClassSubjects($user)) {
            $tabs[] = ['code' => 'class', 'label' => __('Class books')];
        }

        if ($this->catalogue->hasGeneralSubjects()) {
            $tabs[] = ['code' => 'general', 'label' => __('General books')];
        }

        return response()->json(['data' => [
            'labels' => [
                'title' => __('E-library'),
                'search' => __('Search'),
                'subjects' => __('Books'),
                'chapters' => __('Chapters'),
                'topics' => __('Topics'),
                'whole_chapter' => __('Whole chapter'),
                'open' => __('Open'),
                'pages' => __('pages'),
                'author' => __('Author'),
                'language' => __('Language'),
                'loading' => __('Opening the PDF…'),
                'empty_subjects' => __('No books yet.'),
                'empty_documents' => __('No PDFs here yet.'),
                'error_open' => __('This PDF could not be opened. Please try again.'),
                'download' => __('Download'),
                'subject_pdfs' => __('PDFs of this book'),
                // Flip books (docs/design/elibrary-flipbook-plan.md 6.1).
                'contents' => __('Contents'),
                'open_in_book' => __('Open in flip book'),
                'page' => __('Page'),
                'loading_book' => __('Opening the flip book…'),
                'error_book' => __('This flip book could not be opened. Please try again.'),
                // Tooltips on the flip view's zoom buttons (2026-11-20).
                'zoom_in' => __('Zoom in'),
                'zoom_out' => __('Zoom out'),
                'fit_page' => __('Show the whole page'),
            ],
            'tabs' => $tabs,
            'picker' => $this->catalogue->picker($user),
            'can_download' => app(ElibrarySettings::class)->allowDownload(),
        ]]);
    }

    /** GET /elibrary/classes - the E-library classes alone (the home's picker carries them too). */
    public function classes(Request $request): JsonResponse
    {
        $picker = $this->catalogue->picker($this->reader($request));

        return response()->json(['data' => $picker['options'], 'meta' => [
            'label' => $picker['label'],
            'selected_id' => $picker['selected_id'],
        ]]);
    }

    /** GET /elibrary/subjects?kind=class&class_id= | ?kind=general */
    public function subjects(ElibraryClassRequest $request): AnonymousResourceCollection
    {
        $user = $this->reader($request);
        $kind = $request->string('kind')->value();

        if ($kind === 'general') {
            return ElibrarySubjectResource::collection($this->catalogue->generalSubjects($user));
        }

        if ($kind !== 'class') {
            throw ValidationException::withMessages(['kind' => [__('Choose class or general books.')]]);
        }

        $classId = $request->classId();

        if ($classId === null) {
            throw ValidationException::withMessages(['class_id' => [__('Please select a class.')]]);
        }

        $class = $this->catalogue->readableClass($classId);

        return ElibrarySubjectResource::collection($this->catalogue->classSubjects($user, $class->id));
    }

    /**
     * GET /elibrary/subjects/{subject}/chapters - a class or a general
     * subject's chapters, each chapter and topic with its book_links.
     * class_id is not needed; when sent for a class
     * subject it must be that subject's class (404 otherwise), and for a
     * general subject it is ignored.
     */
    public function chapters(ElibraryClassRequest $request, int $subject): AnonymousResourceCollection
    {
        $user = $this->reader($request);
        $found = $this->catalogue->subject($subject);
        $classId = $request->classId();

        if ($classId !== null && $found->sc_class_id !== null && $found->sc_class_id !== $classId) {
            throw (new ModelNotFoundException)->setModel(Subject::class, [$subject]);
        }

        return ElibraryChapterResource::collection(
            $this->books->withBookLinks($user, $this->catalogue->chapters($user, $found)),
        );
    }

    /** GET /elibrary/chapters/{chapter}/documents - the PDFs on the chapter with no topic, class or general. */
    public function chapterDocuments(Request $request, int $chapter): AnonymousResourceCollection
    {
        $user = $this->reader($request);

        return ElibraryDocumentResource::collection(
            $this->catalogue->chapterDocuments($user, $this->catalogue->readableChapter($user, $chapter)),
        );
    }

    /** GET /elibrary/topics/{topic}/documents */
    public function topicDocuments(Request $request, int $topic): AnonymousResourceCollection
    {
        $user = $this->reader($request);

        return ElibraryDocumentResource::collection(
            $this->catalogue->topicDocuments($user, $this->catalogue->readableTopic($user, $topic)),
        );
    }

    /** GET /elibrary/subjects/{subject}/documents?q=&page= - a general subject's own PDFs (on no chapter), paged. */
    public function subjectDocuments(ElibrarySearchRequest $request, int $subject): AnonymousResourceCollection
    {
        $user = $this->reader($request);
        $found = $this->catalogue->generalSubject($subject);

        $documents = $this->catalogue->generalDocuments($user, $found, $request->string('q')->value())
            ->paginate($request->integer('per_page', 20) ?: 20)
            ->withQueryString();

        return ElibraryDocumentResource::collection($documents);
    }
}
