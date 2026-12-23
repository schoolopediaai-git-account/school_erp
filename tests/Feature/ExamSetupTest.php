<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Exams\ExamList;
use App\Livewire\Exams\ExamSubjects;
use App\Livewire\Exams\MarkDistribution;
use App\Models\AcademicSession;
use App\Models\AdmitCardSchedule;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamComponent;
use App\Models\ExamSubject;
use App\Models\Holiday;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\MarkDistributionService;
use App\Services\StudentSubjectService;
use App\Support\Context\SchoolContext;
use App\Support\Exams\ExamSteps;
use App\Support\Exams\MarkPatterns;
use App\Support\Lookups\LookupBehaviours;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| Exam setup (M11-02): exams, the classes that sit them, how each class's
| result is made up (marks distribution), and every paper - with the owner's
| rule that only subjects ticked for Exams on Subjects can have a paper.
|
| Wednesday 9 September 2026. The exam has no days of its own: they are its
| date sheet's, so it has none until a paper is dated. Classes VI and VIII
| are both marked Theory 80 + Internal assessment 20.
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
    // 0 is a part only some subjects have (Exam subjects); a split of nothing but that is refused.
    'out of nothing' => [[['title' => 'Theory', 'marks' => '0']], 'rows', 'At least one part needs marks'],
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

it('will not re-weight a class whose marks are entered, and clears one with its own numbers', function () {
    $this->exams->savePaper($this->exam, $this->eight, $this->english, ['marks' => [$this->internal => '10']]);

    // A mark entered for Class VI: its parts stay as they are.
    DB::table('exam_marks')->insert([
        'school_id' => $this->school->id, 'exam_id' => $this->exam->id, 'school_class_id' => $this->six->id,
        'subject_id' => $this->english->id, 'student_id' => Student::factory()->create(['school_id' => $this->school->id])->id,
        'exam_component_id' => examPart($this->exam, $this->six, 'Theory'), 'marks' => 50, 'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(fn () => $this->marks->clear($this->exam, $this->six))
        ->toThrow(RuntimeException::class, 'Marks are already entered for Class VI')
        ->and(fn () => $this->marks->save($this->exam, [$this->six->id, $this->eight->id], [['title' => 'Theory', 'marks' => '100']]))
        ->toThrow(RuntimeException::class, 'Marks are already entered for Class VI');

    // Class VIII has none: it can change, and its subjects' own numbers go.
    $this->marks->clear($this->exam, $this->eight);

    expect(($this->parts)($this->eight))->toBeEmpty()
        ->and(ExamSubject::first()->marks)->toBeNull();
});

it('fills a pattern with the earlier tests of its kind that every class sits', function () {
    $pt1 = $this->exams->saveExam(['name' => 'Periodic Test 1', 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => '2026-07-20', 'ends_on' => '2026-07-25', 'classes' => [$this->six->id, $this->eight->id]]);
    // Only Class VIII sits this one.
    $this->exams->saveExam(['name' => 'Periodic Test 1B', 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => '2026-08-03', 'ends_on' => '2026-08-05', 'classes' => [$this->eight->id]]);
    // After this exam, and in term 2.
    $pt3 = $this->exams->saveExam(['name' => 'Periodic Test 3', 'kind' => 'PERIODIC_TEST', 'term' => 2, 'starts_on' => '2026-11-02', 'ends_on' => '2026-11-06', 'classes' => [$this->six->id, $this->eight->id]]);

    // An exam's days are its date sheet's; set them as dated papers would.
    foreach ([[$pt1, '2026-07-20'], [Exam::where('name', 'Periodic Test 1B')->sole(), '2026-08-03'], [$pt3, '2026-11-02'], [$this->exam, '2026-09-14']] as [$exam, $on]) {
        $exam->update(['starts_on' => $on, 'ends_on' => $on]);
    }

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

it('takes the pass marks from the subject, never from the marks distribution', function () {
    // No pass marks set yet: nobody passes or fails.
    $paper = $this->exams->includePaper($this->exam, $this->eight, $this->english)->load('subject');
    expect($paper->passMarksFor(($this->parts)($this->eight)))->toBeNull();

    // A number left on the class from before is not read (owner, 2026-09-30).
    $this->marks->save($this->exam, [$this->eight->id], [
        ['part' => 'THEORY', 'marks' => '80'],
        ['part' => 'INTERNAL', 'marks' => '20'],
    ], null, '40');
    expect($paper->fresh()->load('subject')->passMarksFor(($this->parts)($this->eight)))->toBeNull();

    // The subject's own, from Settings -> Subjects.
    $this->english->update(['theory_pass_marks' => 33]);
    expect($paper->fresh()->load('subject')->passMarksFor(($this->parts)($this->eight)))->toBe(33);
});

// ---------------------------------------------------------- the dates

it('refuses a paper dated outside the session', function () {
    expect(fn () => $this->exams->savePaper($this->exam, $this->eight, $this->english, ['exam_on' => '2027-04-05']))
        ->toThrow(RuntimeException::class, 'outside the 2026-27 session');
});

it('takes the exam’s days from its date sheet', function () {
    // Nothing asks for them: a new exam has no days until a paper is dated.
    expect($this->exam->fresh()->starts_on)->toBeNull()
        ->and($this->exam->fresh()->dateLabel())->toBe('Dates not set yet');

    $this->exams->savePaper($this->exam, $this->eight, $this->english, ['exam_on' => '2026-09-25']);
    $this->exams->savePaper($this->exam, $this->six, $this->english, ['exam_on' => '2026-09-16']);

    $exam = $this->exam->fresh();
    expect($exam->starts_on->toDateString())->toBe('2026-09-16')
        ->and($exam->ends_on->toDateString())->toBe('2026-09-25');

    // The last paper taken out, the exam has no days again.
    $this->exams->excludePaper($this->exam, $this->eight, $this->english);
    expect($this->exam->fresh()->ends_on->toDateString())->toBe('2026-09-16');

    $this->exams->excludePaper($this->exam, $this->six, $this->english);
    expect($this->exam->fresh()->starts_on)->toBeNull();
});

it('lets two streams sit their own subjects at the same time, and refuses a student’s two at once', function () {
    // XI Arts and XI Commerce (owner, 2026-12-07): two optional subjects, no shared group.
    $options = app(StudentSubjectService::class);
    $options->setOptional($this->eight, $this->sanskrit, true, null);
    $options->setOptional($this->eight, $this->french, true, null);

    $enrol = function (string $name) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $this->eight->id, 'section_id' => null, 'roll_no' => 1, 'status' => 'ACTIVE',
        ]);

        return $student;
    };
    $options->choose($enrol('Asha'), [$this->sanskrit->id]);
    $options->choose($enrol('Bilal'), [$this->french->id]);

    $slot = ['exam_on' => '2026-09-14', 'starts_at' => '10:00', 'ends_at' => '13:00'];
    $this->exams->savePaper($this->exam, $this->eight, $this->sanskrit, $slot);
    $this->exams->savePaper($this->exam, $this->eight, $this->french, $slot);
    expect(ExamSubject::query()->whereNotNull('starts_at')->count())->toBe(2);

    // A compulsory subject at the same time is sat by both: refused.
    expect(fn () => $this->exams->savePaper($this->exam, $this->eight, $this->english, $slot))
        ->toThrow(RuntimeException::class, 'already sits');

    // A student who takes both makes them clash.
    $options->choose($enrol('Chetan'), [$this->sanskrit->id, $this->french->id]);
    $this->exams->savePaper($this->exam, $this->eight, $this->french, ['exam_on' => null, 'starts_at' => null, 'ends_at' => null]);
    expect(fn () => $this->exams->savePaper($this->exam, $this->eight, $this->french, $slot))
        ->toThrow(RuntimeException::class, 'already sits Sanskrit');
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
        ->toThrow(RuntimeException::class, 'already sits English from 09:00 AM to 12:00 PM on 14/09/2026');

    // Straight after is fine.
    $this->exams->savePaper($this->exam, $this->eight, $this->science, ['exam_on' => '2026-09-14', 'starts_at' => '12:00', 'ends_at' => '13:00']);
    expect(ExamSubject::count())->toBe(2);
});

it('lets a subject share a slot with one no admit card of the class ticks alongside it', function () {
    // XI Science sits Maths, XI Commerce Accountancy: Commerce is taught
    // Maths but its card does not tick it (owner, 2026-12-07).
    $slot = ['exam_on' => '2026-09-14', 'starts_at' => '09:00', 'ends_at' => '12:00'];
    $this->exams->savePaper($this->exam, $this->eight, $this->english, $slot);
    $this->exams->savePaper($this->exam, $this->eight, $this->science, ['exam_on' => null, 'starts_at' => null, 'ends_at' => null]);

    AdmitCardSchedule::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'exam_id' => $this->exam->id,
        'school_class_id' => $this->eight->id, 'section_id' => null, 'subject_type' => 'all', 'subject_ids' => [$this->science->id],
    ]);

    $this->exams->savePaper($this->exam, $this->eight, $this->science, $slot);
    expect(ExamSubject::query()->whereNotNull('starts_at')->count())->toBe(2);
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

// -------------------------------------------------------- publishing

it('will not put a date sheet out until every class is marked, has a subject, and is worth something - no date needed', function () {
    $this->marks->clear($this->exam, $this->six);
    expect(fn () => $this->exams->publish($this->exam))->toThrow(RuntimeException::class, 'Class VI has no marks distribution');

    $this->marks->save($this->exam, [$this->six->id], [['title' => 'Theory', 'source' => 'WRITTEN', 'marks' => '100']]);
    expect(fn () => $this->exams->publish($this->exam))->toThrow(RuntimeException::class, 'No subjects are set');

    $this->exams->savePaper($this->exam, $this->eight, $this->english, ['marks' => [$this->theory => '0', $this->internal => '0']]);
    expect(fn () => $this->exams->publish($this->exam))->toThrow(RuntimeException::class, 'out of 0 marks');

    // Undated, as Exam subjects leaves every paper now.
    $this->exams->savePaper($this->exam, $this->eight, $this->english, []);
    $this->exams->includePaper($this->exam, $this->eight, $this->art);

    expect($this->exams->publish($this->exam, $this->principal->id)->isPublished())->toBeTrue();
});

it('needs no date for a result with nothing to sit', function () {
    $this->marks->save($this->exam, [$this->six->id, $this->eight->id], [
        ['title' => 'Project', 'source' => 'INTERNAL', 'marks' => '50'],
    ]);

    $this->exams->includePaper($this->exam, $this->eight, $this->english);

    expect($this->exams->publish($this->exam)->isPublished())->toBeTrue();
});

it('will not remove an exam whose marks are entered', function () {
    $this->exams->includePaper($this->exam, $this->eight, $this->english);

    $mark = DB::table('exam_marks')->insertGetId([
        'school_id' => $this->school->id, 'exam_id' => $this->exam->id, 'school_class_id' => $this->eight->id,
        'subject_id' => $this->english->id, 'student_id' => Student::factory()->create(['school_id' => $this->school->id])->id,
        'exam_component_id' => $this->theory, 'marks' => 50, 'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(fn () => $this->exams->deleteExam($this->exam->fresh()))->toThrow(RuntimeException::class, 'Marks are already entered');

    DB::table('exam_marks')->where('id', $mark)->delete();
    $this->exams->deleteExam($this->exam->fresh());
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

it('adds an exam from the Exams screen with a name and its classes only, and marks a missing name where it goes', function () {
    Livewire::actingAs($this->principal)->test(ExamList::class)
        ->call('compose')
        ->assertDontSee('Starts on')
        ->assertDontSee('Ends on')
        ->set('form.classes', [(string) $this->six->id])
        ->call('save')
        ->assertHasErrors('form.name');

    Livewire::actingAs($this->principal)->test(ExamList::class)
        ->call('compose')
        ->set('form.name', 'Periodic Test 2')
        ->set('form.classes', [(string) $this->six->id])
        ->call('save')
        ->assertHasNoErrors();

    $exam = Exam::where('code', 'PERIODIC_TEST_2')->sole();
    expect($exam->starts_on)->toBeNull()
        ->and($exam->kind)->toBe('TERM')
        ->and($exam->term_code)->toBeNull();

    // Changing it keeps a term set before the form stopped asking.
    $this->exam->update(['term_code' => 'TERM_1']);
    Livewire::actingAs($this->principal)->withQueryParams(['edit' => $this->exam->id])->test(ExamList::class)
        ->set('form.name', 'Half Yearly Exam')
        ->call('save')
        ->assertHasNoErrors();
    expect($this->exam->fresh()->term_code)->toBe('TERM_1');
});

it('sets marks from one form, for one class or several, and lists every class', function () {
    $screen = Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->exam->id, 'class' => $this->six->id])
        ->test(MarkDistribution::class)
        // Edit from the list: that class's saved parts, each linked to its type.
        ->assertSet('classIds', [(string) $this->six->id])
        ->assertSet('rows.0.part', 'THEORY')
        ->assertSet('rows.1.part', 'INTERNAL')
        ->assertSet('outOf', '100')
        ->assertSee('Exam list')
        ->assertSee('Internal assessment')
        // A class row opens that class in the form, like its Edit.
        ->assertSeeHtml('wire:click="edit('.$this->eight->id.', '.$this->exam->id.')"')
        ->set('outOf', '')
        ->set('rows.1.marks', '1000')
        ->call('save')
        ->assertHasErrors('rows.1.marks');

    // The exam marks, when typed, have to be what the parts add up to.
    $screen->set('rows.1.marks', '20')->set('outOf', '90')
        ->call('save')
        ->assertHasErrors('outOf');

    // As many parts as needed, for two classes at once: tick them first.
    $screen->call('fresh')
        ->set('classIds', [(string) $this->six->id, (string) $this->eight->id])
        ->set('rows.0.part', 'THEORY')
        ->set('rows.0.marks', '70')
        ->call('addRow')
        ->set('rows.1.part', 'INTERNAL')
        ->set('rows.1.marks', '20')
        ->call('addRow')
        ->set('rows.2.marks', '10')
        // A part is picked from the list, not typed.
        ->call('save')
        ->assertHasErrors('rows.2.part');

    $screen->set('rows.2.part', 'NOTEBOOK')
        ->call('save')
        ->assertHasNoErrors()
        // Saved: the form is ready for the next one.
        ->assertSet('classId', null);

    $notebook = app(LookupCatalogue::class)->id('mark_part', 'NOTEBOOK');

    foreach ([$this->six, $this->eight] as $class) {
        $parts = ($this->parts)($class);
        expect($parts->pluck('marks', 'title')->all())->toBe(['Theory' => 70, 'Internal assessment' => 20, 'Notebook' => 10])
            // Linked by id, and counted the way the type says.
            ->and($parts->last()->part_id)->toBe($notebook)
            ->and($parts->pluck('source')->all())->toBe(['WRITTEN', 'INTERNAL', 'INTERNAL']);
    }

    // Two parts counted as the exam paper: refused, on the part that is second.
    $screen->call('edit', $this->six->id)
        ->set('rows.1.part', 'WRITTEN')
        ->call('save')
        ->assertHasErrors('rows.1.part');

    // Clear from the list.
    $screen->call('clear', $this->eight->id);
    expect(($this->parts)($this->eight))->toBeEmpty();
});

it('lets the classes change while marks are typed, and opens no other row over unsaved marks', function () {
    $this->marks->clear($this->exam, $this->eight);

    Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->exam->id])
        ->test(MarkDistribution::class)
        ->set('classIds', [(string) $this->six->id])
        ->set('rows.0.part', 'THEORY')
        ->set('rows.0.marks', '80')
        ->set('classIds', [(string) $this->eight->id])
        ->assertSet('classIds', [(string) $this->eight->id])
        ->call('edit', $this->six->id)
        ->assertSet('classId', null)
        ->call('addRow')
        ->set('rows.1.part', 'NOTEBOOK')
        ->set('rows.1.marks', '20')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('classIds', []);

    expect(($this->parts)($this->eight)->pluck('marks', 'title')->all())->toBe(['Theory' => 80, 'Notebook' => 20])
        ->and(($this->parts)($this->six)->pluck('title')->all())->toBe(['Theory', 'Internal assessment']);
});

it('links a part to its type, so a renamed type still matches across classes', function () {
    // beforeEach saved Theory + Internal assessment by name: linked to the types.
    $theory = app(LookupCatalogue::class)->id('mark_part', 'THEORY');
    expect(($this->parts)($this->six)->first()->part_id)->toBe($theory);

    // A name that is on no list becomes the school's own type.
    $this->marks->save($this->exam, [$this->six->id], [
        ['title' => 'Viva', 'source' => 'INTERNAL', 'marks' => '20'],
        ['title' => 'Theory', 'source' => 'WRITTEN', 'marks' => '80'],
    ]);
    app(LookupCatalogue::class)->forget();
    expect(app(LookupCatalogue::class)->mapsTo('mark_part', 'VIVA'))->toBe('INTERNAL');

    // Renamed on Settings -> Lists: copying still finds the same part in the
    // other class by its type, so its subjects keep their own numbers.
    Lookup::query()->whereKey($theory)->update(['name' => 'Theory paper']);
    app(LookupCatalogue::class)->forget();
    $this->exams->savePaper($this->exam, $this->eight, $this->science, ['marks' => [$this->theory => '70', $this->internal => '30']]);

    $this->marks->save($this->exam, [$this->eight->id], [
        ['part' => 'THEORY', 'marks' => '80'],
        ['part' => 'INTERNAL', 'marks' => '20'],
    ]);

    $eight = ($this->parts)($this->eight);
    expect($eight->first()->id)->toBe($this->theory)
        ->and($eight->first()->title)->toBe('Theory paper')
        ->and(ExamSubject::where(['school_class_id' => $this->eight->id, 'subject_id' => $this->science->id])->value('marks'))
        ->toBe([$this->theory => 70, $this->internal => 30]);
});

it('starts a new split with no class ticked, and a type and marks a part', function () {
    $pt1 = $this->exams->saveExam(['name' => 'Periodic Test 1', 'kind' => 'PERIODIC_TEST', 'term' => 1, 'classes' => [$this->six->id, $this->eight->id]]);
    // Its days, and this exam's, as their date sheets would give them.
    $pt1->update(['starts_on' => '2026-07-20', 'ends_on' => '2026-07-25']);
    $this->exam->update(['starts_on' => '2026-09-14', 'ends_on' => '2026-09-18']);
    $this->marks->clear($this->exam, $this->eight);

    Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->exam->id])
        ->test(MarkDistribution::class)
        // A new split starts with no class ticked - the person picks - and one blank part.
        ->assertSet('classId', null)
        ->assertSet('classIds', [])
        ->call('tickUnset')
        ->assertSet('classIds', [(string) $this->eight->id])
        ->assertSet('rows.0.title', '')
        ->assertSee('Nothing set yet')
        ->assertDontSee('Counted as')
        ->assertDontSee('Fill from a pattern');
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

it('puts a subject in the exam with the next order number, and saves a typed order', function () {
    $science = $this->science->id;
    $english = $this->english->id;

    $screen = Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->exam->id, 'for' => 'exam', 'class' => $this->eight->id])
        ->test(ExamSubjects::class)
        ->assertSee('English')
        ->assertDontSee('Library')
        // Only a tick and an order: no marks, date or time.
        ->assertDontSee('dd/mm/yyyy')
        ->assertDontSeeHtml('type="time"')
        ->call('toggle', $english)
        ->call('toggle', $science)
        // Each goes to the end of the order.
        ->assertSet("orders.{$english}", '1')
        ->assertSet("orders.{$science}", '2');

    // Science first.
    $screen->set("orders.{$science}", '1')->call('saveOrder', $science)
        ->set("orders.{$english}", '2')->call('saveOrder', $english)
        ->assertHasNoErrors();

    expect($this->exams->papersFor($this->exam, $this->eight)->filter(fn ($r) => $r['paper'])->map(fn ($r) => $r['subject']->code)->values()->all())
        ->toBe(['SCI', 'ENG']);

    // Not a number from 1 to 99: refused on its row, the saved one untouched.
    $screen->set("orders.{$science}", '0')->call('saveOrder', $science)
        ->assertHasErrors("orders.{$science}");

    expect(ExamSubject::where('subject_id', $science)->value('sort_order'))->toBe(1);
});

// ---------------------------------------------------- steps and order

it('walks an exam through its three steps, done as each is finished', function () {
    // Every class has its marks split (beforeEach), no papers yet.
    expect(ExamSteps::for($this->exam)['passed'])->toBe([ExamSteps::NAME, ExamSteps::SETUP])
        ->and(ExamSteps::for(null)['steps'][1]['href'])->toBeNull();

    $this->exams->includePaper($this->exam, $this->six, $this->english);
    $this->exams->includePaper($this->exam, $this->eight, $this->english);

    expect(ExamSteps::for($this->exam)['passed'])->toBe([ExamSteps::NAME, ExamSteps::SETUP, ExamSteps::SUBJECTS]);

    // Save and continue goes on to the exam's marks distribution.
    Livewire::actingAs($this->principal)->test(ExamList::class)
        ->call('compose')
        ->assertSee('Exam setup')
        ->set('form.name', 'Periodic Test 2')
        ->set('form.classes', [(string) $this->six->id])
        ->call('saveAndContinue')
        ->assertRedirect(route('exams.marks', ['exam' => Exam::where('code', 'PERIODIC_TEST_2')->value('id')]));

    // Step 1 opens again from the stepper's link.
    Livewire::actingAs($this->principal)->withQueryParams(['edit' => $this->exam->id])->test(ExamList::class)
        ->assertSet('form.name', 'Half Yearly');

    $this->actingAs($this->principal)->get('/exams/subjects?exam='.$this->exam->id)
        ->assertSee('every exam of the class uses them');
});

it('puts the papers in the order set on Exam subjects, for the marksheet too', function () {
    foreach ([$this->english, $this->science, $this->art] as $s) {
        $this->exams->includePaper($this->exam, $this->eight, $s);
    }

    $order = fn () => $this->exams->papersFor($this->exam, $this->eight)
        ->filter(fn ($row) => $row['paper'])->map(fn ($row) => $row['subject']->code)->values()->all();

    // Put in one after another: numbered in that order.
    expect($order())->toBe(['ENG', 'SCI', 'ART']);

    // Numbers typed on Exam subjects decide it.
    $this->exams->orderPaper($this->exam, $this->eight, $this->art, '1');
    $this->exams->orderPaper($this->exam, $this->eight, $this->english, '2');
    $this->exams->orderPaper($this->exam, $this->eight, $this->science, '3');

    expect($order())->toBe(['ART', 'ENG', 'SCI'])
        ->and(ExamSubject::where('subject_id', $this->art->id)->value('sort_order'))->toBe(1);

    // Left blank, a subject prints after the numbered ones.
    $this->exams->orderPaper($this->exam, $this->eight, $this->art, '');
    expect($order())->toBe(['ENG', 'SCI', 'ART']);
    $this->exams->orderPaper($this->exam, $this->eight, $this->art, '1');

    // Already first: nothing moves.
    $this->exams->movePaper($this->exam, $this->eight, $this->art, -1);
    expect($order())->toBe(['ART', 'ENG', 'SCI']);

    // A subject not in the exam cannot be placed.
    expect(fn () => $this->exams->movePaper($this->exam, $this->eight, $this->french, 1))->toThrow(DomainRefusal::class);

    // Copied to another class, the order goes with the papers.
    $this->exams->includePaper($this->exam, $this->six, $this->english);
    $this->exams->copyPapers($this->exam, $this->eight, [$this->six->id], false);
    expect(ExamSubject::where(['school_class_id' => $this->six->id, 'subject_id' => $this->science->id])->value('sort_order'))->toBe(3);
});

it('shows each subject’s theory and practical pass marks from Subjects, and takes none on Exam subjects', function () {
    // Science is examined in both, English in theory only (Settings -> Subjects).
    $this->science->update(['theory_pass_marks' => 23, 'practical_pass_marks' => 10]);
    $this->english->update(['theory_pass_marks' => 33]);
    $this->marks->save($this->exam, [$this->eight->id], [
        ['part' => 'THEORY', 'marks' => '80'],
        ['part' => 'INTERNAL', 'marks' => '20'],
    ]);

    $screen = Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->exam->id, 'for' => 'exam', 'class' => $this->eight->id])
        ->test(ExamSubjects::class)
        ->call('toggle', $this->english->id)
        ->call('toggle', $this->science->id)
        ->assertSee('Theory pass')
        ->assertSee('Practical pass')
        // Nothing to type: no box, no method.
        ->assertDontSeeHtml('savePass');

    expect(fn () => $screen->call('savePass', $this->english->id))->toThrow(Exception::class);

    // The numbers are the subject's.
    $html = $screen->html();
    expect($html)->toContain('>33<')->toContain('>23<')->toContain('>10<');

    // A number typed on this page before is no longer read: the subject's decides.
    ExamSubject::where(['exam_id' => $this->exam->id, 'subject_id' => $this->english->id])->update(['pass_marks' => 40]);
    $paper = ExamSubject::where(['exam_id' => $this->exam->id, 'subject_id' => $this->english->id])->first()->load('subject');
    expect($paper->passMarksFor(($this->parts)($this->eight)))->toBe(33);
});

it('passes theory and practical apart on the subject’s own numbers, unless the exam sets pass marks', function () {
    // Science is examined in both: theory 23, practical 10.
    $this->science->update(['theory_pass_marks' => 23, 'practical_pass_marks' => 10]);
    $this->marks->save($this->exam, [$this->eight->id], [
        ['part' => 'THEORY', 'marks' => '70'],
        ['part' => 'PRACTICAL', 'marks' => '30'],
    ], null, '');

    $paper = fn () => ExamSubject::where(['exam_id' => $this->exam->id, 'subject_id' => $this->science->id])->first()->load('subject');
    $this->exams->includePaper($this->exam, $this->eight, $this->science);
    $parts = ($this->parts)($this->eight);

    expect($paper()->passesPartsSeparately($parts))->toBeTrue()
        ->and($paper()->passMarksFor($parts))->toBe(33);

    // A class pass mark left on Marks distribution changes nothing.
    $this->marks->save($this->exam, [$this->eight->id], [
        ['part' => 'THEORY', 'marks' => '70'],
        ['part' => 'PRACTICAL', 'marks' => '30'],
    ], null, '40');

    expect($paper()->passesPartsSeparately($parts))->toBeTrue()
        ->and($paper()->passMarksFor($parts))->toBe(33);
});

it('copies one class’s marks distribution to the classes ticked, never over marks already entered', function () {
    $this->marks->save($this->exam, [$this->eight->id], [
        ['part' => 'THEORY', 'marks' => '80'],
        ['part' => 'INTERNAL', 'marks' => '20'],
    ]);

    Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->exam->id])
        ->test(MarkDistribution::class)
        ->call('startCopy', $this->eight->id)
        ->assertSee('Copy Class VIII’s marks distribution to')
        // Nothing ticked: refused, under the list.
        ->call('copy')->assertHasErrors('classes')
        ->set('copyTo', [(string) $this->six->id])
        ->call('copy')
        ->assertHasNoErrors()
        ->assertSet('copyFrom', null);

    expect(($this->parts)($this->six)->pluck('marks', 'title')->all())
        ->toBe(($this->parts)($this->eight)->pluck('marks', 'title')->all());
});

it('links each figure on Exams to what it counts, and narrows the list to it', function () {
    // Half Yearly is ready; Periodic Test 1 has Class VI with no subjects.
    $this->exams->includePaper($this->exam, $this->six, $this->english);
    $this->exams->includePaper($this->exam, $this->eight, $this->english);
    $this->exams->saveExam(['name' => 'Periodic Test 1', 'classes' => [$this->six->id]], null, $this->principal->id);

    Livewire::actingAs($this->principal)->test(ExamList::class)
        ->assertSeeHtml('href="'.route('exams.index').'"')
        ->assertSeeHtml(e(route('exams.index', ['show' => 'ready'])))
        ->assertSeeHtml(e(route('exams.subjects', ['exam' => $this->exam->id])))
        ->assertSeeHtml(e(route('exams.index', ['show' => 'empty'])))
        ->assertSee('Periodic Test 1')
        ->assertSee('Half Yearly');

    Livewire::actingAs($this->principal)->withQueryParams(['show' => 'ready'])->test(ExamList::class)
        ->assertSee('Half Yearly')
        ->assertDontSee('Periodic Test 1')
        ->assertSee('Showing the 1 exam that is ready.')
        ->assertSee('Show all 2');

    Livewire::actingAs($this->principal)->withQueryParams(['show' => 'empty'])->test(ExamList::class)
        ->assertSee('Periodic Test 1')
        ->assertDontSee('Half Yearly')
        // Narrowed to one, not the "no exams yet" of an empty session.
        ->assertDontSee('No exams this session yet');

    // A value that is not a filter shows everything.
    Livewire::actingAs($this->principal)->withQueryParams(['show' => 'nonsense'])->test(ExamList::class)
        ->assertSet('show', 'all')
        ->assertSee('Periodic Test 1')
        ->assertSee('Half Yearly');
});

it('turns a part into one brought in from earlier tests when its type is counted that way', function () {
    // Settings -> Lists -> Marks distribution types: a type counted as
    // "From earlier tests" (owner, 2026-11-10).
    Lookup::query()->create([
        'school_id' => $this->school->id, 'type' => 'mark_part', 'code' => 'PT_ONE',
        'name' => 'Periodic Test I', 'maps_to' => 'CARRIED', 'is_active' => true,
    ]);
    app(LookupCatalogue::class)->forget();

    expect(LookupBehaviours::for('mark_part')['options'] ?? [])->toHaveKey('CARRIED');

    $this->marks->clear($this->exam, $this->eight);

    Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->exam->id])
        ->test(MarkDistribution::class)
        ->set('classIds', [(string) $this->eight->id])
        ->set('rows.0.part', 'PT_ONE')
        ->assertSet('rows.0.source', 'CARRIED')
        // Another type turns it back.
        ->set('rows.0.part', 'THEORY')
        ->assertSet('rows.0.source', '')
        ->assertSet('rows.0.from', []);
});
