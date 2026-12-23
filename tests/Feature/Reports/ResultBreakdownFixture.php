<?php

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\ResultSetup;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\GradeScaleService;
use App\Services\MarkDistributionService;
use App\Services\MarkEntryService;
use App\Services\ResultService;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;

/*
| Shared by ResultBreakdownTest and SubjectMarksBreakdownTest - built with
| the domain's own services, as ResultEngineTest does.
|
| Class VIII A: Aarav, Bela. Class VIII B: Chirag, Dev. Class VII A: Esha.
| English and Maths are marked (pass 33), Art is graded (co-scholastic).
| Term 1 is one written paper of 100. The "Term 1 result" is made for
| Class VIII only, so Esha never has a result.
|
|                English   Maths   Art    overall
|   Aarav  VIII A    90       80     A     170/200 85%   A  PASS
|   Bela   VIII A    50       20     B      70/200 35%   D  FAIL (Maths)
|   Chirag VIII B   absent    70     C      70/200 35%   D  FAIL (English)
|   Dev    VIII B    65       --     B     Maths missing -> INCOMPLETE
|   Esha   VII  A    no result
*/

if (! function_exists('buildResultBreakdownFixture')) {
    function buildResultBreakdownFixture(object $t, bool $gradeScales = true): void
    {
        $t->travelTo(Carbon::parse('2026-09-01 10:00'));

        $t->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
        $t->session = AcademicSession::create([
            'school_id' => $t->school->id,
            'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
        ]);

        app(SchoolContext::class)->forget();
        app(LookupCatalogue::class)->forget();
        app(TeachingScope::class)->forget();

        $structure = app(AcademicStructureService::class);
        $exams = app(ExamService::class);

        $t->eight = SchoolClass::create(['school_id' => $t->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
        $t->seven = SchoolClass::create(['school_id' => $t->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
        $t->a = Section::create(['school_id' => $t->school->id, 'name' => 'A']);
        $t->b = Section::create(['school_id' => $t->school->id, 'name' => 'B']);

        $t->english = $structure->saveSubject(['code' => 'ENG', 'name' => 'English', 'pass_percent' => 33]);
        $t->maths = $structure->saveSubject(['code' => 'MATH', 'name' => 'Maths', 'pass_percent' => 33]);
        $t->art = $structure->saveSubject(['code' => 'ART', 'name' => 'Art', 'category' => 'CO_SCHOLASTIC']);

        foreach ([$t->english, $t->maths, $t->art] as $s) {
            $structure->assignSubject($t->eight, $s);
            $structure->assignSubject($t->seven, $s);
        }
        foreach ([$t->english, $t->maths] as $s) {
            $s->update(['theory_pass_marks' => 33]);
        }

        $enrol = function (string $name, SchoolClass $class, Section $section, int $roll) use ($t) {
            $student = Student::factory()->create(['school_id' => $t->school->id, 'first_name' => $name]);
            Enrollment::create([
                'school_id' => $t->school->id, 'academic_session_id' => $t->session->id, 'student_id' => $student->id,
                'school_class_id' => $class->id, 'section_id' => $section->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
            ]);

            return $student;
        };

        $t->aarav = $enrol('Aarav', $t->eight, $t->a, 1);
        $t->bela = $enrol('Bela', $t->eight, $t->a, 2);
        $t->chirag = $enrol('Chirag', $t->eight, $t->b, 1);
        $t->dev = $enrol('Dev', $t->eight, $t->b, 2);
        $t->esha = $enrol('Esha', $t->seven, $t->a, 1);

        if ($gradeScales) {
            $grades = app(GradeScaleService::class);
            $grades->createFromTemplate('percentage-five');      // A 80 · B 60 · C 45 · D 33 · E
            $grades->createFromTemplate('cbse-coscholastic-3');  // A · B · C, given directly
        }

        $exam = $exams->saveExam(['name' => 'Term 1', 'kind' => 'TERM', 'starts_on' => '2026-09-10', 'ends_on' => '2026-09-10', 'classes' => [$t->eight->id]]);
        app(MarkDistributionService::class)->save($exam, [$t->eight->id], [['title' => 'Written', 'source' => 'WRITTEN', 'marks' => '100']]);
        // Without grade scales Art cannot be graded, so it gets no paper.
        foreach ($gradeScales ? [$t->english, $t->maths, $t->art] : [$t->english, $t->maths] as $s) {
            $exams->savePaper($exam, $t->eight, $s, ['exam_on' => '2026-09-10']);
        }
        $t->term = $exams->publish($exam);

        $t->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

        $part = app(MarkDistributionService::class)->components($t->term, $t->eight)->first()->id;
        $enter = function (Section $section, $subject, array $values) use ($t, $part) {
            $rows = collect($values)->mapWithKeys(fn ($v, $sid) => [$sid => $subject->isGraded() ? ['grade' => $v] : [$part => $v]])->all();
            $result = app(MarkEntryService::class)->saveRows($t->term, $t->eight, $section, $subject, $rows, $t->admin);
            expect($result['errors'])->toBe([]);
        };

        $enter($t->a, $t->english, [$t->aarav->id => '90', $t->bela->id => '50']);
        $enter($t->a, $t->maths, [$t->aarav->id => '80', $t->bela->id => '20']);
        $enter($t->b, $t->english, [$t->chirag->id => 'A', $t->dev->id => '65']);
        $enter($t->b, $t->maths, [$t->chirag->id => '70']);

        if ($gradeScales) {
            $enter($t->a, $t->art, [$t->aarav->id => 'A', $t->bela->id => 'B']);
            $enter($t->b, $t->art, [$t->chirag->id => 'C', $t->dev->id => 'B']);
        }

        $t->setup = app(ResultService::class)->save([
            'name' => 'Term 1 result',
            'classes' => [$t->eight->id],
            'exams' => [$t->term->id => '100'],
        ]);
        app(ResultService::class)->generate($t->setup, $t->admin);
    }
}

/** A result setup that has not been made: no stored results. */
if (! function_exists('unmadeResultSetup')) {
    function unmadeResultSetup(object $t): ResultSetup
    {
        return app(ResultService::class)->save([
            'name' => 'Annual result',
            'classes' => [$t->eight->id],
            'exams' => [$t->term->id => '100'],
        ]);
    }
}
