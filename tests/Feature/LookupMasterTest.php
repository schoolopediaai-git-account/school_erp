<?php

use App\Livewire\Settings\LookupMaster;
use App\Models\AcademicSession;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| The master behind designation, department, employment type and the rest -
| one table, one screen, a type picker (ADR-017).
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

    $this->user = User::factory()->create([
        'role_id' => Role::where('code', 'super_admin')->value('id'),
    ]);
});

it('manages the four lists the staff form offers', function () {
    $types = LookupMaster::types();

    expect($types)->toHaveKeys(['designation', 'department', 'employment_type', 'qualification']);

    Livewire::actingAs($this->user)
        ->test(LookupMaster::class)
        ->assertSet('type', 'designation')
        ->assertSee('Principal')
        ->set('type', 'department')
        ->assertSee('Mathematics')
        ->set('type', 'employment_type')
        ->assertSee('Guest faculty');
});

it('adds a value the school invented and offers it on the form straight away', function () {
    Livewire::actingAs($this->user)
        ->test(LookupMaster::class)
        ->set('type', 'designation')
        ->call('startAdding')
        ->set('form.name', 'Robotics instructor')
        ->set('form.code', 'ROBOTICS')
        ->call('save')
        ->assertHasNoErrors();

    $value = Lookup::where('code', 'ROBOTICS')->first();

    // It belongs to this school, not to the national tier.
    expect($value->school_id)->toBe($this->school->id)
        ->and($value->type)->toBe('designation');

    app(LookupCatalogue::class)->forget();

    expect(app(LookupCatalogue::class)->options('designation'))->toHaveKey('ROBOTICS');
});

it('refuses a code that is already in the list', function () {
    Livewire::actingAs($this->user)
        ->test(LookupMaster::class)
        ->set('type', 'designation')
        ->call('startAdding')
        ->set('form.name', 'Another principal')
        ->set('form.code', 'PRINCIPAL')
        ->call('save')
        ->assertHasErrors(['form.code']);
});

it('insists a code is a code', function () {
    Livewire::actingAs($this->user)
        ->test(LookupMaster::class)
        ->call('startAdding')
        ->set('form.name', 'Sports coach')
        ->set('form.code', 'sports coach')
        ->call('save')
        ->assertHasErrors(['form.code']);
});

it('renames a built-in designation to the school’s word, keeping its code', function () {
    $builtIn = Lookup::where('school_id', 0)->where('type', 'designation')->where('code', 'PRINCIPAL')->first();

    Livewire::actingAs($this->user)
        ->test(LookupMaster::class)
        ->call('edit', $builtIn->id)
        ->set('form.name', 'Head teacher')
        ->set('form.code', 'HEAD')
        ->call('save')
        ->assertHasNoErrors();

    expect($builtIn->fresh()->name)->toBe('Head teacher')
        ->and($builtIn->fresh()->code)->toBe('PRINCIPAL');
});

it('will not rename a value a government return defines', function () {
    $builtIn = Lookup::where('school_id', 0)->where('type', 'category')->where('code', 'OBC')->first();

    Livewire::actingAs($this->user)
        ->test(LookupMaster::class)
        ->set('type', 'category')
        ->call('edit', $builtIn->id)
        ->set('form.name', 'Backward')
        ->call('save');

    // "OBC" meaning something else in one school is how a UDISE+ return goes
    // wrong; the national tier is shared.
    expect($builtIn->fresh()->name)->toBe('OBC');
});

it('deactivates a value instead of deleting it', function () {
    $builtIn = Lookup::where('school_id', 0)->where('type', 'designation')->where('code', 'NTT')->first();

    Livewire::actingAs($this->user)
        ->test(LookupMaster::class)
        ->call('toggleActive', $builtIn->id);

    $builtIn->refresh();
    app(LookupCatalogue::class)->forget();
    $catalogue = app(LookupCatalogue::class);

    expect($builtIn->is_active)->toBeFalse()
        // Not offered on the form...
        ->and($catalogue->options('designation'))->not->toHaveKey('NTT')
        // ...but a record that already holds it still resolves and validates.
        ->and($catalogue->codes('designation'))->toContain('NTT');
});

it('refuses to delete a value somebody holds', function () {
    $value = Lookup::create([
        'school_id' => $this->school->id,
        'type' => 'designation',
        'code' => 'ROBOTICS',
        'name' => 'Robotics instructor',
    ]);

    app(LookupCatalogue::class)->forget();

    Staff::factory()->create([
        'school_id' => $this->school->id,
        'designation_code' => 'ROBOTICS',
    ]);

    Livewire::actingAs($this->user)
        ->test(LookupMaster::class)
        ->set('confirmingDelete', $value->id)
        ->call('delete');

    // Deleting it would leave that record pointing at nothing and a report
    // would quietly stop counting it.
    expect(Lookup::find($value->id))->not->toBeNull();
});

it('deletes a value nobody holds', function () {
    $value = Lookup::create([
        'school_id' => $this->school->id,
        'type' => 'department',
        'code' => 'ROBOTICS',
        'name' => 'Robotics',
    ]);

    Livewire::actingAs($this->user)
        ->test(LookupMaster::class)
        ->set('type', 'department')
        ->set('confirmingDelete', $value->id)
        ->call('delete');

    expect(Lookup::find($value->id))->toBeNull();
});

it('never offers to delete a built-in value', function () {
    Livewire::actingAs($this->user)
        ->test(LookupMaster::class)
        ->set('type', 'employment_type')
        ->set('confirmingDelete', Lookup::where('school_id', 0)->where('code', 'PERMANENT')->value('id'))
        ->call('delete');

    expect(Lookup::where('school_id', 0)->where('code', 'PERMANENT')->exists())->toBeTrue();
});

it('counts what holds each value without a query per row', function () {
    Staff::factory()->count(3)->create([
        'school_id' => $this->school->id,
        'designation_code' => 'TGT',
    ]);

    $counts = Livewire::actingAs($this->user)
        ->test(LookupMaster::class)
        ->viewData('counts');

    $tgt = Lookup::where('school_id', 0)->where('type', 'designation')->where('code', 'TGT')->value('id');

    expect($counts[$tgt])->toBe(3);
});
