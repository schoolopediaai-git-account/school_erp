<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\ExamMark;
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
use App\Services\MarkDistributionService;
use App\Services\MarkEntryService;
use App\Services\MarkRegisterService;
use App\Services\ResultService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;

/*
| Subjects by section, part B: marks entry, the marks register, exam sheets
| and results show a section only the subjects taught in it.
|
| Class XI has two sections, Science (Asha 1, Isha 2) and Arts (Ravi 1).
| English is taught in both; Biology, once limited, in Science only. The
| Half Yearly has one part, Term exam out of 80. Meera, the principal,
| enters every list.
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
    AcademicStructureService::forgetSubjectSections();

    $this->structure = $structure = app(AcademicStructureService::class);
    $this->exams = $exams = app(ExamService::class);
    $this->entry = app(MarkEntryService::class);
    $this->register = app(MarkRegisterService::class);

    $this->eleven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'XI', 'name' => 'Class XI', 'sequence' => 110]);
    $this->science = Section::create(['school_id' => $this->school->id, 'name' => 'Science']);
    $this->arts = Section::create(['school_id' => $this->school->id, 'name' => 'Arts']);
    $structure->assignSection($this->eleven, $this->science);
    $structure->assignSection($this->eleven, $this->arts);

    $subject = fn (array $data) => $structure->saveSubject($data + ['source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33, 'type' => 'THEORY']);
    $this->english = $subject(['code' => 'ENG', 'name' => 'English']);
    $this->biology = $subject(['code' => 'BIO', 'name' => 'Biology']);
    $structure->assignSubject($this->eleven, $this->english);
    $structure->assignSubject($this->eleven, $this->biology);

    $enrol = function (string $name, Section $section, int $roll): Student {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $this->eleven->id, 'section_id' => $section->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->asha = $enrol('Asha', $this->science, 1);
    $this->isha = $enrol('Isha', $this->science, 2);
    $this->ravi = $enrol('Ravi', $this->arts, 1);

    $this->principal = User::factory()->create(['name' => 'Meera Iyer', 'role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal'])->id]);

    $this->exam = $exams->saveExam(['name' => 'Half Yearly', 'kind' => 'TERM', 'term' => 1, 'starts_on' => '2026-09-10', 'ends_on' => '2026-09-20', 'classes' => [$this->eleven->id]]);
    app(MarkDistributionService::class)->save($this->exam, [$this->eleven->id], [['title' => 'Term exam', 'source' => 'WRITTEN', 'marks' => '80']], null, '27');
    $exams->savePaper($this->exam, $this->eleven, $this->english, ['exam_on' => '2026-09-14']);
    $exams->savePaper($this->exam, $this->eleven, $this->biology, ['exam_on' => '2026-09-15']);
    $exams->publish($this->exam);

    $this->term = app(MarkDistributionService::class)->components($this->exam, $this->eleven)->firstWhere('title', 'Term exam')->id;

    $this->fill = fn (Section $section, $subject, array $rows) => $this->entry
        ->saveRows($this->exam, $this->eleven, $section, $subject, $rows, $this->principal);

    // Biology in XI Science only - the owner's case.
    $this->limit = function (): void {
        $this->structure->limitSubjectToSections($this->eleven->fresh(), $this->biology, [$this->science->id]);
        AcademicStructureService::forgetSubjectSections();
    };

    // Marks entry's lists as "section subject-code".
    $this->sheetNames = fn () => $this->entry->sheets($this->exam, $this->principal)
        ->map(fn (array $s) => $s['section']?->name.' '.$s['subject']->code)
        ->sort()->values()->all();
});

// ------------------------------------------------------------ no rows

it('gives every section every subject when a subject has no section rows', function () {
    expect(($this->sheetNames)())->toBe(['Arts BIO', 'Arts ENG', 'Science BIO', 'Science ENG'])
        ->and($this->register->grid($this->exam, $this->eleven, $this->arts, $this->term, $this->principal)['columns']->pluck('subject.code')->all())
        ->toBe(['ENG', 'BIO']);
});

// ------------------------------------------------------------ marks entry

it('lists a limited subject on Marks entry only for its sections', function () {
    ($this->limit)();

    expect(($this->sheetNames)())->toBe(['Arts ENG', 'Science BIO', 'Science ENG']);
});

it('refuses the Marks entry list of a subject not taught in the section', function () {
    ($this->limit)();

    expect(fn () => $this->entry->sheet($this->exam, $this->eleven, $this->arts, $this->biology, $this->principal))
        ->toThrow(DomainRefusal::class, 'not taught in')
        ->and(fn () => ($this->fill)($this->arts, $this->biology, [$this->ravi->id => [$this->term => '50']]))
        ->toThrow(DomainRefusal::class, 'not taught in')
        ->and($this->entry->roster($this->exam, $this->eleven, $this->arts, $this->biology))->toHaveCount(0)
        ->and($this->entry->sheet($this->exam, $this->eleven, $this->science, $this->biology, $this->principal)['rows'])->toHaveCount(2);
});

// ------------------------------------------------------------ marks register

it('shows a section on the register only the subjects taught in it', function () {
    ($this->limit)();

    $columns = fn (Section $section) => $this->register->grid($this->exam, $this->eleven, $section, $this->term, $this->principal)['columns']->pluck('subject.code')->all();

    expect($columns($this->arts))->toBe(['ENG'])
        ->and($columns($this->science))->toBe(['ENG', 'BIO'])
        ->and($this->register->subjects($this->exam, $this->eleven, $this->principal, $this->arts->id)->pluck('code')->all())->toBe(['ENG'])
        ->and($this->register->subjects($this->exam, $this->eleven, $this->principal)->pluck('code')->all())->toBe(['ENG', 'BIO']);
});

it('does not count a subject not taught in a section as missing there', function () {
    ($this->limit)();
    ($this->fill)($this->arts, $this->english, [$this->ravi->id => [$this->term => '60']]);

    $sections = collect($this->register->summary($this->exam, $this->principal)->first()['parts'][0]['sections'])
        ->mapWithKeys(fn (array $row) => [$row['section']->name => $row['missing']])
        ->all();

    expect($sections)->toBe(['Arts' => 0, 'Science' => 2]);
});

it('hides marks entered before a section lost the subject, and keeps them', function () {
    ($this->fill)($this->arts, $this->biology, [$this->ravi->id => [$this->term => '50']]);
    ($this->limit)();

    expect($this->register->grid($this->exam, $this->eleven, $this->arts, $this->term, $this->principal)['columns']->pluck('subject.code')->all())->toBe(['ENG'])
        ->and(ExamMark::query()->where('student_id', $this->ravi->id)->where('subject_id', $this->biology->id)->value('marks'))->toEqual(50);

    // Taught there again: the marks come back.
    $this->structure->limitSubjectToSections($this->eleven->fresh(), $this->biology, [$this->science->id, $this->arts->id]);
    AcademicStructureService::forgetSubjectSections();

    $grid = $this->register->grid($this->exam, $this->eleven, $this->arts, $this->term, $this->principal);
    expect($grid['rows']->first()['cells'][$this->biology->id])->toBe('50');
});

// ------------------------------------------------------------ sheets and results

it('leaves a subject not taught in a student’s section off their exam sheet', function () {
    ($this->fill)($this->arts, $this->biology, [$this->ravi->id => [$this->term => '50']]);
    ($this->fill)($this->arts, $this->english, [$this->ravi->id => [$this->term => '60']]);
    ($this->limit)();

    $sheets = app(ExamSheetService::class);
    $whole = collect($sheets->sheet($this->exam, $this->eleven)['students'])->keyBy(fn (array $s) => $s['student']->first_name);
    $arts = $sheets->sheet($this->exam, $this->eleven, $this->arts);

    expect(array_keys($whole['Ravi']['exams'][$this->exam->id]['subjects']))->toBe([$this->english->id])
        ->and($whole['Ravi']['grand'])->toEqual(60)
        ->and(array_keys($whole['Asha']['exams'][$this->exam->id]['subjects']))->toBe([$this->english->id, $this->biology->id])
        ->and(collect($arts['subjects'])->pluck('code')->all())->toBe(['ENG']);
});

it('makes a student’s result from the subjects of their section', function () {
    ($this->fill)($this->arts, $this->biology, [$this->ravi->id => [$this->term => '50']]);
    ($this->fill)($this->arts, $this->english, [$this->ravi->id => [$this->term => '60']]);
    ($this->fill)($this->science, $this->english, [$this->asha->id => [$this->term => '70'], $this->isha->id => [$this->term => '40']]);
    ($this->fill)($this->science, $this->biology, [$this->asha->id => [$this->term => '72'], $this->isha->id => [$this->term => '44']]);
    ($this->limit)();

    $results = app(ResultService::class);
    $setup = $results->save([
        'name' => 'Half Yearly result', 'report_title' => 'Report Card', 'compartment_limit' => '1',
        'classes' => [$this->eleven->id], 'exams' => [$this->exam->id => '100'],
    ]);
    $results->generate($setup, $this->principal);

    $codes = fn (Student $student) => collect(Result::query()->where('result_setup_id', $setup->id)->where('student_id', $student->id)->first()?->subjects)
        ->pluck('code')->all();

    expect($codes($this->ravi))->toBe(['ENG'])
        ->and($codes($this->asha))->toBe(['ENG', 'BIO']);
});
