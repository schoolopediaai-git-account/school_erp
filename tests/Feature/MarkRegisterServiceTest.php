<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamGrade;
use App\Models\ExamMark;
use App\Models\ExamMarkChange;
use App\Models\ExamSubject;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\Subject;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\GradeScaleService;
use App\Services\MarkDistributionService;
use App\Services\MarkEntryService;
use App\Services\MarkRegisterService;
use App\Services\PermissionService;
use App\Services\StudentSubjectService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
| Marks register (MarkRegisterService) - the marks of Marks entry, a section
| and a part at a time, every subject across.
|
| The same school as MarksEntryTest: Class VIII, sections A (Aarav 1, Bela 2,
| Chirag 3) and B (Dev 1). English for everyone; Sanskrit or French as a
| choice - Aarav and Chirag took Sanskrit, Bela French, Dev nothing; Art is
| graded. The Half Yearly is Periodic test 10 (carried from PT 1 and PT 2) +
| Notebook 10 + Term exam 80. Asha teaches English in VIII A only; Meera, the
| principal, enters every class.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->structure = $structure = app(AcademicStructureService::class);
    $this->exams = $exams = app(ExamService::class);
    $this->marks = $marks = app(MarkDistributionService::class);
    $this->entry = app(MarkEntryService::class);
    $this->register = app(MarkRegisterService::class);

    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);

    $this->subject = fn (array $data) => $structure->saveSubject($data + ['source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33]);
    $this->english = ($this->subject)(['code' => 'ENG', 'name' => 'English', 'type' => 'THEORY']);
    $this->sanskrit = ($this->subject)(['code' => 'SANS', 'name' => 'Sanskrit', 'type' => 'THEORY']);
    $this->french = ($this->subject)(['code' => 'FR', 'name' => 'French', 'type' => 'THEORY']);
    $this->art = ($this->subject)(['code' => 'ART', 'name' => 'Art Education', 'type' => 'PRACTICAL', 'category' => 'CO_SCHOLASTIC']);

    foreach ([$this->english, $this->sanskrit, $this->french, $this->art] as $s) {
        $structure->assignSubject($this->eight, $s);
    }

    $options = app(StudentSubjectService::class);
    $options->setOptional($this->eight, $this->sanskrit, true, 'Third language');
    $options->setOptional($this->eight, $this->french, true, 'Third language');

    $this->enrol = function (string $name, SchoolClass $class, ?Section $section, int $roll): Student {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $class->id, 'section_id' => $section?->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->aarav = ($this->enrol)('Aarav', $this->eight, $this->a, 1);
    $this->bela = ($this->enrol)('Bela', $this->eight, $this->a, 2);
    $this->chirag = ($this->enrol)('Chirag', $this->eight, $this->a, 3);
    $this->dev = ($this->enrol)('Dev', $this->eight, $this->b, 1);

    $options->pick($this->aarav, $this->sanskrit);
    $options->pick($this->chirag, $this->sanskrit);
    $options->pick($this->bela, $this->french);

    $this->teacherRole = Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher']);
    $this->teacher = User::factory()->create(['name' => 'Asha Rao', 'role_id' => $this->teacherRole->id]);
    $staff = Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Rao',
        'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $this->teacherRole->id, 'user_id' => $this->teacher->id,
    ]);
    DB::table('subject_teachers')->insert([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'school_class_id' => $this->eight->id,
        'section_id' => $this->a->id, 'subject_id' => $this->english->id, 'staff_id' => $staff->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->principal = User::factory()->create(['name' => 'Meera Iyer', 'role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal'])->id]);

    $test = function (string $name, string $from, array $papers) use ($exams, $marks) {
        $exam = $exams->saveExam(['name' => $name, 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => $from, 'ends_on' => Carbon::parse($from)->addDays(5)->toDateString(), 'classes' => [$this->eight->id]]);
        $marks->save($exam, [$this->eight->id], [['title' => 'Test paper', 'source' => 'WRITTEN', 'marks' => '40']], null, '14');
        foreach ($papers as [$subject, $on]) {
            $exams->savePaper($exam, $this->eight, $subject, ['exam_on' => $on]);
        }

        return $exams->publish($exam);
    };

    $this->pt1 = $test('Periodic Test 1', '2026-07-20', [[$this->english, '2026-07-20'], [$this->sanskrit, '2026-07-21']]);
    $this->pt2 = $test('Periodic Test 2', '2026-08-17', [[$this->english, '2026-08-17']]);

    $this->exam = $exams->saveExam(['name' => 'Half Yearly', 'kind' => 'TERM', 'term' => 1, 'starts_on' => '2026-09-10', 'ends_on' => '2026-09-20', 'classes' => [$this->eight->id]]);
    $marks->save($this->exam, [$this->eight->id], [
        ['title' => 'Periodic test', 'source' => 'CARRIED', 'marks' => '10', 'from' => [$this->pt1->id, $this->pt2->id]],
        ['title' => 'Notebook', 'source' => 'INTERNAL', 'marks' => '10'],
        ['title' => 'Term exam', 'source' => 'WRITTEN', 'marks' => '80'],
    ], null, '33');

    foreach ([[$this->english, '2026-09-14'], [$this->sanskrit, '2026-09-15'], [$this->french, '2026-09-15'], [$this->art, '2026-09-16']] as [$s, $on]) {
        $exams->savePaper($this->exam, $this->eight, $s, ['exam_on' => $on]);
    }

    $exams->publish($this->exam);

    $part = fn (Exam $exam, string $title) => $marks->components($exam, $this->eight)->firstWhere('title', $title)->id;
    $this->notebook = $part($this->exam, 'Notebook');
    $this->term = $part($this->exam, 'Term exam');
    $this->carried = $part($this->exam, 'Periodic test');
    $this->pt1Paper = $part($this->pt1, 'Test paper');
    $this->pt2Paper = $part($this->pt2, 'Test paper');

    // Art takes grades once a scale applies to it.
    $this->withScale = function (): void {
        $grades = app(GradeScaleService::class);
        $grades->setUses($grades->createFromTemplate('cbse-coscholastic-3'), [], []);
    };

    // One Marks entry list of the Half Yearly, typed by the principal.
    $this->fill = fn (?Section $section, Subject $subject, array $rows, ?User $who = null, ?Exam $exam = null) => $this->entry
        ->saveRows($exam ?? $this->exam, $this->eight, $section, $subject, $rows, $who ?? $this->principal);

    // A register page as the test reads it: first name => [subject code => cell].
    $this->cells = function (array $grid): array {
        $codes = $grid['columns']->mapWithKeys(fn (array $c) => [$c['id'] => $c['subject']->code]);

        return $grid['rows']->mapWithKeys(fn (array $r) => [
            $r['student']->first_name => collect($r['cells'])->mapWithKeys(fn ($v, $id) => [$codes[$id] => $v])->all(),
        ])->all();
    };

    // An exam of Class VIII with Art as its only paper.
    $this->artOnly = function (): Exam {
        $exam = $this->exams->saveExam(['name' => 'Art Fest', 'kind' => 'TERM', 'term' => 1, 'starts_on' => '2026-10-05', 'ends_on' => '2026-10-09', 'classes' => [$this->eight->id]]);
        $this->marks->save($exam, [$this->eight->id], [['title' => 'Written', 'source' => 'WRITTEN', 'marks' => '20']], null, '7');
        $this->exams->savePaper($exam, $this->eight, $this->art, ['exam_on' => '2026-10-05']);

        return $exam;
    };
});

// ----------------------------------------------------------------- parts

it('lists the parts, flags the carried one, and puts grades with the largest typed part', function () {
    $parts = $this->register->parts($this->exam, $this->eight);

    expect($parts->map(fn ($p) => [$p['id'], $p['title'], $p['marks'], $p['carried'], $p['grades']])->all())->toBe([
        [$this->carried, 'Periodic test', 10, true, false],
        [$this->notebook, 'Notebook', 10, false, false],
        [$this->term, 'Term exam', 80, false, true],
    ]);
});

it('leaves out a part no marked subject has marks in', function () {
    foreach ([[$this->english, '2026-09-14'], [$this->sanskrit, '2026-09-15'], [$this->french, '2026-09-15']] as [$s, $on]) {
        $this->exams->savePaper($this->exam, $this->eight, $s, ['marks' => [$this->notebook => '0'], 'exam_on' => $on]);
    }

    expect($this->register->parts($this->exam, $this->eight)->pluck('title')->all())->toBe(['Periodic test', 'Term exam']);
});

it('puts grades with the first of two equal parts', function () {
    $exam = $this->exams->saveExam(['name' => 'Unit Test', 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => '2026-10-05', 'ends_on' => '2026-10-09', 'classes' => [$this->eight->id]]);
    $this->marks->save($exam, [$this->eight->id], [
        ['title' => 'Theory', 'source' => 'WRITTEN', 'marks' => '50'],
        ['title' => 'Practical', 'source' => 'PRACTICAL', 'marks' => '50'],
    ], null, '33');
    $this->exams->savePaper($exam, $this->eight, $this->english, ['exam_on' => '2026-10-05']);
    $this->exams->savePaper($exam, $this->eight, $this->art, ['exam_on' => '2026-10-06']);

    expect($this->register->parts($exam, $this->eight)->map(fn ($p) => [$p['title'], $p['grades']])->all())
        ->toBe([['Theory', true], ['Practical', false]]);
});

it('gives a class with only graded subjects the one Grades part', function () {
    $parts = $this->register->parts(($this->artOnly)(), $this->eight);

    expect($parts->all())->toBe([
        ['id' => MarkRegisterService::GRADES, 'title' => 'Grades', 'marks' => 0, 'carried' => false, 'grades' => true],
    ]);
});

it('puts grades with no part when no subject is graded', function () {
    $parts = $this->register->parts($this->pt1, $this->eight);

    expect($parts->pluck('title')->all())->toBe(['Test paper'])
        ->and($parts->pluck('grades')->all())->toBe([false]);
});

// ------------------------------------------------- classes and subjects

it('lists classes in school order, and a teacher only the sections they teach', function () {
    $seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $this->structure->assignSubject($seven, $this->english);
    ($this->enrol)('Esha', $seven, $this->a, 1);

    $exam = $this->exams->saveExam(['name' => 'Annual', 'kind' => 'TERM', 'term' => 2, 'starts_on' => '2027-02-15', 'ends_on' => '2027-02-26', 'classes' => [$this->eight->id, $seven->id]]);
    $this->marks->save($exam, [$this->eight->id, $seven->id], [['title' => 'Written', 'source' => 'WRITTEN', 'marks' => '100']], null, '33');
    $this->exams->savePaper($exam, $this->eight, $this->english, ['exam_on' => '2027-02-15']);
    $this->exams->savePaper($exam, $seven, $this->english, ['exam_on' => '2027-02-16']);

    $read = fn ($classes) => $classes->map(fn ($row) => [$row['class']->code, $row['sections']->map(fn ($s) => $s?->name)->all()])->all();

    expect($read($this->register->classes($exam, $this->principal)))->toBe([['VII', ['A']], ['VIII', ['A', 'B']]])
        ->and($read($this->register->classes($exam, $this->teacher)))->toBe([['VIII', ['A']]]);
});

it('lists a class’s subjects in marksheet order, and a teacher only theirs', function () {
    $codes = fn ($subjects) => $subjects->pluck('code')->all();

    expect($codes($this->register->subjects($this->exam, $this->eight, $this->principal)))->toBe(['ENG', 'SANS', 'FR', 'ART']);

    // Art moved to the top of the marksheet on Exam subjects.
    ExamSubject::query()->where(['exam_id' => $this->exam->id, 'subject_id' => $this->art->id])->update(['sort_order' => 0]);

    expect($codes($this->register->subjects($this->exam, $this->eight, $this->principal)))->toBe(['ART', 'ENG', 'SANS', 'FR'])
        ->and($codes($this->register->subjects($this->exam, $this->eight, $this->teacher)))->toBe(['ENG']);
});

// ------------------------------------------------------------------ grid

it('shows a column per subject marked in the part, each out of its own marks', function () {
    // English's term paper is out of 70; French has no notebook.
    $this->exams->savePaper($this->exam, $this->eight, $this->english, ['marks' => [$this->term => '70'], 'exam_on' => '2026-09-14']);
    $this->exams->savePaper($this->exam, $this->eight, $this->french, ['marks' => [$this->notebook => '0'], 'exam_on' => '2026-09-15']);

    $term = $this->register->grid($this->exam, $this->eight, $this->a, $this->term, $this->principal);

    expect($term['columns']->map(fn ($c) => [$c['subject']->code, $c['max'], $c['graded'], $c['carried']])->all())->toBe([
        ['ENG', 70, false, false], ['SANS', 80, false, false], ['FR', 80, false, false],
    ])
        // No scale applies to Art yet: Marks entry would refuse its list too.
        ->and($term['skipped'])->toBe(['Art Education'])
        ->and($term['part']['id'])->toBe($this->term)
        ->and($term['label'])->toBe('VIII / A')
        ->and($term['readOnly'])->toBeNull();

    $notebook = $this->register->grid($this->exam, $this->eight, $this->a, $this->notebook, $this->principal);

    expect($notebook['columns']->pluck('subject.code')->all())->toBe(['ENG', 'SANS'])
        // Art is not with this part at all, so nothing is skipped.
        ->and($notebook['skipped'])->toBe([]);
});

it('shows a graded subject only with the grades part, with its bands', function () {
    ($this->withScale)();

    $term = $this->register->grid($this->exam, $this->eight, $this->a, $this->term, $this->principal);
    $art = $term['columns']->firstWhere('id', $this->art->id);

    expect($term['columns']->pluck('subject.code')->all())->toBe(['ENG', 'SANS', 'FR', 'ART'])
        ->and($art['graded'])->toBeTrue()
        ->and($art['max'])->toBeNull()
        ->and($art['bands'])->toBe(['A', 'B', 'C'])
        ->and($term['skipped'])->toBe([])
        ->and($term['kinds'])->toHaveKeys(['SCHOLASTIC', 'CO_SCHOLASTIC']);

    expect($this->register->grid($this->exam, $this->eight, $this->a, $this->notebook, $this->principal)['columns']->pluck('subject.code')->all())
        ->toBe(['ENG', 'SANS', 'FR']);
});

it('reads marks, AB and grades, and has no box for an optional subject not chosen', function () {
    ($this->withScale)();
    ($this->fill)($this->a, $this->english, [$this->aarav->id => [$this->term => '32.5'], $this->bela->id => [$this->term => 'a']]);
    ($this->fill)($this->a, $this->sanskrit, [$this->aarav->id => [$this->term => '50']]);
    ($this->fill)($this->a, $this->art, [$this->chirag->id => ['grade' => 'b']]);

    $grid = $this->register->grid($this->exam, $this->eight, $this->a, $this->term, $this->principal);

    expect(($this->cells)($grid))->toBe([
        'Aarav' => ['ENG' => '32.5', 'SANS' => '50', 'FR' => null, 'ART' => ''],
        'Bela' => ['ENG' => 'AB', 'SANS' => null, 'FR' => '', 'ART' => ''],
        'Chirag' => ['ENG' => '', 'SANS' => '', 'FR' => null, 'ART' => 'B'],
    ]);

    expect($grid['columns']->map(fn ($c) => [$c['subject']->code, $c['students'], $c['filled']])->all())->toBe([
        ['ENG', 3, 2], ['SANS', 2, 1], ['FR', 1, 0], ['ART', 3, 1],
    ]);
});

it('has no box for a normal subject a student does not take, anywhere marks are typed', function () {
    ($this->fill)($this->a, $this->english, [$this->aarav->id => [$this->term => '32.5']]);
    app(StudentSubjectService::class)->setNormal($this->aarav, $this->english, false);

    $grid = $this->register->grid($this->exam, $this->eight, $this->a, $this->term, $this->principal);

    expect(($this->cells)($grid)['Aarav']['ENG'])->toBeNull()
        ->and(($this->cells)($grid)['Bela']['ENG'])->toBe('')
        ->and($grid['columns']->first(fn ($c) => $c['subject']->code === 'ENG')['students'])->toBe(2)
        // Marks entry's own list and its counts (the app reads these too).
        ->and($this->entry->roster($this->exam, $this->eight, $this->a, $this->english)->pluck('student_id')->all())->toBe([$this->bela->id, $this->chirag->id])
        ->and($this->entry->sheets($this->exam, $this->principal)->firstWhere('key', MarkEntryService::key($this->eight->id, $this->a->id, $this->english->id))['students'])->toBe(2);

    // Nothing can be typed for them, and what was typed is kept.
    $saved = $this->register->save($this->exam, $this->eight, $this->a, $this->term, [$this->aarav->id => [$this->english->id => '70']], $this->principal);
    expect($saved['saved'][$this->aarav->id] ?? [])->toBe([])
        ->and(ExamMark::query()->where('student_id', $this->aarav->id)->where('subject_id', $this->english->id)->whereNotNull('marks')->value('marks'))->toEqual(32.5);

    // Nobody waits for a box that is not there.
    ($this->fill)($this->a, $this->english, [$this->bela->id => [$this->term => '60'], $this->chirag->id => [$this->term => '60']]);
    ($this->fill)($this->a, $this->sanskrit, [$this->aarav->id => [$this->term => '60'], $this->chirag->id => [$this->term => '60']]);
    ($this->fill)($this->a, $this->french, [$this->bela->id => [$this->term => '60']]);
    expect(collect($this->register->summary($this->exam, $this->principal)->sole()['parts'])->firstWhere('title', 'Term exam')['sections'][0]['missing'])->toBe(0);

    // Ticked again, the marks are back.
    app(StudentSubjectService::class)->setNormal($this->aarav, $this->english, true);
    expect(($this->cells)($this->register->grid($this->exam, $this->eight, $this->a, $this->term, $this->principal))['Aarav']['ENG'])->toBe('32.5');
});

it('shows a list submitted on Marks entry as locked, and a closed exam as read only', function () {
    ($this->fill)($this->a, $this->english, collect([$this->aarav, $this->bela, $this->chirag])
        ->mapWithKeys(fn ($s) => [$s->id => [$this->notebook => '8', $this->term => '60']])->all());
    $this->entry->submit($this->exam, $this->eight, $this->a, $this->english, $this->principal);

    $grid = $this->register->grid($this->exam, $this->eight, $this->a, $this->term, $this->principal);

    expect($grid['columns']->pluck('locked', 'subject.code')->all())->toBe([
        'ENG' => 'Submitted by Meera Iyer on 09/09/2026', 'SANS' => null, 'FR' => null,
    ])->and($grid['readOnly'])->toBeNull();

    // Section B's English is its own list, and is not locked.
    expect($this->register->grid($this->exam, $this->eight, $this->b, $this->term, $this->principal)['columns']->pluck('locked')->filter()->all())->toBe([]);

    $this->exam->update(['marks_closed_at' => now(), 'marks_closed_by' => $this->principal->id]);

    expect($this->register->grid($this->exam->fresh(), $this->eight, $this->a, $this->term, $this->principal)['readOnly'])
        ->toBe('Marks entry for Half Yearly was closed on 09/09/2026. Nothing in it can change.');
});

it('gives a teacher only the columns they teach', function () {
    $mine = $this->register->grid($this->exam, $this->eight, $this->a, $this->term, $this->teacher);

    expect($mine['columns']->pluck('subject.code')->all())->toBe(['ENG'])
        ->and($mine['rows'])->toHaveCount(3)
        ->and($this->register->grid($this->exam, $this->eight, $this->b, $this->term, $this->teacher)['columns'])->toBeEmpty();
});

it('lists the streams of a section and narrows the rows to one', function () {
    Enrollment::query()->where('student_id', $this->aarav->id)->first()->update(['stream_code' => 'SCI']);
    Enrollment::query()->where('student_id', $this->bela->id)->first()->update(['stream_code' => 'COM']);

    $grid = $this->register->grid($this->exam, $this->eight, $this->a, $this->term, $this->principal);

    expect(array_values($grid['streams']))->toBe(['Commerce', 'Science'])
        ->and($grid['rows']->pluck('stream', 'student.first_name')->all())->toBe(['Aarav' => 'Science', 'Bela' => 'Commerce', 'Chirag' => null]);

    $science = array_search('Science', $grid['streams'], true);
    $narrow = $this->register->grid($this->exam, $this->eight, $this->a, $this->term, $this->principal, $science);

    expect($narrow['rows']->pluck('student.first_name')->all())->toBe(['Aarav'])
        // The picker keeps every stream of the section.
        ->and($narrow['streams'])->toBe($grid['streams'])
        ->and($narrow['columns']->pluck('students', 'subject.code')->all())->toBe(['ENG' => 1, 'SANS' => 1, 'FR' => 0]);
});

it('shows attendance from the daily register, and nothing where none is marked', function () {
    foreach (['2026-07-01' => 'P', '2026-07-02' => 'P', '2026-07-03' => 'A'] as $day => $status) {
        foreach ([[$this->aarav, $this->a], [$this->dev, $this->b]] as [$student, $section]) {
            StudentAttendance::create([
                'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
                'school_class_id' => $this->eight->id, 'section_id' => $section->id, 'date' => $day, 'status' => $status,
            ]);
        }
    }

    $rows = $this->register->grid($this->exam, $this->eight, $this->a, $this->term, $this->principal)['rows']
        ->keyBy(fn ($r) => $r['student']->first_name);

    expect($rows['Aarav']['attendance'])->toBe(['attended' => 2.0, 'marked' => 3])
        ->and($rows['Bela']['attendance'])->toBeNull()
        ->and($rows['Chirag']['attendance'])->toBeNull();
});

it('shows a carried part as the worked-out values', function () {
    $this->entry->saveRows($this->pt1, $this->eight, $this->a, $this->english, [
        $this->aarav->id => [$this->pt1Paper => '30'],
        $this->bela->id => [$this->pt1Paper => 'A'],
    ], $this->principal);
    $this->entry->saveRows($this->pt2, $this->eight, $this->a, $this->english, [
        $this->aarav->id => [$this->pt2Paper => '40'],
        $this->bela->id => [$this->pt2Paper => '20'],
    ], $this->principal);

    $grid = $this->register->grid($this->exam, $this->eight, $this->a, $this->carried, $this->principal);

    // Each subject: a box per test it sits (typed), that test scaled to 10,
    // all of them added when there are two or more, and the part.
    expect($grid['part']['carried'])->toBeTrue()
        ->and($grid['columns']->map(fn ($c) => [$c['subject']->code, $c['role'], $c['label'], $c['max'], $c['carried']])->all())
        ->toBe([
            ['ENG', 'box', 'Periodic Test 1', 40, false],
            ['ENG', 'scaled', '→', 10, true],
            ['ENG', 'box', 'Periodic Test 2', 40, false],
            ['ENG', 'scaled', '→', 10, true],
            ['ENG', 'best', 'All 2', 20, true],
            ['ENG', 'value', 'Periodic test', 10, true],
            ['SANS', 'box', 'Periodic Test 1', 40, false],
            ['SANS', 'scaled', '→', 10, true],
            ['SANS', 'value', 'Periodic test', 10, true],
            ['FR', 'value', 'Periodic test', 10, true],
        ]);

    $rows = $grid['rows']->mapWithKeys(fn ($r) => [$r['student']->first_name => array_values($r['cells'])])->all();

    // 30/40 and 40/40 average 87.5% of 10; absent counts as nothing.
    expect($rows)->toBe([
        'Aarav' => ['30', '7.5', '40', '10', '17.5', '8.75', '', '', '', null],
        'Bela' => ['AB', '0', '20', '5', '5', '2.5', null, null, null, ''],
        'Chirag' => ['', '', '', '', '', '', '', '', '', null],
    ]);
});

it('drops a removed test from the part that took marks from it, and keeps the last one', function () {
    $this->exams->deleteExam($this->pt2);

    $part = $this->marks->components($this->exam->fresh(), $this->eight)->firstWhere('id', $this->carried);
    expect($part->carried_from)->toBe([$this->pt1->id]);

    // Periodic test would be left taking marks from nothing.
    expect(fn () => $this->exams->deleteExam($this->pt1->fresh()))
        ->toThrow(DomainRefusal::class, 'Periodic test of Half Yearly takes its marks only from Periodic Test 1');

    // A test with marks in it stays, as before.
    $this->entry->saveRows($this->pt1, $this->eight, $this->a, $this->english, [$this->aarav->id => [$this->pt1Paper => '30']], $this->principal);
    expect(fn () => $this->exams->deleteExam($this->pt1->fresh()))->toThrow(DomainRefusal::class, 'Marks are already entered');
});

it('counts the best N of the tests when the part says so', function () {
    $this->marks->save($this->exam, [$this->eight->id], [
        ['title' => 'Periodic test', 'source' => 'CARRIED', 'marks' => '10', 'from' => [$this->pt1->id, $this->pt2->id], 'best_of' => '1'],
        ['title' => 'Notebook', 'source' => 'INTERNAL', 'marks' => '10'],
        ['title' => 'Term exam', 'source' => 'WRITTEN', 'marks' => '80'],
    ]);
    $this->entry->saveRows($this->pt1, $this->eight, $this->a, $this->english, [$this->bela->id => [$this->pt1Paper => 'A']], $this->principal);
    $this->entry->saveRows($this->pt2, $this->eight, $this->a, $this->english, [$this->bela->id => [$this->pt2Paper => '20']], $this->principal);

    $grid = $this->register->grid($this->exam, $this->eight, $this->a, $this->carried, $this->principal);
    $best = $grid['columns']->firstWhere('role', 'best');
    $bela = $grid['rows']->first(fn ($r) => $r['student']->is($this->bela))['cells'];

    expect($best['label'])->toBe('Best of 1')
        ->and($best['max'])->toBe(10)
        // Absent in PT 1, half of PT 2: the better one alone.
        ->and($bela[$best['id']])->toBe('5')
        ->and($bela[$this->english->id])->toBe('5');
});

it('refuses a part that is not one of the class’s', function () {
    expect(fn () => $this->register->grid($this->exam, $this->eight, $this->a, $this->pt1Paper, $this->principal))
        ->toThrow(DomainRefusal::class, 'Pick which part of Half Yearly');

    expect(fn () => $this->register->grid($this->exam, $this->eight, $this->a, MarkRegisterService::GRADES, $this->principal))
        ->toThrow(DomainRefusal::class);
});

// ------------------------------------------------------------------ save

it('saves a row across subjects through Marks entry, and logs a change', function () {
    ($this->withScale)();

    $result = $this->register->save($this->exam, $this->eight, $this->a, $this->term, [
        $this->aarav->id => [$this->english->id => '60', $this->sanskrit->id => '55', $this->art->id => 'a'],
        $this->bela->id => [$this->english->id => '58', $this->french->id => '61'],
    ], $this->principal);

    expect($result['errors'])->toBe([])
        ->and($result['saved'])->toEqual([
            $this->aarav->id => [$this->english->id => '60', $this->sanskrit->id => '55', $this->art->id => 'A'],
            $this->bela->id => [$this->english->id => '58', $this->french->id => '61'],
        ])
        ->and(ExamMark::query()->where('exam_component_id', $this->term)->count())->toBe(4)
        ->and(ExamGrade::query()->where('student_id', $this->aarav->id)->sole()->band->grade)->toBe('A')
        // A first entry is not a change.
        ->and(ExamMarkChange::query()->count())->toBe(0);

    $this->register->save($this->exam, $this->eight, $this->a, $this->term, [$this->aarav->id => [$this->english->id => '62']], $this->principal);

    $change = ExamMarkChange::query()->sole();
    expect([$change->action, $change->subject_id, $change->exam_component_id, $change->old_value, $change->new_value, $change->section_id])
        ->toBe(['CHANGED', $this->english->id, $this->term, '60', '62', $this->a->id]);
});

it('refuses a mark above the max while the row’s other subjects save', function () {
    $result = $this->register->save($this->exam, $this->eight, $this->a, $this->term, [
        $this->aarav->id => [$this->english->id => '85', $this->sanskrit->id => '50'],
    ], $this->principal);

    expect($result['errors'][$this->aarav->id][$this->english->id])->toBe('Term exam is out of 80.')
        ->and($result['errors'][$this->aarav->id])->not->toHaveKey($this->sanskrit->id)
        ->and($result['saved'][$this->aarav->id])->toBe([$this->sanskrit->id => '50'])
        ->and(ExamMark::query()->where('subject_id', $this->english->id)->exists())->toBeFalse();
});

it('refuses a locked subject while the others save', function () {
    ($this->fill)($this->a, $this->english, collect([$this->aarav, $this->bela, $this->chirag])
        ->mapWithKeys(fn ($s) => [$s->id => [$this->notebook => '8', $this->term => '60']])->all());
    $this->entry->submit($this->exam, $this->eight, $this->a, $this->english, $this->principal);

    $result = $this->register->save($this->exam, $this->eight, $this->a, $this->term, [
        $this->aarav->id => [$this->english->id => '10', $this->sanskrit->id => '40'],
        $this->chirag->id => [$this->english->id => '12'],
    ], $this->principal);

    expect($result['errors'][$this->aarav->id][$this->english->id])->toBe('English marks for VIII / A were submitted by Meera Iyer on 09/09/2026. Ask for them to be reopened to change a mark.')
        ->and($result['errors'][$this->chirag->id][$this->english->id])->toContain('were submitted by')
        ->and($result['saved'])->toBe([$this->aarav->id => [$this->sanskrit->id => '40']])
        ->and(ExamMark::query()->where(['subject_id' => $this->english->id, 'student_id' => $this->aarav->id, 'exam_component_id' => $this->term])->value('marks'))->toEqual(60);
});

it('refuses every subject once the exam is closed', function () {
    $this->exam->update(['marks_closed_at' => now(), 'marks_closed_by' => $this->principal->id]);

    $result = $this->register->save($this->exam->fresh(), $this->eight, $this->a, $this->term, [
        $this->aarav->id => [$this->english->id => '10', $this->sanskrit->id => '40'],
    ], $this->principal);

    expect($result['saved'])->toBe([])
        ->and($result['errors'][$this->aarav->id])->toHaveCount(2)
        ->and($result['errors'][$this->aarav->id][$this->sanskrit->id])->toContain('was closed on 09/09/2026');
});

it('lets a teacher save their own subject and refuses the one that is not', function () {
    $result = $this->register->save($this->exam, $this->eight, $this->a, $this->term, [
        $this->aarav->id => [$this->english->id => '60', $this->sanskrit->id => '50'],
    ], $this->teacher);

    expect($result['saved'][$this->aarav->id])->toBe([$this->english->id => '60'])
        ->and($result['errors'][$this->aarav->id][$this->sanskrit->id])->toBe('Marks for Sanskrit in VIII / A are entered by the teacher who takes it.')
        ->and(ExamMark::query()->where('subject_id', $this->sanskrit->id)->exists())->toBeFalse()
        ->and(ExamMark::query()->where('subject_id', $this->english->id)->value('entered_by'))->toBe($this->teacher->id);
});

it('stores "a" as absent, reads it back as AB, and clears a blank box', function () {
    $save = fn (string $value) => $this->register->save($this->exam, $this->eight, $this->a, $this->term,
        [$this->aarav->id => [$this->english->id => $value]], $this->principal);

    expect($save('a')['saved'][$this->aarav->id][$this->english->id])->toBe('AB')
        ->and(ExamMark::query()->sole()->is_absent)->toBeTrue()
        ->and(($this->cells)($this->register->grid($this->exam, $this->eight, $this->a, $this->term, $this->principal))['Aarav']['ENG'])->toBe('AB');

    expect($save('')['saved'][$this->aarav->id][$this->english->id])->toBe('')
        ->and(ExamMark::query()->count())->toBe(0);
});

it('takes a grade in any case, or AB, for a graded subject', function () {
    ($this->withScale)();

    $result = $this->register->save($this->exam, $this->eight, $this->a, $this->term, [
        $this->aarav->id => [$this->art->id => 'b'],
        $this->bela->id => [$this->art->id => 'ab'],
        $this->chirag->id => [$this->art->id => 'Z'],
    ], $this->principal);

    expect($result['saved'])->toBe([$this->aarav->id => [$this->art->id => 'B'], $this->bela->id => [$this->art->id => 'AB']])
        ->and($result['errors'][$this->chirag->id][$this->art->id])->toBe('Type one of A, B, C, or AB for absent.')
        ->and(ExamGrade::query()->where('student_id', $this->bela->id)->sole()->is_absent)->toBeTrue();
});

it('refuses a subject typed into a part it has no box in', function () {
    ($this->withScale)();
    // French has no notebook in this exam.
    $this->exams->savePaper($this->exam, $this->eight, $this->french, ['marks' => [$this->notebook => '0'], 'exam_on' => '2026-09-15']);

    $result = $this->register->save($this->exam, $this->eight, $this->a, $this->notebook, [
        $this->aarav->id => [$this->art->id => 'A', $this->english->id => '8'],
        $this->bela->id => [$this->french->id => '7'],
    ], $this->principal);

    expect($result['errors'])->toBe([
        $this->aarav->id => [$this->art->id => 'Art Education is not entered with Notebook.'],
        $this->bela->id => [$this->french->id => 'French is not entered with Notebook.'],
    ])
        ->and($result['saved'])->toBe([$this->aarav->id => [$this->english->id => '8']])
        ->and(ExamGrade::query()->exists())->toBeFalse()
        ->and(ExamMark::query()->where('subject_id', $this->french->id)->exists())->toBeFalse();
});

it('takes grades on the Grades part, and refuses a marked subject there', function () {
    ($this->withScale)();
    $exam = ($this->artOnly)();

    $result = $this->register->save($exam, $this->eight, $this->a, MarkRegisterService::GRADES, [
        $this->aarav->id => [$this->art->id => 'A', $this->english->id => '50'],
    ], $this->principal);

    expect($result['saved'])->toBe([$this->aarav->id => [$this->art->id => 'A']])
        ->and($result['errors'])->toBe([$this->aarav->id => [$this->english->id => 'English is not entered with Grades.']])
        ->and(($this->cells)($this->register->grid($exam, $this->eight, $this->a, MarkRegisterService::GRADES, $this->principal)))
        ->toBe(['Aarav' => ['ART' => 'A'], 'Bela' => ['ART' => ''], 'Chirag' => ['ART' => '']]);
});

it('refuses a subject that is not in the exam', function () {
    $maths = ($this->subject)(['code' => 'MATH', 'name' => 'Mathematics', 'type' => 'THEORY']);

    $result = $this->register->save($this->exam, $this->eight, $this->a, $this->term, [
        $this->aarav->id => [$maths->id => '50', 999999 => '10'],
    ], $this->principal);

    expect($result['saved'])->toBe([])
        ->and($result['errors'][$this->aarav->id][$maths->id])->toContain('Mathematics is not in Half Yearly')
        ->and($result['errors'][$this->aarav->id][999999])->toContain('This subject is not in Half Yearly');
});

it('saves a carried part’s test boxes into those tests, and never its worked-out columns', function () {
    $box = $this->english->id.'-'.$this->pt1->id;

    $result = $this->register->save($this->exam, $this->eight, $this->a, $this->carried, [
        $this->aarav->id => [$box => '30', $this->english->id => '5'],
    ], $this->principal);

    expect($result['saved'][$this->aarav->id])->toBe([$box => '30'])
        ->and($result['errors'][$this->aarav->id][$this->english->id])->toContain('Periodic test is worked out from earlier tests')
        // Only PT 1 is in: 30/40 of 10. PT 2 has nothing yet.
        ->and($result['derived'][$this->aarav->id])->toBe([
            $box.'-s' => '7.5',
            $this->english->id.'-'.$this->pt2->id.'-s' => '',
            $this->english->id.'-best' => '7.5',
            $this->english->id => '7.5',
        ]);

    expect(ExamMark::query()->where('exam_id', $this->pt1->id)->where('student_id', $this->aarav->id)->value('marks'))->toEqual(30)
        ->and(ExamMark::query()->where('exam_id', $this->exam->id)->exists())->toBeFalse();
});

it('keeps a test’s own rules when its box is typed on the register', function () {
    // Asha teaches English in VIII A only - not Sanskrit.
    $result = $this->register->save($this->exam, $this->eight, $this->a, $this->carried, [
        $this->aarav->id => [$this->sanskrit->id.'-'.$this->pt1->id => '20', $this->english->id.'-'.$this->pt1->id => '50'],
    ], $this->teacher);

    expect($result['saved'])->toBe([])
        ->and($result['errors'][$this->aarav->id])->toHaveKeys([$this->sanskrit->id.'-'.$this->pt1->id, $this->english->id.'-'.$this->pt1->id])
        ->and($result['errors'][$this->aarav->id][$this->english->id.'-'.$this->pt1->id])->toContain('out of 40');

    expect(ExamMark::query()->exists())->toBeFalse();
});

it('returns what each box now holds, written the one way', function () {
    $result = $this->register->save($this->exam, $this->eight, $this->a, $this->term, [
        $this->aarav->id => [$this->english->id => '32.50'],
        $this->bela->id => [$this->english->id => ' 07 '],
        $this->chirag->id => [$this->english->id => 'Absent'],
    ], $this->principal);

    expect($result['saved'])->toBe([
        $this->aarav->id => [$this->english->id => '32.5'],
        $this->bela->id => [$this->english->id => '7'],
        $this->chirag->id => [$this->english->id => 'AB'],
    ]);
});

// --------------------------------------------------------------- summary

it('counts, per section, the students with a box still empty in each typed part', function () {
    $read = fn () => collect($this->register->summary($this->exam, $this->principal)->sole()['parts'])
        ->mapWithKeys(fn ($p) => [$p['title'] => collect($p['sections'])->map(fn ($s) => [$s['section']?->name, $s['students'], $s['missing']])->all()])
        ->all();

    $summary = $this->register->summary($this->exam, $this->principal)->sole();

    expect($summary['class']->is($this->eight))->toBeTrue()
        ->and($summary['total'])->toBe(100)
        ->and(collect($summary['parts'])->pluck('students', 'title')->all())->toBe(['Notebook' => 4, 'Term exam' => 4])
        // The carried part is worked out, never behind.
        ->and($read())->toBe([
            'Notebook' => [['A', 3, 3], ['B', 1, 1]],
            'Term exam' => [['A', 3, 3], ['B', 1, 1]],
        ]);

    // Every notebook box - an optional subject only for those who chose it.
    ($this->fill)($this->a, $this->english, collect([$this->aarav, $this->bela, $this->chirag])->mapWithKeys(fn ($s) => [$s->id => [$this->notebook => '8']])->all());
    ($this->fill)($this->a, $this->sanskrit, [$this->aarav->id => [$this->notebook => '7'], $this->chirag->id => [$this->notebook => 'A']]);
    ($this->fill)($this->b, $this->english, [$this->dev->id => [$this->notebook => '9']]);

    expect($read())->toBe([
        'Notebook' => [['A', 3, 1], ['B', 1, 0]],
        'Term exam' => [['A', 3, 3], ['B', 1, 1]],
    ]);

    ($this->fill)($this->a, $this->french, [$this->bela->id => [$this->notebook => '6']]);

    expect($read()['Notebook'])->toBe([['A', 3, 0], ['B', 1, 0]]);
});

it('counts a graded box with the grades part once a scale applies', function () {
    $termA = fn () => collect($this->register->summary($this->exam, $this->principal)->sole()['parts'])
        ->firstWhere('title', 'Term exam')['sections'][0]['missing'];

    ($this->fill)($this->a, $this->english, collect([$this->aarav, $this->bela, $this->chirag])->mapWithKeys(fn ($s) => [$s->id => [$this->term => '60']])->all());
    ($this->fill)($this->a, $this->sanskrit, [$this->aarav->id => [$this->term => '60'], $this->chirag->id => [$this->term => '60']]);
    ($this->fill)($this->a, $this->french, [$this->bela->id => [$this->term => '60']]);

    // No scale: Art has no list, so nothing of it is missing.
    expect($termA())->toBe(0);

    ($this->withScale)();
    expect($termA())->toBe(3);

    ($this->fill)($this->a, $this->art, [$this->aarav->id => ['grade' => 'A'], $this->bela->id => ['grade' => 'AB']]);
    expect($termA())->toBe(1);
});

it('gives a teacher a summary of their own lists only', function () {
    $summary = $this->register->summary($this->exam, $this->teacher)->sole();

    expect(collect($summary['parts'])->map(fn ($p) => [$p['title'], $p['students'], collect($p['sections'])->map(fn ($s) => $s['section']->name)->all()])->all())
        ->toBe([['Notebook', 3, ['A']], ['Term exam', 3, ['A']]]);

    // A teacher with no lists has nothing to chase.
    $nobody = User::factory()->create(['role_id' => $this->teacherRole->id]);
    expect($this->register->summary($this->exam, $nobody))->toBeEmpty();
});

// --------------------------------------------------------------- missing

it('names the students with an empty box and the subjects still empty', function () {
    ($this->fill)($this->a, $this->english, [$this->aarav->id => [$this->term => '60'], $this->bela->id => [$this->term => '55']]);
    ($this->fill)($this->a, $this->sanskrit, [$this->aarav->id => [$this->term => '50']]);

    $missing = $this->register->missing($this->exam, $this->eight, $this->a, $this->term, $this->principal);

    expect($missing->map(fn ($m) => [$m['student']->first_name, $m['subjects']])->all())->toBe([
        ['Bela', ['French']],
        ['Chirag', ['English', 'Sanskrit']],
    ]);

    // A teacher is behind only on their own subject.
    expect($this->register->missing($this->exam, $this->eight, $this->a, $this->term, $this->teacher)->map(fn ($m) => [$m['student']->first_name, $m['subjects']])->all())
        ->toBe([['Chirag', ['English']]]);
});

// --------------------------------------------------------------- the log

it('lists every box with a value, who entered it and when, latest first', function () {
    ($this->withScale)();

    ($this->fill)($this->a, $this->english, [$this->aarav->id => [$this->term => '60']]);
    ($this->fill)($this->b, $this->english, [$this->dev->id => [$this->term => '50']]);
    $this->travelTo(Carbon::parse('2026-09-09 11:00'));
    ($this->fill)($this->a, $this->art, [$this->bela->id => ['grade' => 'a']]);
    $this->travelTo(Carbon::parse('2026-09-09 12:00'));
    ($this->fill)($this->a, $this->english, [$this->aarav->id => [$this->term => '62']]);

    $page = $this->register->entries($this->exam, $this->principal);
    $read = fn ($page) => collect($page->items())->map(fn ($e) => [$e['student']->first_name, $e['subject'], $e['part'], $e['value']])->all();

    expect($page->total())->toBe(3)
        ->and($read($page))->toBe([
            ['Aarav', 'English', 'Term exam', '62'],
            ['Bela', 'Art Education', 'Grade', 'A'],
            ['Dev', 'English', 'Term exam', '50'],
        ]);

    [$aarav, $bela] = $page->items();

    expect($aarav['class'])->toBe('VIII / A')
        ->and((string) $aarav['roll'])->toBe('1')
        ->and($aarav['by'])->toBe('Meera Iyer')
        ->and($aarav['entered_at']->format('H:i'))->toBe('10:00')
        // Changed after it was first entered...
        ->and($aarav['changed_at']?->format('H:i'))->toBe('12:00')
        // ...and never changed.
        ->and($bela['entered_at']->format('H:i'))->toBe('11:00')
        ->and($bela['changed_at'])->toBeNull();

    // Absent reads AB.
    ($this->fill)($this->b, $this->english, [$this->dev->id => [$this->term => 'a']]);
    expect(collect($this->register->entries($this->exam, $this->principal, ['section' => $this->b->id])->items())->pluck('value')->all())->toBe(['AB']);
});

it('filters the log by class, section, subject and part, and pages it', function () {
    ($this->withScale)();
    ($this->fill)($this->a, $this->english, [$this->aarav->id => [$this->notebook => '8', $this->term => '60']]);
    ($this->fill)($this->b, $this->english, [$this->dev->id => [$this->term => '50']]);
    ($this->fill)($this->a, $this->art, [$this->bela->id => ['grade' => 'A']]);

    $who = fn (array $filters, ?User $user = null) => collect($this->register->entries($this->exam, $user ?? $this->principal, $filters)->items())
        ->map(fn ($e) => $e['student']->first_name.' '.$e['part'])->sort()->values()->all();

    expect($who([]))->toBe(['Aarav Notebook', 'Aarav Term exam', 'Bela Grade', 'Dev Term exam'])
        ->and($who(['class' => $this->eight->id]))->toHaveCount(4)
        ->and($who(['section' => $this->b->id]))->toBe(['Dev Term exam'])
        ->and($who(['subject' => $this->art->id]))->toBe(['Bela Grade'])
        ->and($who(['part' => $this->term]))->toBe(['Aarav Term exam', 'Dev Term exam'])
        ->and($who(['part' => MarkRegisterService::GRADES]))->toBe(['Bela Grade'])
        // From a URL the part comes as text.
        ->and($who(['part' => '0']))->toBe(['Bela Grade'])
        ->and($who(['part' => (string) $this->notebook]))->toBe(['Aarav Notebook'])
        ->and($who(['part' => '']))->toHaveCount(4)
        // A teacher sees only the lists they teach.
        ->and($who([], $this->teacher))->toBe(['Aarav Notebook', 'Aarav Term exam']);

    $page = $this->register->entries($this->exam, $this->principal, [], 3);
    expect($page->total())->toBe(4)->and($page->items())->toHaveCount(3)->and($page->lastPage())->toBe(2);
});

it('lists the changes across lists, with class and subject names', function () {
    ($this->withScale)();
    ($this->fill)($this->a, $this->english, collect([$this->aarav, $this->bela, $this->chirag])
        ->mapWithKeys(fn ($s) => [$s->id => [$this->notebook => '8', $this->term => '60']])->all());
    ($this->fill)($this->a, $this->english, [$this->aarav->id => [$this->term => '64']]);
    $this->entry->submit($this->exam, $this->eight, $this->a, $this->english, $this->principal);
    ($this->fill)($this->a, $this->sanskrit, [$this->aarav->id => [$this->term => '50']]);
    ($this->fill)($this->a, $this->sanskrit, [$this->aarav->id => [$this->term => '45']]);
    ($this->fill)($this->a, $this->art, [$this->aarav->id => ['grade' => 'A']]);
    ($this->fill)($this->a, $this->art, [$this->aarav->id => ['grade' => 'B']]);
    ($this->fill)($this->b, $this->english, [$this->dev->id => [$this->term => '50']]);
    ($this->fill)($this->b, $this->english, [$this->dev->id => [$this->term => '']]);

    $read = fn (array $filters = [], ?User $user = null) => collect($this->register->changes($this->exam, $user ?? $this->principal, $filters)->items())
        ->map(fn ($c) => [$c->action, $c->class_label, $c->subject_name, $c->old_value, $c->new_value])->all();

    expect($read())->toBe([
        ['CLEARED', 'VIII / B', 'English', '50', null],
        ['CHANGED', 'VIII / A', 'Art Education', 'A', 'B'],
        ['CHANGED', 'VIII / A', 'Sanskrit', '50', '45'],
        ['SUBMITTED', 'VIII / A', 'English', null, null],
        ['CHANGED', 'VIII / A', 'English', '60', '64'],
    ]);

    expect(array_column($read(['subject' => $this->english->id]), 0))->toBe(['CLEARED', 'SUBMITTED', 'CHANGED'])
        ->and(array_column($read(['section' => $this->b->id]), 2))->toBe(['English'])
        ->and(array_column($read(['class' => $this->eight->id]), 0))->toHaveCount(5)
        ->and(array_column($read(['part' => $this->term]), 2))->toBe(['English', 'Sanskrit', 'English'])
        // Grades only: not the submit, which has no part either.
        ->and(array_column($read(['part' => MarkRegisterService::GRADES]), 2))->toBe(['Art Education'])
        ->and(array_column($read(['part' => '0']), 2))->toBe(['Art Education'])
        ->and(array_column($read([], $this->teacher), 0))->toBe(['SUBMITTED', 'CHANGED']);
});

// ------------------------------------------------------------ permissions

it('gives a teacher the register and its Edit by default', function () {
    expect(Abilities::defaults('teacher'))->toContain('exam.marks.register', 'exam.marks.register:edit')
        ->and(Abilities::defaults('principal'))->toContain('exam.marks.register', 'exam.marks.register:edit');
});

it('copies the register onto an edited role that holds Marks entry, and nothing onto one that does not', function () {
    $permissions = app(PermissionService::class);
    $admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    // Edited before the register existed: Marks entry and its Edit, no register.
    $permissions->set($this->teacherRole, 'staff.view', true, $admin);
    RoleAbility::query()->where('role_id', $this->teacherRole->id)->where('ability', 'like', 'exam.marks.register%')->delete();

    // Edited, and holding only View of Marks entry.
    $viewer = Role::create(['code' => 'test_exam_viewer', 'name' => 'Exam viewer']);
    $permissions->setMany($viewer, ['exam.marks.enter'], true, $admin);

    // Edited, without Marks entry at all.
    $librarian = Role::create(['code' => 'test_keeper', 'name' => 'Record keeper']);
    $permissions->set($librarian, 'students.view', true, $admin);
    RoleAbility::query()->where('role_id', $librarian->id)->where('ability', 'like', 'exam.marks.%')->delete();

    // Never edited: it reads the defaults, and needs no row.
    $untouched = Role::create(['code' => 'test_counsellor', 'name' => 'Counsellor']);

    $migration = require database_path('migrations/2026_09_30_100000_grant_marks_register_page.php');
    $migration->up();
    $migration->up();
    app(RoleAbilities::class)->forget();

    $rows = fn (Role $role) => RoleAbility::query()->where('role_id', $role->id)->where('ability', 'like', 'exam.marks.register%')
        ->orderBy('ability')->pluck('ability')->all();

    expect($rows($this->teacherRole))->toBe(['exam.marks.register', 'exam.marks.register:edit'])
        ->and($rows($viewer))->toBe(['exam.marks.register'])
        ->and($rows($librarian))->toBe([])
        ->and($rows($untouched))->toBe([])
        ->and(Abilities::allows($this->teacher->fresh(), 'exam.marks.register:edit'))->toBeTrue();
});

// ---------------------------------------------------------- query budget

it('opens a register page and its summary without a query per student', function () {
    $nine = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IX', 'name' => 'Class IX', 'sequence' => 90]);

    $subjects = collect([$this->english, $this->sanskrit, $this->french])
        ->merge(collect([['HIN', 'Hindi'], ['MATH', 'Mathematics'], ['SCI', 'Science'], ['SST', 'Social Science']])
            ->map(fn ($s) => ($this->subject)(['code' => $s[0], 'name' => $s[1], 'type' => 'THEORY'])))
        ->push($this->art);

    foreach ($subjects as $subject) {
        $this->structure->assignSubject($nine, $subject);
    }

    ($this->withScale)();

    $students = ['A' => [], 'B' => []];

    foreach ([[$this->a, 40], [$this->b, 3]] as [$section, $count]) {
        for ($i = 1; $i <= $count; $i++) {
            $students[$section->name][] = ($this->enrol)("Pupil {$section->name}{$i}", $nine, $section, $i);
        }
    }

    $exam = $this->exams->saveExam(['name' => 'Pre Board', 'kind' => 'TERM', 'term' => 2, 'starts_on' => '2026-11-02', 'ends_on' => '2026-11-20', 'classes' => [$nine->id]]);
    $this->marks->save($exam, [$nine->id], [
        ['title' => 'Notebook', 'source' => 'INTERNAL', 'marks' => '10'],
        ['title' => 'Term exam', 'source' => 'WRITTEN', 'marks' => '80'],
    ], null, '33');

    foreach ($subjects->values() as $i => $subject) {
        $this->exams->savePaper($exam, $nine, $subject, ['exam_on' => Carbon::parse('2026-11-02')->addWeekdays($i)->toDateString()]);
    }

    $term = $this->marks->components($exam, $nine)->firstWhere('title', 'Term exam')->id;

    // Every box filled, and a day of attendance, in both sections.
    foreach ([$this->a, $this->b] as $section) {
        foreach ($subjects as $subject) {
            $rows = collect($students[$section->name])->mapWithKeys(fn ($s, $i) => [$s->id => $subject->isGraded()
                ? ['grade' => 'B']
                : [$term => (string) (40 + $i % 30)]])->all();
            $this->entry->saveRows($exam, $nine, $section, $subject, $rows, $this->principal);
        }

        foreach ($students[$section->name] as $student) {
            StudentAttendance::create([
                'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
                'school_class_id' => $nine->id, 'section_id' => $section->id, 'date' => '2026-07-01', 'status' => 'P',
            ]);
        }
    }

    // Queries run, and how often the most repeated one ran.
    $measure = function (callable $work): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $work();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $repeat = collect($log)->map(fn ($q) => preg_replace('/[0-9]+/', '?', $q['query']))->countBy()->max() ?? 0;

        return [count($log), $repeat, $result];
    };

    [$forty, $repeat, $grid] = $measure(fn () => $this->register->grid($exam, $nine, $this->a, $term, $this->principal));
    [$three] = $measure(fn () => $this->register->grid($exam, $nine, $this->b, $term, $this->principal));

    expect($grid['rows'])->toHaveCount(40)
        ->and($grid['columns'])->toHaveCount(8)
        ->and($grid['columns']->pluck('filled')->unique()->all())->toBe([40])
        ->and($grid['rows']->first()['attendance'])->toBe(['attended' => 1.0, 'marked' => 1])
        // Forty students cost what three do.
        ->and($forty)->toBe($three)
        ->and($forty)->toBeLessThan(40)
        ->and($repeat)->toBeLessThan(5);

    [$before, $summaryRepeat] = $measure(fn () => $this->register->summary($exam, $this->principal));

    for ($i = 41; $i <= 60; $i++) {
        ($this->enrol)("Pupil A{$i}", $nine, $this->a, $i);
    }

    [$after, , $summary] = $measure(fn () => $this->register->summary($exam, $this->principal));

    $sections = collect(collect($summary->first(fn ($row) => $row['class']->is($nine))['parts'])->firstWhere('title', 'Term exam')['sections'])
        ->map(fn ($s) => [$s['section']->name, $s['students'], $s['missing']])->all();

    expect($after)->toBe($before)
        ->and($summaryRepeat)->toBeLessThan(5)
        // The twenty new pupils have nothing typed yet.
        ->and($sections)->toBe([['A', 60, 20], ['B', 3, 0]]);
});

it('opens the whole section to its class teacher, and only her subject elsewhere', function () {
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->eight->id, 'section_id' => $this->b->id, 'staff_id' => $this->teacher->staff->id,
    ]);
    app(TeachingScope::class)->forget();

    $codes = fn (?Section $section) => $this->register->grid($this->exam, $this->eight, $section, $this->term, $this->teacher)['columns']
        ->map(fn (array $c) => $c['subject']->code)->sort()->values()->all();

    // VIII B is her own class: every subject marked in the part (Art is graded, so not here). VIII A: her English only.
    expect($codes($this->b))->toBe(['ENG', 'FR', 'SANS'])
        ->and($codes($this->a))->toBe(['ENG']);

    // And she may type them: Dev's English in VIII B goes in.
    ($this->fill)($this->b, $this->english, [$this->dev->id => [$this->term => '50']], $this->teacher);
    expect(fn () => ($this->fill)($this->a, $this->french, [$this->bela->id => [$this->term => '50']], $this->teacher))
        ->toThrow(AuthorizationException::class);
});
