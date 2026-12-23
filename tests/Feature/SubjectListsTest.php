<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Settings\LookupMaster;
use App\Livewire\Settings\SubjectMaster;
use App\Models\AcademicSession;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\LookupService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Every choice on the subject form is a list the school manages: whose subject,
| examined as, kind (which is its report card part), result type. Values are renamed and
| added; each says how it behaves, so marks, grades and the TC keep working.
*/

function subjectListsSchool(string $board = 'CBSE'): School
{
    $school = School::create(['name' => 'Test School', 'board_code' => $board]);

    AcademicSession::create([
        'school_id' => $school->id,
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    return $school;
}

beforeEach(function () {
    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
});

it('ships every subject choice as a list', function () {
    subjectListsSchool();
    $catalogue = app(LookupCatalogue::class);

    expect($catalogue->options('subject_source'))->toHaveKeys(['BOARD', 'SCHOOL'])
        ->and($catalogue->options('subject_exam_type'))->toHaveKeys(['THEORY', 'PRACTICAL', 'BOTH'])
        ->and($catalogue->options('subject_result'))->toHaveKeys(['MARKS', 'GRADE', 'MARKS_TO_GRADE'])
        ->and($catalogue->options('subject_kind'))->toBe(['SCHOLASTIC' => 'Scholastic', 'CO_SCHOLASTIC' => 'Co-scholastic'])
        ->and(LookupMaster::types())->toHaveKeys(['subject_source', 'subject_exam_type', 'subject_result', 'subject_kind'])
        ->and(LookupMaster::types())->not->toHaveKey('report_card_part');
});

it('offers an ICSE school the ICSE groups, and a CBSE school none of them', function () {
    subjectListsSchool('ICSE');

    expect(app(LookupCatalogue::class)->options('subject_kind'))
        ->toHaveKeys(['SCHOLASTIC', 'ICSE_GROUP_1', 'ICSE_GROUP_2', 'ICSE_GROUP_3', 'ICSE_SUPW'])
        ->and(app(LookupCatalogue::class)->mapsTo('subject_kind', 'ICSE_SUPW'))->toBe('GRADE');

    // The same install, now a CBSE school.
    School::query()->update(['board_code' => 'CBSE']);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    expect(app(LookupCatalogue::class)->options('subject_kind'))->not->toHaveKey('ICSE_GROUP_1');
});

it('prints a subject in a kind the school added, starting it the way the kind says', function () {
    subjectListsSchool();
    app(LookupService::class)->addSchoolValue('subject_kind', 'Activities', 'GRADE');

    Livewire::actingAs($this->admin)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form.kind_code', 'ACTIVITIES')
        ->assertSet('form.result_code', 'MARKS_OR_GRADE')
        ->assertSee('Each category prints as its own section of the report card')
        ->set('form.code', 'ROBO')
        ->set('form.name', 'Robotics')
        ->call('save')
        ->assertHasNoErrors();

    $subject = Subject::where('code', 'ROBO')->sole();

    expect($subject->category)->toBe('ACTIVITIES')
        ->and($subject->partLabel())->toBe('Activities')
        ->and($subject->marksOrGrade())->toBeTrue();
});

it('uses a school’s own exam type, result type and source by how each behaves', function () {
    subjectListsSchool();
    $lookups = app(LookupService::class);

    $lookups->addSchoolValue('subject_exam_type', 'Oral and written', 'BOTH');
    // Only a value that behaves like Number or Grade is offered on Subjects.
    $lookups->addSchoolValue('subject_result', 'Indicators', 'MARKS_OR_GRADE');
    $lookups->addSchoolValue('subject_source', 'Skill course', 'SCHOOL');

    Livewire::actingAs($this->admin)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form.source_code', 'SKILL_COURSE')
        ->set('form.exam_type_code', 'ORAL_AND_WRITTEN')
        ->set('form.result_code', 'INDICATORS')
        ->set('form.code', 'SPK')
        ->set('form.name', 'Spoken English')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Indicators')
        ->assertSee('Skill course');

    $subject = Subject::where('code', 'SPK')->sole();

    expect($subject->source)->toBe('SCHOOL')
        ->and($subject->isShownIn('tc'))->toBeFalse()
        ->and($subject->type)->toBe('BOTH')
        ->and($subject->hasPractical())->toBeTrue()
        ->and($subject->result_as)->toBe('MARKS_OR_GRADE')
        ->and($subject->resultLabel())->toBe('Indicators')
        ->and($subject->exam_type_code)->toBe('ORAL_AND_WRITTEN');

    // Straight from the list, by the school's code.
    app(AcademicStructureService::class)->setResultAs($subject, 'MARKS_TO_GRADE');
    expect($subject->fresh()->result_as)->toBe('MARKS_TO_GRADE');
});

it('renames a built-in value, keeping its code', function () {
    subjectListsSchool();
    $kind = Lookup::where(['school_id' => 0, 'type' => 'subject_kind', 'code' => 'SCHOLASTIC'])->sole();

    Livewire::actingAs($this->admin)
        ->test(LookupMaster::class)
        ->set('type', 'subject_kind')
        ->assertSee('Edit')
        ->call('edit', $kind->id)
        ->set('form.name', 'Main subjects')
        ->set('form.code', 'SOMETHING_ELSE')
        ->call('save')
        ->assertHasNoErrors();

    expect($kind->fresh()->name)->toBe('Main subjects')
        ->and($kind->fresh()->code)->toBe('SCHOLASTIC');
});

it('still keeps the built-in values of other lists from being renamed', function () {
    subjectListsSchool();
    $gender = Lookup::where(['school_id' => 0, 'type' => 'gender', 'code' => 'M'])->sole();

    Livewire::actingAs($this->admin)
        ->test(LookupMaster::class)
        ->set('type', 'gender')
        ->call('edit', $gender->id)
        ->set('form.name', 'Boy')
        ->call('save');

    expect($gender->fresh()->name)->toBe('Male');
});

it('renames the report card part with the kind, and leaves existing subjects marked as they were', function () {
    subjectListsSchool();
    $kind = app(LookupService::class)->addSchoolValue('subject_kind', 'Language', 'MARKS');
    $subject = app(AcademicStructureService::class)->saveSubject([
        'code' => 'HIN', 'name' => 'Hindi', 'kind_code' => 'LANGUAGE',
    ]);

    expect($subject->category)->toBe('LANGUAGE')
        ->and($subject->result_as)->toBe('MARKS');

    Livewire::actingAs($this->admin)
        ->test(LookupMaster::class)
        ->set('type', 'subject_kind')
        ->call('edit', $kind->id)
        ->set('form.name', 'Languages')
        ->set('form.maps_to', 'GRADE')
        ->call('save')
        ->assertHasNoErrors();

    app(LookupCatalogue::class)->forget();

    // The part is the kind, so it prints under the new name - but "new
    // subjects start as" is only for new subjects.
    expect($subject->fresh()->partLabel())->toBe('Languages')
        ->and($subject->fresh()->category)->toBe('LANGUAGE')
        ->and($subject->fresh()->result_as)->toBe('MARKS');
});

it('counts a kind as held by its subjects, and will not change a held code', function () {
    subjectListsSchool();
    $kind = app(LookupService::class)->addSchoolValue('subject_kind', 'Club', 'GRADE');
    app(AcademicStructureService::class)->saveSubject(['code' => 'ROBO', 'name' => 'Robotics', 'kind_code' => 'CLUB']);

    Livewire::actingAs($this->admin)
        ->test(LookupMaster::class)
        ->set('type', 'subject_kind')
        ->assertViewHas('counts', fn (array $counts) => ($counts[$kind->id] ?? 0) === 1)
        ->call('edit', $kind->id)
        ->set('form.code', 'CLUBS')
        ->call('save')
        ->assertHasErrors('form.code')
        ->set('confirmingDelete', $kind->id)
        ->call('delete');

    expect($kind->fresh())->not->toBeNull()
        ->and($kind->fresh()->code)->toBe('CLUB');
});

it('refuses a list value that does not exist', function () {
    subjectListsSchool();

    Livewire::actingAs($this->admin)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form.code', 'X1')
        ->set('form.name', 'Nothing')
        ->set('form.exam_type_code', 'ORAL')
        ->call('save')
        ->assertHasErrors('form.exam_type_code');

    expect(fn () => app(AcademicStructureService::class)->saveSubject(['code' => 'X2', 'name' => 'X', 'type' => 'ORAL']))
        ->toThrow(DomainRefusal::class);
});

it('has no second list to add from the kind form', function () {
    subjectListsSchool();

    Livewire::actingAs($this->admin)
        ->test(LookupMaster::class)
        ->set('type', 'subject_kind')
        ->call('startAdding')
        ->assertDontSee('Add a part')
        ->call('startAddingOption')
        ->assertNotFound();
});

it('offers the add-a-part shortcut only where the choices are a list', function () {
    subjectListsSchool();

    Livewire::actingAs($this->admin)
        ->test(LookupMaster::class)
        ->set('type', 'subject_result')
        ->call('startAdding')
        ->assertDontSee('Add a part')
        ->call('startAddingOption')
        ->assertNotFound();
});
