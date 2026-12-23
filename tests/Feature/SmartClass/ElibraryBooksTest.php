<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\ElibrarySetting;
use App\Models\Role;
use App\Models\School;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\DocumentContent;
use App\Models\SmartClass\DocumentPage;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Notifications\ElibraryPdfAdded;
use App\Services\SmartClass\ElibraryBooks;
use App\Services\SmartClass\ElibraryManager;
use App\Services\SmartClass\ElibraryNotifier;
use App\Support\Access\ElibraryScope;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
| Flip books made from a book zip (docs/design/elibrary-flipbook-plan.md 3, 4,
| 5.2, 7, 10, 14.1) - the server's own checks on what the browser sends, the
| page store, resume, contents, Save, Add pages - and PDF upload at most 10.
|
| E-library class V with Mathematics (no chapters yet) and Science (chapter
| 3 Fractions with its topic). Novel is general. The admin manages
| everything, the librarian general subjects only, a clerk nothing.
*/

if (! function_exists('bookWebp')) {
    /** A small real WebP picture, as a page upload. */
    function bookWebp(string $name = '0001.webp', int $width = 40, int $height = 60): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagewebp($image, null, 80);
        $bytes = (string) ob_get_clean();

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    /**
     * A good book.json.
     *
     * @param  array<string, mixed>  $over
     * @return array<string, mixed>
     */
    function bookJson(array $over = []): array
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
                ['title' => 'Chapter 2 — Shapes', 'printed_page' => '5', 'page' => 5, 'level' => 1],
            ],
            ...$over,
        ];
    }

    /** @return array<int, UploadedFile> */
    function bookPages(int ...$numbers): array
    {
        $pages = [];

        foreach ($numbers as $n) {
            $pages[$n] = bookWebp(sprintf('%04d.webp', $n));
        }

        return $pages;
    }
}

beforeEach(function () {
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $role = fn (string $code) => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => 'staff']);
    $this->admin = User::factory()->create(['role_id' => $role('admin')->id]);
    $this->librarian = User::factory()->create(['role_id' => $role('librarian')->id]);
    $this->clerk = User::factory()->create(['role_id' => $role('clerk')->id]);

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
    $this->readers = ['for_staff' => true, 'for_parents' => true, 'for_students' => true];

    // A 5-page Mathematics book on the subject itself ("Whole book").
    $this->start = fn (array $over = [], int $pages = 5, ?array $target = null) => $this->books->start(
        $this->admin,
        $target ?? ['subject_id' => $this->maths->id],
        ['title' => '', ...$this->readers],
        bookJson($over),
        $pages,
    );
});

// ------------------------------------------------------------ PDF upload (F2)

it('takes 10 PDFs in one upload and refuses 11', function () {
    $pdf = fn (int $i) => ['file' => UploadedFile::fake()->createWithContent("p{$i}.pdf", "%PDF-1.4\n%{$i}\n%%EOF\n"), 'title' => "Part {$i}"];
    $target = ['subject_id' => $this->science->id, 'chapter_id' => $this->chapter->id];
    $manager = app(ElibraryManager::class);

    expect(ElibraryManager::MAX_PER_UPLOAD)->toBe(10);
    expect($manager->upload($this->admin, $target, array_map($pdf, range(1, 10)), $this->readers))->toHaveCount(10);

    expect(fn () => $manager->upload($this->admin, $target, array_map($pdf, range(11, 21)), $this->readers))
        ->toThrow(DomainRefusal::class, 'Up to 10 PDFs');
    expect(Document::query()->count())->toBe(10);
});

it('still refuses a class subject PDF with no chapter, while a book may sit on the subject itself', function () {
    $file = [['file' => UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\n%%EOF\n"), 'title' => 'A']];

    expect(fn () => app(ElibraryManager::class)->upload($this->admin, ['subject_id' => $this->maths->id], $file, $this->readers))
        ->toThrow(DomainRefusal::class, 'Choose a chapter');

    $book = ($this->start)();
    expect($book->isWholeBook())->toBeTrue();
});

// ------------------------------------------------------------------ start

it('starts a book: not active, uploading, every page row empty, the contents lines saved', function () {
    $book = ($this->start)();

    expect($book->format)->toBe(Document::FORMAT_BOOK)
        ->and($book->book_status)->toBe(Document::BOOK_UPLOADING)
        ->and($book->is_active)->toBeFalse()
        ->and($book->title)->toBe('Maths — Class 5')
        ->and($book->author)->toBe('NCERT')
        ->and($book->page_count)->toBe(5)
        ->and($book->file_path)->toBeNull();

    expect(DocumentPage::query()->where('document_id', $book->id)->orderBy('page_no')->pluck('page_no')->all())->toBe([1, 2, 3, 4, 5])
        ->and(DocumentPage::query()->where('document_id', $book->id)->where('is_contents_page', true)->pluck('page_no')->all())->toBe([2])
        ->and($this->books->missingPages($book))->toBe([1, 2, 3, 4, 5]);

    $lines = DocumentContent::query()->where('document_id', $book->id)->orderBy('sort_order')->get();
    expect($lines->pluck('title')->all())->toBe(['Chapter 1 — Numbers', '1.1 Place value', 'Chapter 2 — Shapes'])
        ->and($lines->pluck('page_no')->all())->toBe([3, 4, 5])
        ->and($lines->pluck('level')->all())->toBe([1, 2, 1])
        ->and($lines->every(fn ($l) => ! $l->is_checked))->toBeTrue();

    // Not shown to readers, and nobody told.
    expect(Document::query()->active()->whereKey($book->id)->exists())->toBeFalse();
    $this->notifier->shouldNotHaveReceived('added');
});

it('refuses a bad book.json with a plain reason', function (array $over, int $pages, string $reason) {
    expect(fn () => ($this->start)($over, $pages))->toThrow(DomainRefusal::class, $reason);
    expect(Document::query()->count())->toBe(0);
})->with([
    'wrong format' => [['format' => 'something-else'], 5, 'is not from a flip book zip'],
    'wrong version' => [['version' => 2], 5, 'version 2. Only version 1'],
    'contents page past the last page' => [['contents' => [['title' => 'Ch 9', 'page' => 6, 'level' => 1]]], 5, 'opens page 6, but the flip book has pages 1 to 5'],
    'contents_pages past the last page' => [['contents_pages' => [9]], 5, 'page 9 is a contents page'],
    'level 3' => [['contents' => [['title' => 'Deep', 'page' => 2, 'level' => 3]]], 5, 'Only 1 (chapter) and 2'],
    'line without a title' => [['contents' => [['title' => ' ', 'page' => 2, 'level' => 1]]], 5, 'has no title'],
    'no pages' => [[], 0, 'has no pages'],
    'more than 500 pages' => [[], 501, 'at most 500 pages'],
]);

it('refuses book.json text that is not JSON', function () {
    expect(fn () => ElibraryBooks::decodeBookJson('{not json'))->toThrow(DomainRefusal::class, 'not valid JSON');
});

it('keeps a book where it is allowed: inside the chapter, the topic of its chapter, and by the ability', function () {
    $topicBook = ($this->start)([], 5, ['subject_id' => $this->science->id, 'chapter_id' => $this->chapter->id, 'topic_id' => $this->topic->id]);
    expect($topicBook->topic_id)->toBe($this->topic->id);

    $other = Chapter::factory()->create(['subject_id' => $this->maths->id, 'name' => 'Other']);
    expect(fn () => ($this->start)([], 5, ['subject_id' => $this->science->id, 'chapter_id' => $other->id]))
        ->toThrow(DomainRefusal::class, 'Choose a chapter of Science');

    // The librarian manages general subjects only.
    expect(fn () => $this->books->start($this->librarian, ['subject_id' => $this->maths->id], $this->readers, bookJson(), 5))
        ->toThrow(HttpException::class);
    expect($this->books->start($this->librarian, ['subject_id' => $this->novel->id], $this->readers, bookJson(), 5)->subject_id)
        ->toBe($this->novel->id);
});

// ------------------------------------------------------------------ pages

it('takes pages 10 at a time, stores them as WebP on the private disk, and refuses 11', function () {
    $book = ($this->start)([], 12);

    expect(fn () => $this->books->addPages($this->admin, $book, bookPages(...range(1, 11))))
        ->toThrow(DomainRefusal::class, 'Up to 10 pages');
    expect($this->books->missingPages($book))->toHaveCount(12);

    $answer = $this->books->addPages($this->admin, $book, bookPages(...range(1, 10)));
    expect($answer)->toBe(['received' => range(1, 10), 'missing' => [11, 12], 'status' => 'uploading']);

    $page = DocumentPage::query()->where('document_id', $book->id)->where('page_no', 3)->firstOrFail();
    expect($page->path)->toBe("smartclass/elibrary/books/{$book->id}/0003.webp")
        ->and($page->width)->toBe(40)->and($page->height)->toBe(60)->and($page->bytes)->toBeGreaterThan(0);
    Storage::disk('local')->assertExists($page->path);

    // Resume: only the missing pages are asked for, and an arrived page is refused.
    expect(fn () => $this->books->addPages($this->admin, $book, bookPages(3)))
        ->toThrow(DomainRefusal::class, 'Page 3 is already uploaded');

    $done = $this->books->addPages($this->admin, $book, bookPages(11, 12));
    expect($done['missing'])->toBe([])->and($done['status'])->toBe('review');
});

it('refuses a page that is not really WebP, a PDF named as a page, an over-size page and a page past the end', function () {
    $book = ($this->start)(['contents' => []], 3);

    $renamed = UploadedFile::fake()->createWithContent('0001.webp', "\x89PNG\r\n\x1a\n".str_repeat("\x00", 40));
    expect(fn () => $this->books->addPages($this->admin, $book, [1 => $renamed]))
        ->toThrow(DomainRefusal::class, 'Page 1 is not a WebP picture');

    $pdf = UploadedFile::fake()->createWithContent('book.pdf', "%PDF-1.4\n%%EOF\n");
    expect(fn () => $this->books->addPages($this->admin, $book, [1 => $pdf]))
        ->toThrow(DomainRefusal::class, '“book.pdf” is not a WebP page');

    // A WebP header with junk after it passes the mark but cannot be read as a picture.
    $riff = UploadedFile::fake()->createWithContent('0001.webp', 'RIFF'.pack('V', 100).'WEBPjunkjunkjunk');
    expect(fn () => $this->books->addPages($this->admin, $book, [1 => $riff]))->toThrow(DomainRefusal::class, 'Page 1 could not be read as a picture');

    ElibrarySetting::current()->forceFill(['max_book_page_kb' => 1])->save();
    $noisy = imagecreatetruecolor(400, 400);
    for ($i = 0; $i < 4000; $i++) {
        imagesetpixel($noisy, random_int(0, 399), random_int(0, 399), random_int(0, 0xFFFFFF));
    }
    ob_start();
    imagewebp($noisy, null, 100);
    $big = UploadedFile::fake()->createWithContent('0002.webp', (string) ob_get_clean());
    expect(fn () => $this->books->addPages($this->admin, $book, [2 => $big]))
        ->toThrow(DomainRefusal::class, 'A page can be at most 1 KB');

    expect(fn () => $this->books->addPages($this->admin, $book, [4 => bookWebp('0004.webp')]))
        ->toThrow(DomainRefusal::class, 'Page 4 is past the end of this flip book');

    // One wrong page keeps none of the batch.
    expect(fn () => $this->books->addPages($this->admin, $book, [1 => bookWebp(), 2 => $renamed]))->toThrow(DomainRefusal::class);
    expect($this->books->missingPages($book))->toBe([1, 2, 3]);
    expect(Storage::disk('local')->allFiles("smartclass/elibrary/books/{$book->id}"))->toBe([]);
});

it('refuses a page 501 even when asked for, and leaves a PDF alone', function () {
    $book = ($this->start)([], 500);
    expect(fn () => $this->books->addPages($this->admin, $book, [501 => bookWebp('0501.webp')]))
        ->toThrow(DomainRefusal::class, 'Page 501 is past the end');

    $pdf = Document::factory()->wholeChapter($this->chapter)->create();
    expect(fn () => $this->books->addPages($this->admin, $pdf, bookPages(1)))->toThrow(DomainRefusal::class, 'This is a PDF');
});

it('lets only whoever manages the book send pages', function () {
    $book = ($this->start)(['contents' => [], 'contents_pages' => []], 2);

    expect(fn () => $this->books->addPages($this->clerk, $book, bookPages(1)))->toThrow(HttpException::class);
    expect(fn () => $this->books->addPages($this->librarian, $book, bookPages(1)))->toThrow(HttpException::class);
});

// ------------------------------------------------------------ save (finish)

it('keeps the book hidden and untold until Save, refuses Save with pages missing or a line not checked', function () {
    $book = ($this->start)([], 5);
    $this->books->addPages($this->admin, $book, bookPages(1, 2, 3));

    expect(fn () => $this->books->finish($this->admin, $book))->toThrow(DomainRefusal::class, '2 pages are not uploaded yet (4, 5)');

    $this->books->addPages($this->admin, $book, bookPages(4, 5));
    expect($book->fresh()->book_status)->toBe(Document::BOOK_REVIEW);

    // Mathematics has no chapters: suggest() ticks every line.
    expect(DocumentContent::query()->where('document_id', $book->id)->where('is_checked', false)->count())->toBe(0);

    DocumentContent::query()->where('document_id', $book->id)->where('page_no', 4)->update(['is_checked' => false]);
    expect(fn () => $this->books->finish($this->admin, $book))
        ->toThrow(DomainRefusal::class, 'This contents line still needs a look: “1.1 Place value”');

    // Switching it on before Save is refused too.
    expect(fn () => app(ElibraryManager::class)->setActive($this->admin, $book->fresh(), true))
        ->toThrow(DomainRefusal::class, 'not ready yet');
    $this->notifier->shouldNotHaveReceived('added');

    DocumentContent::query()->where('document_id', $book->id)->update(['is_checked' => true]);
    $ready = $this->books->finish($this->admin, $book->fresh());

    expect($ready->book_status)->toBe(Document::BOOK_READY)->and($ready->is_active)->toBeTrue();
    expect(Document::query()->active()->whereKey($book->id)->exists())->toBeTrue();
    $this->notifier->shouldHaveReceived('added')->once()->withArgs(fn ($docs) => $docs->pluck('id')->all() === [$book->id]);
});

it('words a ready book’s notification "New book in …" and tells nobody twice', function () {
    $this->app->forgetInstance(ElibraryNotifier::class);
    $this->app->offsetUnset(ElibraryNotifier::class);

    $note = new ElibraryPdfAdded(['subject_id' => 1, 'class_id' => 2, 'chapter_id' => null, 'topic_id' => null], 'Mathematics · Class V', 1, 'Maths — Class 5', true);
    expect($note->body())->toBe('New flip book in Mathematics · Class V: Maths — Class 5')
        ->and($note->toDatabase(new stdClass)['format'])->toBe('book');

    $pdf = new ElibraryPdfAdded(['subject_id' => 1, 'class_id' => 2, 'chapter_id' => 3, 'topic_id' => null], 'Science', 1, 'Worksheet');
    expect($pdf->body())->toBe('Science: Worksheet (PDF)');

    // The real notifier claims the book once.
    $book = Document::factory()->book()->withPages(2)->wholeBook($this->maths)->create(['is_active' => true]);
    app(ElibraryNotifier::class)->added(collect([$book]));
    $first = $book->fresh()->notified_at;
    expect($first)->not->toBeNull();

    app(ElibraryNotifier::class)->added(collect([$book]));
    expect($book->fresh()->notified_at->equalTo($first))->toBeTrue();
});

// ------------------------------------------------------------- contents

it('saves the Check contents table: lines replaced, contents pages re-ticked, links kept inside the subject', function () {
    $book = ($this->start)([], 5, ['subject_id' => $this->science->id, 'chapter_id' => $this->chapter->id]);

    $this->books->saveContents($this->admin, $book, [
        ['title' => 'Fractions', 'printed_page' => '1', 'page' => 2, 'level' => 1, 'chapter_id' => $this->chapter->id, 'is_checked' => true],
        ['title' => 'Adding', 'printed_page' => null, 'page' => 3, 'level' => 2, 'topic_id' => $this->topic->id, 'is_checked' => true],
    ], [1, 5]);

    $lines = DocumentContent::query()->where('document_id', $book->id)->orderBy('sort_order')->get();
    expect($lines)->toHaveCount(2)
        ->and($lines[1]->chapter_id)->toBe($this->chapter->id)
        ->and($lines[1]->topic_id)->toBe($this->topic->id);
    expect(DocumentPage::query()->where('document_id', $book->id)->where('is_contents_page', true)->pluck('page_no')->all())->toBe([1, 5]);

    // A chapter-level book cannot link outside its chapter, nor to another subject.
    $sibling = Chapter::factory()->create(['subject_id' => $this->science->id, 'name' => 'Decimals']);
    $mathsChapter = Chapter::factory()->create(['subject_id' => $this->maths->id, 'name' => 'Numbers']);

    expect(fn () => $this->books->saveContents($this->admin, $book, [['title' => 'X', 'page' => 1, 'level' => 1, 'chapter_id' => $sibling->id]], []))
        ->toThrow(DomainRefusal::class, 'links outside this flip book’s chapter');
    expect(fn () => $this->books->saveContents($this->admin, $book, [['title' => 'X', 'page' => 1, 'level' => 1, 'chapter_id' => $mathsChapter->id]], []))
        ->toThrow(DomainRefusal::class, 'chapter of another book');
    expect(fn () => $this->books->saveContents($this->admin, $book, [['title' => 'X', 'page' => 6, 'level' => 1]], []))
        ->toThrow(DomainRefusal::class, 'opens page 6');
    expect(fn () => $this->books->saveContents($this->admin, $book, [], [6]))
        ->toThrow(DomainRefusal::class, 'A contents page must be one of the flip book’s pages');

    // Nothing changed by the refusals.
    expect(DocumentContent::query()->where('document_id', $book->id)->count())->toBe(2);
});

// -------------------------------------------------------------- add pages

it('adds part 2 after the last page, its contents shifted and to be checked; a ready book stays readable', function () {
    $book = Document::factory()->book()->withPages(150)->wholeBook($this->maths)->create(['is_active' => true, 'notified_at' => now()]);

    $part = $this->books->addPart($this->admin, $book, bookJson([
        'contents_pages' => [1],
        'contents' => [['title' => 'Chapter 9 — Time', 'printed_page' => '140', 'page' => 4, 'level' => 1]],
    ]), 20);

    expect($part['first_page'])->toBe(151)->and($part['missing'])->toBe(range(151, 170));

    $book->refresh();
    expect($book->page_count)->toBe(170)->and($book->book_status)->toBe(Document::BOOK_READY);
    expect(Document::query()->active()->whereKey($book->id)->exists())->toBeTrue();

    $line = DocumentContent::query()->where('document_id', $book->id)->firstOrFail();
    expect($line->page_no)->toBe(154)->and($line->is_checked)->toBeFalse();
    expect(DocumentPage::query()->where('document_id', $book->id)->where('is_contents_page', true)->pluck('page_no')->all())->toBe([151]);

    // Over 500 in all is refused; a second part while pages are missing too.
    expect(fn () => $this->books->addPart($this->admin, $book, bookJson(['contents' => []]), 400))
        ->toThrow(DomainRefusal::class, 'still has pages to upload');

    $this->books->addPages($this->admin, $book, bookPages(...range(151, 160)));
    $this->books->addPages($this->admin, $book, bookPages(...range(161, 170)));
    expect(fn () => $this->books->addPart($this->admin, $book, bookJson(['contents' => []]), 331))
        ->toThrow(DomainRefusal::class, 'it would have 501');
});

// ----------------------------------------------------- PDF-only actions

it('refuses a book’s PDF-only actions with a plain reason, and counts books before removing a chapter or topic', function () {
    $manager = app(ElibraryManager::class);
    $book = Document::factory()->book()->withPages(2)->onTopic($this->topic)->create();

    expect(fn () => $manager->replaceFile($this->admin, $book, UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\n%%EOF\n")))
        ->toThrow(DomainRefusal::class, 'has no file to replace');

    expect(fn () => $manager->removeTopic($this->admin, $this->topic))
        ->toThrow(DomainRefusal::class, 'This topic still has no PDFs and 1 flip book');

    Topic::factory()->create(['chapter_id' => $this->chapter->id]);
    expect(fn () => $manager->removeChapter($this->admin, $this->chapter))
        ->toThrow(DomainRefusal::class, 'This chapter still has 2 topics, no PDFs and 1 flip book');
});
