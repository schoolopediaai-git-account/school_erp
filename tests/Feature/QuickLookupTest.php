<?php

use App\Livewire\Settings\QuickLookup;
use App\Livewire\StudentForm;
use App\Models\AcademicSession;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\PermissionService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| "+ Add to …" under a dropdown that reads a school list: a popup adds the
| value to Master lists and the dropdown gets it, chosen, without leaving the
| form.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
});

it('offers “+ Add to …” under a list dropdown to whoever may add to the lists', function () {
    Livewire::actingAs($this->admin)->test(StudentForm::class)
        // The first step's lists; each step shows its own.
        ->assertSee('Add to Admission types')
        ->assertSee('Add to Streams')
        ->assertSee("\$dispatch('quick-lookup'", false);
});

it('keeps the link from somebody who cannot add to the lists', function () {
    $role = Role::where('code', 'vice_principal')->first();
    app(PermissionService::class)->setMany($role, ['students.view', 'students.view:add'], true, $this->admin);
    app(RoleAbilities::class)->forget();
    $clerk = User::factory()->create(['role_id' => $role->id]);

    Livewire::actingAs($clerk)->test(StudentForm::class)
        ->assertSee('Admission')
        ->assertDontSee('Add to Admission types');
});

it('adds the value and tells the dropdown that asked', function () {
    Livewire::actingAs($this->admin)->test(QuickLookup::class)
        ->dispatch('quick-lookup', type: 'religion', origin: 'form-religion_code')
        ->assertSet('open', true)
        ->assertSee('Add to Religions')
        ->set('name', 'Zoroastrian')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('open', false)
        ->assertDispatched('lookup-added', function (string $name, array $params) {
            return $params['type'] === 'religion'
                && $params['label'] === 'Zoroastrian'
                && $params['origin'] === 'form-religion_code'
                && Lookup::where('type', 'religion')->where('code', $params['code'])->exists();
        });

    // The form's own list has it on the next render.
    app(LookupCatalogue::class)->forget();
    expect(app(LookupCatalogue::class)->options('religion'))->toContain('Zoroastrian');
});

it('refuses a value already on the list', function () {
    $existing = collect(app(LookupCatalogue::class)->options('religion'))->first();

    Livewire::actingAs($this->admin)->test(QuickLookup::class)
        ->dispatch('quick-lookup', type: 'religion', origin: 'x')
        ->set('name', $existing)
        ->call('save')
        ->assertHasErrors('name')
        ->assertNotDispatched('lookup-added');
});

it('asks what a value works as, for a list whose values behave like built-in ones', function () {
    Livewire::actingAs($this->admin)->test(QuickLookup::class)
        ->dispatch('quick-lookup', type: 'student_status', origin: 'form-status_code')
        ->assertSee('Works as')
        ->set('name', 'On exchange')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('lookup-added');

    expect(Lookup::where('type', 'student_status')->where('name', 'On exchange')->value('maps_to'))->not->toBeNull();
});

it('will not add without Master lists’ Add, whatever is sent', function () {
    $role = Role::where('code', 'vice_principal')->first();
    app(PermissionService::class)->setMany($role, ['settings.lists'], true, $this->admin);
    app(RoleAbilities::class)->forget();
    $viewer = User::factory()->create(['role_id' => $role->id]);

    Livewire::actingAs($viewer)->test(QuickLookup::class)
        ->dispatch('quick-lookup', type: 'religion', origin: 'x')
        ->set('name', 'Something new')
        ->call('save')
        ->assertDispatched('toast', variant: 'error');

    expect(Lookup::where('type', 'religion')->where('name', 'Something new')->exists())->toBeFalse();
});
