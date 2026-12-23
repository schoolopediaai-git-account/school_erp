<?php

use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentSubject;
use App\Models\SubjectTeacher;
use App\Models\TimetableEntry;
use App\Models\TransferCertificate;
use App\Services\AcademicStructureService;
use App\Services\StudentSubjectService;
use App\Services\TeacherAssignmentService;
use App\Services\TimetableGenerator;
use App\Services\TimetableSetupService;
use App\Services\TransferCertificateService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Database\Seeders\SchoolSeeder;

/*
| Subjects by section, part C (docs/design/subject-sections-plan.md): the
| owner's case - Biology in XI Science, not in XI Arts, both sections of one
| class. The timetable, optional subjects, subject teachers and the TC read
| only the section's own subjects; what was saved before the limit is kept,
| just not shown.
*/

beforeEach(function () {
    $this->seed(SchoolSeeder::class);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->structure = app(AcademicStructureService::class);
    $this->setup = app(TimetableSetupService::class);
    $this->assign = app(TeacherAssignmentService::class);
    $this->picker = app(StudentSubjectService::class);

    $this->setup->saveSchedule([
        'name' => 'Main school',
        'days' => [1 => 4, 2 => 4, 3 => 4, 4 => 4, 5 => 4],
        'slots' => [
            ['kind' => 'PERIOD', 'starts_at' => '08:00', 'ends_at' => '08:40'],
            ['kind' => 'PERIOD', 'starts_at' => '08:40', 'ends_at' => '09:20'],
            ['kind' => 'PERIOD', 'starts_at' => '09:40', 'ends_at' => '10:20'],
            ['kind' => 'PERIOD', 'starts_at' => '10:20', 'ends_at' => '11:00'],
        ],
    ]);

    $this->class = SchoolClass::create(['code' => 'XI', 'name' => 'Class XI', 'sequence' => 110]);
    $this->sci = Section::create(['name' => 'Science']);
    $this->arts = Section::create(['name' => 'Arts']);
    $this->structure->assignSection($this->class, $this->sci);
    $this->structure->assignSection($this->class, $this->arts);

    $this->english = $this->structure->saveSubject(['code' => 'ENG', 'name' => 'English', 'type' => 'THEORY']);
    $this->physics = $this->structure->saveSubject(['code' => 'PHY', 'name' => 'Physics', 'type' => 'THEORY']);
    $this->biology = $this->structure->saveSubject(['code' => 'BIO', 'name' => 'Biology', 'type' => 'THEORY']);
    $this->history = $this->structure->saveSubject(['code' => 'HIS', 'name' => 'History', 'type' => 'THEORY']);

    foreach ([$this->english, $this->physics, $this->biology, $this->history] as $subject) {
        $this->structure->assignSubject($this->class, $subject);
    }

    $teacher = fn (string $first) => Staff::factory()->create(['first_name' => $first, 'status' => 'ACTIVE', 'is_teaching' => true]);
    $this->asha = $teacher('Asha');   // English, both
    $this->bina = $teacher('Bina');   // Physics, both
    $this->chetan = $teacher('Chetan'); // Biology
    $this->dipa = $teacher('Dipa');   // History

    foreach ([$this->sci, $this->arts] as $section) {
        $this->setup->setSubjectTeacher($this->class, $section, $this->english, $this->asha);
        $this->setup->setSubjectTeacher($this->class, $section, $this->physics, $this->bina);
    }

    // Saved while Biology was still in every section: kept, never shown.
    $this->setup->setSubjectTeacher($this->class, $this->sci, $this->biology, $this->chetan);
    $this->setup->setSubjectTeacher($this->class, $this->arts, $this->biology, $this->chetan);

    $this->structure->limitSubjectToSections($this->class, $this->biology, [$this->sci->id]);
    $this->structure->limitSubjectToSections($this->class, $this->history, [$this->arts->id]);
    $this->setup->setSubjectTeacher($this->class, $this->arts, $this->history, $this->dipa);

    $this->setup->setLoad($this->class, $this->english, ['periods_per_week' => 6, 'max_per_day' => 2]);
    $this->setup->setLoad($this->class, $this->physics, ['periods_per_week' => 6, 'max_per_day' => 2]);
    $this->setup->setLoad($this->class, $this->biology, ['periods_per_week' => 5, 'max_per_day' => 2]);
    $this->setup->setLoad($this->class, $this->history, ['periods_per_week' => 4, 'max_per_day' => 2]);

    foreach ([$this->asha, $this->bina, $this->chetan, $this->dipa] as $person) {
        $this->setup->setLimits($person, ['max_per_day' => 8, 'max_per_week' => 30, 'max_in_a_row' => 4]);
    }

    $this->enrol = function (string $first, Section $section) {
        $student = Student::factory()->create(['first_name' => $first]);
        Enrollment::create([
            'academic_session_id' => app(SchoolContext::class)->sessionId(),
            'student_id' => $student->id,
            'school_class_id' => $this->class->id,
            'section_id' => $section->id,
            'roll_no' => 1,
            'status' => 'ACTIVE',
        ]);

        return $student;
    };
});

function sectionRow(array $plan, Section $section): array
{
    return $plan['sections']->firstWhere('key', $section->id);
}

it('plans each section with its own subjects only', function () {
    $plan = $this->setup->classPlan($this->class);
    $sci = sectionRow($plan, $this->sci);
    $arts = sectionRow($plan, $this->arts);

    expect($sci['subject_ids'])->toContain($this->biology->id)->not->toContain($this->history->id)
        ->and($arts['subject_ids'])->toContain($this->history->id)->not->toContain($this->biology->id)
        ->and($sci['planned'])->toBe(17)
        ->and($arts['planned'])->toBe(16)
        // The class is as full as its fullest section, not the sum of all four.
        ->and($plan['planned'])->toBe(17)
        // Chetan's Biology in Arts was saved before the limit: not read there.
        ->and($arts['teachers'])->not->toHaveKey($this->biology->id)
        ->and($arts['missing'])->toBe(0)
        ->and($sci['missing'])->toBe(0);

    // ... and not deleted either.
    expect(SubjectTeacher::where('section_id', $this->arts->id)->where('subject_id', $this->biology->id)->exists())->toBeTrue();
});

it('makes a timetable with no Biology in Arts and no History in Science', function () {
    $generator = app(TimetableGenerator::class);
    $readiness = $generator->readiness();

    expect($readiness['blockers'])->toBeEmpty()
        ->and($readiness['periods'])->toBe(33);

    $timetable = $generator->generate();
    $entries = TimetableEntry::where('timetable_id', $timetable->id)->get();

    expect($timetable->unplaced())->toBeEmpty()
        ->and($entries->where('section_id', $this->arts->id)->where('subject_id', $this->biology->id))->toBeEmpty()
        ->and($entries->where('section_id', $this->sci->id)->where('subject_id', $this->history->id))->toBeEmpty()
        ->and($entries->where('section_id', $this->sci->id)->where('subject_id', $this->biology->id))->toHaveCount(5)
        ->and($entries->where('section_id', $this->arts->id)->where('subject_id', $this->history->id))->toHaveCount(4);
});

it('does not count a hidden teacher row in the teacher loads', function () {
    $chetan = $this->setup->teacherLoads()->first(fn ($row) => $row['staff']->id === $this->chetan->id);

    // Biology in Science only: 5, not 10.
    expect($chetan['periods'])->toBe(5);
});

it('fills the periods so that no section runs over its week', function () {
    $this->setup->fillLoads($this->class);
    $plan = $this->setup->classPlan($this->class);

    expect(sectionRow($plan, $this->sci)['planned'])->toBe(20)
        ->and(sectionRow($plan, $this->arts)['planned'])->toBe(20)
        ->and($plan['planned'])->toBeLessThanOrEqual($plan['capacity']);
});

it('refuses a teacher for a subject the section is not taught, but lets one be taken off', function () {
    expect(fn () => $this->setup->setSubjectTeacher($this->class, $this->arts, $this->biology, $this->chetan))
        ->toThrow(RuntimeException::class, 'not taught in Class XI Arts');

    $this->setup->setSubjectTeacher($this->class, $this->arts, $this->biology, null);

    expect(SubjectTeacher::where('section_id', $this->arts->id)->where('subject_id', $this->biology->id)->exists())->toBeFalse();
});

it('lists only the section\'s subjects on the class teachers sheet and spreads only there', function () {
    $sci = $this->assign->sheet($this->class, $this->sci)['subjects']->map(fn ($row) => $row['subject']->code)->all();
    $arts = $this->assign->sheet($this->class, $this->arts)['subjects']->map(fn ($row) => $row['subject']->code)->all();

    expect($sci)->toContain('BIO')->not->toContain('HIS')
        ->and($arts)->toContain('HIS')->not->toContain('BIO');

    $overview = $this->assign->overview()->keyBy('key');
    expect($overview[$this->sci->id]['subjects'])->toBe(3)
        ->and($overview[$this->arts->id]['subjects'])->toBe(3)
        ->and($overview[$this->arts->id]['missing'])->toBe(0);

    // Science's teachers given to Arts: Biology is not carried across.
    $this->setup->setSubjectTeacher($this->class, $this->arts, $this->biology, null);
    $this->assign->spread($this->class, $this->sci);

    expect(SubjectTeacher::where('section_id', $this->arts->id)->where('subject_id', $this->biology->id)->exists())->toBeFalse();
});

it('offers an optional subject only in the sections that are taught it', function () {
    $this->picker->setOptional($this->class, $this->biology, true, 'Elective');
    $this->picker->setOptional($this->class, $this->history, true, 'Elective');

    $riya = ($this->enrol)('Riya', $this->sci);
    $sohan = ($this->enrol)('Sohan', $this->arts);

    expect($this->picker->optionsFor($this->class, $this->sci)['optional']->pluck('code')->all())->toBe(['BIO'])
        ->and($this->picker->optionsFor($this->class, $this->arts)['optional']->pluck('code')->all())->toBe(['HIS'])
        ->and($this->picker->optionsFor($this->class)['optional'])->toHaveCount(2);

    $this->picker->pick($riya, $this->biology);

    expect(fn () => $this->picker->pick($sohan, $this->biology))->toThrow(RuntimeException::class)
        ->and(fn () => $this->picker->pickForRest($this->class, $this->arts, $this->biology))->toThrow(RuntimeException::class);

    expect($this->picker->subjectsIn(Enrollment::where('student_id', $riya->id)->first())->pluck('code')->all())
        ->toContain('BIO')->not->toContain('HIS');
});

it('hides a choice saved before the limit, without deleting it', function () {
    $this->picker->setOptional($this->class, $this->biology, true, 'Elective');
    $this->picker->setOptional($this->class, $this->history, true, 'Elective');
    $sohan = ($this->enrol)('Sohan', $this->arts);

    // A Biology choice from before Arts lost Biology.
    StudentSubject::create([
        'academic_session_id' => app(SchoolContext::class)->sessionId(),
        'student_id' => $sohan->id,
        'school_class_id' => $this->class->id,
        'section_id' => $this->arts->id,
        'subject_id' => $this->biology->id,
        'option_group' => 'Elective',
    ]);

    $row = $this->picker->roster($this->class, $this->arts)->first();

    expect($row['choices'])->toBe([])
        ->and($row['offered'])->toBe([$this->history->id])
        ->and($row['done'])->toBeFalse()
        ->and($this->picker->counts($this->class, $this->arts))->toBe([])
        ->and(StudentSubject::where('student_id', $sohan->id)->count())->toBe(1);
});

it('gives a TC the subjects of the pupil\'s own section', function () {
    $tc = new TransferCertificate;
    $tc->forceFill(['school_class_id' => $this->class->id, 'section_id' => $this->arts->id]);

    $choices = app(TransferCertificateService::class)->subjectChoices($tc);

    expect($choices)->toContain('History')->not->toContain('Biology');
});
