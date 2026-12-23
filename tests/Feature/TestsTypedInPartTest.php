<?php

use App\Livewire\Exams\ExamList;
use App\Livewire\Exams\ExamReports;
use App\Livewire\Exams\ExamSubjects;
use App\Livewire\Exams\MarksEntry;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamComponent;
use App\Models\ExamMark;
use App\Models\ExamMarkSheet;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\AdmitCardService;
use App\Services\ExamService;
use App\Services\ExamSubjectListService;
use App\Services\MarkDistributionService;
use App\Services\MarkEntryService;
use App\Services\MarkRegisterService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| Tests typed in a part (tests-typed-in-part-plan.md, TP.4): the old ERP's
| class IX-X "All -> PT" - a box per test, each scaled to the part, best N.
|
| Class IX, section A: Aarav (1) and Bela (2), English. PT-1 (out of 10),
| PT-2 (out of 80) and PT-3 (out of 10) are tests of their own; "All" has PT
| (out of 5) brought in from the three, best of 2, then Annual Exam (80).
| The switch is set on the part directly - Marks distribution's screen for it
| is TP.3.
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

    $structure = app(AcademicStructureService::class);
    $this->exams = $exams = app(ExamService::class);
    $this->marks = $marks = app(MarkDistributionService::class);
    $this->entry = app(MarkEntryService::class);

    $this->nine = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IX', 'name' => 'Class IX', 'sequence' => 90]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->english = $structure->saveSubject(['code' => 'ENG', 'name' => 'English', 'type' => 'THEORY', 'source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33]);
    $structure->assignSubject($this->nine, $this->english);

    $enrol = function (string $name, int $roll): Student {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $this->nine->id, 'section_id' => $this->a->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->aarav = $enrol('Aarav', 1);
    $this->bela = $enrol('Bela', 2);

    $this->principal = User::factory()->create(['name' => 'Meera Iyer', 'role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal'])->id]);

    $test = function (string $name, string $from, string $outOf) use ($exams, $marks) {
        $exam = $exams->saveExam(['name' => $name, 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => $from, 'ends_on' => Carbon::parse($from)->addDays(2)->toDateString(), 'classes' => [$this->nine->id]]);
        $marks->save($exam, [$this->nine->id], [['title' => 'Test paper', 'source' => 'WRITTEN', 'marks' => $outOf]], null, '3');
        $exams->savePaper($exam, $this->nine, $this->english, ['exam_on' => $from]);

        return $exams->publish($exam);
    };

    $this->pt1 = $test('PT-1', '2026-05-11', '10');
    $this->pt2 = $test('PT-2', '2026-07-13', '80');
    $this->pt3 = $test('PT-3', '2026-08-10', '10');

    $this->all = $exams->saveExam(['name' => 'All', 'kind' => 'TERM', 'term' => 1, 'starts_on' => '2026-09-01', 'ends_on' => '2026-09-08', 'classes' => [$this->nine->id]]);
    $marks->save($this->all, [$this->nine->id], [
        ['title' => 'PT', 'source' => 'CARRIED', 'marks' => '5', 'from' => [$this->pt1->id, $this->pt2->id, $this->pt3->id], 'best_of' => '2'],
        ['title' => 'Annual Exam', 'source' => 'WRITTEN', 'marks' => '80'],
    ], null, '33');
    $exams->savePaper($this->all, $this->nine, $this->english, ['exam_on' => '2026-09-02']);
    $exams->publish($this->all);

    $part = fn (Exam $exam, string $title) => $marks->components($exam, $this->nine)->firstWhere('title', $title);
    $this->pt = $part($this->all, 'PT');
    $this->annual = $part($this->all, 'Annual Exam')->id;
    $this->paper = fn (Exam $exam) => $part($exam, 'Test paper')->id;

    // Tests' marks are typed in this part.
    $this->typeHere = function (bool $on = true): void {
        ExamComponent::query()->whereKey($this->pt->id)->update(['typed_in_part' => $on]);
        $this->pt = $this->pt->fresh();
    };

    $this->key = fn (Exam $test) => MarkEntryService::testKey($this->pt->id, $test->id);
});

// ------------------------------------------------------------------ lists

it('lists the tests on their own until the class types them in the part', function () {
    $names = fn () => [
        'entry' => $this->entry->exams()->pluck('name')->all(),
        'register' => app(MarkRegisterService::class)->classes($this->pt1, $this->principal)->count(),
        'sheets' => $this->entry->sheets($this->pt1, $this->principal)->count(),
    ];

    expect($names())->toBe(['entry' => ['All', 'PT-3', 'PT-2', 'PT-1'], 'register' => 1, 'sheets' => 1]);

    Sanctum::actingAs($this->principal, ['exams.view']);
    $this->getJson('/api/v1/exams')->assertOk()->assertJsonCount(4, 'data');

    $reports = fn () => array_values(Livewire::actingAs($this->principal)->withQueryParams(['class' => $this->nine->id])->test(ExamReports::class, ['page' => 'all-class'])->viewData('examOptions'));
    expect($reports())->toHaveCount(4);

    ($this->typeHere)();

    expect($names())->toBe(['entry' => ['All'], 'register' => 0, 'sheets' => 0]);

    Sanctum::actingAs($this->principal, ['exams.view']);
    $this->getJson('/api/v1/exams')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'All');

    expect($reports())->toHaveCount(1)
        ->and($reports()[0])->toStartWith('All');
});

it('keeps the tests out of the setup and print lists once they are typed in the part', function () {
    $admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $lists = fn () => [
        'subjectsFor' => Livewire::actingAs($admin)->withQueryParams(['class' => $this->nine->id])->test(ExamSubjects::class)->viewData('exams')->pluck('name')->all(),
        'classExams' => app(ExamSubjectListService::class)->examsOf($this->nine)->map(fn ($r) => $r['exam']->name)->all(),
        'admitCards' => app(AdmitCardService::class)->exams($this->nine)->pluck('name')->all(),
        'listed' => $this->exams->listedExams()->pluck('name')->all(),
    ];

    expect($lists()['subjectsFor'])->toContain('PT-1', 'PT-2', 'PT-3', 'All');

    ($this->typeHere)();

    expect($lists())->toBe([
        'subjectsFor' => ['All'],
        'classExams' => ['All'],
        'admitCards' => ['All'],
        'listed' => ['All'],
    ]);
});

// ------------------------------------------------------------ marks entry

it('shows a box per test in the part, and keeps the part read only without the switch', function () {
    $sheet = $this->entry->sheet($this->all, $this->nine, $this->a, $this->english, $this->principal);
    expect($sheet['tests'])->toBe([]);

    ($this->typeHere)();

    $sheet = $this->entry->sheet($this->all, $this->nine, $this->a, $this->english, $this->principal);
    expect(collect($sheet['tests'][$this->pt->id])->map(fn ($box) => [$box['exam']->name, $box['out_of'], $box['entry'] !== null])->all())
        ->toBe([['PT-1', 10, true], ['PT-2', 80, true], ['PT-3', 10, true]])
        ->and($sheet['rows'][0]['tests'])->toBe([($this->key)($this->pt1) => '', ($this->key)($this->pt2) => '', ($this->key)($this->pt3) => '']);

    Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->all->id, 'class' => $this->nine->id, 'section' => $this->a->id, 'subject' => $this->english->id])
        ->test(MarksEntry::class)
        ->assertOk()
        ->assertSee('PT-1')
        ->assertSee('PT-2')
        ->assertSee('out of 80')
        ->assertSee('out of 5 · best 2')
        ->assertDontSee('out of 5 · auto');
});

it('saves a test box into its test and works the part out, best of two, decimals kept', function () {
    ($this->typeHere)();

    $screen = Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->all->id, 'class' => $this->nine->id, 'section' => $this->a->id, 'subject' => $this->english->id])
        ->test(MarksEntry::class);

    // PT-1 7/10 = 3.5, PT-2 50/80 = 3.125, PT-3 9/10 = 4.5: best two 4.5 and 3.5 -> 4.
    $result = $screen->instance()->saveRows([
        $this->aarav->id => [($this->key)($this->pt1) => '7', ($this->key)($this->pt2) => '50', ($this->key)($this->pt3) => '9', $this->annual => '60'],
        // 6.5/10 = 3.25 and 3/10 = 1.5: one decimal more than the boxes.
        $this->bela->id => [($this->key)($this->pt1) => '6.5', ($this->key)($this->pt3) => '3'],
    ], app(MarkEntryService::class));

    expect($result['ok'])->toBeTrue()
        ->and($result['errors'])->toBe([])
        ->and((array) $result['saved'][$this->aarav->id]['carried'])->toBe([$this->pt->id => 4.0])
        ->and($result['saved'][$this->aarav->id]['total'])->toBe('64')
        ->and($result['saved'][$this->aarav->id]['complete'])->toBeTrue()
        ->and((array) $result['saved'][$this->bela->id]['carried'])->toBe([$this->pt->id => 2.38])
        // Annual Exam is still empty for Bela.
        ->and($result['saved'][$this->bela->id]['complete'])->toBeFalse();

    // Stored in the tests, never in All.
    $stored = fn (Exam $test, Student $who) => ExamMark::query()->where('exam_id', $test->id)->where('student_id', $who->id)->value('marks');
    expect((float) $stored($this->pt1, $this->aarav))->toBe(7.0)
        ->and((float) $stored($this->pt2, $this->aarav))->toBe(50.0)
        ->and((float) $stored($this->pt1, $this->bela))->toBe(6.5)
        ->and(ExamMark::query()->where('exam_id', $this->all->id)->where('exam_component_id', $this->pt->id)->exists())->toBeFalse();

    $sheet = $this->entry->sheet($this->all, $this->nine, $this->a, $this->english, $this->principal);
    expect($sheet['rows'][1]['tests'][($this->key)($this->pt1)])->toBe('6.5')
        ->and($sheet['rows'][1]['carried'][$this->pt->id])->toBe(2.38)
        ->and($sheet['rows'][1]['carried_exact'][$this->pt->id])->toBe(2.375)
        ->and($sheet['done'])->toBe(1);
});

it('checks a test box like any other, and lets a locked test alone when it is not changed', function () {
    ($this->typeHere)();

    $result = $this->entry->saveRows($this->all, $this->nine, $this->a, $this->english, [
        $this->aarav->id => [($this->key)($this->pt1) => '11'],
        $this->bela->id => [($this->key)($this->pt1) => 'a', ($this->key)($this->pt2) => '40.123'],
    ], $this->principal);

    expect($result['errors'][$this->aarav->id][($this->key)($this->pt1)])->toContain('out of 10')
        ->and($result['errors'][$this->bela->id][($this->key)($this->pt2)])->toContain('32.5')
        // Bela's PT-1 went in as absent: a test wholly AB counts as 0.
        ->and($result['saved'][$this->bela->id]['tests'][($this->key)($this->pt1)])->toBe('AB')
        ->and($result['saved'][$this->bela->id]['carried'][$this->pt->id])->toEqual(0);

    // The worked-out part is never typed, nor a part not brought in this way.
    $refused = $this->entry->saveRows($this->all, $this->nine, $this->a, $this->english, [
        $this->aarav->id => [$this->annual.'-'.$this->pt1->id => '5'],
    ], $this->principal);
    expect($refused['errors'][$this->aarav->id])->toHaveKey($this->annual.'-'.$this->pt1->id);

    // A row is sent whole: the PT-1 box as stored is left alone even with
    // PT-1's list locked, and the Annual box still saves.
    ExamMarkSheet::query()->updateOrCreate(
        ['exam_id' => $this->pt1->id, 'school_class_id' => $this->nine->id, 'section_id' => $this->a->id, 'subject_id' => $this->english->id],
        ['status' => ExamMarkSheet::SUBMITTED, 'submitted_by' => $this->principal->id, 'submitted_at' => now()],
    );

    $row = $this->entry->saveRows($this->all, $this->nine, $this->a, $this->english, [
        $this->bela->id => [($this->key)($this->pt1) => 'AB', $this->annual => '40'],
    ], $this->principal);
    expect($row['errors'])->toBe([]);

    $changed = $this->entry->saveRows($this->all, $this->nine, $this->a, $this->english, [
        $this->bela->id => [($this->key)($this->pt1) => '5'],
    ], $this->principal);
    expect($changed['errors'][$this->bela->id][($this->key)($this->pt1)])->toContain('submitted');
});

it('needs the part worked out before the list is done, and locks the tests with the list', function () {
    ($this->typeHere)();

    $this->entry->saveRows($this->all, $this->nine, $this->a, $this->english, [
        $this->aarav->id => [$this->annual => '60'],
        $this->bela->id => [$this->annual => '50', ($this->key)($this->pt2) => '40'],
    ], $this->principal);

    expect($this->entry->sheets($this->all, $this->principal)->first()['done'])->toBe(1)
        ->and(fn () => $this->entry->submit($this->all, $this->nine, $this->a, $this->english, $this->principal))
        ->toThrow(RuntimeException::class, 'marks missing');

    $this->entry->saveRows($this->all, $this->nine, $this->a, $this->english, [
        $this->aarav->id => [($this->key)($this->pt3) => '8'],
    ], $this->principal);
    $this->entry->submit($this->all, $this->nine, $this->a, $this->english, $this->principal);

    // Submitted: no test box changes from it, nor from the register.
    expect(fn () => $this->entry->saveRows($this->all, $this->nine, $this->a, $this->english, [
        $this->aarav->id => [($this->key)($this->pt1) => '9'],
    ], $this->principal))->toThrow(RuntimeException::class, 'submitted');

    $register = app(MarkRegisterService::class)->save($this->all, $this->nine, $this->a, $this->pt->id, [
        $this->aarav->id => [$this->english->id.'-'.$this->pt1->id => '9'],
    ], $this->principal);
    expect($register['errors'][$this->aarav->id][$this->english->id.'-'.$this->pt1->id])->toContain('submitted')
        ->and(ExamMark::query()->where('exam_id', $this->pt1->id)->exists())->toBeFalse();
});

// -------------------------------------------------------------------- API

it('gives and takes the test boxes over the API', function () {
    ($this->typeHere)();
    Sanctum::actingAs($this->principal, ['exam.marks.register', 'exam.marks.register:edit']);

    $query = ['exam' => $this->all->id, 'class' => 'IX', 'section' => 'A', 'subject' => 'ENG'];

    $this->getJson('/api/v1/marks/sheet?'.http_build_query($query))
        ->assertOk()
        ->assertJsonPath('data.parts.0.id', $this->annual)
        ->assertJsonPath('data.parts.0.tests', [])
        ->assertJsonPath('data.parts.1.id', $this->pt->id)
        ->assertJsonPath('data.parts.1.typed', false)
        ->assertJsonPath('data.parts.1.max', 5)
        ->assertJsonPath('data.parts.1.best_of', 2)
        ->assertJsonPath('data.parts.1.tests.0', [
            'key' => ($this->key)($this->pt1), 'exam_id' => $this->pt1->id, 'exam_name' => 'PT-1', 'out_of' => 10, 'typed' => true,
        ])
        ->assertJsonPath('data.parts.1.tests.1.out_of', 80)
        ->assertJsonPath('data.rows.0.tests.'.($this->key)($this->pt3), '');

    $this->postJson('/api/v1/marks/sheet', $query + ['rows' => [
        $this->aarav->id => [($this->key)($this->pt1) => '7', ($this->key)($this->pt3) => '9', $this->annual => '60'],
    ]])
        ->assertOk()
        ->assertJsonPath('data.saved.0.tests.'.($this->key)($this->pt1), '7')
        ->assertJsonPath('data.saved.0.carried.'.$this->pt->id, 4)
        ->assertJsonPath('data.saved.0.complete', true);

    $this->postJson('/api/v1/marks/sheet', $query + ['rows' => [
        $this->bela->id => [($this->key)($this->pt2) => '81'],
    ]])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ["rows.{$this->bela->id}.".($this->key)($this->pt2)]]);

    expect((float) ExamMark::query()->where('exam_id', $this->pt3->id)->where('student_id', $this->aarav->id)->value('marks'))->toBe(9.0);

    $this->getJson('/api/v1/marks/sheet?'.http_build_query($query))
        ->assertJsonPath('data.rows.0.tests.'.($this->key)($this->pt1), '7')
        ->assertJsonPath('data.rows.0.carried.'.$this->pt->id, 4);
});

it('shows one PT on Exams, its tests under it, with one Enter marks', function () {
    ($this->typeHere)();
    $admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $html = Livewire::actingAs($admin)->test(ExamList::class)
        ->assertSee('More for PT')
        ->assertSee(['PT-1', 'PT-2', 'PT-3'])
        ->assertSee('out of 5 · best 2 of 3, averaged')
        ->assertDontSee('PT is made from')
        ->html();

    // Enter marks goes to All (the test boxes are there), never to a test.
    expect($html)->toContain(route('exams.entry', ['exam' => $this->all->id]))
        ->not->toContain(route('exams.entry', ['exam' => $this->pt1->id]));
});
