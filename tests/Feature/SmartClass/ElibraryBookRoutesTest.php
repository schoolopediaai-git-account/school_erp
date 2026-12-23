<?php

use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\User;
use App\Services\SmartClass\ElibraryNotifier;
use App\Support\Access\ElibraryScope;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
| The Manage page's book zip routes (docs/design/elibrary-flipbook-plan.md
| 5.2, 14.3) - start, pages, status, parts, a page's WebP - answered as JSON,
| refusals as 422 {message, errors}; and a book on the web read routes: its
| viewer and file 404 (app only, Q8), its cover still shown.
*/

if (! function_exists('routeBookWebp')) {
    function routeBookWebp(string $name): UploadedFile
    {
        $image = imagecreatetruecolor(30, 40);
        ob_start();
        imagewebp($image, null, 80);

        return UploadedFile::fake()->createWithContent($name, (string) ob_get_clean());
    }
}

beforeEach(function () {
    Storage::fake('local');

    $school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $role = fn (string $code) => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => 'staff']);
    $this->admin = User::factory()->create(['role_id' => $role('admin')->id]);
    $this->librarian = User::factory()->create(['role_id' => $role('librarian')->id]);
    $this->clerk = User::factory()->create(['role_id' => $role('clerk')->id]);

    $five = ElibraryClass::factory()->create(['name' => 'Class V']);
    $this->maths = Subject::factory()->inClass($five)->create(['name' => 'Mathematics']);

    app(ParentScope::class)->forget();
    app(ElibraryScope::class)->forget();
    app(RoleAbilities::class)->forget();
    $this->app->instance(ElibraryNotifier::class, Mockery::spy(ElibraryNotifier::class));

    $this->bookJson = json_encode([
        'format' => 'school-erp-book', 'version' => 1, 'title' => 'Maths — Class 5', 'author' => '', 'language' => 'English',
        'contents_pages' => [1],
        'contents' => [['title' => 'Chapter 1 — Numbers', 'printed_page' => '1', 'page' => 2, 'level' => 1]],
    ]);
    $this->startBody = [
        'subject_id' => $this->maths->id, 'chapter_id' => '', 'topic_id' => '',
        'title' => '', 'author' => '', 'language' => '',
        'for_staff' => '1', 'for_parents' => '1', 'for_students' => '1',
        'page_count' => 3, 'book' => $this->bookJson,
    ];
});

it('starts a book, takes its pages, says the status, and serves a page to whoever manages it', function () {
    $start = $this->actingAs($this->admin)->postJson(route('smartclass.elibrary.manage.books.start'), $this->startBody)
        ->assertCreated()
        ->assertJson(['page_count' => 3, 'missing' => [1, 2, 3]]);
    $id = $start->json('document_id');

    $this->actingAs($this->admin)->post(route('smartclass.elibrary.manage.books.pages', $id), [
        'pages' => [1 => routeBookWebp('0001.webp'), 2 => routeBookWebp('0002.webp')],
    ], ['Accept' => 'application/json'])->assertOk()->assertExactJson(['received' => [1, 2], 'missing' => [3], 'status' => 'uploading']);

    $this->actingAs($this->admin)->getJson(route('smartclass.elibrary.manage.books.status', $id))
        ->assertOk()->assertExactJson(['status' => 'uploading', 'page_count' => 3, 'missing' => [3]]);

    $this->actingAs($this->admin)->get(route('smartclass.elibrary.manage.books.page', [$id, 1]))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/webp')
        ->assertHeader('Cache-Control', 'max-age=86400, private');
    $this->actingAs($this->admin)->get(route('smartclass.elibrary.manage.books.page', [$id, 3]))->assertNotFound();

    // Not theirs: the librarian (general subjects only) and a clerk.
    $this->actingAs($this->librarian)->get(route('smartclass.elibrary.manage.books.page', [$id, 1]))->assertForbidden();
    $this->actingAs($this->clerk)->getJson(route('smartclass.elibrary.manage.books.status', $id))->assertForbidden();
    $this->actingAs($this->librarian)->post(route('smartclass.elibrary.manage.books.pages', $id), [
        'pages' => [3 => routeBookWebp('0003.webp')],
    ], ['Accept' => 'application/json'])->assertForbidden();

    // Removed: 404.
    Document::query()->findOrFail($id)->delete();
    $this->actingAs($this->admin)->get(route('smartclass.elibrary.manage.books.page', [$id, 1]))->assertNotFound();
});

it('answers a refusal as 422 with the plain reason as the message', function () {
    $bad = $this->actingAs($this->admin)->postJson(route('smartclass.elibrary.manage.books.start'), [...$this->startBody, 'book' => '{"format":"school-erp-book","version":2}'])
        ->assertStatus(422);
    expect($bad->json('message'))->toContain('Only version 1')->and($bad->json('errors'))->toHaveKey('book');

    $this->actingAs($this->admin)->postJson(route('smartclass.elibrary.manage.books.start'), [...$this->startBody, 'book' => 'not json'])
        ->assertStatus(422)->assertJsonPath('message', 'book.json could not be read. It is not valid JSON. Make the zip again with the prompt.');

    $id = $this->actingAs($this->admin)->postJson(route('smartclass.elibrary.manage.books.start'), $this->startBody)->json('document_id');

    // A PDF renamed as a page.
    $pdf = UploadedFile::fake()->createWithContent('book.pdf', "%PDF-1.4\n%%EOF\n");
    $this->actingAs($this->admin)->post(route('smartclass.elibrary.manage.books.pages', $id), ['pages' => [1 => $pdf]], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('message', '“book.pdf” is not a WebP page. Only WebP pages and book.json are allowed in a flip book zip.');

    // A batch PHP dropped for being over post_max_size arrives with no files.
    $this->actingAs($this->admin)->post(route('smartclass.elibrary.manage.books.pages', $id), [], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('message', 'This batch was too big for the server, so no pages arrived. Send fewer pages at once, or make the pages smaller.');

    // 11 pages in one request: refused by the request's shape, also as {message, errors}.
    $eleven = [];
    foreach (range(1, 11) as $n) {
        $eleven[$n] = routeBookWebp(sprintf('%04d.webp', $n));
    }
    $this->actingAs($this->admin)->post(route('smartclass.elibrary.manage.books.pages', $id), ['pages' => $eleven])
        ->assertStatus(422)->assertJsonPath('message', 'Up to 10 pages can be sent at once.');
});

it('adds a part through its route', function () {
    $book = Document::factory()->book()->withPages(4)->wholeBook($this->maths)->create();

    $this->actingAs($this->admin)->postJson(route('smartclass.elibrary.manage.books.parts', $book->id), ['page_count' => 2, 'book' => $this->bookJson])
        ->assertOk()->assertExactJson(['first_page' => 5, 'missing' => [5, 6]]);

    // A PDF has no book routes.
    $pdf = Document::factory()->wholeChapter(Chapter::factory()->create(['subject_id' => $this->maths->id]))->create();
    $this->actingAs($this->admin)->getJson(route('smartclass.elibrary.manage.books.status', $pdf->id))->assertNotFound();
});

it('keeps a book off the web viewer and file routes (app only), but shows its cover', function () {
    $book = Document::factory()->book()->withPages(2)->wholeBook($this->maths)->create(['cover_path' => 'smartclass/elibrary/covers/c.webp', 'is_active' => true]);
    Storage::disk('local')->put('smartclass/elibrary/covers/c.webp', (string) routeBookWebp('c.webp')->getContent());

    $this->actingAs($this->admin)->get(route('smartclass.elibrary.document', $book->id))->assertNotFound();
    $this->actingAs($this->admin)->get(route('smartclass.elibrary.file', $book->id))->assertNotFound();
    $this->actingAs($this->admin)->get(route('smartclass.elibrary.manage.file', $book->id))->assertNotFound();
    $this->actingAs($this->admin)->get(route('smartclass.elibrary.cover', $book->id))->assertOk();
});

it('turns a batch over post_max_size into the 422 the uploader shows', function () {
    $handler = app(ExceptionHandler::class);

    $book = Request::create('/smart-class/elibrary/manage/books/5/pages', 'POST');
    $response = $handler->render($book, new PostTooLargeException);
    expect($response->getStatusCode())->toBe(422)
        ->and(json_decode((string) $response->getContent(), true)['message'])->toStartWith('This batch was too big for the server');

    // Anywhere else stays Laravel's own 413.
    $other = Request::create('/students', 'POST');
    expect($handler->render($other, new PostTooLargeException)->getStatusCode())->toBe(413);
});
