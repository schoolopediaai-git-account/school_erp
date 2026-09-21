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
| examined as, kind, report card part, result type. Values are renamed and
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
        ->and($catalogue->options('report_card_part'))->toBe(['SCHOLASTIC' => 'Scholastic', 'CO_SCHOLASTIC' => 'Co-scholastic'])
        ->and(LookupMaster::types())->toHaveKeys(['subject_source', 'subject_exam_type', 'subject_result', 'report_card_part']);
});

it('offers an ICSE school the ICSE groups, and a CBSE school none of them', function () {
    subjectListsSchool('ICSE');

    expect(app(LookupCatalogue::class)->options('report_card_part'))
        ->toHaveKeys(['SCHOLASTIC', 'ICSE_GROUP_1', 'ICSE_GROUP_2', 'ICSE_GROUP_3', 'ICSE_SUPW'])
        ->and(app(LookupCatalogue::class)->mapsTo('subject_kind', 'ICSE_SUPW'))->toBe('ICSE_SUPW');

    // The same install, now a CBSE school.
    School::query()->update(['board_code' => 'CBSE']);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    expect(app(LookupCatalogue::class)->options('report_card_part'))->not->toHaveKey('ICSE_GROUP_1');
});

it('prints a subject in a part the school added, starting it the way the part says', function () {
    subjectListsSchool();
    $lookups = app(LookupService::class);

    $lookups->addSchoolValue('report_card_part', 'Activities', 'GRADE');
    $lookups->addSchoolValue('subject_kind', 'Club', 'ACTIVITIES');

    Livewire::actingAs($this->admin)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form.kind_code', 'CLUB')
        ->assertSet('form.result_code', 'GRADE')
        ->assertSee('Prints in the activities part of the report card')
        ->set('form.code', 'ROBO')
        ->set('form.name', 'Robotics')
        ->call('save')
        ->assertHasNoErrors();

    $subject = Subject::where('code', 'ROBO')->sole();

    expect($subject->category)->toBe('ACTIVITIES')
        ->and($subject->partLabel())->toBe('Activities')
        ->and($subject->isGraded())->toBeTrue();
});

it('adds a kind in a school part straight from the subject form', function () {
    subjectListsSchool();
    app(LookupService::class)->addSchoolValue('report_card_part', 'Additional subjects', 'MARKS');

    Livewire::actingAs($this->admin)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->call('startAddingKind')
        ->assertSee('Additional subjects')
        ->set('kindForm.name', 'Third language')
        ->set('kindForm.maps_to', 'ADDITIONAL_SUBJECTS')
        ->call('addKind')
        ->assertHasNoErrors()
        ->assertSet('form.kind_code', 'THIRD_LANGUAGE');

    expect(app(LookupCatalogue::class)->mapsTo('subject_kind', 'THIRD_LANGUAGE'))->toBe('ADDITIONAL_SUBJECTS');
});

it('uses a school’s own exam type, result type and source by how each behaves', function () {
    subjectListsSchool();
    $lookups = app(LookupService::class);

    $lookups->addSchoolValue('subject_exam_type', 'Oral and written', 'BOTH');
    $lookups->addSchoolValue('subject_result', 'Indicators', 'GRADE');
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
        ->and($subject->result_as)->toBe('GRADE')
        ->and($subject->resultLabel())->toBe('Indicators')
        ->and($subject->exam_type_code)->toBe('ORAL_AND_WRITTEN');

    // Straight from the list, by the school's code.
    app(AcademicStructureService::class)->setResultAs($subject, 'MARKS_TO_GRADE');
    expect($subject->fresh()->result_as)->toBe('MARKS_TO_GRADE');
});

it('renames a built-in value, keeping its code', function () {
    subjectListsSchool();
    $part = Lookup::where(['school_id' => 0, 'type' => 'report_card_part', 'code' => 'SCHOLASTIC'])->sole();

    Livewire::actingAs($this->admin)
        ->test(LookupMaster::class)
        ->set('type', 'report_card_part')
        ->assertSee('Edit')
        ->call('edit', $part->id)
        ->set('form.name', 'Main subjects')
        ->set('form.code', 'SOMETHING_ELSE')
        ->call('save')
        ->assertHasNoErrors();

    expect($part->fresh()->name)->toBe('Main subjects')
        ->and($part->fresh()->code)->toBe('SCHOLASTIC');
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

it('moves every subject of a kind when the kind moves to another part', function () {
    subjectListsSchool();
    $kind = app(LookupService::class)->addSchoolValue('subject_kind', 'Language', 'SCHOLASTIC');
    $subject = app(AcademicStructureService::class)->saveSubject([
        'code' => 'HIN', 'name' => 'Hindi', 'kind_code' => 'LANGUAGE',
    ]);

    expect($subject->category)->toBe('SCHOLASTIC');

    Livewire::actingAs($this->admin)
        ->test(LookupMaster::class)
        ->set('type', 'subject_kind')
        ->call('edit', $kind->id)
        ->set('form.maps_to', 'CO_SCHOLASTIC')
        ->call('save')
        ->assertHasNoErrors();

    expect($subject->fresh()->category)->toBe('CO_SCHOLASTIC');
});

it('counts a report card part as held by its kinds, and will not change a held code', function () {
    subjectListsSchool();
    $part = app(LookupService::class)->addSchoolValue('report_card_part', 'Activities', 'GRADE');
    app(LookupService::class)->addSchoolValue('subject_kind', 'Club', 'ACTIVITIES');

    Livewire::actingAs($this->admin)
        ->test(LookupMaster::class)
        ->set('type', 'report_card_part')
        ->assertViewHas('counts', fn (array $counts) => ($counts[$part->id] ?? 0) === 1)
        ->call('edit', $part->id)
        ->set('form.code', 'CLUBS')
        ->call('save')
        ->assertHasErrors('form.code')
        ->set('confirmingDelete', $part->id)
        ->call('delete');

    expect($part->fresh())->not->toBeNull()
        ->and($part->fresh()->code)->toBe('ACTIVITIES');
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

it('adds a report card part straight from the kind form and chooses it', function () {
    subjectListsSchool();

    Livewire::actingAs($this->admin)
        ->test(LookupMaster::class)
        ->set('type', 'subject_kind')
        ->call('startAdding')
        ->assertSee('Add a part')
        ->assertSee(route('settings.lists', ['type' => 'report_card_part']))
        ->call('startAddingOption')
        ->set('optionForm.name', 'Scholastic')
        ->call('addOption')
        ->assertHasErrors('optionForm.name')
        ->set('optionForm.name', 'Activities')
        ->set('optionForm.maps_to', 'GRADE')
        ->call('addOption')
        ->assertHasNoErrors()
        ->assertSet('addingOption', false)
        ->assertSet('form.maps_to', 'ACTIVITIES')
        ->set('form.name', 'Club')
        ->set('form.code', 'CLUB')
        ->call('save')
        ->assertHasNoErrors();

    expect(app(LookupCatalogue::class)->mapsTo('report_card_part', 'ACTIVITIES'))->toBe('GRADE')
        ->and(Lookup::where(['type' => 'subject_kind', 'code' => 'CLUB'])->value('maps_to'))->toBe('ACTIVITIES');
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
