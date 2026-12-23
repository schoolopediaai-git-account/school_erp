<?php

use App\Livewire\SmartClass\Elibrary;
use App\Livewire\SmartClass\Elibrary\Manage;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\DocumentContent;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Services\SmartClass\ElibraryBooks;
use App\Services\SmartClass\ElibraryNotifier;
use App\Support\Access\ElibraryScope;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Manage E-library, the book zip screens (docs/design/elibrary-flipbook-plan.md
| 5.1-5.4, 6.2, 14): where Upload book zip shows, its drawer, book rows,
| Continue upload, Check contents (saved through ElibraryBooks), Save with a
| line still needing a look, Make chapters from contents, the centred refusal
| box, "up to 10 PDFs at once" and the read screen's "App only".
|
| Class V: Mathematics (no chapters) and Science (chapter 3 Fractions with a
| topic). Novel is general. The admin manages everything, the librarian
| general subjects only.
*/

/** A small real WebP picture. */
function manageBookWebp(string $name): UploadedFile
{
    $image = imagecreatetruecolor(40, 60);
    ob_start();
    imagewebp($image, null, 80);

    return UploadedFile::fake()->createWithContent($name, (string) ob_get_clean());
}

/** @return array<string, mixed> */
function manageBookJson(): array
{
    return [
        'format' => 'school-erp-book',
        'version' => 1,
        'title' => 'Maths — Class 5',
        'author' => 'NCERT',
        'language' => 'English',
        'contents_pages' => [2],
        'contents' => [
            ['title' => 'Chapter 1 — Numbers', 'printed_page' => '1', 'page' => 3, 'level' => 1],
            ['title' => '1.1 Place value', 'printed_page' => '2', 'page' => 4, 'level' => 2],
        ],
    ];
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

    $this->five = ElibraryClass::factory()->create(['name' => 'Class V', 'sort_order' => 1]);
    $this->maths = Subject::factory()->inClass($this->five)->create(['name' => 'Mathematics']);
    $this->science = Subject::factory()->inClass($this->five)->create(['name' => 'Science']);
    $this->chapter = Chapter::factory()->create(['subject_id' => $this->science->id, 'number' => '3', 'name' => 'Fractions']);
    $this->topic = Topic::factory()->create(['chapter_id' => $this->chapter->id, 'name' => 'Adding fractions']);
    $this->novel = Subject::factory()->general()->create(['name' => 'Novel']);

    app(ParentScope::class)->forget();
    app(ElibraryScope::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->notifier = Mockery::spy(ElibraryNotifier::class);
    $this->app->instance(ElibraryNotifier::class, $this->notifier);

    $this->books = app(ElibraryBooks::class);

    // A 5-page Mathematics book on the subject itself ("Whole book").
    $this->makeBook = fn (bool $allPages = true) => tap($this->books->start(
        $this->admin,
        ['subject_id' => $this->maths->id],
        ['title' => '', 'for_staff' => true, 'for_parents' => true, 'for_students' => true],
        manageBookJson(),
        5,
    ), function (Document $book) use ($allPages) {
        $this->books->addPages($this->admin, $book, [1 => manageBookWebp('0001.webp'), 2 => manageBookWebp('0002.webp')]);

        if ($allPages) {
            $this->books->addPages($this->admin, $book, [3 => manageBookWebp('0003.webp'), 4 => manageBookWebp('0004.webp'), 5 => manageBookWebp('0005.webp')]);
        }
    });
});

it('offers Upload book zip on a class subject itself, a chapter, a topic and a general subject - Upload PDF not on a class subject', function () {
    $page = Livewire::actingAs($this->admin)->test(Manage::class)->call('open', 'subject', $this->maths->id);
    $page->assertSee('Upload flip book zip')->assertDontSeeHtml('dusk="upload-pdf"')
        ->call('startBook')
        ->assertSet('drawer', 'book')->assertSet('bookMode', 'new')
        ->assertSee('How to make the zip')->assertSee('Copy prompt')
        ->assertSee('school-erp-book')
        // The URLs reach the uploader as JSON inside @js's JSON.parse('...'), slashes escaped twice.
        ->assertSeeHtml(str_replace('/', '\\\\\\/', route('smartclass.elibrary.manage.books.start')))
        ->assertSeeHtml('elibraryBookUpload(');

    Livewire::actingAs($this->admin)->test(Manage::class)->call('open', 'chapter', $this->chapter->id)
        ->assertSeeHtml('dusk="upload-book"')->assertSeeHtml('dusk="upload-pdf"')
        ->call('startBook')->assertSet('drawer', 'book');
    Livewire::actingAs($this->admin)->test(Manage::class)->call('open', 'topic', $this->topic->id)
        ->call('startBook')->assertSet('drawer', 'book');
    Livewire::actingAs($this->admin)->test(Manage::class, ['tab' => 'general'])->call('open', 'subject', $this->novel->id)
        ->assertSeeHtml('dusk="upload-book"')
        ->call('startBook')->assertSet('drawer', 'book');

    // A class is no place for a book.
    Livewire::actingAs($this->admin)->test(Manage::class)->call('open', 'class', $this->five->id)
        ->assertDontSeeHtml('dusk="upload-book"')
        ->call('startBook')->assertSet('drawer', null);
});

it('says up to 10 PDFs at once in the PDF upload box', function () {
    Livewire::actingAs($this->admin)->test(Manage::class)->call('open', 'topic', $this->topic->id)
        ->call('startUpload')
        ->assertSee('Up to 10 PDFs at once.');
});

it('lists a half-uploaded book with its Book badge and Continue upload, which opens the resume drawer', function () {
    $book = ($this->makeBook)(false);

    Livewire::actingAs($this->admin)->test(Manage::class)->call('open', 'subject', $this->maths->id)
        ->assertSeeHtml('dusk="book-badge-'.$book->id.'"')
        ->assertSee('Uploading')
        ->assertSee('App only')
        ->assertSeeHtml('dusk="continue-upload-'.$book->id.'"')
        ->call('continueBook', $book->id)
        ->assertSet('drawer', 'book')->assertSet('bookMode', 'resume')->assertSet('editingId', $book->id)
        ->assertSee('Pick the same zip you started with')
        ->assertSeeHtml(str_replace(['999999999', '/'], ['__ID__', '\\\\\\/'], route('smartclass.elibrary.manage.books.status', ['document' => 999999999])))
        // Check contents waits until every page is in: the resume drawer stays.
        ->call('checkContents', $book->id)
        ->assertSet('drawer', 'book')->assertSet('bookMode', 'resume');
});

it('goes to Check contents after the last page and saves the table through ElibraryBooks, making the book ready', function () {
    $book = ($this->makeBook)();

    $page = Livewire::actingAs($this->admin)->test(Manage::class)->call('open', 'subject', $this->maths->id)
        ->call('bookUploaded', $book->id)
        ->assertSet('drawer', 'contents')
        ->assertSee('Check contents')
        ->assertSeeHtml(route('smartclass.elibrary.manage.books.page', ['document' => $book->id, 'n' => 3]))
        ->assertSet('contentsPagesText', '2');

    expect($page->get('bookLines'))->toHaveCount(2);

    $page->set('bookLines.0.title', 'Chapter 1 — Big numbers')
        ->set('bookLines.0.is_checked', true)
        ->set('bookLines.1.is_checked', true)
        ->set('contentsPagesText', '2, 3')
        ->call('addLine')
        ->set('bookLines.2.title', 'Answers')
        ->set('bookLines.2.page', 5)
        ->call('saveContents')
        ->assertHasNoErrors()
        ->assertSet('drawer', null)
        ->assertSet('bookLeft', []);

    $book->refresh();
    expect($book->book_status)->toBe(Document::BOOK_READY)
        ->and($book->is_active)->toBeTrue()
        ->and($book->contents()->pluck('title')->all())->toBe(['Chapter 1 — Big numbers', '1.1 Place value', 'Answers'])
        ->and($book->pages()->where('is_contents_page', true)->pluck('page_no')->all())->toBe([2, 3]);
});

it('refuses Save while a line still needs a look, listing it in the centred box, but keeps the table', function () {
    $book = ($this->makeBook)();

    $page = Livewire::actingAs($this->admin)->test(Manage::class)->call('open', 'subject', $this->maths->id)
        ->call('checkContents', $book->id)
        ->set('bookLines.0.title', 'Chapter 1 — Numbers again')
        ->set('bookLines.0.is_checked', true)
        ->set('bookLines.1.is_checked', false)
        ->call('saveContents')
        ->assertSet('drawer', 'contents')
        ->assertSee('1 line still needs a look')
        ->assertSee('Line 2: 1.1 Place value')
        ->assertSeeHtml('dusk="book-left"');

    expect($book->fresh()->book_status)->not->toBe(Document::BOOK_READY)
        ->and(DocumentContent::query()->where('document_id', $book->id)->orderBy('sort_order')->value('title'))->toBe('Chapter 1 — Numbers again');

    // Ticking the line from the table, then Save: ready.
    $page->call('closeBookProblem')->call('tickLine', 1)->call('saveContents')->assertSet('drawer', null);
    expect($book->fresh()->book_status)->toBe(Document::BOOK_READY);
});

it('picks a link as checked, and makes chapters from the contents for a subject with none', function () {
    $book = ($this->makeBook)();

    $page = Livewire::actingAs($this->admin)->test(Manage::class)->call('open', 'subject', $this->maths->id)
        ->call('checkContents', $book->id)
        ->assertSeeHtml('dusk="make-chapters"')
        ->call('makeChaptersFromContents');

    $chapter = Chapter::query()->where('subject_id', $this->maths->id)->first();
    expect($chapter)->not->toBeNull()
        ->and($page->get('bookLines.0.link'))->toBe('c'.$chapter->id)
        ->and($page->get('bookLines.0.is_checked'))->toBeTrue();

    $page->assertDontSeeHtml('dusk="make-chapters"')
        ->set('bookLines.0.is_checked', false)
        ->set('bookLines.0.link', 'c'.$chapter->id)
        ->assertSet('bookLines.0.is_checked', true);
});

it('shows a refusal in the centred box until Cancel', function () {
    Livewire::actingAs($this->admin)->test(Manage::class)->call('open', 'subject', $this->maths->id)
        ->call('startBook')
        ->call('showBookProblem', 'This zip has a PDF inside (pages/book.pdf). Only WebP pages and book.json are allowed.')
        ->assertSeeHtml('dusk="book-problem"')
        ->assertSee('This zip has a PDF inside (pages/book.pdf).')
        ->assertSet('drawer', 'book')
        ->call('closeBookProblem')
        ->assertDontSeeHtml('dusk="book-problem"');
});

it('keeps a librarian off a class subject’s book', function () {
    $book = ($this->makeBook)(false);

    Livewire::actingAs($this->librarian)->test(Manage::class, ['tab' => 'general'])
        ->call('continueBook', $book->id)
        ->assertForbidden();
});

it('lists a ready book on the read screen with App only and no link to open it', function () {
    $book = ($this->makeBook)();
    $this->books->saveContents($this->admin, $book, DocumentContent::query()->where('document_id', $book->id)->get()
        ->map(fn ($l) => ['title' => $l->title, 'printed_page' => $l->printed_page, 'page' => $l->page_no, 'level' => $l->level, 'is_checked' => true])->all(), [2]);
    $this->books->finish($this->admin, $book);

    Livewire::actingAs($this->admin)->test(Elibrary::class, ['classId' => $this->five->id])
        ->call('openSubject', $this->maths->id)
        ->assertSee('Maths — Class 5')
        ->assertSee('App only')
        ->assertDontSeeHtml(route('smartclass.elibrary.document', $book->id).'"');
});
