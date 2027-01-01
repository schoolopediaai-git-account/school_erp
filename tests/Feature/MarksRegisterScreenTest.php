<?php

use App\Livewire\Exams\MarksRegister;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\ExamMark;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\GradeScaleService;
use App\Services\MarkDistributionService;
use App\Services\MarkEntryService;
use App\Services\MarkRegisterService;
use App\Services\StudentSubjectService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;

/*
| Examination → Marks register, the screen (MarksRegister). The rules of a box
| are MarkRegisterService's and have their own tests; these are what the
| screen adds: who may open it, the criteria and the address, what the
| browser is handed, and saving through it.
|
| Class VIII, sections A (Aarav 1, Bela 2, Chirag 3) and B (Dev 1). English
| for everyone; Sanskrit or French as a choice - Aarav and Chirag took
| Sanskrit, Bela French; Art is graded. The Half Yearly is Periodic test 10
| (worked out from PT 1) + Notebook 10 + Term exam 80. Asha teaches English
| in VIII A only.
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
    $exams = app(ExamService::class);
    $marks = app(MarkDistributionService::class);
    $this->entry = app(MarkEntryService::class);

    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    foreach ([$this->a, $this->b] as $section) {
        $this->eight->sections()->attach($section->id, ['school_id' => $this->school->id, 'is_active' => true]);
    }

    $subject = fn (array $data) => $structure->saveSubject($data + ['source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33]);
    $this->english = $subject(['code' => 'ENG', 'name' => 'English', 'type' => 'THEORY']);
    $this->sanskrit = $subject(['code' => 'SANS', 'name' => 'Sanskrit', 'type' => 'THEORY']);
    $this->french = $subject(['code' => 'FR', 'name' => 'French', 'type' => 'THEORY']);
    $this->art = $subject(['code' => 'ART', 'name' => 'Art Education', 'type' => 'PRACTICAL', 'category' => 'CO_SCHOLASTIC']);

    foreach ([$this->english, $this->sanskrit, $this->french, $this->art] as $s) {
        $structure->assignSubject($this->eight, $s);
    }

    $options = app(StudentSubjectService::class);
    $options->setOptional($this->eight, $this->sanskrit, true, 'Third language');
    $options->setOptional($this->eight, $this->french, true, 'Third language');

    $enrol = function (string $name, Section $section, int $roll) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $this->eight->id, 'section_id' => $section->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->aarav = $enrol('Aarav', $this->a, 1);
    $this->bela = $enrol('Bela', $this->a, 2);
    $this->chirag = $enrol('Chirag', $this->a, 3);
    $this->dev = $enrol('Dev', $this->b, 1);

    $options->pick($this->aarav, $this->sanskrit);
    $options->pick($this->chirag, $this->sanskrit);
    $options->pick($this->bela, $this->french);

    $teacherRole = Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher']);
    $this->teacher = User::factory()->create(['name' => 'Asha Rao', 'role_id' => $teacherRole->id]);
    $staff = Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Rao',
        'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $teacherRole->id, 'user_id' => $this->teacher->id,
    ]);
    DB::table('subject_teachers')->insert([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'school_class_id' => $this->eight->id,
        'section_id' => $this->a->id, 'subject_id' => $this->english->id, 'staff_id' => $staff->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->principal = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal'])->id]);

    $this->pt1 = $exams->saveExam(['name' => 'Periodic Test 1', 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => '2026-07-20', 'ends_on' => '2026-07-25', 'classes' => [$this->eight->id]]);
    $marks->save($this->pt1, [$this->eight->id], [['title' => 'Test paper', 'source' => 'WRITTEN', 'marks' => '40']], null, '14');
    $exams->savePaper($this->pt1, $this->eight, $this->english, ['exam_on' => '2026-07-20']);
    $exams->publish($this->pt1);

    $this->exam = $exams->saveExam(['name' => 'Half Yearly', 'kind' => 'TERM', 'term' => 1, 'starts_on' => '2026-09-10', 'ends_on' => '2026-09-20', 'classes' => [$this->eight->id]]);
    $marks->save($this->exam, [$this->eight->id], [
        ['title' => 'Periodic test', 'source' => 'CARRIED', 'marks' => '10', 'from' => [$this->pt1->id]],
        ['title' => 'Notebook', 'source' => 'INTERNAL', 'marks' => '10'],
        ['title' => 'Term exam', 'source' => 'WRITTEN', 'marks' => '80'],
    ], null, '33');

    foreach ([[$this->english, '2026-09-14'], [$this->sanskrit, '2026-09-15'], [$this->french, '2026-09-15'], [$this->art, '2026-09-16']] as [$s, $on]) {
        $exams->savePaper($this->exam, $this->eight, $s, ['exam_on' => $on]);
    }

    $exams->publish($this->exam);

    $part = fn ($exam, string $title) => $marks->components($exam, $this->eight)->firstWhere('title', $title)->id;
    $this->notebook = $part($this->exam, 'Notebook');
    $this->term = $part($this->exam, 'Term exam');
    $this->carried = $part($this->exam, 'Periodic test');
    $this->pt1Paper = $part($this->pt1, 'Test paper');

    $this->grades = function () {
        $scale = app(GradeScaleService::class)->createFromTemplate('cbse-coscholastic-3');
        app(GradeScaleService::class)->setUses($scale, [], []);
    };

    // The register open on VIII A, Term exam, as someone.
    $this->open = fn (User $user, array $query = []) => Livewire::actingAs($user)
        ->withQueryParams($query + ['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id, 'part' => $this->term])
        ->test(MarksRegister::class);
});

function registerMark(int $exam, int $student, int $subject, int $part): ?ExamMark
{
    return ExamMark::query()->where(['exam_id' => $exam, 'student_id' => $student, 'subject_id' => $subject, 'exam_component_id' => $part])->first();
}

// ------------------------------------------------------------ who may

it('is the marks register page, and nobody without it gets in', function () {
    $this->actingAs($this->principal)->get(route('exams.register'))
        ->assertOk()
        ->assertSee('Select criteria')
        ->assertSee('Marks of');

    $role = Role::create(['code' => 'reader', 'name' => 'Reader', 'scope' => 'staff']);
    DB::table('role_abilities')->insert(['role_id' => $role->id, 'ability' => 'exam.marks.enter', 'created_at' => now(), 'updated_at' => now()]);
    $role->forceFill(['abilities_configured_at' => now()])->save();
    app(RoleAbilities::class)->forget();

    $this->actingAs(User::factory()->create(['role_id' => $role->id]))->get(route('exams.register'))->assertForbidden();
});

// ------------------------------------------------------------ criteria

it('lists the classes before any exam is picked', function () {
    Livewire::actingAs($this->principal)
        ->test(MarksRegister::class)
        ->assertSet('classId', null)
        ->assertSet('examId', null)
        ->assertViewHas('grid', null)
        ->assertViewHas('classes', fn ($rows) => $rows->map(fn ($row) => $row['class']->id)->all() === [$this->eight->id])
        ->assertViewHas('examOptions', [])
        ->assertSee('Select section');
});

it('walks class, section, exam and part, and keeps them in the address', function () {
    $screen = Livewire::actingAs($this->principal)
        ->test(MarksRegister::class)
        ->set('classId', $this->eight->id)
        // Two sections and two exams: nothing is picked for them.
        ->assertSet('sectionId', null)
        ->assertSet('examId', null)
        ->assertSet('partId', null)
        ->assertViewHas('sectionOptions', [$this->a->id => 'A', $this->b->id => 'B'])
        ->assertViewHas('examOptions', fn ($options) => collect($options)->sortKeys()->all() === collect([$this->pt1->id => 'Periodic Test 1', $this->exam->id => 'Half Yearly'])->sortKeys()->all())
        ->assertViewHas('partOptions', []);

    $screen->set('sectionId', $this->a->id)
        ->set('examId', $this->exam->id)
        ->assertSet('partId', null)
        ->assertViewHas('partOptions', [
            $this->carried => 'Periodic test · out of 10 · worked out',
            $this->notebook => 'Notebook · out of 10',
            $this->term => 'Term exam · out of 80 · with grades',
        ]);

    $screen->set('partId', $this->notebook);
    expect($screen->viewData('grid'))->not->toBeNull();

    // A new exam keeps the class and section; Periodic Test 1 has one part,
    // so it is picked.
    $screen->set('examId', $this->pt1->id)
        ->assertSet('classId', $this->eight->id)
        ->assertSet('sectionId', $this->a->id)
        ->assertSet('partId', $this->pt1Paper);

    // A class change empties the section but keeps an exam the class still has.
    $screen->set('classId', $this->eight->id)
        ->assertSet('sectionId', null)
        ->assertSet('examId', $this->pt1->id)
        ->assertSet('partId', $this->pt1Paper);
});

it('stays on the same part when another exam has one of that name', function () {
    $annual = app(ExamService::class)->saveExam(['name' => 'Annual', 'kind' => 'TERM', 'term' => 2, 'classes' => [$this->eight->id]]);
    $marks = app(MarkDistributionService::class);
    $marks->save($annual, [$this->eight->id], [['title' => 'Notebook', 'source' => 'INTERNAL', 'marks' => '5'], ['title' => 'Annual paper', 'source' => 'WRITTEN', 'marks' => '95']]);
    app(ExamService::class)->savePaper($annual, $this->eight, $this->english, []);
    $notebook = $marks->components($annual, $this->eight)->firstWhere('title', 'Notebook')->id;

    ($this->open)($this->principal, ['part' => $this->notebook])
        ->set('examId', $annual->id)
        ->assertSet('partId', $notebook)
        ->set('examId', $this->exam->id)
        ->assertSet('partId', $this->notebook);

    // "Term exam" is not one of the Annual's: nothing is guessed.
    ($this->open)($this->principal, ['part' => $this->term])->set('examId', $annual->id)->assertSet('partId', null);
});

it('drops what the address names that the class does not have', function () {
    ($this->open)($this->principal, ['section' => 999999, 'part' => 999999])
        ->assertSet('classId', $this->eight->id)
        ->assertSet('examId', $this->exam->id)
        ->assertSet('sectionId', null)
        ->assertSet('partId', null);

    ($this->open)($this->principal, ['exam' => 999999])
        ->assertSet('classId', $this->eight->id)
        ->assertSet('examId', null)
        ->assertSet('partId', null);

    ($this->open)($this->principal, ['class' => 999999])
        ->assertSet('classId', null)
        ->assertSet('sectionId', null)
        ->assertSet('partId', null);
});

it('keeps the exam on a class change only when the new class has it', function () {
    $structure = app(AcademicStructureService::class);
    $exams = app(ExamService::class);
    $marks = app(MarkDistributionService::class);

    $nine = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IX', 'name' => 'Class IX', 'sequence' => 90]);
    $nine->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $structure->assignSubject($nine, $this->english);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => Student::factory()->create(['school_id' => $this->school->id])->id,
        'school_class_id' => $nine->id, 'section_id' => $this->a->id, 'roll_no' => 1, 'status' => 'ACTIVE',
    ]);
    $unit = $exams->saveExam(['name' => 'Unit Test IX', 'classes' => [$nine->id]]);
    $marks->save($unit, [$nine->id], [['title' => 'Paper', 'source' => 'WRITTEN', 'marks' => '20']]);
    $exams->savePaper($unit, $nine, $this->english, []);

    // Classes in school order, before any exam.
    $screen = Livewire::actingAs($this->principal)->test(MarksRegister::class)
        ->assertViewHas('classes', fn ($rows) => $rows->map(fn ($row) => $row['class']->code)->all() === ['VIII', 'IX']);

    $screen->set('classId', $this->eight->id)->set('examId', $this->exam->id);

    // IX is not in the Half Yearly: dropped, and IX's one exam picked.
    $screen->set('classId', $nine->id)
        ->assertSet('examId', $unit->id)
        ->assertViewHas('examOptions', [$unit->id => 'Unit Test IX']);

    // Back to VIII: Unit Test IX is not VIII's, and VIII has two to pick from.
    $screen->set('classId', $this->eight->id)->assertSet('examId', null);
});

it('lists only the exams of the picked section', function () {
    $exams = app(ExamService::class);
    $marks = app(MarkDistributionService::class);

    // A French test; Asha also takes French in VIII B.
    $french = $exams->saveExam(['name' => 'French Test', 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => '2026-08-01', 'ends_on' => '2026-08-02', 'classes' => [$this->eight->id]]);
    $marks->save($french, [$this->eight->id], [['title' => 'Paper', 'source' => 'WRITTEN', 'marks' => '20']]);
    $exams->savePaper($french, $this->eight, $this->french, ['exam_on' => '2026-08-01']);
    $exams->publish($french);
    DB::table('subject_teachers')->insert([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'school_class_id' => $this->eight->id,
        'section_id' => $this->b->id, 'subject_id' => $this->french->id, 'staff_id' => Staff::where('user_id', $this->teacher->id)->value('id'),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $screen = Livewire::actingAs($this->teacher)->test(MarksRegister::class)
        ->set('classId', $this->eight->id)
        ->assertViewHas('sectionOptions', [$this->a->id => 'A', $this->b->id => 'B'])
        ->assertViewHas('examOptions', fn ($o) => array_key_exists($french->id, $o) && array_key_exists($this->pt1->id, $o));

    // VIII A: English only, so no French Test.
    $screen->set('sectionId', $this->a->id)
        ->assertViewHas('examOptions', fn ($o) => ! array_key_exists($french->id, $o) && array_key_exists($this->pt1->id, $o));

    // VIII B: the French Test and the Half Yearly's French, never PT 1's English.
    $screen->set('examId', $this->exam->id)
        ->set('sectionId', $this->b->id)
        ->assertSet('examId', $this->exam->id)
        ->assertViewHas('examOptions', fn ($o) => array_key_exists($french->id, $o) && ! array_key_exists($this->pt1->id, $o));
});

it('offers a stream before the exam, and lists only that stream’s exams', function () {
    $science = Lookup::create(['school_id' => $this->school->id, 'type' => 'stream', 'code' => 'SCI_MR', 'name' => 'Science']);
    $commerce = Lookup::create(['school_id' => $this->school->id, 'type' => 'stream', 'code' => 'COM_MR', 'name' => 'Commerce']);
    app(LookupCatalogue::class)->forget();
    Enrollment::whereIn('student_id', [$this->aarav->id, $this->chirag->id])->update(['stream_id' => $science->id]);
    Enrollment::whereIn('student_id', [$this->bela->id, $this->dev->id])->update(['stream_id' => $commerce->id]);

    // French only: Science (English + Sanskrit here) sits no paper of it.
    $exams = app(ExamService::class);
    $french = $exams->saveExam(['name' => 'French Test', 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => '2026-08-01', 'ends_on' => '2026-08-02', 'classes' => [$this->eight->id]]);
    app(MarkDistributionService::class)->save($french, [$this->eight->id], [['title' => 'Paper', 'source' => 'WRITTEN', 'marks' => '20']]);
    $exams->savePaper($french, $this->eight, $this->french, ['exam_on' => '2026-08-01']);
    $exams->publish($french);

    // The Stream dropdown is in the criteria as soon as the class is picked.
    $screen = Livewire::actingAs($this->principal)->test(MarksRegister::class)
        ->set('classId', $this->eight->id)
        ->assertViewHas('grid', null)
        ->assertSeeHtml('name="registerStream"')
        ->assertViewHas('streamOptions', [$commerce->id => 'Commerce', $science->id => 'Science'])
        ->assertViewHas('examOptions', fn ($o) => array_key_exists($french->id, $o));

    $screen->set('streamId', $science->id)
        ->assertViewHas('examOptions', fn ($o) => ! array_key_exists($french->id, $o) && array_key_exists($this->exam->id, $o));

    $screen->set('streamId', $commerce->id)->set('examId', $french->id);

    // Section B has Commerce only, and nobody there took French: the stream
    // stays, the French Test goes.
    $screen->set('sectionId', $this->b->id)
        ->assertViewHas('streamOptions', [$commerce->id => 'Commerce'])
        ->assertSet('streamId', $commerce->id)
        ->assertSet('examId', null);

    // Science would show nobody in B; the exam picked stays.
    $screen->set('examId', $this->exam->id)
        ->set('streamId', $science->id)
        ->assertSet('streamId', null)
        ->assertSet('examId', $this->exam->id);

    // The grid takes the stream: VIII A, Commerce is Bela.
    $grid = ($this->open)($this->principal, ['stream' => $commerce->id])->viewData('sheet');
    expect(collect($grid['students'])->pluck('id')->all())->toBe([$this->bela->id]);
});

it('has no stream dropdown for a class without streams, before or after the grid', function () {
    ($this->open)($this->principal)
        ->assertViewHas('streamOptions', [])
        ->assertViewHas('grid', fn ($grid) => $grid !== null)
        ->assertDontSeeHtml('name="registerStream"');
});

// ------------------------------------------------------------ the grid

it('hands the browser the students, one column a subject and every box', function () {
    ($this->grades)();

    $screen = ($this->open)($this->principal)
        ->assertSee('VIII / A')
        ->assertSee('from the daily register');

    $sheet = $screen->viewData('sheet');

    expect(collect($sheet['columns'])->map(fn ($c) => [$c['name'], $c['max'], $c['graded']])->all())->toBe([
        ['English', 80, false],
        ['Sanskrit', 80, false],
        ['French', 80, false],
        ['Art Education', null, true],
    ])
        ->and(collect($sheet['students'])->pluck('name')->map(fn ($n) => explode(' ', $n)[0])->all())->toBe(['Aarav', 'Bela', 'Chirag'])
        ->and($sheet['columns'][3]['bands'])->not->toBeEmpty();

    $values = json_decode(json_encode($sheet['values']), true);

    // Optional subjects: a box only for whoever chose it.
    expect($values[$this->aarav->id][$this->french->id])->toBeNull()
        ->and($values[$this->aarav->id][$this->sanskrit->id])->toBe('')
        ->and($values[$this->bela->id][$this->sanskrit->id])->toBeNull()
        ->and($values[$this->bela->id][$this->french->id])->toBe('');

    // Two kinds of subject: the view tabs.
    expect($screen->viewData('grid')['kinds'])->toHaveCount(2);
});

it('says which graded subject has no scale, and hides graded ones from a smaller part', function () {
    ($this->open)($this->principal)
        ->assertSee('Art Education is not shown')
        ->assertSee('Grade scales');

    ($this->grades)();

    $sheet = ($this->open)($this->principal, ['part' => $this->notebook])->viewData('sheet');
    expect(collect($sheet['columns'])->pluck('name')->all())->toBe(['English', 'Sanskrit', 'French']);
});

it('opens a worked-out part with a box for each earlier test, and answers what it works out to', function () {
    $screen = ($this->open)($this->principal, ['part' => $this->carried])
        ->assertSee('Periodic Test 1');

    $english = $this->english->id;
    $box = $english.'-'.$this->pt1->id;

    // English: PT 1's box, its share of 10, the part. Sanskrit and French sit no test.
    expect(collect($screen->viewData('sheet')['columns'])->map(fn ($c) => [$c['id'], $c['role'], $c['carried']])->all())->toBe([
        [$box, 'box', false],
        [$box.'-s', 'scaled', true],
        [$english, 'value', true],
        [$this->sanskrit->id, 'value', true],
        [$this->french->id, 'value', true],
    ])->and($screen->viewData('readOnly'))->toBeNull();

    $result = $screen->call('saveRows', [$this->aarav->id => [$box => '30']])->effects['returns'][0];

    expect($result['saved'][$this->aarav->id])->toBe([$box => '30'])
        ->and($result['derived'][$this->aarav->id])->toBe([$box.'-s' => '7.5', $english => '7.5'])
        ->and((float) registerMark($this->pt1->id, $this->aarav->id, $english, $this->pt1Paper)->marks)->toBe(30.0);
});

it('keeps each response small with a full class', function () {
    ($this->grades)();

    foreach (range(4, 60) as $roll) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Kid'.$roll]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $this->eight->id, 'section_id' => $this->a->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);
    }

    $html = ($this->open)($this->principal)->html();

    expect(count(($this->open)($this->principal)->viewData('sheet')['students']))->toBe(60)
        ->and(strlen($html))->toBeLessThan(100_000);
});

// ------------------------------------------------------------ saving

it('saves the boxes sent and paints the refused ones', function () {
    $screen = ($this->open)($this->principal)->call('saveRows', [
        $this->aarav->id => [$this->english->id => '72.50', $this->sanskrit->id => 'a'],
        $this->bela->id => [$this->english->id => '99'],
    ]);

    $result = $screen->effects['returns'][0];

    expect($result['ok'])->toBeTrue()
        ->and($result['saved'][$this->aarav->id])->toBe([$this->english->id => '72.5', $this->sanskrit->id => 'AB'])
        ->and($result['errors'][$this->bela->id][$this->english->id])->toContain('80');

    expect((float) registerMark($this->exam->id, $this->aarav->id, $this->english->id, $this->term)->marks)->toBe(72.5)
        ->and(registerMark($this->exam->id, $this->aarav->id, $this->sanskrit->id, $this->term)->is_absent)->toBeTrue()
        ->and(registerMark($this->exam->id, $this->bela->id, $this->english->id, $this->term))->toBeNull();

    $screen->assertDispatched('toast', variant: 'error');
});

it('never touches a box that was not sent', function () {
    $this->entry->saveRows($this->exam, $this->eight, $this->a, $this->english, [$this->aarav->id => [$this->notebook => '8', $this->term => '60']], $this->principal);

    ($this->open)($this->principal)->call('saveRows', [$this->aarav->id => [$this->english->id => '61']]);

    expect((float) registerMark($this->exam->id, $this->aarav->id, $this->english->id, $this->notebook)->marks)->toBe(8.0)
        ->and((float) registerMark($this->exam->id, $this->aarav->id, $this->english->id, $this->term)->marks)->toBe(61.0);
});

it('refuses to save without the register’s Edit, and says it is read-only', function () {
    $role = Role::create(['code' => 'marks_reader', 'name' => 'Marks reader', 'scope' => 'staff']);
    foreach (['exam.marks.register', 'exam.marks.all'] as $ability) {
        DB::table('role_abilities')->insert(['role_id' => $role->id, 'ability' => $ability, 'created_at' => now(), 'updated_at' => now()]);
    }
    $role->forceFill(['abilities_configured_at' => now()])->save();
    app(RoleAbilities::class)->forget();
    $reader = User::factory()->create(['role_id' => $role->id]);

    $screen = ($this->open)($reader)
        ->assertSee('You can see these marks but not change them.')
        ->call('saveRows', [$this->aarav->id => [$this->english->id => '50']])
        ->assertDispatched('toast', variant: 'error');

    expect(registerMark($this->exam->id, $this->aarav->id, $this->english->id, $this->term))->toBeNull();
});

it('gives a teacher only the subjects and sections they teach', function () {
    ($this->grades)();

    $screen = Livewire::actingAs($this->teacher)
        ->withQueryParams(['exam' => $this->exam->id, 'class' => $this->eight->id, 'part' => $this->term])
        ->test(MarksRegister::class)
        // One section of theirs: offered, but left for them to pick.
        ->assertSet('sectionId', null)
        ->assertViewHas('sectionOptions', [$this->a->id => 'A'])
        ->set('sectionId', $this->a->id);

    expect(collect($screen->viewData('sheet')['columns'])->pluck('name')->all())->toBe(['English']);

    // Sanskrit is not theirs: refused, box by box.
    $result = $screen->call('saveRows', [$this->aarav->id => [$this->english->id => '40', $this->sanskrit->id => '40']])->effects['returns'][0];

    expect($result['saved'][$this->aarav->id])->toBe([$this->english->id => '40'])
        ->and($result['errors'][$this->aarav->id])->toHaveKey($this->sanskrit->id);

    // Section B is not theirs either: dropped from the address, not swapped for A.
    Livewire::actingAs($this->teacher)
        ->withQueryParams(['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->b->id, 'part' => $this->term])
        ->test(MarksRegister::class)
        ->assertSet('sectionId', null);
});

it('shows a subject submitted on Marks entry locked, and refuses its boxes', function () {
    $this->entry->saveRows($this->exam, $this->eight, $this->a, $this->english, [
        $this->aarav->id => [$this->notebook => '8', $this->term => '60'],
        $this->bela->id => [$this->notebook => '7', $this->term => '50'],
        $this->chirag->id => [$this->notebook => '9', $this->term => '70'],
    ], $this->principal);
    $this->entry->submit($this->exam, $this->eight, $this->a, $this->english, $this->principal);

    $screen = ($this->open)($this->principal)->assertSee('Locked subjects were submitted on Marks entry');
    $english = collect($screen->viewData('sheet')['columns'])->firstWhere('name', 'English');

    expect($english['locked'])->toContain('Submitted by');

    $result = $screen->call('saveRows', [$this->aarav->id => [$this->english->id => '10', $this->sanskrit->id => '33']])->effects['returns'][0];

    expect($result['errors'][$this->aarav->id])->toHaveKey($this->english->id)
        ->and($result['saved'][$this->aarav->id])->toBe([$this->sanskrit->id => '33'])
        ->and((float) registerMark($this->exam->id, $this->aarav->id, $this->english->id, $this->term)->marks)->toBe(60.0);
});

it('is read-only once the exam’s marks entry is closed', function () {
    $this->exam->update(['marks_closed_at' => now(), 'marks_closed_by' => $this->principal->id]);

    $screen = ($this->open)($this->principal)->assertSee('was closed on');

    expect($screen->viewData('readOnly'))->toContain('closed');

    $result = $screen->call('saveRows', [$this->aarav->id => [$this->english->id => '50']])->effects['returns'][0];

    expect($result['errors'][$this->aarav->id])->toHaveKey($this->english->id)
        ->and(registerMark($this->exam->id, $this->aarav->id, $this->english->id, $this->term))->toBeNull();
});

it('says what to do when there is nothing to open', function () {
    // A teacher with no subject in the exam.
    $nobody = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher'])->id]);

    Livewire::actingAs($nobody)
        ->withQueryParams(['exam' => $this->exam->id])
        ->test(MarksRegister::class)
        ->assertSee('No class of yours has marks to enter yet.')
        ->assertDontSee('Half Yearly')
        ->assertSee('Subject teachers');
});

it('says so when the class has no exam for the stream picked', function () {
    $structure = app(AcademicStructureService::class);
    $exams = app(ExamService::class);

    // Class X: Sanskrit is a choice and the only paper; the one Commerce
    // student did not take it.
    $ten = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'X', 'name' => 'Class X', 'sequence' => 100]);
    $ten->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $structure->assignSubject($ten, $this->english);
    $structure->assignSubject($ten, $this->sanskrit);
    app(StudentSubjectService::class)->setOptional($ten, $this->sanskrit, true, 'Language');
    $commerce = Lookup::create(['school_id' => $this->school->id, 'type' => 'stream', 'code' => 'COM_MR2', 'name' => 'Commerce']);
    $science = Lookup::create(['school_id' => $this->school->id, 'type' => 'stream', 'code' => 'SCI_MR2', 'name' => 'Science']);
    app(LookupCatalogue::class)->forget();

    foreach ([$commerce, $science] as $i => $stream) {
        $student = Student::factory()->create(['school_id' => $this->school->id]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $ten->id, 'section_id' => $this->a->id, 'roll_no' => $i + 1, 'status' => 'ACTIVE', 'stream_id' => $stream->id,
        ]);
        if ($stream->is($science)) {
            app(StudentSubjectService::class)->pick($student, $this->sanskrit);
        }
    }

    $test = $exams->saveExam(['name' => 'Sanskrit Test', 'classes' => [$ten->id]]);
    app(MarkDistributionService::class)->save($test, [$ten->id], [['title' => 'Paper', 'source' => 'WRITTEN', 'marks' => '20']]);
    $exams->savePaper($test, $ten, $this->sanskrit, []);

    Livewire::actingAs($this->principal)->test(MarksRegister::class)
        ->set('classId', $ten->id)
        ->assertSet('examId', $test->id)
        ->set('streamId', $commerce->id)
        ->assertSet('examId', null)
        ->assertViewHas('examOptions', [])
        ->assertSee('No exam has marks for Class X · Commerce yet.')
        ->assertSee('Try another section or stream.');
});

// ------------------------------------------------------------ students who left, views, taking it away

it('shows the students who left, and never saves a mark of theirs', function () {
    $tc = app(LookupCatalogue::class)->firstMappedTo('student_status', 'TRANSFERRED');
    $tcId = app(LookupCatalogue::class)->id('student_status', $tc);

    ($this->open)($this->principal)->assertDontSee('Active students');

    $this->bela->forceFill(['status' => $tc])->save();
    Enrollment::where('student_id', $this->bela->id)->update(['status' => 'TRANSFERRED']);

    ($this->open)($this->principal)
        ->assertSee('Active students')
        ->assertViewHas('sheet', fn ($sheet) => count($sheet['students']) === 2);

    $screen = ($this->open)($this->principal, ['students' => $tcId])
        ->assertSee('These students have left')
        ->assertViewHas('sheet', fn ($sheet) => collect($sheet['students'])->pluck('id')->all() === [$this->bela->id]);

    $screen->call('saveRows', [$this->bela->id => [$this->english->id => '50']]);
    expect(registerMark($this->exam->id, $this->bela->id, $this->english->id, $this->term))->toBeNull();

    // Bela left from Science. Commerce picked with it shows nobody - never
    // Bela under a dropdown that says Commerce.
    [$science, $commerce] = collect(['SCI_T', 'COM_T'])->map(fn ($code) => Lookup::create(['type' => 'stream', 'code' => $code, 'name' => $code])->id)->all();
    Enrollment::where('student_id', $this->bela->id)->update(['stream_id' => $science]);
    Enrollment::where('student_id', $this->aarav->id)->update(['stream_id' => $commerce]);
    ($this->open)($this->principal, ['students' => $tcId])->set('streamId', $commerce)
        ->assertSet('streamId', $commerce)
        ->assertViewHas('grid', fn ($grid) => $grid['rows']->isEmpty())
        ->assertSee('Nobody in this stream is on the list.');

    // A status nobody left with goes back to the active students.
    ($this->open)($this->principal, ['students' => 999999])->assertSet('statusId', null);
});

it('has the view buttons and the class of each student', function () {
    ($this->grades)();

    ($this->open)($this->principal)
        ->assertSee(['Number marks', 'Grade marks', 'Class / Section', 'Copy', 'Excel', 'CSV', 'Print / PDF'])
        ->assertViewHas('sheet', fn ($sheet) => $sheet['students'][0]['cls'] === 'VIII / A');

    // Nothing graded in a smaller part.
    ($this->open)($this->principal, ['part' => $this->notebook])->assertSee('Number marks')->assertDontSee('Grade marks');
});

it('downloads only the columns and students asked for', function () {
    $screen = ($this->open)($this->principal);
    $screen->call('saveRows', [$this->aarav->id => [$this->english->id => '61.5'], $this->bela->id => [$this->english->id => 'A']]);
    $screen->call('exportExcel', [$this->english->id], [$this->aarav->id, $this->dev->id], true)->assertFileDownloaded();

    $file = tempnam(sys_get_temp_dir(), 'reg');
    file_put_contents($file, base64_decode($screen->effects['download']['content']));
    $reader = new Reader;
    $reader->open($file);
    $rows = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = $row->toArray();
        }
    }
    $reader->close();
    unlink($file);

    $last = end($rows);
    expect($rows[count($rows) - 2])->toContain('English (80)')->not->toContain('Sanskrit (80)')
        ->and($last[2])->toBe('VIII / A')
        ->and($last[3])->toContain('Aarav')
        ->and(end($last))->toEqual(61.5)
        // Dev is in VIII B, and Bela was not asked for.
        ->and(collect($rows)->flatten()->implode('|'))->not->toContain('Bela')->not->toContain('|Dev ');
});

// Periodic tests as each class type runs them: I-VIII typed in the term, IX-X
// the best 2 of 3 tests, XI-XII no periodic test.
it('opens the periodic test each class is set up with', function () {
    $structure = app(AcademicStructureService::class);
    $exams = app(ExamService::class);
    $marks = app(MarkDistributionService::class);

    $make = function (string $code, int $sequence) use ($structure) {
        $class = SchoolClass::firstOrCreate(['school_id' => $this->school->id, 'code' => $code], ['name' => 'Class '.$code, 'sequence' => $sequence]);
        if ($code !== 'VIII') {
            $class->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
            $structure->assignSubject($class, $this->english);
        }
        $student = Student::factory()->create(['school_id' => $this->school->id]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $class->id, 'section_id' => $this->a->id, 'roll_no' => 9, 'status' => 'ACTIVE',
        ]);

        return [$class, $student];
    };
    $exam = function (string $name, SchoolClass $class, array $parts) use ($exams, $marks) {
        $exam = $exams->saveExam(['name' => $name.' '.$class->code, 'classes' => [$class->id]]);
        $marks->save($exam, [$class->id], $parts);
        $exams->savePaper($exam, $class, $this->english, []);

        return $exam;
    };
    $partId = fn ($exam, $class, $title) => $marks->components($exam, $class)->firstWhere('title', $title)->id;
    $open = fn ($exam, $class, $title) => Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $exam->id, 'class' => $class->id, 'section' => $this->a->id, 'part' => $partId($exam, $class, $title)])
        ->test(MarksRegister::class);

    foreach (['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII'] as $i => $code) {
        [$class] = $make($code, $i + 1);
        $term = $exam('Term I', $class, [['title' => 'PT 1', 'source' => 'INTERNAL', 'marks' => '10'], ['title' => 'Term', 'source' => 'WRITTEN', 'marks' => '90']]);
        $columns = $open($term, $class, 'PT 1')->viewData('sheet')['columns'];
        expect(collect($columns)->map(fn ($c) => [$c['name'], $c['max'], $c['carried']])->all())->toBe([['English', 10, false]]);
    }

    foreach (['IX' => 90, 'X' => 100] as $code => $sequence) {
        [$class, $student] = $make($code, $sequence);
        $tests = array_map(fn ($t) => $exam($t[0], $class, [['title' => 'Test', 'source' => 'WRITTEN', 'marks' => $t[1]]]), [['PT-1', '10'], ['PT-2', '80'], ['PT-3', '10']]);
        $all = $exam('All', $class, [
            ['title' => 'PT', 'source' => 'CARRIED', 'marks' => '5', 'from' => array_map(fn ($t) => $t->id, $tests), 'best_of' => '2'],
            ['title' => 'Annual', 'source' => 'WRITTEN', 'marks' => '80'],
        ]);
        $screen = $open($all, $class, 'PT')->assertSee('English (5)');
        $columns = collect($screen->viewData('sheet')['columns']);
        expect($columns->pluck('max')->all())->toBe([10, 5, 80, 5, 10, 5, 10, 5])
            ->and($columns->pluck('role')->all())->toBe(['box', 'scaled', 'box', 'scaled', 'box', 'scaled', 'best', 'value']);

        $boxes = $columns->where('role', 'box')->pluck('id')->all();
        $answer = app(MarkRegisterService::class)->save($all, $class, $this->a, $partId($all, $class, 'PT'), [$student->id => array_combine($boxes, ['8', '40', '9'])], $this->principal);

        // 4, 2.5 and 4.5 out of 5: the best two make 8.5, and half of that is PT.
        expect($answer['derived'][$student->id][$this->english->id.'-best'])->toBe('8.5')
            ->and($answer['derived'][$student->id][$this->english->id])->toBe('4.25');
    }

    foreach (['XI' => 110, 'XII' => 120] as $code => $sequence) {
        [$class] = $make($code, $sequence);
        $half = $exam('Half', $class, [['title' => 'Theory', 'source' => 'WRITTEN', 'marks' => '80'], ['title' => 'Practical', 'source' => 'PRACTICAL', 'marks' => '20']]);
        expect(array_values($open($half, $class, 'Theory')->viewData('partOptions')))->toBe(['Theory · out of 80', 'Practical · out of 20']);
    }
});
