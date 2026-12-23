<?php

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\GradeBand;
use App\Models\GradeScale;
use App\Models\Result;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\ExamSheetService;
use App\Services\GradeScaleService;
use App\Services\MarkDistributionService;
use App\Services\MarkEntryService;
use App\Services\ResultService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Printing\Letterhead;
use Illuminate\Support\Carbon;

/*
| Marks or grade in the result engine and on the exam sheets
| (docs/design/marks-or-grade-plan.md, owner 2026-12-05).
|
| Class VIII A: Aarav, Bela, Chirag. Term 1 (40%) and Term 2 (60%), each one
| written paper of 100.
|
|   - English  MARKS           pass 33.
|   - Maths    MARKS_TO_GRADE  pass 33. Bela is given B directly in Term 2.
|   - Moral    MARKS_OR_GRADE  pass 33 set, but it decides no pass. Aarav
|                              and Chirag get marks, Bela a grade (A).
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
    $this->moral = $subject(['code' => 'MORAL', 'name' => 'Moral Science']);
    $structure->setResultAs($this->moral, 'MARKS_OR_GRADE');
    $this->moral->refresh();

    foreach ([$this->english, $this->maths, $this->moral] as $s) {
        $structure->assignSubject($this->eight, $s);
        // 33 of 100 to pass - Moral Science has one too, and still fails nobody.
        $s->update(['theory_pass_marks' => 33]);
    }

    foreach (['Aarav', 'Bela', 'Chirag'] as $i => $name) {
        $this->{strtolower($name)} = $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $this->eight->id, 'section_id' => $this->a->id, 'roll_no' => $i + 1, 'status' => 'ACTIVE',
        ]);
    }

    $grades = app(GradeScaleService::class);
    // Marks -> grade: A 80 · B 60 · C 45 · D 33 · E. Picked directly: A, B, C.
    // Simple grades: the total scale, and Moral Science's own scale.
    $grades->setForTotal($grades->createFromTemplate('percentage-five'));
    $this->picked = $grades->createFromTemplate('cbse-coscholastic-3');
    $grades->setSubjectScale($this->moral, $this->picked->id);
    $this->moral->refresh();

    $this->term = function (string $name, string $on) use ($exams) {
        $exam = $exams->saveExam(['name' => $name, 'kind' => 'TERM', 'starts_on' => $on, 'ends_on' => $on, 'classes' => [$this->eight->id]]);
        app(MarkDistributionService::class)->save($exam, [$this->eight->id], [['title' => 'Written', 'source' => 'WRITTEN', 'marks' => '100']]);

        foreach ([$this->english, $this->maths, $this->moral] as $s) {
            $exams->savePaper($exam, $this->eight, $s, ['exam_on' => $on]);
        }

        return $exams->publish($exam);
    };

    $this->t1 = ($this->term)('Term 1', '2026-09-10');
    $this->t2 = ($this->term)('Term 2', '2026-09-21');

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    // exam => subject => [student id => marks, or ['grade' => letter]]
    $this->enter = function ($exam, $subject, array $values) {
        $part = app(MarkDistributionService::class)->components($exam, $this->eight)->first()->id;
        $rows = collect($values)->mapWithKeys(fn ($v, $sid) => [$sid => is_array($v) ? $v : [$part => $v]])->all();
        $result = $this->entry->saveRows($exam, $this->eight, $this->a, $subject, $rows, $this->admin);

        expect($result['errors'])->toBe([]);
    };

    // Term 1: everyone has marks, except Bela's Moral Science grade.
    ($this->enter)($this->t1, $this->english, [$this->aarav->id => '80', $this->bela->id => '50', $this->chirag->id => '70']);
    ($this->enter)($this->t1, $this->maths, [$this->aarav->id => '60', $this->bela->id => '40', $this->chirag->id => '90']);
    ($this->enter)($this->t1, $this->moral, [$this->aarav->id => '10', $this->bela->id => ['grade' => 'A'], $this->chirag->id => '90']);

    // Term 2: Bela is given B in Maths directly, instead of marks.
    ($this->enter)($this->t2, $this->english, [$this->aarav->id => '90', $this->bela->id => '50', $this->chirag->id => '70']);
    ($this->enter)($this->t2, $this->maths, [$this->aarav->id => '60', $this->bela->id => ['grade' => 'B'], $this->chirag->id => '90']);
    ($this->enter)($this->t2, $this->moral, [$this->aarav->id => '10', $this->bela->id => ['grade' => 'A'], $this->chirag->id => '90']);

    $this->setup = app(ResultService::class)->save([
        'name' => 'Annual',
        'report_title' => 'Annual Report Card',
        'compartment_limit' => '1',
        'classes' => [$this->eight->id],
        'exams' => [$this->t1->id => '40', $this->t2->id => '60'],
    ]);
});

it('leaves a marks-or-grade subject out of every total and pass, and shows what was entered', function () {
    expect($this->results->generate($this->setup, $this->admin))->toBe(3);

    $by = Result::query()->with('student')->get()->keyBy(fn ($r) => $r->student->first_name);
    $line = fn (string $who, string $code) => collect($by[$who]->subjects)->firstWhere('code', $code);

    // Aarav's Moral Science: his marks, shown as marks - in no total, no
    // grade worked out, and 10% fails nobody.
    $moral = $line('Aarav', 'MORAL');
    expect($moral['graded'])->toBeFalse()
        ->and($moral['either'])->toBeTrue()
        ->and($moral['direct'])->toBeFalse()
        ->and($moral['in_total'])->toBeFalse()
        ->and($moral['counted'])->toBeFalse()
        ->and($moral['obtained'])->toEqual(10)
        ->and($moral['max'])->toEqual(100)
        ->and($moral['exams'][$this->t2->id]['obtained'])->toEqual(10)
        ->and($moral['grade'])->toBeNull()
        ->and($moral['passed'])->toBeNull();

    // Aarav: ENG 0.4 x 80 + 0.6 x 90 = 86, MATH 60 - Moral Science left out.
    expect((float) $by['Aarav']->obtained)->toBe(146.0)
        ->and((float) $by['Aarav']->max)->toBe(200.0)
        ->and((float) $by['Aarav']->percent)->toBe(73.0)
        ->and($by['Aarav']->status)->toBe('PASS')
        ->and($by['Aarav']->failed_subjects)->toBe(0);

    // Bela's Moral Science: the grade she was given, no marks.
    $moral = $line('Bela', 'MORAL');
    expect($moral['graded'])->toBeTrue()
        ->and($moral['direct'])->toBeTrue()
        ->and($moral['grade'])->toBe('A')
        ->and($moral['obtained'])->toBeNull()
        ->and($moral['passed'])->toBeNull()
        ->and($moral['complete'])->toBeTrue()
        ->and($moral['exams'][$this->t1->id]['grade'])->toBe('A');

    // Chirag's 90 in Moral Science is not added either: 70 + 90 of 200.
    expect($line('Chirag', 'MORAL')['obtained'])->toEqual(90)
        ->and((float) $by['Chirag']->obtained)->toBe(160.0)
        ->and((float) $by['Chirag']->percent)->toBe(80.0);
});

it('makes a marks-to-grade line given a grade directly a graded line, out of the total', function () {
    $this->results->generate($this->setup, $this->admin);

    $by = Result::query()->with('student')->get()->keyBy(fn ($r) => $r->student->first_name);
    $maths = collect($by['Bela']->subjects)->firstWhere('code', 'MATH');

    // The grade of the latest complete exam (Term 2, given directly); Term 1's
    // marks still show for that exam.
    expect($maths['graded'])->toBeTrue()
        ->and($maths['direct'])->toBeTrue()
        ->and($maths['in_total'])->toBeFalse()
        ->and($maths['counted'])->toBeFalse()
        ->and($maths['grade'])->toBe('B')
        ->and($maths['obtained'])->toBeNull()
        ->and($maths['passed'])->toBeNull()
        ->and($maths['exams'][$this->t2->id]['grade'])->toBe('B')
        ->and($maths['exams'][$this->t2->id]['direct'])->toBeTrue()
        ->and($maths['exams'][$this->t1->id]['obtained'])->toEqual(40)
        ->and($maths['exams'][$this->t1->id]['direct'])->toBeFalse();

    // Bela: English alone, 50 of 100 - Maths and Moral Science are graded.
    expect((float) $by['Bela']->obtained)->toBe(50.0)
        ->and((float) $by['Bela']->max)->toBe(100.0)
        ->and((float) $by['Bela']->percent)->toBe(50.0)
        ->and($by['Bela']->status)->toBe('PASS');

    // Aarav's Maths is marks: counted, and shown as the grade 60% reaches.
    $aarav = collect($by['Aarav']->subjects)->firstWhere('code', 'MATH');
    expect($aarav['graded'])->toBeFalse()
        ->and($aarav['counted'])->toBeTrue()
        ->and($aarav['grade'])->toBe('B')
        ->and($aarav['passed'])->toBeTrue();

    // Ranked on what counts: Chirag 80, Aarav 73, Bela 50.
    expect($by['Chirag']->rank)->toBe(1)
        ->and($by['Aarav']->rank)->toBe(2)
        ->and($by['Bela']->rank)->toBe(3);
});

it('prints marks or the grade in one column on the tabulation sheet and the report card', function () {
    $this->results->generate($this->setup, $this->admin);

    $sheet = $this->results->tabulation($this->setup, $this->eight->id);
    $columns = collect($sheet['columns'])->keyBy('code');

    // Moral Science is a marks column (somebody has marks), in no total.
    expect($columns['MORAL']['graded'])->toBeFalse()
        ->and($columns['MORAL']['in_total'])->toBeFalse()
        ->and($columns['MATH']['graded'])->toBeFalse()
        ->and($columns['MATH']['in_total'])->toBeTrue();

    $html = view('pdf.tabulation', ['sheet' => $sheet, 'letterhead' => Letterhead::for($this->school)])->render();
    expect($html)->toContain('10†')
        ->toContain('Marks shown as entered')
        ->not->toContain('the board counts the best subjects only');

    $aarav = Result::query()->where('student_id', $this->aarav->id)->sole();
    $card = $this->results->reportCard($aarav);
    $html = view('pdf.report-card', ['cards' => [$card], 'letterhead' => Letterhead::for($card['school'])])->render();
    expect($html)->toContain('Moral Science †')->toContain('Marks shown as entered');

    // Bela's card: Moral Science and Maths among the graded lines.
    $bela = $this->results->reportCard(Result::query()->where('student_id', $this->bela->id)->sole());
    expect(collect($bela['graded'])->flatMap(fn ($g) => $g['subjects'])->pluck('code')->sort()->values()->all())->toBe(['MATH', 'MORAL']);
});

it('prints a marks-or-grade cell as entered on the exam sheets, out of the exam total', function () {
    $sheet = app(ExamSheetService::class)->sheet($this->t2, $this->eight, $this->a);
    $subjects = collect($sheet['subjects'])->keyBy('code');
    $who = fn (string $first) => collect($sheet['students'])->first(fn ($s) => $s['student']->first_name === $first);
    $cell = fn (string $first, string $code) => $who($first)['exams'][$this->t2->id]['subjects'][$subjects[$code]['id']];

    expect($subjects['MORAL']['either'])->toBeTrue()
        ->and($subjects['MORAL']['in_total'])->toBeFalse()
        ->and($subjects['MORAL']['shows_grade'])->toBeFalse()
        ->and($subjects['MORAL']['decides_pass'])->toBeFalse()
        ->and($subjects['MATH']['either'])->toBeTrue()
        ->and($subjects['MATH']['shows_grade'])->toBeTrue();

    // Aarav's Moral Science: marks, no grade.
    expect($cell('Aarav', 'MORAL')['graded'])->toBeFalse()
        ->and($cell('Aarav', 'MORAL')['direct'])->toBeFalse()
        ->and($cell('Aarav', 'MORAL')['total'])->toEqual(10)
        ->and($cell('Aarav', 'MORAL')['grade'])->toBeNull();

    // Bela's Moral Science and Maths: the grade she was given, as a graded cell.
    expect($cell('Bela', 'MORAL'))->toMatchArray(['graded' => true, 'direct' => true, 'letter' => 'A', 'total' => null, 'max' => 0])
        ->and($cell('Bela', 'MATH'))->toMatchArray(['graded' => true, 'direct' => true, 'letter' => 'B']);

    // Chirag's Maths marks print as the grade they reach.
    expect($cell('Chirag', 'MATH')['graded'])->toBeFalse()
        ->and($cell('Chirag', 'MATH')['grade'])->toBe('A');

    // The exam total: English only (Maths prints as a grade, Moral Science
    // counts in none) - Aarav 90 of 100, Bela 50 of 100.
    expect($who('Aarav')['exams'][$this->t2->id]['total'])->toEqual(90)
        ->and($who('Aarav')['exams'][$this->t2->id]['max'])->toBe(100)
        ->and($who('Bela')['exams'][$this->t2->id]['total'])->toEqual(50)
        ->and($who('Aarav')['failed'])->toBeFalse();
});

it('turns marks-or-grade marks into a grade when its scale says where each grade starts', function () {
    // The old ERP's co-scholastic: A from 62%, B from 32%, C from 0 - picked
    // directly or reached by marks (owner, 2026-12-05).
    $scale = $this->picked;
    $scale->update(['kind' => GradeScale::BOTH]);
    foreach (['A' => 62, 'B' => 32, 'C' => 0] as $grade => $from) {
        GradeBand::query()->where('grade', $grade)->whereIn('grade_scale_version_id', $scale->versions()->pluck('id'))->update(['min_percent' => $from]);
    }

    // Exam sheet: Moral Science prints as a grade - Aarav's 10 is a C,
    // Chirag's 90 an A; Bela keeps the A she was given. Still in no total.
    $sheet = app(ExamSheetService::class)->sheet($this->t2, $this->eight, $this->a);
    $subjects = collect($sheet['subjects'])->keyBy('code');
    $who = fn (string $first) => collect($sheet['students'])->first(fn ($s) => $s['student']->first_name === $first);
    $cell = fn (string $first) => $who($first)['exams'][$this->t2->id]['subjects'][$subjects['MORAL']['id']];

    expect($subjects['MORAL']['shows_grade'])->toBeTrue()
        ->and($subjects['MORAL']['in_total'])->toBeFalse()
        ->and($cell('Aarav')['grade'])->toBe('C')
        ->and($cell('Chirag')['grade'])->toBe('A')
        ->and($cell('Bela'))->toMatchArray(['graded' => true, 'direct' => true, 'letter' => 'A'])
        ->and($who('Aarav')['exams'][$this->t2->id]['total'])->toEqual(90);

    // Marks entry shows the grade the marks reach.
    $rows = $this->entry->scores($this->t2, $this->eight, $this->moral, collect([$this->aarav->id, $this->chirag->id]))['rows'];
    expect($rows[$this->aarav->id]['grade'])->toBe('C')
        ->and($rows[$this->chirag->id]['grade'])->toBe('A');

    // Results: the grade, never a pass or a total.
    $this->results->generate($this->setup, $this->admin);
    $moral = collect(Result::query()->where('student_id', $this->chirag->id)->sole()->subjects)->firstWhere('code', 'MORAL');
    expect($moral['grade'])->toBe('A')
        ->and($moral['in_total'])->toBeFalse()
        ->and($moral['passed'])->toBeNull();
});
