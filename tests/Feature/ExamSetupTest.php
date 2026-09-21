<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Exams\ExamList;
use App\Livewire\Exams\ExamSubjects;
use App\Livewire\Exams\MarkDistribution;
use App\Models\AcademicSession;
use App\Models\Exam;
use App\Models\ExamComponent;
use App\Models\ExamSubject;
use App\Models\Holiday;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\MarkDistributionService;
use App\Services\StudentSubjectService;
use App\Support\Context\SchoolContext;
use App\Support\Exams\MarkPatterns;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| Exam setup (M11-02): exams, the classes that sit them, how each class's
| result is made up (marks distribution), and every paper - with the owner's
| rule that only subjects ticked for Exams on Subjects can have a paper.
|
| Wednesday 9 September 2026. The exam runs Thursday 10th to Sunday 20th, so
| Sunday the 13th sits inside it. Classes VI and VIII are both marked
| Theory 80 + Internal assessment 20.
*/

/** The id of a class's part in an exam, by its name. */
function examPart(Exam $exam, SchoolClass $class, string $title): int
{
    return ExamComponent::query()
        ->where('exam_id', $exam->id)
        ->where('school_class_id', $class->id)
        ->where('title', $title)
        ->value('id');
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $structure = app(AcademicStructureService::class);
    $this->exams = app(ExamService::class);
    $this->marks = app(MarkDistributionService::class);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);

    $subject = fn (array $data) => $structure->saveSubject($data + ['source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33]);

    $this->english = $subject(['code' => 'ENG', 'name' => 'English', 'type' => 'THEORY']);
    $this->science = $subject(['code' => 'SCI', 'name' => 'Science', 'type' => 'BOTH']);
    $this->maths = $subject(['code' => 'MATH', 'name' => 'Mathematics', 'type' => 'THEORY']);
    $this->art = $subject(['code' => 'ART', 'name' => 'Art Education', 'type' => 'PRACTICAL', 'category' => 'CO_SCHOLASTIC']);
    $this->sanskrit = $subject(['code' => 'SANS', 'name' => 'Sanskrit', 'type' => 'THEORY']);
    $this->french = $subject(['code' => 'FR', 'name' => 'French', 'type' => 'THEORY']);
    // Taught, but not examined: ticked everywhere except Exams.
    $this->library = $subject(['code' => 'LIB', 'name' => 'Library', 'type' => 'PRACTICAL', 'modules' => ['timetable', 'attendance']]);

    foreach ([$this->english, $this->science, $this->art, $this->sanskrit, $this->french, $this->library] as $s) {
        $structure->assignSubject($this->eight, $s);
    }

    foreach ([$this->english, $this->science] as $s) {
        $structure->assignSubject($this->six, $s);
    }

    // Maths is examined, but Class VIII does not run it in this test.
    $structure->assignSubject($this->six, $this->maths);

    // Sanskrit or French: one choice, sat side by side.
    $options = app(StudentSubjectService::class);
    $options->setOptional($this->eight, $this->sanskrit, true, 'Third language');
    $options->setOptional($this->eight, $this->french, true, 'Third language');

    $this->principal = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal', 'scope' => 'staff'])->id]);
    $this->teacher = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher', 'scope' => 'staff'])->id]);

    $this->exam = $this->exams->saveExam([
        'name' => 'Half Yearly', 'kind' => 'TERM', 'term' => 1,
        'starts_on' => '2026-09-10', 'ends_on' => '2026-09-20',
        'classes' => [$this->six->id, $this->eight->id],
    ], null, $this->principal->id);

    $this->marks->save($this->exam, [$this->six->id, $this->eight->id], [
        ['title' => 'Theory', 'source' => 'WRITTEN', 'marks' => '80'],
        ['title' => 'Internal assessment', 'source' => 'INTERNAL', 'marks' => '20'],
    ]);

    $this->theory = examPart($this->exam, $this->eight, 'Theory');
    $this->internal = examPart($this->exam, $this->eight, 'Internal assessment');
    $this->parts = fn (SchoolClass $class) => $this->marks->components($this->exam, $class);
});

// ------------------------------------------------------ which subjects

it('lists only subjects ticked for Exams that the class runs', function () {
    $codes = $this->exams->papersFor($this->exam, $this->eight)->pluck('subject.code')->all();

    expect($codes)->toContain('ENG', 'SCI', 'ART', 'SANS', 'FR')
        // Taught in VIII but not ticked for Exams.
        ->not->toContain('LIB')
        // Ticked for Exams but not run by VIII.
        ->not->toContain('MATH');
});

it('refuses a paper for a subject that is not ticked for Exams', function () {
    expect(fn () => $this->exams->includePaper($this->exam, $this->eight, $this->library))
        ->toThrow(RuntimeException::class, 'ticked for Exams on Subjects');
});

it('takes a subject off every exam when its Exams tick is removed', function () {
    $this->exams->savePaper($this->exam, $this->eight, $this->english, ['exam_on' => '2026-09-14']);

    expect($this->exams->papers($this->exam)->count())->toBe(1);

    app(AcademicStructureService::class)->saveSubject([
        'code' => 'ENG', 'name' => 'English', 'type' => 'THEORY', 'modules' => ['timetable'],
    ], $this->english);

    expect($this->exams->papersFor($this->exam, $this->eight)->pluck('subject.code')->all())->not->toContain('ENG')
        ->and($this->exams->papers($this->exam)->count())->toBe(0);

    // The paper is kept, so ticking Exams again brings it back as it was.
    expect(ExamSubject::query()->count())->toBe(1);
});

// ---------------------------------------------------- marks distribution

it('sets one distribution for several classes, in report card order', function () {
    foreach ([$this->six, $this->eight] as $class) {
        $parts = ($this->parts)($class);

        expect($parts->pluck('title')->all())->toBe(['Theory', 'Internal assessment'])
            ->and($parts->pluck('sequence')->all())->toBe([1, 2])
            ->and((int) $parts->sum('marks'))->toBe(100);
    }
});

it('refuses a distribution that does not add up', function (array $rows, string $field, string $message) {
    try {
        $this->marks->save($this->exam, [$this->eight->id], $rows);
        $this->fail('The distribution was saved.');
    } catch (DomainRefusal $e) {
        expect($e->getMessage())->toContain($message)
            ->and($e->field)->toBe($field);
    }
})->with([
    'no parts' => [[['title' => '', 'marks' => '']], 'rows', 'Add at least one part'],
    'a name twice' => [[['title' => 'Theory', 'marks' => '80'], ['title' => 'theory', 'source' => 'INTERNAL', 'marks' => '20']], 'rows.1.title', 'in the list twice'],
    'out of nothing' => [[['title' => 'Theory', 'marks' => '0']], 'rows.0.marks', 'needs its marks'],
    'two written papers' => [[['title' => 'Paper 1', 'source' => 'WRITTEN', 'marks' => '50'], ['title' => 'Paper 2', 'source' => 'WRITTEN', 'marks' => '50']], 'rows.1.source', 'Only one part can be the exam paper'],
    'over 999' => [[['title' => 'Theory', 'marks' => '900'], ['title' => 'Project', 'source' => 'INTERNAL', 'marks' => '200']], 'rows', 'add up to 1100'],
]);

it('brings a part in only from exams every class sits', function () {
    $pt1 = $this->exams->saveExam(['name' => 'Periodic Test 1', 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => '2026-07-20', 'ends_on' => '2026-07-25', 'classes' => [$this->six->id, $this->eight->id]]);
    $pt2 = $this->exams->saveExam(['name' => 'Periodic Test 2', 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => '2026-08-17', 'ends_on' => '2026-08-22', 'classes' => [$this->eight->id]]);

    $carried = fn (array $from, string $bestOf = '') => [
        ['title' => 'Periodic test', 'source' => 'CARRIED', 'marks' => '10', 'from' => $from, 'best_of' => $bestOf],
        ['title' => 'Term exam', 'source' => 'WRITTEN', 'marks' => '90'],
    ];

    expect(fn () => $this->marks->save($this->exam, [$this->six->id], $carried([])))
        ->toThrow(RuntimeException::class, 'tick which ones');

    expect(fn () => $this->marks->save($this->exam, [$this->six->id], $carried([$pt1->id, $pt2->id])))
        ->toThrow(RuntimeException::class, 'Class VI does not sit Periodic Test 2');

    expect(fn () => $this->marks->save($this->exam, [$this->eight->id], $carried([$pt1->id, $pt2->id], '3')))
        ->toThrow(RuntimeException::class, 'Best of is a number from 1 to 2');

    $this->marks->save($this->exam, [$this->eight->id], $carried([$pt1->id, $pt2->id], '1'));
    $part = ($this->parts)($this->eight)->first();

    expect($part->carried_from)->toBe([$pt1->id, $pt2->id])->and($part->best_of)->toBe(1);

    // The best 2 of 2 is all of them.
    $this->marks->save($this->exam, [$this->eight->id], $carried([$pt1->id, $pt2->id], '2'));
    expect(($this->parts)($this->eight)->first()->best_of)->toBeNull();
});

it('keeps a subject’s own numbers while its part survives, and forgets them when it goes', function () {
    $this->exams->savePaper($this->exam, $this->eight, $this->science, ['marks' => [$this->theory => '70', $this->internal => '30']]);

    // Theory is renamed but kept (same id); Internal assessment is dropped.
    $this->marks->save($this->exam, [$this->eight->id], [
        ['id' => $this->theory, 'title' => 'Written exam', 'source' => 'WRITTEN', 'marks' => '80'],
        ['title' => 'Practical', 'source' => 'PRACTICAL', 'marks' => '20'],
    ]);

    $paper = ExamSubject::where('subject_id', $this->science->id)->first();

    expect($paper->marks)->toBe([$this->theory => 70])
        ->and(ExamComponent::find($this->internal))->toBeNull();
});

it('will not re-weight a published exam, and clears a class with its own numbers', function () {
    $this->exams->savePaper($this->exam, $this->eight, $this->english, ['marks' => [$this->internal => '10'], 'exam_on' => '2026-09-14']);
    $this->exams->publish($this->exam);

    expect(fn () => $this->marks->clear($this->exam->fresh(), $this->eight))
        ->toThrow(RuntimeException::class, 'Take it back to draft on Exams');

    $this->marks->clear($this->exams->unpublish($this->exam->fresh()), $this->eight);

    expect(($this->parts)($this->eight))->toBeEmpty()
        ->and(ExamSubject::first()->marks)->toBeNull();
});

it('fills a pattern with the earlier tests of its kind that every class sits', function () {
    $pt1 = $this->exams->saveExam(['name' => 'Periodic Test 1', 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => '2026-07-20', 'ends_on' => '2026-07-25', 'classes' => [$this->six->id, $this->eight->id]]);
    // Only Class VIII sits this one.
    $this->exams->saveExam(['name' => 'Periodic Test 1B', 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => '2026-08-03', 'ends_on' => '2026-08-05', 'classes' => [$this->eight->id]]);
    // After this exam, and in term 2.
    $this->exams->saveExam(['name' => 'Periodic Test 3', 'kind' => 'PERIODIC_TEST', 'term' => 2, 'starts_on' => '2026-11-02', 'ends_on' => '2026-11-06', 'classes' => [$this->six->id, $this->eight->id]]);

    $rows = $this->marks->patternRows($this->exam, 'cbse-6-8-term', collect([$this->six, $this->eight]));

    expect(array_column($rows, 'title'))->toBe(['Periodic test', 'Notebook', 'Subject enrichment', 'Term exam'])
        ->and(array_sum(array_column($rows, 'marks')))->toBe(100)
        ->and($rows[0]['from'])->toBe([(string) $pt1->id]);

    // Best of 2 with a single test to bring in is just that test.
    $nine10 = $this->marks->patternRows($this->exam, 'cbse-9-10', collect([$this->six, $this->eight]));
    expect($nine10[0]['best_of'])->toBe('');
});

it('ships only patterns that would save', function () {
    foreach (MarkPatterns::all() as $key => $pattern) {
        $titles = array_map('mb_strtolower', array_column($pattern['components'], 'title'));

        expect($pattern['name'])->not->toBeEmpty()
            ->and($titles)->toBe(array_values(array_unique($titles)))
            ->and(array_sum(array_column($pattern['components'], 'marks')))->toBeLessThanOrEqual(999)
            ->and(count(array_filter($pattern['components'], fn ($c) => $c['source'] === 'WRITTEN')))->toBeLessThanOrEqual(1);

        foreach ($pattern['components'] as $component) {
            expect($component['source'])->toBeIn(ExamComponent::SOURCES, $key)
                ->and($component['marks'])->toBeGreaterThanOrEqual(1);

            if ($component['source'] === 'CARRIED') {
                expect($component['from_kind'] ?? null)->toBeIn(Exam::KINDS, $key);
            }
        }
    }
});

it('lists the school’s own board’s patterns first', function () {
    expect(array_key_first(MarkPatterns::options('ICSE')))->toBe('icse-9-10')
        ->and(array_key_first(MarkPatterns::options('CBSE')))->toBe('cbse-6-8-term')
        ->and(array_keys(MarkPatterns::options('STATE')))->toContain('term-with-tests', 'written-100');
});

// ------------------------------------------------------------ the marks

it('marks a new paper the way its class is', function () {
    $paper = $this->exams->includePaper($this->exam, $this->eight, $this->science)->load('subject');

    expect($paper->hasOwnMarks())->toBeFalse()
        ->and($paper->totalFor(($this->parts)($this->eight)))->toBe(100);
});

it('keeps only the numbers where a subject differs from its class', function () {
    $paper = $this->exams->savePaper($this->exam, $this->eight, $this->science, [
        'marks' => [$this->theory => '80', $this->internal => '30'],
    ])->load('subject');

    expect($paper->marks)->toBe([$this->internal => 30])
        ->and($paper->totalFor(($this->parts)($this->eight)))->toBe(110);
});

it('holds no marks at all for a graded subject', function () {
    $paper = $this->exams->savePaper($this->exam, $this->eight, $this->art, ['marks' => [$this->theory => '50']])->load('subject');

    expect($paper->marks)->toBeNull()
        ->and($paper->totalFor(($this->parts)($this->eight)))->toBe(0);
});

it('refuses marks that are not a whole number', function () {
    expect(fn () => $this->exams->savePaper($this->exam, $this->eight, $this->english, ['marks' => [$this->theory => '80.5']]))
        ->toThrow(RuntimeException::class, 'whole number from 0 to 999');
});

it('works out the pass marks from the subject’s percentage, rounding up', function () {
    // Theory 60 + Internal assessment 20 = 80, and 33% of 80 is 26.4.
    $paper = $this->exams->savePaper($this->exam, $this->eight, $this->english, ['marks' => [$this->theory => '60']])->load('subject');

    expect($paper->passMarksFor(($this->parts)($this->eight)))->toBe(27);
});

// ---------------------------------------------------------- the dates

it('refuses a paper dated outside the exam', function () {
    expect(fn () => $this->exams->savePaper($this->exam, $this->eight, $this->english, ['exam_on' => '2026-09-25']))
        ->toThrow(RuntimeException::class, 'runs from');
});

it('refuses a paper on a Sunday or a declared holiday', function () {
    expect(fn () => $this->exams->savePaper($this->exam, $this->eight, $this->english, ['exam_on' => '2026-09-13']))
        ->toThrow(RuntimeException::class, 'weekly holiday');

    Holiday::create(['school_id' => $this->school->id, 'date' => '2026-09-15', 'name' => 'Ganesh Chaturthi']);

    expect(fn () => $this->exams->savePaper($this->exam, $this->eight, $this->english, ['exam_on' => '2026-09-15']))
        ->toThrow(RuntimeException::class, 'Ganesh Chaturthi');
});

it('refuses two papers for one class at the same time', function () {
    $this->exams->savePaper($this->exam, $this->eight, $this->english, ['exam_on' => '2026-09-14', 'starts_at' => '09:00', 'ends_at' => '12:00']);

    expect(fn () => $this->exams->savePaper($this->exam, $this->eight, $this->science, ['exam_on' => '2026-09-14', 'starts_at' => '11:00', 'ends_at' => '13:00']))
        ->toThrow(RuntimeException::class, 'already sits English');

    // Straight after is fine.
    $this->exams->savePaper($this->exam, $this->eight, $this->science, ['exam_on' => '2026-09-14', 'starts_at' => '12:00', 'ends_at' => '13:00']);
    expect(ExamSubject::count())->toBe(2);
});

it('lets two subjects of one option group share a slot', function () {
    $this->exams->savePaper($this->exam, $this->eight, $this->sanskrit, ['exam_on' => '2026-09-16', 'starts_at' => '09:00', 'ends_at' => '12:00']);
    $this->exams->savePaper($this->exam, $this->eight, $this->french, ['exam_on' => '2026-09-16', 'starts_at' => '09:00', 'ends_at' => '12:00']);

    expect(ExamSubject::whereNotNull('exam_on')->count())->toBe(2);
});

it('lets two classes sit at the same time', function () {
    $this->exams->savePaper($this->exam, $this->eight, $this->english, ['exam_on' => '2026-09-14', 'starts_at' => '09:00', 'ends_at' => '12:00']);
    $this->exams->savePaper($this->exam, $this->six, $this->science, ['exam_on' => '2026-09-14', 'starts_at' => '09:00', 'ends_at' => '12:00']);

    expect(ExamSubject::count())->toBe(2);
});

it('wants both times or neither, the right way round, and a date to go with them', function () {
    expect(fn () => $this->exams->savePaper($this->exam, $this->eight, $this->english, ['exam_on' => '2026-09-14', 'starts_at' => '09:00']))
        ->toThrow(RuntimeException::class, 'start and an end');

    expect(fn () => $this->exams->savePaper($this->exam, $this->eight, $this->english, ['exam_on' => '2026-09-14', 'starts_at' => '12:00', 'ends_at' => '09:00']))
        ->toThrow(RuntimeException::class, 'end after it starts');

    expect(fn () => $this->exams->savePaper($this->exam, $this->eight, $this->english, ['starts_at' => '09:00', 'ends_at' => '12:00']))
        ->toThrow(RuntimeException::class, 'needs a date');
});

// ---------------------------------------------------------- the exam

it('keeps an exam inside the session', function () {
    expect(fn () => $this->exams->saveExam([
        'name' => 'Annual', 'starts_on' => '2027-04-02', 'ends_on' => '2027-04-10', 'classes' => [$this->six->id],
    ]))->toThrow(RuntimeException::class, 'inside the 2026-27 session');
});

it('refuses a typed code another exam uses, and numbers a made one', function () {
    expect(fn () => $this->exams->saveExam([
        'name' => 'Something', 'code' => 'HALF_YEARLY', 'starts_on' => '2026-10-01', 'ends_on' => '2026-10-02', 'classes' => [$this->six->id],
    ]))->toThrow(RuntimeException::class, 'already uses the code');

    $again = $this->exams->saveExam([
        'name' => 'Half Yearly', 'starts_on' => '2026-10-01', 'ends_on' => '2026-10-02', 'classes' => [$this->six->id],
    ]);

    expect($this->exam->code)->toBe('HALF_YEARLY')->and($again->code)->toBe('HALF_YEARLY_2');
});

it('will not take a class out of an exam while it has papers', function () {
    $this->exams->includePaper($this->exam, $this->eight, $this->english);

    expect(fn () => $this->exams->saveExam([
        'name' => 'Half Yearly', 'starts_on' => '2026-09-10', 'ends_on' => '2026-09-20', 'classes' => [$this->six->id],
    ], $this->exam))->toThrow(RuntimeException::class, 'Class VIII has 1 paper');
});

it('drops the distribution of a class that no longer sits the exam', function () {
    $this->exams->saveExam([
        'name' => 'Half Yearly', 'starts_on' => '2026-09-10', 'ends_on' => '2026-09-20', 'classes' => [$this->eight->id],
    ], $this->exam);

    expect(($this->parts)($this->six))->toBeEmpty()->and(($this->parts)($this->eight))->toHaveCount(2);
});

it('will not move an exam off the days its papers are dated', function () {
    $this->exams->savePaper($this->exam, $this->eight, $this->english, ['exam_on' => '2026-09-18']);

    expect(fn () => $this->exams->saveExam([
        'name' => 'Half Yearly', 'starts_on' => '2026-09-10', 'ends_on' => '2026-09-16',
        'classes' => [$this->six->id, $this->eight->id],
    ], $this->exam))->toThrow(RuntimeException::class, 'outside those days');
});

// -------------------------------------------------------- publishing

it('will not put a date sheet out until every class is marked, dated and worth something', function () {
    $this->marks->clear($this->exam, $this->six);
    expect(fn () => $this->exams->publish($this->exam))->toThrow(RuntimeException::class, 'Class VI has no marks distribution');

    $this->marks->save($this->exam, [$this->six->id], [['title' => 'Theory', 'source' => 'WRITTEN', 'marks' => '100']]);
    expect(fn () => $this->exams->publish($this->exam))->toThrow(RuntimeException::class, 'No subjects are set');

    $this->exams->includePaper($this->exam, $this->eight, $this->english);
    expect(fn () => $this->exams->publish($this->exam))->toThrow(RuntimeException::class, 'no date yet');

    $this->exams->savePaper($this->exam, $this->eight, $this->english, ['marks' => [$this->theory => '0', $this->internal => '0'], 'exam_on' => '2026-09-14']);
    expect(fn () => $this->exams->publish($this->exam))->toThrow(RuntimeException::class, 'out of 0 marks');

    $this->exams->savePaper($this->exam, $this->eight, $this->english, ['exam_on' => '2026-09-14']);
    // A graded paper needs a date but no marks.
    $this->exams->savePaper($this->exam, $this->eight, $this->art, ['exam_on' => '2026-09-15']);

    expect($this->exams->publish($this->exam, $this->principal->id)->isPublished())->toBeTrue();
});

it('needs no date for a result with nothing to sit', function () {
    $this->marks->save($this->exam, [$this->six->id, $this->eight->id], [
        ['title' => 'Project', 'source' => 'INTERNAL', 'marks' => '50'],
    ]);

    $this->exams->includePaper($this->exam, $this->eight, $this->english);

    expect($this->exams->publish($this->exam)->isPublished())->toBeTrue();
});

it('will not remove an exam whose date sheet is out', function () {
    $this->exams->savePaper($this->exam, $this->eight, $this->english, ['exam_on' => '2026-09-14']);
    $this->exams->publish($this->exam);

    expect(fn () => $this->exams->deleteExam($this->exam->fresh()))->toThrow(RuntimeException::class, 'back to draft');

    $this->exams->deleteExam($this->exams->unpublish($this->exam->fresh()));
    // Removed from every list, kept in the database - papers and all.
    expect(Exam::count())->toBe(0)
        ->and(Exam::withTrashed()->count())->toBe(1)
        ->and(ExamSubject::count())->toBe(1);
});

// ------------------------------------------------------------- copying

it('copies papers to another class by part name, leaving a clashing date to set', function () {
    $this->exams->savePaper($this->exam, $this->eight, $this->english, ['marks' => [$this->internal => '30'], 'exam_on' => '2026-09-14', 'starts_at' => '09:00', 'ends_at' => '12:00']);
    $this->exams->savePaper($this->exam, $this->eight, $this->science, ['exam_on' => '2026-09-16', 'starts_at' => '09:00', 'ends_at' => '12:00']);

    // Class VI already sits Maths in English's slot.
    $this->exams->savePaper($this->exam, $this->six, $this->maths, ['exam_on' => '2026-09-14', 'starts_at' => '10:00', 'ends_at' => '11:00']);

    $result = $this->exams->copyPapers($this->exam, $this->eight, [$this->six->id], true);

    // English and Science go across (VI does not run Art, Sanskrit or French).
    expect($result)->toBe(['copied' => 2, 'undated' => 1]);

    $sixParts = ($this->parts)($this->six);
    $english = ExamSubject::where('school_class_id', $this->six->id)->where('subject_id', $this->english->id)->with('subject')->first();
    $science = ExamSubject::where('school_class_id', $this->six->id)->where('subject_id', $this->science->id)->with('subject')->first();

    expect($english->marks)->toBe([examPart($this->exam, $this->six, 'Internal assessment') => 30])
        ->and($english->totalFor($sixParts))->toBe(110)
        ->and($english->exam_on)->toBeNull()
        ->and($science->totalFor($sixParts))->toBe(100)
        ->and($science->exam_on->toDateString())->toBe('2026-09-16');
});

// ------------------------------------------------------------- screens

it('opens exam setup for the principal and not for a teacher', function () {
    foreach (['/exams', '/exams/subjects', '/exams/marks'] as $page) {
        $this->actingAs($this->principal)->get($page)->assertOk();
        $this->actingAs($this->teacher)->get($page)->assertForbidden();
    }

    $this->actingAs($this->principal)->get('/exams/marks?exam='.$this->exam->id)
        ->assertSee('Internal assessment');
});

it('adds an exam from the Exams screen, and marks a wrong date where it was typed', function () {
    Livewire::actingAs($this->principal)->test(ExamList::class)
        ->call('compose')
        ->set('form.name', 'Periodic Test 2')
        ->set('form.kind', 'PERIODIC_TEST')
        ->set('form.starts_on', '2026-11-10')
        ->set('form.ends_on', '2026-11-05')
        ->set('form.classes', [(string) $this->six->id])
        ->call('save')
        ->assertHasErrors('form.ends_on');

    Livewire::actingAs($this->principal)->test(ExamList::class)
        ->call('compose')
        ->set('form.name', 'Periodic Test 2')
        ->set('form.kind', 'PERIODIC_TEST')
        ->set('form.starts_on', '2026-11-10')
        ->set('form.ends_on', '2026-11-14')
        ->set('form.classes', [(string) $this->six->id])
        ->call('save')
        ->assertHasNoErrors();

    expect(Exam::where('code', 'PERIODIC_TEST_2')->exists())->toBeTrue();
});

it('sets one class at a time on the Marks distribution screen, and copies it on', function () {
    $screen = Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->exam->id, 'class' => $this->six->id])
        ->test(MarkDistribution::class)
        ->assertSet('rows.0.title', 'Theory')
        ->set('rows.1.marks', '0')
        ->call('save')
        ->assertHasErrors('rows.1.marks');

    $screen->call('usePattern', 'written-100')
        ->assertSet('rows.0.title', 'Written exam')
        ->assertSet('rows.0.marks', '100')
        ->call('save')
        ->assertHasNoErrors();

    $parts = ($this->parts)($this->six);
    expect($parts->pluck('title')->all())->toBe(['Written exam'])
        ->and($parts->first()->pattern)->toBe('written-100');

    $screen->set('copyTo', [(string) $this->eight->id])->call('copy')->assertHasNoErrors();

    expect(($this->parts)($this->eight)->pluck('title')->all())->toBe(['Written exam']);
});

it('opens on the first class with nothing set, and ticks earlier tests for a part brought in', function () {
    $pt1 = $this->exams->saveExam(['name' => 'Periodic Test 1', 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => '2026-07-20', 'ends_on' => '2026-07-25', 'classes' => [$this->six->id, $this->eight->id]]);
    $this->marks->clear($this->exam, $this->eight);

    Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->exam->id])
        ->test(MarkDistribution::class)
        ->assertSet('classId', $this->eight->id)
        ->assertSet('rows', [])
        ->assertSee('Suggested', false)
        ->call('startBlank')
        ->set('rows.0.source', 'CARRIED')
        ->assertSet('rows.0.from', [(string) $pt1->id]);
});

it('copies a distribution only to classes that sit its tests', function () {
    $pt1 = $this->exams->saveExam(['name' => 'Periodic Test 1', 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => '2026-07-20', 'ends_on' => '2026-07-25', 'classes' => [$this->eight->id]]);

    $this->marks->save($this->exam, [$this->eight->id], [
        ['title' => 'Periodic test', 'source' => 'CARRIED', 'marks' => '20', 'from' => [$pt1->id]],
        ['title' => 'Theory', 'source' => 'WRITTEN', 'marks' => '80'],
    ]);

    expect(fn () => $this->marks->copyTo($this->exam, $this->eight, [$this->six->id]))
        ->toThrow(RuntimeException::class, 'Class VI does not sit Periodic Test 1');

    expect(fn () => $this->marks->copyTo($this->exam, $this->eight, [$this->eight->id]))
        ->toThrow(RuntimeException::class, 'Tick the classes to copy to');
});

it('suggests the pattern made for the class being set', function () {
    $seven = MarkPatterns::ordered('CBSE', 'VII');
    $eleven = MarkPatterns::ordered('ICSE', 'XI');

    expect(array_key_first($seven))->toBe('cbse-6-8-term')
        ->and($seven['cbse-6-8-term']['suggested'])->toBeTrue()
        ->and($seven['cbse-9-10']['suggested'])->toBeFalse()
        ->and(array_key_first($eleven))->toBe('isc-11-12')
        // Another board's pattern for the same classes is never "suggested".
        ->and($eleven['cbse-11-12']['suggested'])->toBeFalse();
});

it('puts a subject in the exam, saves its own marks, and shows a refusal on that row', function () {
    $science = $this->science->id;

    $screen = Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->exam->id, 'class' => $this->eight->id])
        ->test(ExamSubjects::class)
        ->assertSee('English')
        ->assertDontSee('Library')
        ->call('toggle', $science)
        // Blank: marked the way the class is.
        ->assertSet("papers.{$science}.marks.{$this->theory}", '');

    $screen->set("papers.{$science}.marks.{$this->theory}", '70')
        ->set("papers.{$science}.marks.{$this->internal}", '30')
        ->set("papers.{$science}.exam_on", '2026-09-16')
        ->set("papers.{$science}.starts_at", '09:00')
        ->set("papers.{$science}.ends_at", '12:00')
        ->call('savePaper', $science)
        ->assertHasNoErrors();

    $paper = ExamSubject::where('subject_id', $science)->first();
    expect($paper->marks)->toBe([$this->theory => 70, $this->internal => 30])
        ->and($paper->exam_on->toDateString())->toBe('2026-09-16');

    $screen->set("papers.{$science}.exam_on", '2026-09-13')
        ->call('savePaper', $science)
        ->assertHasErrors("papers.{$science}.exam_on");

    // The typed value stays to be corrected; the saved one is untouched.
    expect(ExamSubject::where('subject_id', $science)->first()->exam_on->toDateString())->toBe('2026-09-16');
});
