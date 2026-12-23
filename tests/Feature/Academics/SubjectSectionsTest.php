<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Settings\SubjectMaster;
use App\Models\AcademicSession;
use App\Models\ClassSubjectSection;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Subject;
use App\Models\SubjectTeacher;
use App\Models\Timetable;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| Subjects by section (docs/design/subject-sections-plan.md): Biology in XI
| Science, not XI Arts. No rows for a class-subject = every section.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();

    $this->structure = app(AcademicStructureService::class);

    $this->xi = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'XI', 'name' => 'XI', 'sequence' => 110]);
    $this->science = Section::create(['school_id' => $this->school->id, 'name' => 'Science']);
    $this->arts = Section::create(['school_id' => $this->school->id, 'name' => 'Arts']);
    $this->structure->assignSection($this->xi, $this->science);
    $this->structure->assignSection($this->xi, $this->arts);

    $this->biology = Subject::create(['school_id' => $this->school->id, 'code' => 'BIO', 'name' => 'Biology', 'category' => 'SCHOLASTIC']);
    $this->english = Subject::create(['school_id' => $this->school->id, 'code' => 'ENG', 'name' => 'English', 'category' => 'SCHOLASTIC']);
    $this->structure->assignSubject($this->xi, $this->biology);
    $this->structure->assignSubject($this->xi, $this->english);

    $this->user = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
});

function classSubjectRows(SchoolClass $class, Subject $subject): array
{
    return ClassSubjectSection::query()
        ->join('class_subject', 'class_subject.id', '=', 'class_subject_sections.class_subject_id')
        ->where('class_subject.school_class_id', $class->id)
        ->where('class_subject.subject_id', $subject->id)
        ->orderBy('class_subject_sections.section_id')
        ->pluck('class_subject_sections.section_id')
        ->map(fn ($id) => (int) $id)
        ->all();
}

// ---------------------------------------------------------------- service

it('teaches every subject in every section while there are no rows', function () {
    expect($this->structure->sectionIdsFor($this->xi->id, $this->biology->id))->toBeNull()
        ->and($this->structure->subjectsFor($this->xi, $this->arts)->pluck('name')->all())->toBe(['Biology', 'English'])
        ->and($this->structure->teaches($this->xi->id, $this->arts->id, $this->biology->id))->toBeTrue()
        ->and($this->structure->teaches($this->xi->id, null, $this->biology->id))->toBeTrue();
});

it('limits Biology to XI Science, and keeps English in both sections', function () {
    $this->structure->limitSubjectToSections($this->xi, $this->biology, [$this->science->id]);

    expect(classSubjectRows($this->xi, $this->biology))->toBe([$this->science->id])
        ->and($this->structure->sectionIdsFor($this->xi->id, $this->biology->id))->toBe([$this->science->id])
        ->and($this->structure->sectionIdsFor($this->xi->id, $this->english->id))->toBeNull()
        ->and($this->structure->subjectsFor($this->xi, $this->science)->pluck('name')->all())->toBe(['Biology', 'English'])
        ->and($this->structure->subjectsFor($this->xi->id, $this->arts->id)->pluck('name')->all())->toBe(['English'])
        // The class as a whole still has it.
        ->and($this->structure->subjectsFor($this->xi, null)->pluck('name')->all())->toBe(['Biology', 'English'])
        ->and($this->structure->teaches($this->xi->id, $this->arts->id, $this->biology->id))->toBeFalse()
        ->and($this->structure->teaches($this->xi->id, $this->science->id, $this->biology->id))->toBeTrue()
        ->and($this->structure->teaches($this->xi->id, null, $this->biology->id))->toBeTrue();

    // Same order and pivot as $class->subjects.
    expect($this->structure->subjectsFor($this->xi, $this->arts)->first()->pivot)->not->toBeNull();
});

it('goes back to no rows when every section is ticked again, and ignores other sections', function () {
    $other = Section::create(['school_id' => $this->school->id, 'name' => 'Commerce']);

    $this->structure->limitSubjectToSections($this->xi, $this->biology, [$this->science->id, $other->id]);
    expect(classSubjectRows($this->xi, $this->biology))->toBe([$this->science->id]);

    $this->structure->limitSubjectToSections($this->xi, $this->biology, [$this->science->id, $this->arts->id]);
    expect(classSubjectRows($this->xi, $this->biology))->toBe([])
        ->and($this->structure->sectionIdsFor($this->xi->id, $this->biology->id))->toBeNull();
});

it('refuses an empty list rather than read it as every section', function () {
    $this->structure->limitSubjectToSections($this->xi, $this->biology, []);
})->throws(DomainRefusal::class);

it('says a subject not on the class is not taught there', function () {
    $physics = Subject::create(['school_id' => $this->school->id, 'code' => 'PHY', 'name' => 'Physics', 'category' => 'SCHOLASTIC']);

    expect($this->structure->teaches($this->xi->id, $this->science->id, $physics->id))->toBeFalse()
        ->and($this->structure->teaches($this->xi->id, null, $physics->id))->toBeFalse();
});

it('reads the limits once a request, not once a section', function () {
    $this->structure->limitSubjectToSections($this->xi, $this->biology, [$this->science->id]);
    $this->structure->subjectsFor($this->xi->id, $this->science->id);

    DB::enableQueryLog();
    DB::flushQueryLog();

    foreach ([$this->science, $this->arts, $this->science] as $section) {
        $this->structure->subjectsFor($this->xi->id, $section->id);
        $this->structure->teaches($this->xi->id, $section->id, $this->biology->id);
    }

    expect(DB::getQueryLog())->toBe([]);
    DB::disableQueryLog();
});

it('limits a query to the combinations taught', function () {
    $this->structure->limitSubjectToSections($this->xi, $this->biology, [$this->science->id]);
    $teacher = Staff::factory()->create();
    $sessionId = app(SchoolContext::class)->sessionId();

    foreach ([[$this->science, $this->biology], [$this->arts, $this->biology], [$this->arts, $this->english], [null, $this->biology]] as [$section, $subject]) {
        SubjectTeacher::create([
            'school_id' => $this->school->id, 'academic_session_id' => $sessionId,
            'school_class_id' => $this->xi->id, 'section_id' => $section?->id,
            'subject_id' => $subject->id, 'staff_id' => $teacher->id,
        ]);
    }

    $taught = $this->structure->onTaught(
        SubjectTeacher::query(), 'subject_teachers.school_class_id', 'subject_teachers.section_id', 'subject_teachers.subject_id',
    )->get();

    // Arts + Biology is the one left out; a whole-class row stays.
    expect($taught)->toHaveCount(3)
        ->and($taught->contains(fn ($row) => $row->section_id === $this->arts->id && $row->subject_id === $this->biology->id))->toBeFalse();

    $plain = $this->structure->onTaught(DB::table('subject_teachers'), 'subject_teachers.school_class_id', 'subject_teachers.section_id', 'subject_teachers.subject_id');
    expect($plain->count())->toBe(3);
});

it('takes the section rows off with the subject', function () {
    $this->structure->limitSubjectToSections($this->xi, $this->biology, [$this->science->id]);
    $this->structure->detachSubject($this->xi, $this->biology);

    expect(ClassSubjectSection::count())->toBe(0)
        ->and($this->structure->teaches($this->xi->id, $this->science->id, $this->biology->id))->toBeFalse();

    // Put back, it is in every section again.
    $this->structure->assignSubject($this->xi, $this->biology);
    expect($this->structure->sectionIdsFor($this->xi->id, $this->biology->id))->toBeNull();
});

it('takes a subject off the class when its only section leaves the class', function () {
    $commerce = Section::create(['school_id' => $this->school->id, 'name' => 'Commerce']);
    $this->structure->assignSection($this->xi, $commerce);
    $this->structure->limitSubjectToSections($this->xi, $this->biology, [$this->science->id]);
    $this->structure->limitSubjectToSections($this->xi, $this->english, [$this->science->id, $this->arts->id]);

    $dropped = $this->structure->detachSection($this->xi, $this->science);

    // Biology was Science-only: no rows left would read as "every section", so it goes.
    expect($dropped)->toBe(['Biology'])
        ->and($this->structure->teaches($this->xi->id, null, $this->biology->id))->toBeFalse()
        ->and(classSubjectRows($this->xi, $this->english))->toBe([$this->arts->id])
        ->and($this->structure->subjectsFor($this->xi, $commerce)->pluck('name')->all())->toBe([]);
});

it('drops a deleted section from every class it limited', function () {
    $this->structure->limitSubjectToSections($this->xi, $this->biology, [$this->science->id]);
    $this->structure->limitSubjectToSections($this->xi, $this->english, [$this->science->id]);
    $this->structure->detachSection($this->xi, $this->arts);
    $this->structure->assignSection($this->xi, $this->arts);

    $this->structure->deleteSection($this->science);

    expect(ClassSubjectSection::count())->toBe(0)
        ->and($this->structure->subjectsFor($this->xi, null))->toHaveCount(0);
});

// ----------------------------------------------------------------- screen

it('shows the sections under a ticked class, apart from the class', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('select', $this->biology->id)
        ->assertSee('Untick a section if this subject is not taught there.')
        ->assertSeeHtml('toggleSection('.$this->xi->id.', '.$this->science->id.')')
        ->assertSeeHtml('toggleSection('.$this->xi->id.', '.$this->arts->id.')');
});

it('unticks a section, ticks it back to all, and unticks the class with the last one', function () {
    $screen = Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('select', $this->biology->id)
        ->call('toggleSection', $this->xi->id, $this->arts->id)
        ->assertSet('confirmingSection', null);

    expect(classSubjectRows($this->xi, $this->biology))->toBe([$this->science->id]);

    $screen->call('toggleSection', $this->xi->id, $this->arts->id);
    expect(classSubjectRows($this->xi, $this->biology))->toBe([])
        ->and($this->structure->teaches($this->xi->id, $this->arts->id, $this->biology->id))->toBeTrue();

    $screen->call('toggleSection', $this->xi->id, $this->arts->id)
        ->call('toggleSection', $this->xi->id, $this->science->id);

    expect($this->xi->subjects()->whereKey($this->biology->id)->exists())->toBeFalse()
        ->and(ClassSubjectSection::count())->toBe(0);
});

it('ticks every class and section with All, and clears the limits', function () {
    $this->structure->limitSubjectToSections($this->xi, $this->biology, [$this->science->id]);

    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('select', $this->biology->id)
        ->call('allClassesFor', false)
        ->call('allClassesFor', true);

    expect($this->structure->sectionIdsFor($this->xi->id, $this->biology->id))->toBeNull();
});

it('asks first, with the counts, before hiding what a section already has', function () {
    $sessionId = app(SchoolContext::class)->sessionId();
    $teacher = Staff::factory()->create();

    SubjectTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $sessionId,
        'school_class_id' => $this->xi->id, 'section_id' => $this->arts->id,
        'subject_id' => $this->biology->id, 'staff_id' => $teacher->id,
    ]);
    $timetable = Timetable::create(['school_id' => $this->school->id, 'academic_session_id' => $sessionId, 'name' => 'Main']);

    foreach ([1, 2] as $period) {
        TimetableEntry::create([
            'school_id' => $this->school->id, 'timetable_id' => $timetable->id,
            'school_class_id' => $this->xi->id, 'section_id' => $this->arts->id, 'subject_id' => $this->biology->id,
            'weekday' => 1, 'period_no' => $period, 'starts_at' => '0'.(7 + $period).':00:00', 'ends_at' => '0'.(7 + $period).':40:00',
        ]);
    }

    expect($this->structure->sectionSubjectData($this->xi, $this->biology, $this->arts->id))
        ->toBe(['marks' => 0, 'periods' => 2, 'teachers' => 1, 'choices' => 0]);

    $screen = Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('select', $this->biology->id)
        ->call('toggleSection', $this->xi->id, $this->arts->id)
        ->assertSet('confirmingSection', ['class' => $this->xi->id, 'section' => $this->arts->id])
        ->assertSee('2 timetable periods and 1 subject teacher')
        ->assertSee('Nothing is deleted')
        ->assertSee('Cancel');

    // Nothing saved while it asks; Cancel leaves it as it was.
    expect(classSubjectRows($this->xi, $this->biology))->toBe([]);
    $screen->call('cancelSection')->assertSet('confirmingSection', null);
    expect(classSubjectRows($this->xi, $this->biology))->toBe([]);

    $screen->call('toggleSection', $this->xi->id, $this->arts->id)->call('confirmSection');

    expect(classSubjectRows($this->xi, $this->biology))->toBe([$this->science->id])
        // Hidden, not deleted.
        ->and(SubjectTeacher::count())->toBe(1)
        ->and(TimetableEntry::count())->toBe(2);
});

it('says the subject comes off the class when the last section is unticked over data', function () {
    $this->structure->limitSubjectToSections($this->xi, $this->biology, [$this->arts->id]);
    SubjectTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => app(SchoolContext::class)->sessionId(),
        'school_class_id' => $this->xi->id, 'section_id' => $this->arts->id,
        'subject_id' => $this->biology->id, 'staff_id' => Staff::factory()->create()->id,
    ]);

    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('select', $this->biology->id)
        ->call('toggleSection', $this->xi->id, $this->arts->id)
        ->assertSee('It is the last section ticked, so Biology comes off XI.')
        ->call('confirmSection');

    expect($this->structure->teaches($this->xi->id, null, $this->biology->id))->toBeFalse();
});

it('refuses a section of a class the subject is not on', function () {
    $this->structure->detachSubject($this->xi, $this->biology);

    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('select', $this->biology->id)
        ->call('toggleSection', $this->xi->id, $this->arts->id);

    expect(ClassSubjectSection::count())->toBe(0)
        ->and($this->structure->teaches($this->xi->id, null, $this->biology->id))->toBeFalse();
});

it('will not let somebody without subjects edit change a section', function () {
    $viewer = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'viewer_x'], ['name' => 'Viewer', 'scope' => 'staff'])->id]);

    Livewire::actingAs($viewer)->test(SubjectMaster::class)
        ->set('subjectId', $this->biology->id)
        ->call('toggleSection', $this->xi->id, $this->arts->id);

    expect(ClassSubjectSection::count())->toBe(0);
});

// ------------------------------------------------------------ per session
// Plan section 11: a session's limits apply to that session only.

function olderSession(School $school): AcademicSession
{
    return AcademicSession::create([
        'school_id' => $school->id,
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
        'is_current' => false,
    ]);
}

it('keeps each session its own limits', function () {
    $old = olderSession($this->school);
    $current = app(SchoolContext::class)->sessionId();

    $this->structure->limitSubjectToSections($this->xi, $this->biology, [$this->arts->id], $old->id);
    $this->structure->limitSubjectToSections($this->xi, $this->biology, [$this->science->id]);

    expect(ClassSubjectSection::where('academic_session_id', $old->id)->pluck('section_id')->all())->toBe([$this->arts->id])
        ->and(ClassSubjectSection::where('academic_session_id', $current)->pluck('section_id')->all())->toBe([$this->science->id])
        // The default is the session the user works in.
        ->and($this->structure->sectionIdsFor($this->xi->id, $this->biology->id))->toBe([$this->science->id])
        ->and($this->structure->sectionIdsFor($this->xi->id, $this->biology->id, $current))->toBe([$this->science->id])
        ->and($this->structure->sectionIdsFor($this->xi->id, $this->biology->id, $old->id))->toBe([$this->arts->id])
        ->and($this->structure->teaches($this->xi->id, $this->arts->id, $this->biology->id))->toBeFalse()
        ->and($this->structure->teaches($this->xi->id, $this->arts->id, $this->biology->id, $old->id))->toBeTrue()
        ->and($this->structure->teaches($this->xi->id, $this->science->id, $this->biology->id, $old->id))->toBeFalse()
        ->and($this->structure->subjectsFor($this->xi, $this->arts)->pluck('name')->all())->toBe(['English'])
        ->and($this->structure->subjectsFor($this->xi, $this->arts, $old->id)->pluck('name')->all())->toBe(['Biology', 'English'])
        ->and($this->structure->subjectsFor($this->xi, $this->science, $old->id)->pluck('name')->all())->toBe(['English']);

    // The query helper reads the session it is given.
    $teacher = Staff::factory()->create();
    foreach ([$old->id, $current] as $sessionId) {
        foreach ([$this->science, $this->arts] as $section) {
            SubjectTeacher::create([
                'school_id' => $this->school->id, 'academic_session_id' => $sessionId,
                'school_class_id' => $this->xi->id, 'section_id' => $section->id,
                'subject_id' => $this->biology->id, 'staff_id' => $teacher->id,
            ]);
        }
    }

    $taughtIn = fn (?int $sessionId) => $this->structure->onTaught(
        SubjectTeacher::query()->where('academic_session_id', $sessionId ?? $current),
        'subject_teachers.school_class_id', 'subject_teachers.section_id', 'subject_teachers.subject_id', $sessionId,
    )->pluck('section_id')->map(fn ($id) => (int) $id)->all();

    expect($taughtIn(null))->toBe([$this->science->id])
        ->and($taughtIn($old->id))->toBe([$this->arts->id]);
});

it('leaves an older session alone when the current one changes', function () {
    $old = olderSession($this->school);
    $this->structure->limitSubjectToSections($this->xi, $this->biology, [$this->science->id], $old->id);

    $this->structure->limitSubjectToSections($this->xi, $this->biology, [$this->arts->id]);
    $this->structure->limitSubjectToSections($this->xi, $this->biology, [$this->science->id, $this->arts->id]);
    $this->structure->detachSection($this->xi, $this->arts);

    expect($this->structure->sectionIdsFor($this->xi->id, $this->biology->id))->toBeNull()
        ->and($this->structure->sectionIdsFor($this->xi->id, $this->biology->id, $old->id))->toBe([$this->science->id])
        ->and($this->structure->subjectsFor($this->xi, $this->science, $old->id)->pluck('name')->all())->toBe(['Biology', 'English']);
});

it('teaches every section in a session with no rows, whatever other sessions say', function () {
    $old = olderSession($this->school);
    $this->structure->limitSubjectToSections($this->xi, $this->biology, [$this->science->id], $old->id);

    expect($this->structure->sectionIdsFor($this->xi->id, $this->biology->id))->toBeNull()
        ->and($this->structure->teaches($this->xi->id, $this->arts->id, $this->biology->id))->toBeTrue()
        ->and($this->structure->subjectsFor($this->xi, $this->arts)->pluck('name')->all())->toBe(['Biology', 'English']);
});

it('copies a session\'s limits into a new one once, and only into an empty one', function () {
    $old = olderSession($this->school);
    $current = (int) app(SchoolContext::class)->sessionId();
    $this->structure->limitSubjectToSections($this->xi, $this->biology, [$this->science->id], $old->id);
    $this->structure->limitSubjectToSections($this->xi, $this->english, [$this->arts->id], $old->id);

    expect($this->structure->copySubjectSections($old->id, $current))->toBe(2)
        ->and($this->structure->sectionIdsFor($this->xi->id, $this->biology->id))->toBe([$this->science->id])
        ->and($this->structure->sectionIdsFor($this->xi->id, $this->english->id))->toBe([$this->arts->id]);

    // Again: nothing more.
    expect($this->structure->copySubjectSections($old->id, $current))->toBe(0)
        ->and(ClassSubjectSection::where('academic_session_id', $current)->count())->toBe(2);

    // A session set up by hand keeps its own limits.
    $this->structure->limitSubjectToSections($this->xi, $this->english, [$this->science->id, $this->arts->id]);
    $this->structure->limitSubjectToSections($this->xi, $this->biology, [$this->arts->id], $old->id);
    expect($this->structure->copySubjectSections($old->id, $current))->toBe(0)
        ->and($this->structure->sectionIdsFor($this->xi->id, $this->biology->id))->toBe([$this->science->id])
        ->and($this->structure->sectionIdsFor($this->xi->id, $this->english->id))->toBeNull();
});

it('edits the current session on the Subjects screen', function () {
    $old = olderSession($this->school);

    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('select', $this->biology->id)
        ->call('toggleSection', $this->xi->id, $this->arts->id);

    expect(ClassSubjectSection::where('academic_session_id', app(SchoolContext::class)->sessionId())->pluck('section_id')->all())->toBe([$this->science->id])
        ->and(ClassSubjectSection::where('academic_session_id', $old->id)->count())->toBe(0);
});
