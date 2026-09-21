<?php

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
| Subject kinds: a list the school manages, each kind saying which part of the
| report card it prints in. The subject form has a shortcut to add one.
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
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
});

function kindSubject(array $overrides = []): array
{
    return array_merge([
        'code' => 'HIN', 'source_code' => 'BOARD', 'name' => 'Hindi', 'short_name' => '', 'exam_type_code' => 'THEORY',
        'kind_code' => 'SCHOLASTIC', 'result_code' => 'MARKS', 'is_elective' => false, 'is_active' => true,
        'modules' => Subject::defaultModules('BOARD'), 'pass_percent' => 33,
    ], $overrides);
}

it('ships the two built-in kinds, one for each part of the report card', function () {
    $catalogue = app(LookupCatalogue::class);

    expect($catalogue->options('subject_kind'))->toBe(['SCHOLASTIC' => 'Scholastic', 'CO_SCHOLASTIC' => 'Co-scholastic'])
        ->and($catalogue->mapsTo('subject_kind', 'CO_SCHOLASTIC'))->toBe('CO_SCHOLASTIC')
        ->and(LookupMaster::types())->toHaveKey('subject_kind');
});

it('adds a kind from the subject form and chooses it', function () {
    Livewire::actingAs($this->admin)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->assertSee('Add a kind')
        ->assertSee(route('settings.lists', ['type' => 'subject_kind']))
        ->call('startAddingKind')
        ->assertSet('addingKind', true)
        ->set('kindForm.name', 'Life skills')
        ->set('kindForm.maps_to', 'CO_SCHOLASTIC')
        ->call('addKind')
        ->assertHasNoErrors()
        ->assertSet('addingKind', false)
        ->assertSet('form.kind_code', 'LIFE_SKILLS')
        // A new co-scholastic subject starts graded.
        ->assertSet('form.result_code', 'GRADE')
        ->assertSee('Life skills')
        ->set('form.code', 'LS')
        ->set('form.name', 'Life Skills')
        ->call('save')
        ->assertHasNoErrors();

    $kind = Lookup::where(['type' => 'subject_kind', 'code' => 'LIFE_SKILLS'])->sole();
    $subject = Subject::where('code', 'LS')->sole();

    expect($kind->school_id)->toBe($this->school->id)
        ->and($kind->maps_to)->toBe('CO_SCHOLASTIC')
        ->and($subject->kind_code)->toBe('LIFE_SKILLS')
        ->and($subject->lookupLabel('kind_code'))->toBe('Life skills')
        ->and($subject->category)->toBe('CO_SCHOLASTIC')
        ->and($subject->result_as)->toBe('GRADE');
});

it('refuses a kind that is already on the list, or has no part', function () {
    Livewire::actingAs($this->admin)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->call('startAddingKind')
        ->set('kindForm.name', 'scholastic')
        ->call('addKind')
        ->assertHasErrors('kindForm.name')
        ->set('kindForm.name', 'Language')
        ->set('kindForm.maps_to', 'SOMETHING')
        ->call('addKind')
        ->assertHasErrors('kindForm.maps_to');

    expect(Lookup::where(['type' => 'subject_kind', 'school_id' => $this->school->id])->count())->toBe(0);
});

it('gives two kinds with the same letters different codes', function () {
    $service = app(LookupService::class);

    $a = $service->addSchoolValue('subject_kind', 'Language (first)', 'SCHOLASTIC');
    $b = $service->addSchoolValue('subject_kind', 'Language first', 'SCHOLASTIC');

    expect($a->code)->toBe('LANGUAGE_FIRST')
        ->and($b->code)->toBe('LANGUAGE_FIRST_2');
});

it('keeps the shortcut from somebody who cannot manage lists', function () {
    $coordinator = User::factory()->create([
        'role_id' => Role::firstOrCreate(['code' => 'coordinator'], ['name' => 'Coordinator', 'scope' => 'staff'])->id,
    ]);

    Livewire::actingAs($coordinator)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->assertDontSee('Add a kind')
        ->assertDontSee('Manage kinds')
        ->call('startAddingKind')
        ->assertForbidden();
});

it('refuses a kind that is not on the list', function () {
    Livewire::actingAs($this->admin)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form', kindSubject(['kind_code' => 'NOT_A_KIND']))
        ->call('save')
        ->assertHasErrors('form.kind_code');

    expect(Subject::count())->toBe(0);
});

it('manages subject kinds on Lists, each with its report card part', function () {
    Livewire::actingAs($this->admin)
        ->test(LookupMaster::class)
        ->set('type', 'subject_kind')
        ->assertSee('Report card part')
        ->assertSee('Co-scholastic')
        ->call('startAdding')
        ->set('form.name', 'Additional')
        ->set('form.code', 'ADDITIONAL')
        ->set('form.maps_to', '')
        ->call('save')
        ->assertHasErrors('form.maps_to')
        ->set('form.maps_to', 'SCHOLASTIC')
        ->call('save')
        ->assertHasNoErrors();

    $kind = Lookup::where(['type' => 'subject_kind', 'code' => 'ADDITIONAL'])->sole();
    expect($kind->maps_to)->toBe('SCHOLASTIC');

    Livewire::actingAs($this->admin)
        ->test(LookupMaster::class)
        ->set('type', 'subject_kind')
        ->call('edit', $kind->id)
        ->assertSet('form.maps_to', 'SCHOLASTIC')
        ->set('form.maps_to', 'CO_SCHOLASTIC')
        ->call('save')
        ->assertHasNoErrors();

    expect($kind->fresh()->maps_to)->toBe('CO_SCHOLASTIC');
});

it('leaves other lists without a report card part', function () {
    Livewire::actingAs($this->admin)
        ->test(LookupMaster::class)
        ->set('type', 'department')
        ->assertViewHas('behaviour', null)
        ->call('startAdding')
        ->set('form.name', 'Robotics lab')
        ->set('form.code', 'ROBOTICS_LAB')
        ->call('save')
        ->assertHasNoErrors();

    expect(Lookup::where(['type' => 'department', 'code' => 'ROBOTICS_LAB'])->value('maps_to'))->toBeNull();
});

it('keeps a school kind when older code saves a subject by its part only', function () {
    $structure = app(AcademicStructureService::class);
    app(LookupService::class)->addSchoolValue('subject_kind', 'Language', 'SCHOLASTIC');

    $subject = $structure->saveSubject(kindSubject(['kind_code' => 'LANGUAGE']));
    expect($subject->kind_code)->toBe('LANGUAGE');

    // Same part: the school's kind stays.
    $subject = $structure->saveSubject(['code' => 'HIN', 'name' => 'Hindi', 'category' => 'SCHOLASTIC'], $subject);
    expect($subject->kind_code)->toBe('LANGUAGE');

    // Different part: the built-in kind of that part.
    $subject = $structure->saveSubject(['code' => 'HIN', 'name' => 'Hindi', 'category' => 'CO_SCHOLASTIC'], $subject);
    expect($subject->kind_code)->toBe('CO_SCHOLASTIC')
        ->and($subject->category)->toBe('CO_SCHOLASTIC');

    // A subject made the old way gets the built-in kind named like its part.
    $new = $structure->saveSubject(['code' => 'ART', 'name' => 'Art', 'category' => 'CO_SCHOLASTIC']);
    expect($new->kind_code)->toBe('CO_SCHOLASTIC');
});
