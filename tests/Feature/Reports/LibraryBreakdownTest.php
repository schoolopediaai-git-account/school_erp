<?php

use App\Models\Library\LibraryIssue;
use App\Models\Section;
use App\Models\Student;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryMembershipService;
use App\Services\Reports\Breakdowns\LibraryBreakdown;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpLibrary;

/*
| Reports -> Students · class-wise, "Library books": every student on the roll
| as having a book overdue, a book out on time, or no book out - from every
| library, read as the late-books list reads it. Today is 8 Oct 2026.
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-08-20 10:00'));
    $this->setUpLibrary();

    $this->primary = $this->makeLibrary('Primary Library', 'P', ['V', 'VI']);
    $this->senior = $this->makeLibrary('Senior Library', 'S', ['VII']);

    $this->sectionB = Section::create(['school_id' => $this->school->id, 'name' => 'B']);

    $members = app(LibraryMembershipService::class);
    $circulation = app(LibraryCirculationService::class);

    $this->riya = $this->libraryStudent('V', 'Riya');
    $this->tara = $this->libraryStudent('V', 'Tara');
    $this->kabir = $this->libraryStudent('VI', 'Kabir');
    $this->meera = $this->libraryStudent('VI', 'Meera');
    $this->meera->currentEnrollment->update(['section_id' => $this->sectionB->id]);
    $this->zoya = $this->libraryStudent('VII', 'Zoya');

    $copies = $this->bookWithCopies($this->primary, 'Panchatantra', 6)->values();
    $seniorCopy = $this->bookWithCopies($this->senior, 'Wings of Fire', 1)->first();

    // Riya: one book due 4 Sep (late), one due 16 Oct (on time).
    $circulation->issue($members->memberFor($this->primary, $this->riya), [$copies[0]], Carbon::parse('2026-09-04'));
    // Meera: lent and given back on time - nothing out.
    $circulation->issue($members->memberFor($this->primary, $this->meera), [$copies[1]], Carbon::parse('2026-09-04'));
    // Tara: lent by mistake and cancelled - nothing out.
    $mistake = $circulation->issue($members->memberFor($this->primary, $this->tara), [$copies[2]], Carbon::parse('2026-09-04'))->first();
    $circulation->cancel($mistake, 'Wrong student');

    $this->travelTo(Carbon::parse('2026-09-02 10:00'));
    $circulation->return($copies[1]);

    $this->travelTo(Carbon::parse('2026-10-01 10:00'));
    $circulation->issue($members->memberFor($this->primary, $this->riya), [$copies[3]], Carbon::parse('2026-10-16'));
    // Kabir: due 16 Oct. Zoya: due back today - still on time.
    $circulation->issue($members->memberFor($this->primary, $this->kabir), [$copies[4]], Carbon::parse('2026-10-16'));
    $circulation->issue($members->memberFor($this->senior, $this->zoya), [$seniorCopy], Carbon::parse('2026-10-08'));

    $this->travelTo(Carbon::parse('2026-10-08 10:00'));

    $this->breakdown = app(LibraryBreakdown::class);
});

/** @return list<int> */
function lbIds(string $value, ?int $classId = null, ?int $sectionId = null): array
{
    return test()->breakdown->students(auth()->user(), [], $value, $classId, $sectionId)->pluck('students.id')->map(fn ($id) => (int) $id)->all();
}

it('declares its key, label, no filters and the three values with none muted', function () {
    expect($this->breakdown->key())->toBe('library')
        ->and($this->breakdown->label())->toBe('Library books')
        ->and($this->breakdown->filters())->toBe([])
        ->and($this->breakdown->defaults())->toBe([])
        ->and($this->breakdown->values([]))->toBe([
            'overdue' => 'Has a book overdue', 'out' => 'Has a book, on time', 'none' => 'No book out',
        ])
        ->and($this->breakdown->mutedValues())->toBe(['none']);
});

it('counts students by class and by section', function () {
    expect($this->breakdown->counts($this->admin, [], null, null, 'class'))->toEqualCanonicalizing([
        $this->classes['V']->id => ['overdue' => 1, 'none' => 1],
        $this->classes['VI']->id => ['out' => 1, 'none' => 1],
        $this->classes['VII']->id => ['out' => 1],
    ])->and($this->breakdown->counts($this->admin, [], $this->classes['VI']->id, null, 'section'))->toEqualCanonicalizing([
        $this->sectionA->id => ['out' => 1],
        $this->sectionB->id => ['none' => 1],
    ]);
});

it('lists the students in each value', function () {
    expect(lbIds('overdue'))->toBe([$this->riya->id])
        ->and(lbIds('out'))->toBe([$this->kabir->id, $this->zoya->id])
        ->and(lbIds('none'))->toBe([$this->tara->id, $this->meera->id])
        ->and(lbIds('out', $this->classes['VII']->id))->toBe([$this->zoya->id])
        ->and(lbIds('nonsense'))->toBe([]);
});

it('shows books out, overdue and the oldest due date', function () {
    $students = Student::query()->whereIn('id', [$this->riya->id, $this->zoya->id, $this->tara->id])->get();
    $columns = $this->breakdown->listColumns([], $students);

    expect(array_keys($columns))->toBe(['Books out', 'Overdue', 'Oldest due date'])
        ->and($columns['Books out'][$this->riya->id])->toBe('2')
        ->and($columns['Overdue'][$this->riya->id])->toBe('1')
        ->and($columns['Oldest due date'][$this->riya->id])->toBe('04/09/2026')
        ->and($columns['Books out'][$this->zoya->id])->toBe('1')
        ->and($columns['Overdue'][$this->zoya->id])->toBe('0')
        ->and($columns['Oldest due date'][$this->zoya->id])->toBe('08/10/2026')
        ->and($columns['Books out'][$this->tara->id])->toBe('0')
        ->and($columns['Oldest due date'][$this->tara->id])->toBe('—')
        ->and($this->breakdown->listColumns([], []))->toBe(['Books out' => [], 'Overdue' => [], 'Oldest due date' => []]);
});

it('turns a book overdue the day after it was due, and frees the student once it is back', function () {
    $this->travelTo(Carbon::parse('2026-10-09 10:00'));

    expect(lbIds('overdue'))->toBe([$this->riya->id, $this->zoya->id]);

    app(LibraryCirculationService::class)->return(
        LibraryIssue::query()->open()->whereHas('member', fn ($q) => $q->where('student_id', $this->zoya->id))->firstOrFail()->copy,
    );

    expect(lbIds('none'))->toContain($this->zoya->id);
});
