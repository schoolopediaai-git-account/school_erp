<?php

use App\Exceptions\DomainRefusal;
use App\Jobs\BuildReportCards;
use App\Jobs\RefreshExamResults;
use App\Livewire\Exams\Results;
use App\Livewire\Settings\BoardProfile;
use App\Models\AcademicSession;
use App\Models\BoardProfileVersion;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\Family;
use App\Models\GradeScale;
use App\Models\Guardian;
use App\Models\ReportFile;
use App\Models\Result;
use App\Models\ResultSetup;
use App\Models\Role;
use App\Models\RptExamResult;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\BoardProfileService;
use App\Services\ExamReportService;
use App\Services\ExamService;
use App\Services\GradeScaleService;
use App\Services\MarkDistributionService;
use App\Services\MarkEntryService;
use App\Services\ReportCardTemplateService;
use App\Services\ReportFileService;
use App\Services\ResultService;
use App\Services\StudentSubjectService;
use App\Support\Access\Abilities;
use App\Support\Access\ParentScope;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Printing\Letterhead;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

/*
| The result engine (M12-01, M12-03).
|
| Class VIII A: Aarav, Bela, Chirag, Dev. English and Maths are marked (pass
| 33%), Moral Science is marked with no pass mark, Art is graded, Sanskrit is
| optional (only Aarav). Term 1 and Term 2 are each one written paper of 100.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-01 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $structure = app(AcademicStructureService::class);
    $exams = app(ExamService::class);
    $this->entry = app(MarkEntryService::class);
    $this->results = app(ResultService::class);

    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);

    $subject = fn (array $d) => $structure->saveSubject($d + ['pass_percent' => 33]);
    $this->english = $subject(['code' => 'ENG', 'name' => 'English']);
    $this->maths = $subject(['code' => 'MATH', 'name' => 'Maths', 'result_as' => 'MARKS_TO_GRADE']);
    $this->moral = $subject(['code' => 'MORAL', 'name' => 'Moral Science', 'source' => 'SCHOOL', 'pass_percent' => null]);
    $this->art = $subject(['code' => 'ART', 'name' => 'Art', 'category' => 'CO_SCHOLASTIC']);
    $this->sanskrit = $subject(['code' => 'SANS', 'name' => 'Sanskrit']);

    foreach ([$this->english, $this->maths, $this->moral, $this->art, $this->sanskrit] as $s) {
        $structure->assignSubject($this->eight, $s);
    }
    // 33 of 100 to pass, as set on Settings -> Subjects - the only pass marks
    // there are (owner, 2026-09-30). Moral Science fails nobody.
    foreach ([$this->english, $this->maths, $this->sanskrit] as $s) {
        $s->update(['theory_pass_marks' => 33]);
    }
    app(StudentSubjectService::class)->setOptional($this->eight, $this->sanskrit, true, 'Third language');

    foreach (['Aarav', 'Bela', 'Chirag', 'Dev'] as $i => $name) {
        $this->{strtolower($name)} = $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $this->eight->id, 'section_id' => $this->a->id, 'roll_no' => $i + 1, 'status' => 'ACTIVE',
        ]);
    }
    app(StudentSubjectService::class)->pick($this->aarav, $this->sanskrit);

    $grades = app(GradeScaleService::class);
    $grades->createFromTemplate('percentage-five');           // A 80 · B 60 · C 45 · D 33 · E
    $grades->setUses($grades->createFromTemplate('cbse-coscholastic-3'), [], []);

    $this->term = function (string $name, string $on) use ($exams) {
        $exam = $exams->saveExam(['name' => $name, 'kind' => 'TERM', 'starts_on' => $on, 'ends_on' => $on, 'classes' => [$this->eight->id]]);
        app(MarkDistributionService::class)->save($exam, [$this->eight->id], [['title' => 'Written', 'source' => 'WRITTEN', 'marks' => '100']]);
        foreach ([$this->english, $this->maths, $this->moral, $this->art, $this->sanskrit] as $s) {
            $exams->savePaper($exam, $this->eight, $s, ['exam_on' => $on]);
        }

        return $exams->publish($exam);
    };

    $this->t1 = ($this->term)('Term 1', '2026-09-10');
    $this->t2 = ($this->term)('Term 2', '2026-09-21');

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    // marks: exam => subject => [student => value]
    $this->enter = function ($exam, $subject, array $values) {
        $part = app(MarkDistributionService::class)->components($exam, $this->eight)->first()->id;
        $rows = collect($values)->mapWithKeys(fn ($v, $sid) => [$sid => $subject->isGraded() ? ['grade' => $v] : [$part => $v]])->all();
        $result = $this->entry->saveRows($exam, $this->eight, $this->a, $subject, $rows, $this->admin);
        expect($result['errors'])->toBe([]);
    };

    $this->fillTerm = function ($exam, array $eng, array $math, array $moral, array $art, string $sans) {
        $ids = [$this->aarav->id, $this->bela->id, $this->chirag->id, $this->dev->id];
        ($this->enter)($exam, $this->english, array_combine($ids, $eng));
        ($this->enter)($exam, $this->maths, array_combine($ids, $math));
        ($this->enter)($exam, $this->moral, array_combine($ids, $moral));
        ($this->enter)($exam, $this->art, array_combine($ids, $art));
        ($this->enter)($exam, $this->sanskrit, [$this->aarav->id => $sans]);
    };
});

function annual(array $overrides = []): ResultSetup
{
    return app(ResultService::class)->save($overrides + [
        'name' => 'Annual',
        'report_title' => 'Annual Report Card',
        'compartment_limit' => '1',
        'classes' => [test()->eight->id],
        'exams' => [test()->t1->id => '40', test()->t2->id => '60'],
    ]);
}

it('weights the exams, grades, passes and ranks', function () {
    //                         Aarav Bela Chirag Dev
    ($this->fillTerm)($this->t1, ['90', '50', '20', '70'], ['80', '60', '25', '70'], ['10', '10', '10', '10'], ['A', 'B', 'C', 'B'], '70');
    ($this->fillTerm)($this->t2, ['80', '50', '30', '70'], ['90', '60', '20', '70'], ['20', '20', '20', '20'], ['B', 'B', 'C', 'A'], '90');

    $setup = annual();
    expect($this->results->generate($setup, $this->admin))->toBe(4);

    $by = Result::query()->with('student')->get()->keyBy(fn ($r) => $r->student->first_name);

    // Aarav, English: 0.4 × 90 + 0.6 × 80 = 84 of 100.
    $eng = collect($by['Aarav']->subjects)->firstWhere('code', 'ENG');
    expect($eng['obtained'])->toBe(84)
        ->and($eng['max'])->toBe(100)
        ->and($eng['grade'])->toBe('A')
        ->and($eng['passed'])->toBeTrue()
        ->and($eng['exams'][$this->t1->id]['obtained'])->toBe(90);

    // Art is graded: the grade of the last exam, and no marks.
    $art = collect($by['Aarav']->subjects)->firstWhere('code', 'ART');
    expect($art['graded'])->toBeTrue()->and($art['grade'])->toBe('B')->and($art['obtained'])->toBeNull();

    // Sanskrit is only on Aarav's result.
    expect(collect($by['Aarav']->subjects)->pluck('code')->all())->toContain('SANS')
        ->and(collect($by['Bela']->subjects)->pluck('code')->all())->not->toContain('SANS');

    // Aarav: ENG 84 + MATH 86 + MORAL 16 + SANS 82 = 268 of 400 = 67%.
    expect((float) $by['Aarav']->obtained)->toBe(268.0)
        ->and((float) $by['Aarav']->max)->toBe(400.0)
        ->and((float) $by['Aarav']->percent)->toBe(67.0)
        ->and($by['Aarav']->grade)->toBe('B')
        ->and($by['Aarav']->status)->toBe('PASS');

    // Moral Science sets no pass mark: 16% fails nobody.
    expect(collect($by['Bela']->subjects)->firstWhere('code', 'MORAL')['passed'])->toBeNull();

    // Chirag fails English (26%) and Maths (22%): two, over the limit of one.
    expect($by['Chirag']->status)->toBe('FAIL')
        ->and($by['Chirag']->failed_subjects)->toBe(2)
        ->and($by['Chirag']->rank)->toBeNull();

    // Dev: 70 + 70 + 16 of 300 = 52%; Bela: 50 + 60 + 16 = 42%.
    expect($by['Aarav']->rank)->toBe(1)
        ->and($by['Dev']->rank)->toBe(2)
        ->and($by['Bela']->rank)->toBe(3)
        ->and($by['Dev']->section_rank)->toBe(2);
});

it('leaves a normal subject a student does not take out of their result and its total', function () {
    ($this->fillTerm)($this->t1, ['90', '50', '20', '70'], ['80', '60', '25', '70'], ['10', '10', '10', '10'], ['A', 'B', 'C', 'B'], '70');
    ($this->fillTerm)($this->t2, ['80', '50', '30', '70'], ['90', '60', '20', '70'], ['20', '20', '20', '20'], ['B', 'B', 'C', 'A'], '90');
    app(StudentSubjectService::class)->setNormal($this->dev, $this->maths, false);

    $this->results->generate(annual(), $this->admin);
    $by = Result::query()->with('student')->get()->keyBy(fn ($r) => $r->student->first_name);

    expect(collect($by['Dev']->subjects)->pluck('code')->all())->not->toContain('MATH')
        ->and((float) $by['Dev']->max)->toBe(200.0)
        ->and(collect($by['Bela']->subjects)->pluck('code')->all())->toContain('MATH');
});

it('lists the subjects on the marksheet in the order set on Exam subjects, the latest exam’s', function () {
    ($this->fillTerm)($this->t1, ['90', '50', '20', '70'], ['80', '60', '25', '70'], ['10', '10', '10', '10'], ['A', 'B', 'C', 'B'], '70');
    ($this->fillTerm)($this->t2, ['80', '50', '30', '70'], ['90', '60', '20', '70'], ['20', '20', '20', '20'], ['B', 'B', 'C', 'A'], '90');

    $exams = app(ExamService::class);
    // Term 1 keeps the list's order; Term 2, the later exam, puts Maths first.
    $exams->movePaper($this->t2, $this->eight, $this->maths, -1);

    $this->results->generate(annual(), $this->admin);

    $aarav = Result::query()->where('student_id', $this->aarav->id)->sole();

    expect(collect($aarav->subjects)->pluck('code')->take(2)->all())->toBe(['MATH', 'ENG']);
});

it('gives a compartment within the limit, and shares a rank on equal marks', function () {
    ($this->fillTerm)($this->t1, ['60', '60', '20', '60'], ['60', '60', '60', '60'], ['10', '10', '10', '10'], ['A', 'A', 'A', 'A'], '60');
    ($this->fillTerm)($this->t2, ['60', '60', '20', '60'], ['60', '60', '60', '60'], ['10', '10', '10', '10'], ['A', 'A', 'A', 'A'], '60');

    $this->results->generate(annual(), $this->admin);
    $by = Result::query()->with('student')->get()->keyBy(fn ($r) => $r->student->first_name);

    // Aarav has Sanskrit too: 190 of 400 is 47.5%. Bela and Dev: 130 of 300.
    expect($by['Chirag']->status)->toBe('COMPARTMENT')
        ->and($by['Chirag']->rank)->toBeNull()
        ->and($by['Aarav']->rank)->toBe(1)
        ->and($by['Bela']->rank)->toBe(2)
        ->and($by['Dev']->rank)->toBe(2);
});

it('waits for every mark, and checks attendance', function () {
    ($this->fillTerm)($this->t1, ['90', '50', '40', '70'], ['80', '60', '45', '70'], ['10', '10', '10', '10'], ['A', 'B', 'C', 'B'], '70');
    // Term 2: Dev's English is missing; Bela was absent in Maths.
    ($this->fillTerm)($this->t2, ['80', '50', '40', ''], ['90', 'A', '45', '70'], ['20', '20', '20', '20'], ['B', 'B', 'C', 'A'], '90');

    $setup = annual(['min_attendance' => '75']);

    // Chirag was marked on four days and present on two.
    foreach (['2026-08-03' => 'P', '2026-08-04' => 'A', '2026-08-05' => 'P', '2026-08-06' => 'A'] as $day => $status) {
        DB::table('student_attendances')->insert([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'date' => $day,
            'school_class_id' => $this->eight->id, 'section_id' => $this->a->id, 'student_id' => $this->chirag->id,
            'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $this->results->generate($setup, $this->admin);
    $by = Result::query()->with('student')->get()->keyBy(fn ($r) => $r->student->first_name);

    expect($by['Dev']->status)->toBe('INCOMPLETE')
        ->and($by['Dev']->rank)->toBeNull()
        ->and(collect($by['Dev']->subjects)->firstWhere('code', 'ENG')['complete'])->toBeFalse()
        // Absent counts as nothing: Maths 0.4 × 60 = 24%.
        ->and(collect($by['Bela']->subjects)->firstWhere('code', 'MATH')['percent'])->toBe(24)
        ->and($by['Bela']->status)->toBe('COMPARTMENT')
        ->and((float) $by['Chirag']->attendance_percent)->toBe(50.0)
        ->and($by['Chirag']->status)->toBe('NOT_ELIGIBLE');
});

it('keeps a published result as it was, and remarks through making it again', function () {
    ($this->fillTerm)($this->t1, ['90', '50', '40', '70'], ['80', '60', '45', '70'], ['10', '10', '10', '10'], ['A', 'B', 'C', 'B'], '70');
    ($this->fillTerm)($this->t2, ['80', '50', '40', '70'], ['90', '60', '45', '70'], ['20', '20', '20', '20'], ['B', 'B', 'C', 'A'], '90');

    $setup = annual();

    expect(fn () => $this->results->publish($setup, $this->admin))->toThrow(DomainRefusal::class, 'Make the results');

    $this->results->generate($setup, $this->admin);
    $result = Result::query()->where('student_id', $this->aarav->id)->sole();

    // A class teacher writes the remark; another teacher may not.
    $teacherRole = Role::firstOrCreate(['code' => 'class_teacher'], ['name' => 'Class teacher', 'scope' => 'staff']);
    $teacher = User::factory()->create(['role_id' => $teacherRole->id]);
    $staff = Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $teacher->id, 'role_id' => $teacherRole->id]);
    $other = User::factory()->create(['role_id' => $teacherRole->id]);
    Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $other->id, 'role_id' => $teacherRole->id]);
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->eight->id, 'section_id' => $this->a->id, 'staff_id' => $staff->id,
    ]);

    expect(fn () => $this->results->remark($result, 'Well done', $other))->toThrow(DomainRefusal::class, 'class teacher');
    $this->results->remark($result, 'A steady year.', $teacher);

    $this->results->generate($setup, $this->admin);
    expect($this->results->remarkFor($result->fresh()))->toBe('A steady year.');

    $this->results->publish($setup, $this->admin);

    // Marks change after publishing; the result does not.
    $this->entry->saveRows($this->t2, $this->eight, $this->a, $this->english,
        [$this->aarav->id => [app(MarkDistributionService::class)->components($this->t2, $this->eight)->first()->id => '10']], $this->admin);

    expect(fn () => $this->results->generate($setup->fresh(), $this->admin))->toThrow(DomainRefusal::class, 'is published')
        ->and(fn () => $this->results->save(['name' => 'X'], $setup->fresh()))->toThrow(DomainRefusal::class, 'is published')
        ->and(fn () => $this->results->remark($result->fresh(), 'Changed', $teacher))->toThrow(DomainRefusal::class, 'is published')
        ->and(collect($result->fresh()->subjects)->firstWhere('code', 'ENG')['obtained'])->toBe(84);

    $this->results->unpublish($setup->fresh());
    $this->results->generate($setup->fresh(), $this->admin);
    // 0.4 × 90 + 0.6 × 10.
    expect(collect($result->fresh()->subjects)->firstWhere('code', 'ENG')['obtained'])->toBe(42);
});

it('checks a result setup before saving it', function (array $data, string $field) {
    try {
        annual($data);
        $this->fail('Saved a result that should have been refused.');
    } catch (DomainRefusal $e) {
        expect($e->field)->toBe($field);
    }
})->with([
    'no name' => [['name' => ' '], 'name'],
    'no classes' => [['classes' => []], 'classes'],
    'no exams' => [['exams' => []], 'exams'],
    'weight zero' => [['exams' => [1 => '0']], 'exams'],
    'bad limit' => [['compartment_limit' => '11'], 'compartment_limit'],
    'bad attendance' => [['min_attendance' => '0'], 'min_attendance'],
]);

it('refuses two results of one name, and a class weight overrides the default', function () {
    $setup = annual();

    expect(fn () => annual())->toThrow(DomainRefusal::class, 'already has a result called Annual');

    $setup->exams()->create(['exam_id' => $this->t1->id, 'school_class_id' => $this->eight->id, 'weight' => 20]);

    expect($this->results->weights($setup, $this->eight->id))->toBe([$this->t1->id => 20.0, $this->t2->id => 60.0]);
});

// -------------------------------------------------------------- screens

it('sets a result up, makes it and publishes it on screen', function () {
    ($this->fillTerm)($this->t1, ['90', '50', '20', '70'], ['80', '60', '25', '70'], ['10', '10', '10', '10'], ['A', 'B', 'C', 'B'], '70');
    ($this->fillTerm)($this->t2, ['80', '50', '30', '70'], ['90', '60', '20', '70'], ['20', '20', '20', '20'], ['B', 'B', 'C', 'A'], '90');

    $screen = Livewire\Livewire::actingAs($this->admin)
        ->test(Results::class)
        ->assertSee('No results yet')
        ->call('compose')
        ->set('form.name', 'Annual')
        ->set('form.compartment_limit', '1')
        ->set('form.exams.'.$this->t1->id, '40')
        ->set('form.exams.'.$this->t2->id, '60')
        ->call('save')
        ->assertHasErrors('form.classes')
        ->call('allClasses', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Term 1 40% + Term 2 60%');

    $setup = ResultSetup::sole();

    $screen->call('generate', $setup->id)
        ->assertSet('setupId', $setup->id)
        ->assertSet('classId', $this->eight->id)
        ->assertSee('Aarav')
        ->assertSee('Not passed')
        ->assertSee('All report cards (PDF)')
        ->set('remarks.'.Result::query()->where('student_id', $this->aarav->id)->value('id'), 'Excellent work.')
        ->call('saveRemark', Result::query()->where('student_id', $this->aarav->id)->value('id'))
        ->assertHasNoErrors()
        ->call('publish', $setup->id)
        ->assertSee('Published');

    expect($setup->fresh()->isPublished())->toBeTrue()
        ->and($this->results->remarkFor(Result::query()->where('student_id', $this->aarav->id)->sole()))->toBe('Excellent work.');

    // Read-only for a class teacher who is not this class's.
    $teacher = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'class_teacher'], ['name' => 'Class teacher', 'scope' => 'staff'])->id]);
    Livewire\Livewire::actingAs($teacher)
        ->test(Results::class)
        ->assertDontSee('Add result')
        ->call('generate', $setup->id)
        ->assertDispatched('toast', variant: 'error');

    expect($setup->fresh()->isPublished())->toBeTrue();

    $plain = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher'])->id]);
    $this->actingAs($plain)->get('/exams/results')->assertForbidden();
});

it('prints report cards as PDF, one or a class', function () {
    ($this->fillTerm)($this->t1, ['90', '50', '20', '70'], ['80', '60', '25', '70'], ['10', '10', '10', '10'], ['A', 'B', 'C', 'B'], '70');
    ($this->fillTerm)($this->t2, ['80', '50', '30', '70'], ['90', '60', '20', '70'], ['20', '20', '20', '20'], ['B', 'B', 'C', 'A'], '90');

    $setup = annual();
    $this->results->generate($setup, $this->admin);
    $result = Result::query()->where('student_id', $this->aarav->id)->sole();

    $card = $this->results->reportCard($result);
    expect($card['exams'])->toBe([['id' => $this->t1->id, 'name' => 'Term 1'], ['id' => $this->t2->id, 'name' => 'Term 2']])
        ->and(collect($card['marked'])->pluck('part')->all())->toBe(['Scholastic'])
        ->and(collect($card['graded'])->pluck('part')->all())->toBe(['Co-scholastic']);

    $html = view('pdf.report-card', ['cards' => [$card], 'letterhead' => Letterhead::for($card['school'])])->render();
    expect($html)->toContain('Annual Report Card')->toContain('Aarav')->toContain('Co-scholastic')->toContain('Passed');

    $this->actingAs($this->admin)->get(route('exams.results.card', [$result, 'pdf' => 1]))
        ->assertOk()->assertHeader('content-type', 'application/pdf');

    $this->actingAs($this->admin)->get(route('exams.results.cards', ['setup' => $setup->id, 'class' => $this->eight->id, 'pdf' => 1]))
        ->assertOk()->assertHeader('content-type', 'application/pdf');

    expect($this->results->reportCards($setup, $this->eight->id))->toHaveCount(4);
});

it('prints the office’s tabulation sheet for a class', function () {
    ($this->fillTerm)($this->t1, ['90', '50', '20', '70'], ['80', '60', '25', '70'], ['10', '10', '10', '10'], ['A', 'B', 'C', 'B'], '70');
    ($this->fillTerm)($this->t2, ['80', '50', '30', '70'], ['90', '60', '20', '70'], ['20', '20', '20', '20'], ['B', 'B', 'C', 'A'], '90');

    $setup = annual();
    $this->results->generate($setup, $this->admin);

    $sheet = $this->results->tabulation($setup, $this->eight->id);

    // A column a subject, Sanskrit among them although only Aarav takes it.
    expect(collect($sheet['columns'])->pluck('code')->all())->toBe(['ENG', 'MATH', 'MORAL', 'SANS', 'ART'])
        ->and($sheet['rows'])->toHaveCount(4);

    // Rank order, and a blank cell where a student does not take the subject.
    $first = $sheet['rows'][0];
    $cells = collect($sheet['columns'])->pluck('code')->combine($first['cells']);
    expect($first['student']->first_name)->toBe('Aarav')
        ->and($cells['ENG']['obtained'])->toBe(84)
        ->and($cells['ART']['grade'])->toBe('B');

    $bela = collect($sheet['rows'])->firstWhere(fn ($r) => $r['student']->first_name === 'Bela');
    expect(collect($sheet['columns'])->pluck('code')->combine($bela['cells'])['SANS'])->toBeNull();

    // Three passed, Chirag did not.
    expect($sheet['summary']['appeared'])->toBe(4)
        ->and($sheet['summary']['passed'])->toBe(3)
        ->and($sheet['summary']['failed'])->toBe(1)
        ->and($sheet['summary']['pass_percent'])->toBe(75.0)
        ->and($sheet['summary']['highest'])->toBe(67.0);

    $html = view('pdf.tabulation', ['sheet' => $sheet, 'letterhead' => Letterhead::for($sheet['school'])])->render();
    expect($html)->toContain('Tabulation sheet')->toContain('Aarav')->toContain('Exam controller')
        // The key under the grid says what each short heading stands for.
        ->toContain('MORAL')->toContain('Moral Science');

    $this->actingAs($this->admin)
        ->get(route('exams.results.tabulation', ['setup' => $setup->id, 'class' => $this->eight->id, 'pdf' => 1]))
        ->assertOk()->assertHeader('content-type', 'application/pdf');

    // A class nobody has a result in is a 404, not an empty sheet.
    $this->actingAs($this->admin)
        ->get(route('exams.results.tabulation', ['setup' => $setup->id, 'class' => $this->eight->id, 'section' => 999999]))
        ->assertNotFound();
});

it('puts every result of the year side by side on one consolidated sheet', function () {
    ($this->fillTerm)($this->t1, ['90', '50', '20', '70'], ['80', '60', '25', '70'], ['10', '10', '10', '10'], ['A', 'B', 'C', 'B'], '70');
    ($this->fillTerm)($this->t2, ['80', '50', '30', '70'], ['90', '60', '20', '70'], ['20', '20', '20', '20'], ['B', 'B', 'C', 'A'], '90');

    // Term 1 on its own, then the annual result made from both.
    $term = $this->results->save([
        'name' => 'Term 1 result',
        'classes' => [$this->eight->id],
        'exams' => [$this->t1->id => '100'],
    ]);
    $this->results->generate($term, $this->admin);

    $annual = annual();
    $this->results->generate($annual, $this->admin);

    $sheet = $this->results->consolidated($this->eight->id);

    expect(collect($sheet['setups'])->pluck('name')->all())->toBe(['Term 1 result', 'Annual'])
        ->and($sheet['rows'])->toHaveCount(4);

    $aarav = collect($sheet['rows'])->firstWhere(fn ($r) => $r['student']->first_name === 'Aarav');
    // Term 1 alone: ENG 90 + MATH 80 + MORAL 10 + SANS 70 = 250 of 400.
    expect((float) $aarav['cells'][0]->percent)->toBe(62.5)
        ->and((float) $aarav['cells'][1]->percent)->toBe(67.0);

    // The figures at the foot are the last result's.
    expect($sheet['summary']['passed'])->toBe(3);

    $html = view('pdf.consolidated', ['sheet' => $sheet, 'letterhead' => Letterhead::for($sheet['school'])])->render();
    expect($html)->toContain('Consolidated marksheet')->toContain('Term 1 result')->toContain('Annual')->toContain('Aarav');

    $this->actingAs($this->admin)
        ->get(route('exams.results.consolidated', ['class' => $this->eight->id, 'pdf' => 1]))
        ->assertOk()->assertHeader('content-type', 'application/pdf');
});

it('gives the app only published results', function () {
    ($this->fillTerm)($this->t1, ['90', '50', '20', '70'], ['80', '60', '25', '70'], ['10', '10', '10', '10'], ['A', 'B', 'C', 'B'], '70');
    ($this->fillTerm)($this->t2, ['80', '50', '30', '70'], ['90', '60', '20', '70'], ['20', '20', '20', '20'], ['B', 'B', 'C', 'A'], '90');

    $setup = annual();
    $this->results->generate($setup, $this->admin);

    Sanctum::actingAs($this->admin, ['exams.results']);

    $this->getJson('/api/v1/results')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/results/{$setup->id}/students/{$this->aarav->id}")->assertNotFound();

    $this->results->publish($setup, $this->admin);

    $this->getJson('/api/v1/results')->assertOk()->assertJsonPath('data.0.name', 'Annual');
    $this->getJson("/api/v1/results/{$setup->id}/students/{$this->aarav->id}")
        ->assertOk()
        ->assertJsonPath('data.percent', 67)
        ->assertJsonPath('data.status', 'PASS')
        ->assertJsonPath('data.subjects.0.code', 'ENG');

    $id = Result::query()->where('student_id', $this->aarav->id)->value('id');
    $this->get("/api/v1/results/cards/{$id}")->assertOk()->assertHeader('content-type', 'application/pdf');
});

// ------------------------------------------------------- the reports queue

it('builds a class’s report cards on the queue, behind a signed link', function () {
    ($this->fillTerm)($this->t1, ['90', '50', '20', '70'], ['80', '60', '25', '70'], ['10', '10', '10', '10'], ['A', 'B', 'C', 'B'], '70');
    ($this->fillTerm)($this->t2, ['80', '50', '30', '70'], ['90', '60', '20', '70'], ['20', '20', '20', '20'], ['B', 'B', 'C', 'A'], '90');

    Storage::fake('local');
    Queue::fake();

    $setup = annual();
    $this->results->generate($setup, $this->admin);

    $screen = Livewire\Livewire::actingAs($this->admin)
        ->test(Results::class)
        ->call('open', $setup->id)
        ->call('prepareCards')
        ->assertSee('Waiting for the queue');

    Queue::assertPushedOn('reports', BuildReportCards::class);

    $file = ReportFile::sole();

    expect($file->status)->toBe('QUEUED')
        ->and($file->label)->toBe('Annual · Class VIII')
        ->and($file->params)->toBe(['setup' => $setup->id, 'class' => $this->eight->id, 'section' => null]);

    // A link to a file that is not built yet is a 404.
    $link = fn () => URL::temporarySignedRoute('exams.results.file', now()->addMinutes(30), ['file' => $file->id]);
    $this->actingAs($this->admin)->get($link())->assertNotFound();

    // The queue builds it.
    app(BuildReportCards::class, ['reportFileId' => $file->id])
        ->handle($this->results, app(ReportFileService::class));

    $file->refresh();

    expect($file->status)->toBe('READY')
        ->and($file->pages)->toBe(4)
        ->and($file->bytes)->toBeGreaterThan(1000);
    Storage::disk('local')->assertExists($file->path);

    $this->actingAs($this->admin)->get($link())
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    // Unsigned, or signed and stale, is refused.
    $this->actingAs($this->admin)->get(route('exams.results.file', $file))->assertForbidden();

    Livewire\Livewire::actingAs($this->admin)
        ->test(Results::class)
        ->call('open', $setup->id)
        ->assertSee('Ready')
        ->assertSee('Download');
});

it('says why a file could not be built, and will not queue more than five', function () {
    Queue::fake();
    $setup = annual();
    $files = app(ReportFileService::class);

    $file = $files->request('report_cards', 'Annual · Class VIII', ['setup' => $setup->id, 'class' => $this->eight->id], $this->admin);

    // Nothing is made yet, so there is nothing to print.
    app(BuildReportCards::class, ['reportFileId' => $file->id])
        ->handle($this->results, $files);

    expect($file->fresh()->status)->toBe('FAILED')
        ->and($file->fresh()->error)->toContain('Nobody in that class has a result');

    for ($i = 0; $i < 5; $i++) {
        $files->request('report_cards', 'Waiting '.$i, ['setup' => $setup->id, 'class' => $this->eight->id], $this->admin);
    }

    expect(fn () => $files->request('report_cards', 'One too many', ['setup' => $setup->id, 'class' => $this->eight->id], $this->admin))
        ->toThrow(DomainRefusal::class, 'There are already 5 files being built');
});

it('throws away a built file once it is a week old', function () {
    Storage::fake('local');
    Queue::fake();

    $files = app(ReportFileService::class);
    $file = $files->request('report_cards', 'Annual · Class VIII', ['setup' => annual()->id, 'class' => $this->eight->id], $this->admin);
    $files->store($file, '%PDF-1.4 pretend', 3);

    $path = $file->fresh()->path;
    expect($files->prune())->toBe(0);

    $file->fresh()->update(['expires_at' => now()->subDay()]);

    expect($files->prune())->toBe(1)
        ->and(ReportFile::query()->count())->toBe(0);
    Storage::disk('local')->assertMissing($path);
});

// ------------------------------------------------------ regenerate-identical

it('keeps the class figures in the read model when a result is made', function () {
    ($this->fillTerm)($this->t1, ['90', '50', '20', '70'], ['80', '60', '25', '70'], ['10', '10', '10', '10'], ['A', 'B', 'C', 'B'], '70');
    ($this->fillTerm)($this->t2, ['80', '50', '30', '70'], ['90', '60', '20', '70'], ['20', '20', '20', '20'], ['B', 'B', 'C', 'A'], '90');

    $setup = annual();
    $this->results->generate($setup, $this->admin);

    // The whole class and section A, each overall and for five subjects.
    expect(RptExamResult::query()->where('result_setup_id', $setup->id)->count())->toBe(12);

    $class = RptExamResult::query()->where('result_setup_id', $setup->id)->overall()->wholeClass()->sole();
    expect($class->appeared)->toBe(4)
        ->and($class->passed)->toBe(3)
        ->and($class->failed)->toBe(1)
        ->and($class->incomplete)->toBe(0)
        ->and($class->passPercent())->toBe(75.0)
        ->and((float) $class->highest_percent)->toBe(67.0)
        ->and((float) $class->average_percent)->toBe(round((float) Result::query()->avg('percent'), 2))
        ->and($class->refreshed_at)->not->toBeNull();

    // English: Chirag's 26% is the one below 33.
    $english = RptExamResult::query()->where('result_setup_id', $setup->id)->wholeClass()->where('subject_id', $this->english->id)->sole();
    expect($english->passed)->toBe(3)
        ->and($english->failed)->toBe(1)
        ->and((float) $english->highest_percent)->toBe(84.0)
        ->and(array_key_first($english->grades))->toBe('A');

    // Moral Science has no pass mark: it passes and fails nobody.
    $moral = RptExamResult::query()->where('result_setup_id', $setup->id)->wholeClass()->where('subject_id', $this->moral->id)->sole();
    expect($moral->passed)->toBe(0)
        ->and($moral->failed)->toBe(0)
        ->and($moral->passPercent())->toBeNull();

    // Sanskrit is only Aarav's.
    expect(RptExamResult::query()->where('result_setup_id', $setup->id)->wholeClass()->where('subject_id', $this->sanskrit->id)->value('appeared'))->toBe(1);

    // Made again, the rows are replaced, not added to.
    $this->results->generate($setup, $this->admin);
    expect(RptExamResult::query()->where('result_setup_id', $setup->id)->count())->toBe(12);
});

it('puts drifted figures right in the nightly rebuild, on the reports queue', function () {
    ($this->fillTerm)($this->t1, ['90', '50', '20', '70'], ['80', '60', '25', '70'], ['10', '10', '10', '10'], ['A', 'B', 'C', 'B'], '70');
    ($this->fillTerm)($this->t2, ['80', '50', '30', '70'], ['90', '60', '20', '70'], ['20', '20', '20', '20'], ['B', 'B', 'C', 'A'], '90');

    $setup = annual();
    $this->results->generate($setup, $this->admin);

    // Somebody wrote to the results without coming through the service.
    RptExamResult::query()->overall()->wholeClass()->update(['passed' => 99]);

    // A setup that has not been made has no figures, even left-over ones.
    $unmade = $this->results->save(['name' => 'Term 1 only', 'classes' => [$this->eight->id], 'exams' => [$this->t1->id => '100']]);
    RptExamResult::query()->insert([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'result_setup_id' => $unmade->id,
        'school_class_id' => $this->eight->id, 'refreshed_at' => now(),
    ]);

    $job = new RefreshExamResults;
    expect($job->queue)->toBe(ReportFileService::QUEUE);
    app()->call([$job, 'handle']);

    expect(RptExamResult::query()->overall()->wholeClass()->where('result_setup_id', $setup->id)->value('passed'))->toBe(3)
        ->and(RptExamResult::query()->where('result_setup_id', $unmade->id)->exists())->toBeFalse();

    // And by hand, after a deploy.
    $this->artisan('exams:rebuild-summary')->expectsOutputToContain('1 results, 12 rows')->assertSuccessful();
});

it('shows the class summary above the tabulation', function () {
    ($this->fillTerm)($this->t1, ['90', '50', '20', '70'], ['80', '60', '25', '70'], ['10', '10', '10', '10'], ['A', 'B', 'C', 'B'], '70');
    ($this->fillTerm)($this->t2, ['80', '50', '30', '70'], ['90', '60', '20', '70'], ['20', '20', '20', '20'], ['B', 'B', 'C', 'A'], '90');

    $setup = annual();
    $this->results->generate($setup, $this->admin);

    $summary = app(ExamReportService::class)->summary($setup, $this->eight->id);
    expect($summary['sections']->first()->section_id)->toBeNull()
        ->and($summary['subjects']->pluck('subject_id')->all())->toContain($this->english->id);

    Livewire\Livewire::actingAs($this->admin)
        ->test(Results::class, ['setupId' => $setup->id, 'classId' => $this->eight->id])
        ->assertSee('Class summary')
        ->assertSee('Whole class')
        ->assertSee('Figures as of')
        ->assertSee('75%');
});

it('remembers which design a result’s cards print in', function () {
    $designs = app(ReportCardTemplateService::class);
    $standard = $designs->save(['name' => 'Standard']);
    $board = $designs->save(['name' => 'Board classes']);

    $setup = annual(['design' => (string) $board->id]);
    expect($setup->report_card_template_id)->toBe($board->id)
        ->and($designs->designFor($setup)['name'])->toBe('Board classes');

    // None chosen: the school's default.
    $setup = $this->results->save(['name' => 'Annual', 'design' => '', 'classes' => [$this->eight->id], 'exams' => [$this->t1->id => '100']], $setup);
    expect($setup->report_card_template_id)->toBeNull()
        ->and($designs->designFor($setup)['name'])->toBe('Standard');
});

// ------------------------------------------------------------ board rules

/** The board rules for the school's board, from 1 April. */
function boardRules(array $rules, string $from = '2026-04-01'): BoardProfileVersion
{
    return app(BoardProfileService::class)->save([
        'board' => test()->school->fresh()->board_id,
        'effective_from' => $from,
        'reference' => 'Test circular',
        'rules' => $rules,
    ]);
}

it('counts the best subjects the board says, with the ones it always counts', function () {
    $rules = boardRules(['best_of' => 2, 'always_counted' => ['ENG']]);

    ($this->fillTerm)($this->t1, ['90', '50', '20', '70'], ['80', '60', '25', '70'], ['10', '10', '10', '10'], ['A', 'B', 'C', 'B'], '70');
    ($this->fillTerm)($this->t2, ['80', '50', '30', '70'], ['90', '60', '20', '70'], ['20', '20', '20', '20'], ['B', 'B', 'C', 'A'], '90');

    $setup = annual();
    $this->results->generate($setup, $this->admin);
    $by = Result::query()->with('student')->get()->keyBy(fn ($r) => $r->student->first_name);

    // Aarav: English always (84), then the best of the rest - Maths 86, not
    // Sanskrit 82 or Moral Science 16. 170 of 200.
    $counted = collect($by['Aarav']->subjects)->mapWithKeys(fn ($l) => [$l['code'] => $l['counted']])->sortKeys()->all();
    expect($counted)->toBe(['ART' => false, 'ENG' => true, 'MATH' => true, 'MORAL' => false, 'SANS' => false])
        ->and((float) $by['Aarav']->obtained)->toBe(170.0)
        ->and((float) $by['Aarav']->percent)->toBe(85.0);

    // Passing is still every subject's own pass mark: Chirag fails.
    expect($by['Chirag']->status)->toBe('FAIL');

    // The result says which rules it was made on, and those rules are now fixed.
    expect($by['Aarav']->board_profile_version_id)->toBe($rules->id)
        ->and($rules->fresh()->isLocked())->toBeTrue();

    // The card stars what was left out.
    $html = view('pdf.report-card', [
        'cards' => [$this->results->reportCard($by['Aarav'])],
        'design' => app(ReportCardTemplateService::class)->design(null),
        'letterhead' => Letterhead::for($this->school),
    ])->render();
    expect($html)->toContain('Sanskrit *')->toContain('Not counted in the total');
});

it('makes a result the same again after the board’s rules change, and refuses to reach back', function () {
    $board = app(BoardProfileService::class);
    $rules = boardRules(['best_of' => 2, 'always_counted' => ['ENG']]);

    ($this->fillTerm)($this->t1, ['90', '50', '20', '70'], ['80', '60', '25', '70'], ['10', '10', '10', '10'], ['A', 'B', 'C', 'B'], '70');
    ($this->fillTerm)($this->t2, ['80', '50', '30', '70'], ['90', '60', '20', '70'], ['20', '20', '20', '20'], ['B', 'B', 'C', 'A'], '90');

    $setup = annual();
    $this->results->generate($setup, $this->admin);
    $before = Result::query()->orderBy('student_id')->get(['student_id', 'obtained', 'max', 'percent', 'grade', 'status', 'rank', 'subjects'])->toArray();

    // A version a result was made on cannot change.
    expect(fn () => $board->save(['effective_from' => '2026-04-01', 'rules' => ['best_of' => 3]], $rules->fresh()))
        ->toThrow(DomainRefusal::class);

    // New rules cannot start inside the time already decided (Term 2 ended 21 Sep).
    expect(fn () => $board->newVersionFrom($rules->fresh(), '2026-09-15'))->toThrow(DomainRefusal::class);

    // From October every subject counts - which leaves September's result alone.
    $october = $board->newVersionFrom($rules->fresh(), '2026-10-01');
    $board->save(['effective_from' => '2026-10-01', 'rules' => ['best_of' => null]], $october);

    $this->results->generate($setup->fresh(), $this->admin);
    $after = Result::query()->orderBy('student_id')->get(['student_id', 'obtained', 'max', 'percent', 'grade', 'status', 'rank', 'subjects'])->toArray();

    expect($after)->toBe($before)
        ->and(Result::query()->distinct()->pluck('board_profile_version_id')->all())->toBe([$rules->id]);
});

it('follows a class’s own board, and prints on the board’s report card design', function () {
    $board = app(BoardProfileService::class);
    $catalogue = app(LookupCatalogue::class);

    // The school's board counts everything; class VIII follows another board
    // that counts only the best subject, and prints on its own card.
    boardRules(['best_of' => null]);
    $design = app(ReportCardTemplateService::class)->save(['name' => 'Other board card']);
    app(ReportCardTemplateService::class)->save(['name' => 'Standard']);
    $other = $catalogue->find('board', 'ICSE');
    $otherRules = $board->save(['board' => $other, 'effective_from' => '2026-04-01', 'rules' => ['best_of' => 1, 'report_card_design' => $design->id]]);
    $board->setClassBoard($this->eight, $other);

    expect($board->boardFor($this->eight->fresh()))->toBe($other);

    ($this->fillTerm)($this->t1, ['90', '50', '20', '70'], ['80', '60', '25', '70'], ['10', '10', '10', '10'], ['A', 'B', 'C', 'B'], '70');
    ($this->fillTerm)($this->t2, ['80', '50', '30', '70'], ['90', '60', '20', '70'], ['20', '20', '20', '20'], ['B', 'B', 'C', 'A'], '90');

    $setup = annual();
    $this->results->generate($setup, $this->admin);
    $aarav = Result::query()->where('student_id', $this->aarav->id)->sole();

    // Maths 86 alone.
    expect($aarav->board_profile_version_id)->toBe($otherRules->id)
        ->and((float) $aarav->percent)->toBe(86.0)
        ->and(app(ReportCardTemplateService::class)->designFor($setup)['name'])->toBe('Other board card');

    // Back to the school's board.
    $board->setClassBoard($this->eight->fresh(), $this->school->fresh()->board_id);
    expect($this->eight->fresh()->board_id)->toBeNull();
});

it('starts a new result from the board’s compartment and attendance rules', function () {
    boardRules(['compartment_limit' => 2, 'min_attendance' => 75]);

    Livewire\Livewire::actingAs($this->admin)
        ->test(Results::class)
        ->call('compose')
        ->assertSet('form.compartment_limit', '2')
        ->assertSet('form.min_attendance', '75');
});

it('sets the board’s rules up on screen, and keeps the screen to those who may', function () {
    $this->actingAs($this->admin);
    $bid = $this->school->fresh()->board_id;

    $screen = Livewire\Livewire::test(BoardProfile::class)
        ->set("start.{$bid}.template", 'cbse-secondary')
        ->set("start.{$bid}.from", '2026-04-01')
        ->call('startFrom', $bid)
        ->assertHasNoErrors();

    $version = BoardProfileVersion::query()->sole();
    expect($version->rulesNormalised()['best_of'])->toBe(5)
        ->and($screen->get('versionId'))->toBe($version->id);

    $screen->set('form.best_of', '4')
        ->set('form.always_counted', ['ENG'])
        ->set('form.reference', 'Circular 12/2026')
        ->call('save')
        ->assertHasNoErrors();

    expect($version->fresh()->rulesNormalised())->toMatchArray(['best_of' => 4, 'always_counted' => ['ENG']])
        ->and($version->fresh()->reference)->toBe('Circular 12/2026');

    // No empty day.
    $screen->set('form.effective_from', '')->call('save')->assertHasErrors('form.effective_from');

    $teacher = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher'])->id]);
    $this->actingAs($teacher)->get(route('settings.board'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('settings.board'))->assertOk();
});

it('leaves a made result alone when the grade scale gets a new version', function () {
    ($this->fillTerm)($this->t1, ['90', '50', '20', '70'], ['80', '60', '25', '70'], ['10', '10', '10', '10'], ['A', 'B', 'C', 'B'], '70');
    ($this->fillTerm)($this->t2, ['80', '50', '30', '70'], ['90', '60', '20', '70'], ['20', '20', '20', '20'], ['B', 'B', 'C', 'A'], '90');

    $setup = annual();
    $this->results->generate($setup, $this->admin);
    $this->results->publish($setup, $this->admin);

    $before = Result::query()->where('student_id', $this->aarav->id)->sole();
    $card = $this->results->reportCard($before);
    $html = view('pdf.report-card', ['cards' => [$card], 'letterhead' => Letterhead::for($card['school'])])->render();

    // The school changes its grades from the new year: A now starts at 95.
    $grades = app(GradeScaleService::class);
    $scale = GradeScale::where('pattern', 'percentage-five')->sole();
    $version = $grades->newVersion($scale, '2027-01-01', 'Principal’s note');
    $grades->saveBands($version, [
        ['grade' => 'A', 'min' => 95], ['grade' => 'B', 'min' => 70], ['grade' => 'C', 'min' => 0],
    ]);

    $after = $before->fresh();

    expect(collect($after->subjects)->firstWhere('code', 'ENG')['grade'])->toBe('A')
        ->and($after->grade)->toBe('B')
        ->and(view('pdf.report-card', ['cards' => [$this->results->reportCard($after)], 'letterhead' => Letterhead::for($card['school'])])->render())
        ->toBe($html);

    // Made again under the old exams, it still reads the old version.
    $this->results->unpublish($setup->fresh());
    $this->results->generate($setup->fresh(), $this->admin);

    expect(collect($before->fresh()->subjects)->firstWhere('code', 'ENG')['grade'])->toBe('A');
});

it('gives a parent their own child’s published results, without the rank, and nobody else’s', function () {
    ($this->fillTerm)($this->t1, ['90', '50', '20', '70'], ['80', '60', '25', '70'], ['10', '10', '10', '10'], ['A', 'B', 'C', 'B'], '70');
    ($this->fillTerm)($this->t2, ['80', '50', '30', '70'], ['90', '60', '20', '70'], ['20', '20', '20', '20'], ['B', 'B', 'C', 'A'], '90');

    $setup = annual();
    $this->results->generate($setup, $this->admin);

    $family = Family::create(['school_id' => $this->school->id]);
    $this->aarav->update(['family_id' => $family->id]);
    $parent = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'parent'], ['name' => 'Parent'])->id]);
    Guardian::create(['school_id' => $this->school->id, 'family_id' => $family->id, 'name' => 'Mr Shah', 'user_id' => $parent->id]);
    app(ParentScope::class)->forget();
    Sanctum::actingAs($parent, Abilities::for($parent));

    // Made but not published: the school has not let anybody see it yet.
    $this->getJson("/api/v1/students/{$this->aarav->id}/results")->assertOk()->assertJsonCount(0, 'data');
    $aaravResult = Result::query()->where('student_id', $this->aarav->id)->value('id');
    $this->get("/api/v1/students/{$this->aarav->id}/results/{$aaravResult}/card")->assertNotFound();

    $this->results->publish($setup, $this->admin);

    $res = $this->getJson("/api/v1/students/{$this->aarav->id}/results")->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.result', 'Annual')
        ->assertJsonPath('data.0.title', 'Annual Report Card')
        ->assertJsonPath('data.0.session', '2026-27')
        ->assertJsonPath('data.0.percent', 67)
        ->assertJsonPath('data.0.status', 'PASS')
        ->assertJsonPath('data.0.subjects.0.code', 'ENG');

    // A child's place in the class never reaches a parent.
    expect($res->json('data.0'))->not->toHaveKey('rank')->not->toHaveKey('section_rank')
        ->and($res->json('data.0.report_card_url'))->toEndWith("/api/v1/students/{$this->aarav->id}/results/{$aaravResult}/card");

    $this->get("/api/v1/students/{$this->aarav->id}/results/{$aaravResult}/card")->assertOk()->assertHeader('content-type', 'application/pdf');

    // Bela is a classmate, not their child: refused by id, and her result
    // under Aarav's address is no result of his.
    $belaResult = Result::query()->where('student_id', $this->bela->id)->value('id');
    $this->getJson("/api/v1/students/{$this->bela->id}/results")->assertForbidden()->assertJsonPath('code', 'forbidden');
    $this->getJson("/api/v1/students/{$this->bela->id}/results/{$belaResult}/card")->assertForbidden();
    $this->getJson("/api/v1/students/{$this->aarav->id}/results/{$belaResult}/card")->assertNotFound();

    // Staff keep the rank, for a class they teach.
    $staffUser = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'class_teacher'], ['name' => 'Class teacher'])->id]);
    $staff = Staff::factory()->create(['school_id' => $this->school->id, 'status' => 'ACTIVE', 'user_id' => $staffUser->id]);
    ClassTeacher::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'school_class_id' => $this->eight->id, 'section_id' => $this->a->id, 'staff_id' => $staff->id]);
    app(TeachingScope::class)->forget();
    Sanctum::actingAs($staffUser, ['students.view', 'exams.results']);

    $staffView = $this->getJson("/api/v1/students/{$this->bela->id}/results")->assertOk();
    expect($staffView->json('data.0'))->toHaveKey('rank');

    Sanctum::actingAs($staffUser, ['students.view']);
    $this->getJson("/api/v1/students/{$this->bela->id}/results")->assertForbidden()->assertJsonPath('code', 'missing_ability');
});
