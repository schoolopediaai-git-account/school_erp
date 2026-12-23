<?php

use App\Livewire\Exams\MarksEntry;
use App\Livewire\Exams\MarksRegister;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamGrade;
use App\Models\ExamMark;
use App\Models\GradeScale;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\GradeScaleService;
use App\Services\MarkDistributionService;
use App\Services\MarkEntryService;
use App\Services\MarkRegisterService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| Simple grades, rule 5 (docs/design/simple-grades-plan.md): a Grade subject's
| box reads what is typed - marks, a grade of the scale (any case), a
| percentage (the grade it reaches, on a scale with percentages), AB for
| absent; anything else is refused with the scale's grades. One reading
| (MarkEntryService::readTyped) for Marks entry, the Marks register and the
| app.
|
| Class VIII A, three students. English is a Grade subject on "A - C" (A from
| 62 %, B from 32 %, C from 0); Art is a Grade subject on "Words" (Good, Fair -
| no percentages). A Unit test has one part (Written, 50); the Half Yearly
| has two (Notebook 10, Term exam 80).
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $structure = app(AcademicStructureService::class);
    $this->exams = app(ExamService::class);
    $this->marks = app(MarkDistributionService::class);
    $this->entry = app(MarkEntryService::class);
    $this->register = app(MarkRegisterService::class);
    $grades = app(GradeScaleService::class);

    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->eight->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);

    $subject = fn (array $data) => $structure->saveSubject($data + ['source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33, 'type' => 'THEORY']);
    $this->english = $subject(['code' => 'ENG', 'name' => 'English']);
    $this->art = $subject(['code' => 'ART', 'name' => 'Art Education', 'category' => 'CO_SCHOLASTIC']);
    $this->maths = $subject(['code' => 'MATH', 'name' => 'Mathematics']);

    foreach ([$this->english, $this->art, $this->maths] as $s) {
        $structure->assignSubject($this->eight, $s);
    }

    $scale = function (string $name, array $bands) use ($grades): GradeScale {
        $scale = $grades->create($name);
        $grades->saveBands($scale->versions()->sole(), $bands);

        return $scale->fresh();
    };

    $this->letters = $scale('A - C', [
        ['grade' => 'A', 'min' => 62, 'remark' => 'Outstanding'],
        ['grade' => 'B', 'min' => 32, 'remark' => 'Very good'],
        ['grade' => 'C', 'min' => 0, 'remark' => 'Fair'],
    ]);
    $this->words = $scale('Words', [
        ['grade' => 'Good', 'remark' => 'Does well'],
        ['grade' => 'Fair', 'remark' => 'Keeps trying'],
    ]);

    foreach ([[$this->english, $this->letters], [$this->art, $this->words]] as [$s, $sc]) {
        $structure->setResultAs($s, 'MARKS_OR_GRADE');
        $grades->setSubjectScale($s->fresh(), $sc->id);
    }

    $this->english = $this->english->fresh();
    $this->art = $this->art->fresh();

    $enrol = function (string $name, int $roll): Student {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => AcademicSession::sole()->id, 'student_id' => $student->id,
            'school_class_id' => $this->eight->id, 'section_id' => $this->a->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->aarav = $enrol('Aarav', 1);
    $this->bela = $enrol('Bela', 2);
    $this->chirag = $enrol('Chirag', 3);

    $this->principal = User::factory()->create(['name' => 'Meera Iyer', 'role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal'])->id]);

    // Unit test: one part, Written out of 50.
    $this->unit = $this->exams->saveExam(['name' => 'Unit Test', 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => '2026-10-05', 'ends_on' => '2026-10-09', 'classes' => [$this->eight->id]]);
    $this->marks->save($this->unit, [$this->eight->id], [['title' => 'Written', 'source' => 'WRITTEN', 'marks' => '50']], null, '17');

    // Half Yearly: Notebook 10 + Term exam 80.
    $this->half = $this->exams->saveExam(['name' => 'Half Yearly', 'kind' => 'TERM', 'term' => 1, 'starts_on' => '2026-09-10', 'ends_on' => '2026-09-20', 'classes' => [$this->eight->id]]);
    $this->marks->save($this->half, [$this->eight->id], [
        ['title' => 'Notebook', 'source' => 'INTERNAL', 'marks' => '10'],
        ['title' => 'Term exam', 'source' => 'WRITTEN', 'marks' => '80'],
    ], null, '33');

    foreach ([$this->unit, $this->half] as $exam) {
        foreach ([$this->english, $this->art, $this->maths] as $s) {
            $this->exams->savePaper($exam, $this->eight, $s, ['exam_on' => '2026-10-05']);
        }
        $this->exams->publish($exam);
    }

    $part = fn (Exam $exam, string $title) => (int) $this->marks->components($exam, $this->eight)->firstWhere('title', $title)->id;
    $this->written = $part($this->unit, 'Written');
    $this->notebook = $part($this->half, 'Notebook');
    $this->term = $part($this->half, 'Term exam');

    $this->save = fn (Subject $subject, array $rows, ?Exam $exam = null) => $this->entry
        ->saveRows($exam ?? $this->unit, $this->eight, $this->a, $subject, $rows, $this->principal);

    $this->gradeOf = fn (Student $student, Subject $subject, ?Exam $exam = null) => ExamGrade::query()
        ->where(['exam_id' => ($exam ?? $this->unit)->id, 'student_id' => $student->id, 'subject_id' => $subject->id])->first();
    $this->markOf = fn (Student $student, Subject $subject, int $part) => ExamMark::query()
        ->where(['student_id' => $student->id, 'subject_id' => $subject->id, 'exam_component_id' => $part])->first();
});

// ------------------------------------------------------------ the reading

it('reads a typed box as marks, a grade, a percentage, absent or empty', function () {
    $version = $this->letters->versionOn(Carbon::parse('2026-10-05'))->load('bands');
    $read = fn (string $typed) => $this->entry->readTyped($this->english, $version, $typed, 50.0);

    expect($read('45'))->toBe(['kind' => 'marks', 'marks' => 45.0])
        ->and($read(' 32.25 '))->toBe(['kind' => 'marks', 'marks' => 32.25])
        ->and($read('b')['kind'])->toBe('grade')
        ->and($read('b')['band']->grade)->toBe('B')
        ->and($read('62%')['band']->grade)->toBe('A')
        ->and($read('61.99 %')['band']->grade)->toBe('B')
        ->and($read('61.99 %')['percent'])->toBe(61.99)
        ->and($read('ab'))->toBe(['kind' => 'absent'])
        ->and($read('Absent'))->toBe(['kind' => 'absent'])
        ->and($read(''))->toBe(['kind' => 'empty'])
        ->and($read('51')['kind'])->toBe('invalid')
        ->and($read('32.555')['kind'])->toBe('invalid')
        ->and($read('101%')['message'])->toBe('A percentage is at most 100%.')
        ->and($read('Z9')['message'])->toBe('Type marks, a grade (A, B, C) or a percentage (62%). AB for absent.');

    // A word grade, any case; no percentages on that scale.
    $words = $this->words->versionOn(Carbon::parse('2026-10-05'))->load('bands');
    $art = fn (string $typed) => $this->entry->readTyped($this->art, $words, $typed, 50.0);

    expect($art('good')['band']->grade)->toBe('Good')
        ->and($art('62%')['message'])->toBe('This scale has no percentages. Type marks or a grade.')
        ->and($art('Excellent')['message'])->toBe('Type marks or a grade (Good, Fair). AB for absent.');

    // A Number subject is as it was: numbers, and A for absent.
    expect($this->entry->readTyped($this->maths, null, 'A', 50.0))->toBe(['kind' => 'absent'])
        ->and($this->entry->readTyped($this->maths, null, '62%', 50.0)['kind'])->toBe('invalid');
});

// ------------------------------------------------------------ saving (one part)

it('saves a number as marks, a letter or a percentage as the grade, AB as absent', function () {
    $result = ($this->save)($this->english, [
        $this->aarav->id => [MarkEntryService::VALUE => '45'],
        $this->bela->id => [MarkEntryService::VALUE => 'b'],
        $this->chirag->id => [MarkEntryService::VALUE => '62%'],
    ]);

    expect($result['errors'])->toBe([])
        // 45 / 50 = 90 %: shown as the A the marks reach.
        ->and((float) ($this->markOf)($this->aarav, $this->english, $this->written)->marks)->toBe(45.0)
        ->and($result['saved'][$this->aarav->id]['grade'])->toBe('A')
        ->and($result['saved'][$this->aarav->id]['value'])->toBe('45')
        ->and(($this->gradeOf)($this->aarav, $this->english))->toBeNull()
        ->and(($this->gradeOf)($this->bela, $this->english)->band->grade)->toBe('B')
        ->and($result['saved'][$this->bela->id]['value'])->toBe('B')
        // 62 % is an A - saved as the grade, no marks.
        ->and(($this->gradeOf)($this->chirag, $this->english)->band->grade)->toBe('A')
        ->and(($this->markOf)($this->chirag, $this->english, $this->written))->toBeNull()
        ->and($result['saved'][$this->chirag->id]['value'])->toBe('A');

    // Marks over a grade clear it; a grade over marks clears them; AB is absent.
    ($this->save)($this->english, [
        $this->aarav->id => [MarkEntryService::VALUE => 'c'],
        $this->bela->id => [MarkEntryService::VALUE => '20.5'],
        $this->chirag->id => [MarkEntryService::VALUE => 'AB'],
    ]);

    expect(($this->markOf)($this->aarav, $this->english, $this->written))->toBeNull()
        ->and(($this->gradeOf)($this->aarav, $this->english)->band->grade)->toBe('C')
        ->and(($this->gradeOf)($this->bela, $this->english))->toBeNull()
        ->and((float) ($this->markOf)($this->bela, $this->english, $this->written)->marks)->toBe(20.5)
        ->and(($this->gradeOf)($this->chirag, $this->english))->toBeNull()
        ->and(($this->markOf)($this->chirag, $this->english, $this->written)->is_absent)->toBeTrue();

    // Empty clears both.
    ($this->save)($this->english, [$this->aarav->id => [MarkEntryService::VALUE => ''], $this->bela->id => [MarkEntryService::VALUE => '']]);

    expect(($this->gradeOf)($this->aarav, $this->english))->toBeNull()
        ->and(($this->markOf)($this->bela, $this->english, $this->written))->toBeNull();
});

it('refuses a wrong value, marks over the maximum, and a percentage on a scale without one', function () {
    ($this->save)($this->english, [$this->aarav->id => [MarkEntryService::VALUE => '40']]);

    $result = ($this->save)($this->english, [
        $this->aarav->id => [MarkEntryService::VALUE => 'Z'],
        $this->bela->id => [MarkEntryService::VALUE => '51'],
        $this->chirag->id => [MarkEntryService::VALUE => '3 marks'],
    ]);

    expect($result['saved'])->toBe([])
        ->and($result['errors'][$this->aarav->id][MarkEntryService::VALUE])->toBe('Type marks, a grade (A, B, C) or a percentage (62%). AB for absent.')
        ->and($result['errors'][$this->bela->id][MarkEntryService::VALUE])->toBe('Written is out of 50.')
        ->and($result['errors'])->toHaveKey($this->chirag->id)
        // Nothing changed for a refused row.
        ->and((float) ($this->markOf)($this->aarav, $this->english, $this->written)->marks)->toBe(40.0);

    $art = ($this->save)($this->art, [
        $this->aarav->id => [MarkEntryService::VALUE => '62%'],
        $this->bela->id => [MarkEntryService::VALUE => 'fair'],
        $this->chirag->id => [MarkEntryService::VALUE => '18'],
    ]);

    expect($art['errors'][$this->aarav->id][MarkEntryService::VALUE])->toBe('This scale has no percentages. Type marks or a grade.')
        ->and(($this->gradeOf)($this->bela, $this->art)->band->grade)->toBe('Fair')
        // No percentages: marks stay marks.
        ->and((float) ($this->markOf)($this->chirag, $this->art, $this->written)->marks)->toBe(18.0)
        ->and($art['saved'][$this->chirag->id]['grade'])->toBeNull();
});

it('reads a letter or a percentage typed in the part box itself', function () {
    $result = ($this->save)($this->english, [
        $this->aarav->id => [$this->written => 'a'],
        $this->bela->id => [$this->written => '40%'],
        $this->chirag->id => [$this->written => '12'],
    ]);

    expect($result['errors'])->toBe([])
        ->and(($this->gradeOf)($this->aarav, $this->english)->band->grade)->toBe('A')
        ->and(($this->gradeOf)($this->bela, $this->english)->band->grade)->toBe('B')
        ->and((float) ($this->markOf)($this->chirag, $this->english, $this->written)->marks)->toBe(12.0);
});

// ------------------------------------------------------------ several parts

it('takes marks in the part boxes and a grade or a percentage in the grade box when a paper has parts', function () {
    $result = ($this->save)($this->english, [
        $this->aarav->id => [$this->notebook => '8', $this->term => '60'],
        $this->bela->id => [MarkEntryService::VALUE => '35%'],
        $this->chirag->id => [MarkEntryService::GRADE => '70 %'],
    ], $this->half);

    expect($result['errors'])->toBe([])
        ->and((float) ($this->markOf)($this->aarav, $this->english, $this->term)->marks)->toBe(60.0)
        ->and(($this->gradeOf)($this->bela, $this->english, $this->half)->band->grade)->toBe('B')
        ->and(($this->gradeOf)($this->chirag, $this->english, $this->half)->band->grade)->toBe('A');

    // A number in the one box cannot say which part it is for.
    $refused = ($this->save)($this->english, [$this->aarav->id => [MarkEntryService::VALUE => '45']], $this->half);

    expect($refused['errors'][$this->aarav->id][MarkEntryService::VALUE])->toBe('Type the marks in each part’s box. This box takes a grade or a percentage.');
});

// ------------------------------------------------------------ the screens

it('shows one box a student on Marks entry for a one-part Grade subject', function () {
    ($this->save)($this->english, [$this->bela->id => [MarkEntryService::VALUE => 'B'], $this->aarav->id => [MarkEntryService::VALUE => '41']]);

    $sheet = $this->entry->sheet($this->unit, $this->eight, $this->a, $this->english, $this->principal);

    expect($sheet['one_box'])->toBeTrue()
        ->and($sheet['percent'])->toBeTrue()
        ->and($sheet['rows']->mapWithKeys(fn ($r) => [$r['student']->first_name => $r['value']])->all())
        ->toBe(['Aarav' => '41', 'Bela' => 'B', 'Chirag' => '']);

    $screen = Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->unit->id, 'class' => $this->eight->id, 'section' => $this->a->id, 'subject' => $this->english->id])
        ->test(MarksEntry::class)
        ->assertOk()
        ->assertSee('Type marks, a grade (A), or a percentage (62%). AB for absent.')
        // No grade list to pick from any more.
        ->assertDontSee('AB · absent');

    $back = $screen->call('saveRows', [$this->chirag->id => [MarkEntryService::VALUE => '70%']])->effects['returns'][0];

    expect($back['ok'])->toBeTrue()
        ->and($back['errors'])->toBe([])
        ->and($back['saved'][$this->chirag->id]['direct'])->toBeTrue()
        ->and($back['saved'][$this->chirag->id]['value'])->toBe('A')
        ->and(($this->gradeOf)($this->chirag, $this->english)->band->grade)->toBe('A');

    // Several parts: the part boxes and a typed Grade box.
    Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->half->id, 'class' => $this->eight->id, 'section' => $this->a->id, 'subject' => $this->english->id])
        ->test(MarksEntry::class)
        ->assertOk()
        ->assertSee('in the Grade box', false)
        ->assertDontSee('AB · absent');
});

it('takes a letter or a percentage in a register box', function () {
    $result = Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->unit->id, 'class' => $this->eight->id, 'section' => $this->a->id, 'part' => $this->written])
        ->test(MarksRegister::class)
        ->call('saveRows', [
            $this->aarav->id => [$this->english->id => '62%'],
            $this->bela->id => [$this->english->id => 'b', $this->art->id => '62%'],
            $this->chirag->id => [$this->english->id => '30'],
        ])->effects['returns'][0];

    expect($result['saved'][$this->aarav->id][$this->english->id])->toBe('A')
        ->and($result['saved'][$this->bela->id][$this->english->id])->toBe('B')
        ->and($result['saved'][$this->chirag->id][$this->english->id])->toBe('30')
        ->and($result['errors'][$this->bela->id][$this->art->id])->toBe('This scale has no percentages. Type marks or a grade.')
        ->and(($this->gradeOf)($this->aarav, $this->english)->band->grade)->toBe('A');

    $grid = $this->register->grid($this->unit, $this->eight, $this->a, $this->written, $this->principal);
    $column = $grid['columns']->firstWhere('subject_id', $this->english->id);

    expect($column['mins'])->toBe([62.0, 32.0, 0.0])
        ->and($grid['columns']->firstWhere('subject_id', $this->art->id)['mins'])->toBe([null, null]);
});

// ------------------------------------------------------------ the app

it('takes the typed value over the API and says so on the list', function () {
    Sanctum::actingAs($this->principal, ['exam.marks.register', 'exam.marks.register:edit']);
    $query = ['exam' => $this->unit->id, 'class' => 'VIII', 'section' => 'A', 'subject' => 'ENG'];

    $this->getJson('/api/v1/marks/sheet?'.http_build_query($query))
        ->assertOk()
        ->assertJsonPath('data.either', true)
        ->assertJsonPath('data.value_box', true)
        ->assertJsonPath('data.one_box', true)
        ->assertJsonPath('data.percent', true)
        ->assertJsonPath('data.hint', 'Type marks, a grade (A), or a percentage (62%). AB for absent.')
        ->assertJsonPath('data.rows.0.value', '');

    $response = $this->postJson('/api/v1/marks/sheet', $query + ['rows' => [
        $this->aarav->id => ['value' => '62%'],
        $this->bela->id => ['value' => '44'],
        $this->chirag->id => ['value' => 'Q'],
    ]]);

    expect($response->json('errors')["rows.{$this->chirag->id}.value"])->toBe(['Type marks, a grade (A, B, C) or a percentage (62%). AB for absent.']);

    $response
        ->assertStatus(422)
        ->assertJsonPath('data.saved.0.value', 'A')
        ->assertJsonPath('data.saved.0.direct', true)
        ->assertJsonPath('data.saved.1.value', '44')
        // 44 / 50 = 88 %: an A from the marks.
        ->assertJsonPath('data.saved.1.grade', 'A');

    // The old keys still work: a grade, and marks by part id.
    $this->postJson('/api/v1/marks/sheet', $query + ['rows' => [
        $this->chirag->id => ['grade' => 'c'],
        $this->aarav->id => [(string) $this->written => '10'],
    ]])->assertOk();

    expect(($this->gradeOf)($this->chirag, $this->english)->band->grade)->toBe('C')
        ->and(($this->gradeOf)($this->aarav, $this->english))->toBeNull();

    // A Number subject's list has no value box.
    $this->getJson('/api/v1/marks/sheet?'.http_build_query(['subject' => 'MATH'] + $query))
        ->assertOk()
        ->assertJsonPath('data.value_box', false)
        ->assertJsonPath('data.hint', null);
});
