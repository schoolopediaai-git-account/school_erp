<?php

use App\Exceptions\DomainRefusal;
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
use App\Services\SmartClass\ElibraryBookLinks;
use App\Services\SmartClass\ElibraryNotifier;
use App\Support\Access\ElibraryScope;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
| Linking a flip book's contents to E-library chapters and topics
| (docs/design/elibrary-flipbook-plan.md 5.3, 14.2): suggest() by number and
| name, Make chapters from contents, and a chapter-level book kept inside its
| chapter.
|
| E-library class V: Mathematics has chapters "1 Numbers" (topic "1.1 Place
| value", "Counting") and "2 Shapes"; English has no chapters.
*/

beforeEach(function () {
    $school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $role = fn (string $code) => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => 'staff']);
    $this->admin = User::factory()->create(['role_id' => $role('admin')->id]);
    $this->clerk = User::factory()->create(['role_id' => $role('clerk')->id]);

    $five = ElibraryClass::factory()->create(['name' => 'Class V']);
    $this->maths = Subject::factory()->inClass($five)->create(['name' => 'Mathematics']);
    $this->english = Subject::factory()->inClass($five)->create(['name' => 'English']);

    $this->numbers = Chapter::factory()->create(['subject_id' => $this->maths->id, 'number' => '1', 'name' => 'Numbers', 'sort_order' => 1]);
    $this->shapes = Chapter::factory()->create(['subject_id' => $this->maths->id, 'number' => '2', 'name' => 'Shapes', 'sort_order' => 2]);
    $this->placeValue = Topic::factory()->create(['chapter_id' => $this->numbers->id, 'name' => '1.1 Place value', 'sort_order' => 1]);
    $this->counting = Topic::factory()->create(['chapter_id' => $this->numbers->id, 'name' => 'Counting', 'sort_order' => 2]);

    app(ParentScope::class)->forget();
    app(ElibraryScope::class)->forget();
    app(RoleAbilities::class)->forget();
    $this->app->instance(ElibraryNotifier::class, Mockery::spy(ElibraryNotifier::class));

    $this->links = app(ElibraryBookLinks::class);

    $this->lines = function (Document $book, array $lines): void {
        foreach ($lines as $i => [$title, $page, $level]) {
            DocumentContent::create([
                'document_id' => $book->id, 'title' => $title, 'printed_page' => (string) $page,
                'page_no' => $page, 'level' => $level, 'sort_order' => $i + 1, 'is_checked' => false,
            ]);
        }
    };
    $this->linesOf = fn (Document $book) => DocumentContent::query()->where('document_id', $book->id)->orderBy('sort_order')->get();
});

it('splits a contents title into its number and name', function (string $title, ?string $number, string $name) {
    expect(ElibraryBookLinks::splitTitle($title))->toBe([$number, $name]);
})->with([
    ['Chapter 1 — Numbers', '1', 'Numbers'],
    ['Ch. 3: Fractions', '3', 'Fractions'],
    ['Lesson 12 Time', '12', 'Time'],
    ['3. Fractions', '3', 'Fractions'],
    ['1.1 Place value', '1.1', 'Place value'],
    ['Preface', null, 'Preface'],
    ['Chapter 4', '4', ''],
]);

it('links number and name as checked, name only or number only as needs a look, nothing as unlinked', function () {
    $book = Document::factory()->book()->withPages(20)->wholeBook($this->maths)->create();
    ($this->lines)($book, [
        ['Chapter 1 — Numbers', 3, 1],     // number + name -> ✅
        ['1.1 Place value', 4, 2],         // topic: number + name -> ✅
        ['Counting', 5, 2],                // topic: name only -> ⚠️
        ['Shapes', 8, 1],                  // name only -> ⚠️
        ['Chapter 2 — Circles', 10, 1],    // number only -> ⚠️
        ['Answers', 18, 1],                // nothing
        ['Odd part', 19, 2],               // its chapter line is not linked -> nothing
    ]);

    $this->links->suggest($book);
    $lines = ($this->linesOf)($book);

    expect($lines->map(fn ($l) => [$l->chapter_id, $l->topic_id, $l->is_checked])->all())->toBe([
        [$this->numbers->id, null, true],
        [$this->numbers->id, $this->placeValue->id, true],
        [$this->numbers->id, $this->counting->id, false],
        [$this->shapes->id, null, false],
        [$this->shapes->id, null, false],
        [null, null, false],
        [null, null, false],
    ]);

    // A line already linked is left alone on the next run.
    $lines[5]->forceFill(['chapter_id' => $this->numbers->id, 'is_checked' => true])->save();
    $this->links->suggest($book);
    expect(($this->linesOf)($book)[5]->chapter_id)->toBe($this->numbers->id);
});

it('ticks every line when the subject has no chapters at all', function () {
    $book = Document::factory()->book()->withPages(10)->wholeBook($this->english)->create();
    ($this->lines)($book, [['Unit 1 Poems', 2, 1], ['A poem', 3, 2]]);

    $this->links->suggest($book);

    expect(($this->linesOf)($book)->every(fn ($l) => $l->is_checked && $l->chapter_id === null))->toBeTrue();
});

it('keeps a chapter-level book inside its chapter', function () {
    $book = Document::factory()->book()->withPages(10)->wholeChapter($this->numbers)->create();
    ($this->lines)($book, [['Chapter 2 — Shapes', 2, 1], ['Chapter 1 — Numbers', 3, 1]]);

    $this->links->suggest($book);
    $lines = ($this->linesOf)($book);

    expect($lines[0]->chapter_id)->toBeNull()
        ->and($lines[1]->chapter_id)->toBe($this->numbers->id)->and($lines[1]->is_checked)->toBeTrue();
    expect($this->links->canMakeChapters($book))->toBeFalse();
});

it('makes chapters and topics from the contents of a whole book on a subject with none, linked and checked', function () {
    $book = Document::factory()->book()->withPages(30)->wholeBook($this->english)->create();
    ($this->lines)($book, [
        ['Chapter 1 — Poems', 3, 1],
        ['1.1 The rain', 4, 2],
        ['1.2 The sun', 6, 2],
        ['Chapter 2 — Stories', 10, 1],
    ]);

    expect($this->links->canMakeChapters($book))->toBeTrue();
    expect(fn () => $this->links->makeChapters($this->clerk, $book))->toThrow(HttpException::class);

    expect($this->links->makeChapters($this->admin, $book))->toBe(2);

    $chapters = Chapter::query()->where('subject_id', $this->english->id)->orderBy('sort_order')->get();
    expect($chapters->map(fn ($c) => [$c->number, $c->name])->all())->toBe([['1', 'Poems'], ['2', 'Stories']]);
    expect(Topic::query()->where('chapter_id', $chapters[0]->id)->orderBy('sort_order')->pluck('name')->all())->toBe(['1.1 The rain', '1.2 The sun']);

    $lines = ($this->linesOf)($book);
    expect($lines->every(fn ($l) => $l->is_checked && $l->chapter_id !== null))->toBeTrue()
        ->and($lines[1]->topic_id)->not->toBeNull();

    // Now the subject has chapters: not offered again.
    expect($this->links->canMakeChapters($book))->toBeFalse();
    expect(fn () => $this->links->makeChapters($this->admin, $book))->toThrow(DomainRefusal::class, 'already has chapters');
});
