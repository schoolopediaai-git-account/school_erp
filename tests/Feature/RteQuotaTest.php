<?php

use App\Livewire\Settings\SchoolProfile;
use App\Livewire\StudentForm;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\PermissionService;
use App\Support\Access\PageActions;
use App\Support\Access\RoleAbilities;
use App\Support\Admissions\AdmissionFormCatalogue;
use App\Support\Context\SchoolContext;
use Livewire\Livewire;

/*
| The RTE quota is the school's (owner, 2026-10-05): School details sets it,
| and the admission forms' RTE tick box says it.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
});

it('starts every school on 25%', function () {
    expect((float) $this->school->fresh()->rte_quota_percent)->toBe(25.0)
        ->and($this->school->fresh()->rteQuotaText())->toBe('25');

    Livewire::actingAs($this->admin)->test(SchoolProfile::class)
        ->assertSet('form.rte_quota_percent', '25')
        ->assertSee('RTE quota (%)');
});

it('saves the quota, one decimal allowed', function () {
    Livewire::actingAs($this->admin)->test(SchoolProfile::class)
        ->set('form.rte_quota_percent', '12.5')
        ->call('save')
        ->assertHasNoErrors();

    expect((float) $this->school->fresh()->rte_quota_percent)->toBe(12.5)
        ->and($this->school->fresh()->rteQuotaText())->toBe('12.5');
});

it('keeps the quota between 1 and 100, a number with one decimal at most', function (string $value) {
    Livewire::actingAs($this->admin)->test(SchoolProfile::class)
        ->set('form.rte_quota_percent', $value)
        ->call('save')
        ->assertHasErrors(['form.rte_quota_percent']);

    expect((float) $this->school->fresh()->rte_quota_percent)->toBe(25.0);
})->with(['0', '101', '-5', '12.55', 'abc', '']);

it('takes no change from a role that may only view School details', function () {
    $role = Role::where('code', 'vice_principal')->firstOrFail();
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, ['settings.school'], true);
    $permissions->setMany($role, PageActions::forPages(['settings.school']), false);
    app(RoleAbilities::class)->forget();

    Livewire::actingAs(User::factory()->create(['role_id' => $role->id]))->test(SchoolProfile::class)
        ->set('form.rte_quota_percent', '20')
        ->call('save');

    expect((float) $this->school->fresh()->rte_quota_percent)->toBe(25.0);
});

it('says the school\'s quota on the student form and the online application', function () {
    $this->school->update(['rte_quota_percent' => 20]);
    app(SchoolContext::class)->forget();

    Livewire::actingAs($this->admin)->test(StudentForm::class)
        ->assertSee('Admission under RTE 20% quota')
        ->assertDontSee('RTE 25% quota');

    expect(app(AdmissionFormCatalogue::class)->field('is_rte')['label'])->toBe('Applying under the RTE 20% quota');
});
