<?php

use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\DocumentContent;
use App\Models\SmartClass\DocumentOpen;
use App\Models\SmartClass\DocumentPage;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Access\ElibraryScope;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\License\LicenseModules;
use App\Support\Lookups\LookupCatalogue;
use App\Support\SmartClass\ElibrarySettings;
use App\Support\SmartClass\MainNames;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;
use Laravel\Sanctum\Sanctum;

/*
| Flip books on the app (docs/design/elibrary-flipbook-plan.md 8, 14.4):
| `format` / `book_url` on the document object, the book manifest (received
| pages, checked contents only), the page stream, `book_links` on chapters
| and topics - with the same checks as the PDF file route, and one open
| logged per book per 30 minutes.
|
| Mathematics is a class subject of E-library class V with chapter 3
| "Fractions" and its topic "Adding fractions". `book` is a ready
| whole-subject book of 4 pages, page 2 its contents page.
*/

beforeEach(function () {
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $role = fn (string $code, string $scope = 'staff') => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope]);
    $user = fn (string $code, string $scope = 'staff') => User::factory()->create(['role_id' => $role($code, $scope)->id]);

    $this->principal = $user('principal');
    $this->parent = $user('parent', 'parent');
    $this->student = $user('student', 'student');

    $this->five = ElibraryClass::factory()->create(['name' => 'Class V', 'sort_order' => 5]);
    $this->maths = Subject::factory()->inClass($this->five)->create(['name' => 'Mathematics']);
    $this->chapter = Chapter::factory()->create(['subject_id' => $this->maths->id, 'number' => '3', 'name' => 'Fractions']);
    $this->topic = Topic::factory()->create(['chapter_id' => $this->chapter->id, 'name' => 'Adding fractions']);

    $this->book = bookApiMake(['subject_id' => $this->maths->id, 'title' => 'Maths — Class 5'], pages: 4, contentsPages: [2]);
    bookApiLine($this->book, 'Contents', null, 2, 1, sort: 0);
    bookApiLine($this->book, 'Chapter 3 — Fractions', '1', 3, 1, chapterId: $this->chapter->id, sort: 1);
    bookApiLine($this->book, '3.1 Adding fractions', '2', 4, 2, chapterId: $this->chapter->id, topicId: $this->topic->id, sort: 2);
    bookApiLine($this->book, '3.2 Not checked yet', '3', 4, 2, checked: false, sort: 3);

    bookApiForget();
});

function bookApiForget(): void
{
    app(TeachingScope::class)->forget();
    app(ParentScope::class)->forget();
    app(ElibraryScope::class)->forget();
    app(RoleAbilities::class)->forget();
    app(MainNames::class)->forget();
}

function bookApiSignIn(User $user): void
{
    Sanctum::actingAs($user, Abilities::for($user));
}

/** A tiny real WebP. */
function bookApiWebp(): string
{
    $image = imagecreatetruecolor(16, 24);
    ob_start();
    imagewebp($image);

    return (string) ob_get_clean();
}

/**
 * A flip book row with its page rows; pages in $missing are not received
 * yet (path NULL), the others are written to the fake private disk.
 *
 * @param  array<string, mixed>  $attributes
 * @param  list<int>  $contentsPages
 * @param  list<int>  $missing
 */
function bookApiMake(array $attributes, int $pages, array $contentsPages = [], array $missing = []): Document
{
    $book = Document::create(array_merge([
        'chapter_id' => null,
        'topic_id' => null,
        'title' => 'A book',
        'format' => Document::FORMAT_BOOK,
        'book_status' => Document::BOOK_READY,
        'file_path' => null,
        'file_size' => null,
        'sha256' => null,
        'original_name' => null,
        'page_count' => $pages,
        'for_staff' => true,
        'for_parents' => true,
        'for_students' => true,
        'sort_order' => 0,
        'is_active' => true,
    ], $attributes));

    for ($n = 1; $n <= $pages; $n++) {
        $path = null;

        if (! in_array($n, $missing, true)) {
            $path = sprintf('smartclass/elibrary/books/%d/%04d.webp', $book->id, $n);
            Storage::disk('local')->put($path, bookApiWebp());
        }

        DocumentPage::create([
            'document_id' => $book->id,
            'page_no' => $n,
            'path' => $path,
            'width' => $path === null ? null : 1600,
            'height' => $path === null ? null : 2263,
            'bytes' => $path === null ? null : 100,
            'is_contents_page' => in_array($n, $contentsPages, true),
        ]);
    }

    return $book;
}

function bookApiLine(Document $book, string $title, ?string $printed, int $page, int $level, ?int $chapterId = null, ?int $topicId = null, bool $checked = true, int $sort = 0): DocumentContent
{
    return DocumentContent::create([
        'document_id' => $book->id,
        'title' => $title,
        'printed_page' => $printed,
        'page_no' => $page,
        'level' => $level,
        'sort_order' => $sort,
        'chapter_id' => $chapterId,
        'topic_id' => $topicId,
        'is_checked' => $checked,
    ]);
}

// ------------------------------------------------------------ document object

it('marks a book in the document object: format, book_url, no file_url, no download', function () {
    // The school allows downloads - still never for a book.
    app(ElibrarySettings::class)->current()->forceFill(['allow_download' => true])->save();
    $pdf = Document::factory()->wholeChapter($this->chapter)->create(['title' => 'Fractions PDF', 'file_size' => 2048]);
    $chapterBook = bookApiMake(['subject_id' => $this->maths->id, 'chapter_id' => $this->chapter->id, 'title' => 'Fractions book'], pages: 2);
    bookApiSignIn($this->principal);

    $data = collect($this->getJson('/api/v1/elibrary/chapters/'.$this->chapter->id.'/documents')->assertOk()->json('data'));

    expect($data->firstWhere('id', $chapterBook->id))->toBe([
        'id' => $chapterBook->id, 'title' => 'Fractions book', 'author' => null, 'language' => null,
        'format' => 'book',
        'cover_url' => url('/api/v1/elibrary/documents/'.$chapterBook->id.'/cover'),
        'page_count' => 2, 'size_label' => null,
        'added_label' => 'Added on '.$chapterBook->created_at->format('j M Y'),
        'file_url' => null,
        'book_url' => url('/api/v1/elibrary/documents/'.$chapterBook->id.'/book'),
        'can_download' => false,
    ])->and($data->firstWhere('id', $pdf->id))->toMatchArray([
        'format' => 'pdf',
        'size_label' => '2 KB',
        'file_url' => url('/api/v1/elibrary/documents/'.$pdf->id.'/file'),
        'book_url' => null,
        'can_download' => true,
    ]);
});

it('lists and counts only ready, active books', function () {
    bookApiMake(['subject_id' => $this->maths->id, 'chapter_id' => $this->chapter->id, 'book_status' => Document::BOOK_UPLOADING, 'is_active' => false], pages: 2, missing: [2]);
    bookApiMake(['subject_id' => $this->maths->id, 'chapter_id' => $this->chapter->id, 'book_status' => Document::BOOK_REVIEW], pages: 2);
    $ready = bookApiMake(['subject_id' => $this->maths->id, 'chapter_id' => $this->chapter->id], pages: 2);
    bookApiSignIn($this->student);

    expect($this->getJson('/api/v1/elibrary/chapters/'.$this->chapter->id.'/documents')->assertOk()->json('data.*.id'))
        ->toBe([$ready->id])
        ->and($this->getJson('/api/v1/elibrary/subjects/'.$this->maths->id.'/chapters')->assertOk()->json('data.0.whole_chapter_count'))
        ->toBe(1)
        // The whole-subject book and the chapter one.
        ->and($this->getJson('/api/v1/elibrary/subjects?kind=class&class_id='.$this->five->id)->assertOk()->json('data.0.documents_count'))
        ->toBe(2);
});

// ------------------------------------------------------------ the manifest

it('gives the manifest: received pages and checked contents lines, in order', function () {
    bookApiSignIn($this->parent);
    $id = $this->book->id;
    $page = fn (int $n, bool $contents = false) => [
        'n' => $n, 'url' => url("/api/v1/elibrary/documents/{$id}/pages/{$n}"),
        'width' => 1600, 'height' => 2263, 'is_contents_page' => $contents,
    ];

    $this->getJson("/api/v1/elibrary/documents/{$id}/book")->assertOk()->assertExactJson(['data' => [
        'id' => $id,
        'title' => 'Maths — Class 5',
        'page_count' => 4,
        'pages' => [$page(1), $page(2, true), $page(3), $page(4)],
        'contents' => [
            ['title' => 'Contents', 'printed_page' => null, 'page' => 2, 'level' => 1],
            ['title' => 'Chapter 3 — Fractions', 'printed_page' => '1', 'page' => 3, 'level' => 1],
            ['title' => '3.1 Adding fractions', 'printed_page' => '2', 'page' => 4, 'level' => 2],
        ],
    ]]);
});

it('leaves out pages not received yet and the lines that open them (part 2 still uploading)', function () {
    $book = bookApiMake(['subject_id' => $this->maths->id], pages: 5, missing: [4, 5]);
    bookApiLine($book, 'Part one', '1', 2, 1);
    bookApiLine($book, 'Part two', '40', 4, 1);
    bookApiSignIn($this->principal);

    $data = $this->getJson('/api/v1/elibrary/documents/'.$book->id.'/book')->assertOk()->json('data');

    expect($data['page_count'])->toBe(3)
        ->and(array_column($data['pages'], 'n'))->toBe([1, 2, 3])
        ->and(array_column($data['contents'], 'title'))->toBe(['Part one']);

    $this->get('/api/v1/elibrary/documents/'.$book->id.'/pages/4')->assertNotFound();
});

it('logs one open per book per 30 minutes, via the app, and none for pages', function () {
    bookApiSignIn($this->student);
    $id = $this->book->id;

    $this->getJson("/api/v1/elibrary/documents/{$id}/book")->assertOk();
    $this->getJson("/api/v1/elibrary/documents/{$id}/book")->assertOk();
    $this->get("/api/v1/elibrary/documents/{$id}/pages/1")->assertOk();
    $this->get("/api/v1/elibrary/documents/{$id}/pages/3")->assertOk();

    expect(DocumentOpen::query()->where('document_id', $id)->get())
        ->toHaveCount(1)
        ->first()->via->toBe(DocumentOpen::APP);

    $this->travel(31)->minutes();
    $this->getJson("/api/v1/elibrary/documents/{$id}/book")->assertOk();
    expect(DocumentOpen::query()->where('document_id', $id)->count())->toBe(2);
});

// ------------------------------------------------------------ the pages

it('streams a page as WebP, kept privately for a day', function () {
    bookApiSignIn($this->parent);

    $response = $this->get('/api/v1/elibrary/documents/'.$this->book->id.'/pages/2')->assertOk()
        ->assertHeader('Content-Type', 'image/webp')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('max-age=86400')
        ->and(file_get_contents($response->baseResponse->getFile()->getPathname()))
        ->toBe(Storage::disk('local')->get(sprintf('smartclass/elibrary/books/%d/0002.webp', $this->book->id)));
});

it('answers 404 for a page that does not exist, is not received, or is gone from disk', function () {
    $book = bookApiMake(['subject_id' => $this->maths->id], pages: 3, missing: [3]);
    bookApiSignIn($this->principal);

    $this->getJson('/api/v1/elibrary/documents/'.$book->id.'/pages/0')->assertNotFound();
    $this->getJson('/api/v1/elibrary/documents/'.$book->id.'/pages/9')->assertNotFound();
    $this->getJson('/api/v1/elibrary/documents/'.$book->id.'/pages/3')->assertNotFound();
    $this->getJson('/api/v1/elibrary/documents/'.$book->id.'/pages/abc')->assertNotFound();

    Storage::disk('local')->delete(sprintf('smartclass/elibrary/books/%d/0001.webp', $book->id));
    $this->getJson('/api/v1/elibrary/documents/'.$book->id.'/pages/1')->assertNotFound();
    $this->get('/api/v1/elibrary/documents/'.$book->id.'/pages/2')->assertOk();
});

// ------------------------------------------------------------ who may open it

it('answers 404 on the manifest and pages for a PDF, a book not ready, a removed or switched-off book', function () {
    $pdf = Document::factory()->wholeChapter($this->chapter)->create();
    $review = bookApiMake(['subject_id' => $this->maths->id, 'book_status' => Document::BOOK_REVIEW], pages: 1);
    $uploading = bookApiMake(['subject_id' => $this->maths->id, 'book_status' => Document::BOOK_UPLOADING, 'is_active' => false], pages: 1);
    $off = bookApiMake(['subject_id' => $this->maths->id, 'is_active' => false], pages: 1);
    $removed = bookApiMake(['subject_id' => $this->maths->id], pages: 1);
    $removed->delete();
    bookApiSignIn($this->parent);

    foreach ([$pdf, $review, $uploading, $off, $removed] as $doc) {
        $this->getJson('/api/v1/elibrary/documents/'.$doc->id.'/book')->assertNotFound()->assertJson(['code' => 'not_found']);
        $this->getJson('/api/v1/elibrary/documents/'.$doc->id.'/pages/1')->assertNotFound();
    }
    $this->getJson('/api/v1/elibrary/documents/999999/book')->assertNotFound();

    // A book has no PDF.
    $this->getJson('/api/v1/elibrary/documents/'.$this->book->id.'/file')->assertNotFound();

    expect(DocumentOpen::query()->count())->toBe(0);
});

it('lets one who manages the E-library open a ready book switched off, but never one not ready', function () {
    $off = bookApiMake(['subject_id' => $this->maths->id, 'is_active' => false], pages: 1);
    $review = bookApiMake(['subject_id' => $this->maths->id, 'book_status' => Document::BOOK_REVIEW, 'is_active' => false], pages: 1);
    bookApiSignIn($this->principal);

    $this->getJson('/api/v1/elibrary/documents/'.$off->id.'/book')->assertOk();
    $this->getJson('/api/v1/elibrary/documents/'.$review->id.'/book')->assertNotFound();
});

it('follows the who-can-read ticks and the class switch, like the PDF route', function () {
    $this->book->forceFill(['for_parents' => false])->save();
    bookApiSignIn($this->parent);
    $this->getJson('/api/v1/elibrary/documents/'.$this->book->id.'/book')->assertNotFound();
    $this->getJson('/api/v1/elibrary/documents/'.$this->book->id.'/pages/1')->assertNotFound();

    bookApiForget();
    bookApiSignIn($this->student);
    $this->getJson('/api/v1/elibrary/documents/'.$this->book->id.'/book')->assertOk();

    $this->five->forceFill(['is_active' => false])->save();
    $this->getJson('/api/v1/elibrary/documents/'.$this->book->id.'/book')->assertNotFound();
    $this->getJson('/api/v1/elibrary/documents/'.$this->book->id.'/pages/1')->assertNotFound();
});

it('asks for a token, the ability and the licence', function () {
    $id = $this->book->id;

    $this->getJson("/api/v1/elibrary/documents/{$id}/book")->assertUnauthorized();
    $this->getJson("/api/v1/elibrary/documents/{$id}/pages/1")->assertUnauthorized();

    Sanctum::actingAs($this->student, ['students.view']);
    $this->getJson("/api/v1/elibrary/documents/{$id}/book")->assertForbidden();
    $this->getJson("/api/v1/elibrary/documents/{$id}/pages/1")->assertForbidden();

    License::fake(new LicenseState(
        reason: null,
        modules: array_values(array_diff(LicenseModules::CODES, ['smart_elibrary'])),
        catalogue: LicenseModules::CODES,
    ));
    bookApiForget();
    bookApiSignIn($this->student);
    $this->getJson("/api/v1/elibrary/documents/{$id}/book")->assertForbidden()->assertJson(['code' => 'module_disabled']);
    $this->getJson("/api/v1/elibrary/documents/{$id}/pages/1")->assertForbidden();
});

// ------------------------------------------------------------ book_links

it('puts book_links on the chapter and the topic from checked lines of readable ready books', function () {
    bookApiSignIn($this->student);

    $chapter = $this->getJson('/api/v1/elibrary/subjects/'.$this->maths->id.'/chapters')->assertOk()->json('data.0');

    expect($chapter['book_links'])->toBe([['document_id' => $this->book->id, 'title' => 'Maths — Class 5', 'page' => 3]])
        ->and($chapter['topics'][0]['book_links'])->toBe([['document_id' => $this->book->id, 'title' => 'Maths — Class 5', 'page' => 4]]);
});

it('leaves out links of books not readable, not ready, switched off, removed, or of unchecked lines', function () {
    $noStudents = bookApiMake(['subject_id' => $this->maths->id, 'for_students' => false], pages: 3);
    bookApiLine($noStudents, 'Fractions', '1', 3, 1, chapterId: $this->chapter->id);
    $review = bookApiMake(['subject_id' => $this->maths->id, 'book_status' => Document::BOOK_REVIEW], pages: 3);
    bookApiLine($review, 'Fractions', '1', 3, 1, chapterId: $this->chapter->id);
    $off = bookApiMake(['subject_id' => $this->maths->id, 'is_active' => false], pages: 3);
    bookApiLine($off, 'Fractions', '1', 3, 1, chapterId: $this->chapter->id);
    $removed = bookApiMake(['subject_id' => $this->maths->id], pages: 3);
    bookApiLine($removed, 'Fractions', '1', 3, 1, chapterId: $this->chapter->id);
    $removed->delete();
    $unchecked = bookApiMake(['subject_id' => $this->maths->id], pages: 3);
    bookApiLine($unchecked, 'Fractions', '1', 3, 1, chapterId: $this->chapter->id, checked: false);
    $missingPage = bookApiMake(['subject_id' => $this->maths->id], pages: 3, missing: [3]);
    bookApiLine($missingPage, 'Fractions', '1', 3, 1, chapterId: $this->chapter->id);
    bookApiSignIn($this->student);

    expect($this->getJson('/api/v1/elibrary/subjects/'.$this->maths->id.'/chapters')->assertOk()->json('data.0.book_links.*.document_id'))
        ->toBe([$this->book->id]);
});

it('gives each book once per chapter, at its first line, and empty lists where nothing links', function () {
    bookApiLine($this->book, 'Fractions again', '9', 4, 1, chapterId: $this->chapter->id, sort: 9);
    $other = Chapter::factory()->create(['subject_id' => $this->maths->id, 'number' => '4', 'name' => 'Decimals']);
    bookApiSignIn($this->principal);

    $data = collect($this->getJson('/api/v1/elibrary/subjects/'.$this->maths->id.'/chapters')->assertOk()->json('data'));

    expect($data->firstWhere('id', $this->chapter->id)['book_links'])->toHaveCount(1)
        ->and($data->firstWhere('id', $this->chapter->id)['book_links'][0]['page'])->toBe(3)
        ->and($data->firstWhere('id', $other->id)['book_links'])->toBe([]);
});

it('finds every chapter’s links in one query, however many chapters there are', function () {
    foreach (range(1, 15) as $i) {
        $chapter = Chapter::factory()->create(['subject_id' => $this->maths->id, 'number' => (string) (10 + $i)]);
        Topic::factory()->create(['chapter_id' => $chapter->id]);
        bookApiLine($this->book, 'Line '.$i, (string) $i, 3, 1, chapterId: $chapter->id);
    }
    bookApiSignIn($this->principal);

    $count = function (): int {
        DB::connection('smartclass')->flushQueryLog();
        DB::connection('smartclass')->enableQueryLog();
        $this->getJson('/api/v1/elibrary/subjects/'.$this->maths->id.'/chapters')->assertOk();
        $n = collect(DB::connection('smartclass')->getQueryLog())
            ->filter(fn (array $q) => str_contains($q['query'], 'sc_document_contents'))
            ->count();
        DB::connection('smartclass')->disableQueryLog();

        return $n;
    };

    expect($count())->toBe(1);
});

it('adds the flip book words to the home labels', function () {
    bookApiSignIn($this->parent);

    expect($this->getJson('/api/v1/elibrary/home')->assertOk()->json('data.labels'))->toMatchArray([
        'contents' => 'Contents',
        'open_in_book' => 'Open in flip book',
        'page' => 'Page',
        'loading_book' => 'Opening the flip book…',
        'error_book' => 'This flip book could not be opened. Please try again.',
        'zoom_in' => 'Zoom in',
        'zoom_out' => 'Zoom out',
        'fit_page' => 'Show the whole page',
    ]);
});
