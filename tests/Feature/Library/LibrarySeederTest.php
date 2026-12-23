<?php

use App\Models\Library\Library;
use App\Models\Library\LibraryBook;
use App\Models\Library\LibraryCopy;
use App\Models\Library\LibraryIssue;
use App\Models\Library\LibraryIssueEvent;
use App\Models\Role;
use App\Models\Staff;
use Database\Seeders\LibrarySeeder;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpLibrary;

/*
| The demonstration library (L-19): two libraries with their own librarian,
| about 150 books each, two months of lending with some of it late - and
| running it again changes nothing.
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 06:00'));
    $this->setUpLibrary();

    foreach (['V', 'VI', 'VII'] as $class) {
        for ($i = 1; $i <= 12; $i++) {
            $this->libraryStudent($class, "Child{$class}{$i}", ['status' => 'ACTIVE']);
        }
    }
});

it('makes two libraries with their own librarians, their books and two months of lending', function () {
    $this->seed(LibrarySeeder::class);

    $primary = Library::query()->where('code', 'P')->firstOrFail();
    $senior = Library::query()->where('code', 'S')->firstOrFail();
    $librarianRole = Role::query()->where('code', 'librarian')->value('id');

    expect($primary->name)->toBe('Primary Library')
        ->and($senior->name)->toBe('Senior Library')
        ->and($primary->classes->pluck('code')->all())->toBe(['V'])
        ->and($senior->classes->pluck('code')->sort()->values()->all())->toBe(['VI', 'VII'])
        ->and($primary->librarians)->toHaveCount(1)
        ->and($senior->librarians)->toHaveCount(1)
        ->and($primary->librarians->first()->id)->not->toBe($senior->librarians->first()->id);

    foreach ([$primary, $senior] as $library) {
        $staff = Staff::query()->findOrFail($library->librarians->first()->id);
        expect($staff->role_id)->toBe($librarianRole)
            ->and($staff->user_id)->not->toBeNull();
    }

    // The clock the test froze is the clock it gets back.
    expect(now()->toDateTimeString())->toBe('2026-10-08 06:00:00');

    // About 150 books in each, 1 to 4 copies a book, across the lists.
    foreach (['P', 'S'] as $code) {
        $library = Library::query()->where('code', $code)->firstOrFail();
        $books = LibraryBook::query()->where('library_id', $library->id)->withCount('copies')->get();

        expect($books->count())->toBeGreaterThan(140)
            ->and($books->min('copies_count'))->toBeGreaterThanOrEqual(1)
            ->and($books->max('copies_count'))->toBeLessThanOrEqual(4)
            ->and($books->pluck('category_id')->filter()->unique()->count())->toBeGreaterThan(10)
            ->and($books->pluck('language_id')->filter()->unique()->count())->toBeGreaterThan(2)
            ->and(LibraryCopy::query()->where('library_id', $library->id)->value('accession_no'))->toStartWith($code.'-');
    }

    // Two months of lending: most back, some out, some late, some more than a month late.
    $issues = LibraryIssue::query()->get();
    $open = $issues->filter->isOpen();
    $late = $open->map->daysLate()->filter();

    expect($issues->count())->toBeGreaterThan(40)
        ->and($issues->min('issued_at')->greaterThanOrEqualTo(Carbon::parse('2026-08-08')->startOfDay()->subDay()))->toBeTrue()
        ->and($issues->max('issued_at')->lessThanOrEqualTo(now()))->toBeTrue()
        ->and($issues->whereNotNull('returned_at')->count())->toBeGreaterThan($open->count())
        ->and($late->filter(fn ($d) => $d >= 5 && $d <= 20)->count())->toBeGreaterThanOrEqual(4)
        ->and($late->filter(fn ($d) => $d > 30)->count())->toBeGreaterThanOrEqual(6)
        ->and($open->filter(fn (LibraryIssue $i) => $i->daysLate() === 0)->count())->toBeGreaterThan(0);

    // Every lending went through the counter's service: an event each, and
    // every copy out is exactly the copies with an open lending.
    expect(LibraryIssueEvent::query()->where('action', 'issued')->count())->toBe($issues->count())
        ->and(LibraryCopy::query()->where('status', 'issued')->pluck('id')->sort()->values()->all())
        ->toBe($open->pluck('library_copy_id')->sort()->values()->all());
});

it('changes nothing the second time', function () {
    $this->seed(LibrarySeeder::class);
    $counts = fn () => [Library::query()->count(), LibraryBook::query()->count(), LibraryCopy::query()->count(), LibraryIssue::query()->count(), Staff::query()->count()];
    $first = $counts();

    $this->seed(LibrarySeeder::class);

    expect($counts())->toBe($first);
});
