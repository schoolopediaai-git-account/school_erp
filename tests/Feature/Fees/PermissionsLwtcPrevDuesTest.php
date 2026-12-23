<?php

use App\Livewire\Settings\Permissions;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Settings -> Permissions offers the LWTC abilities and Previous year pending
| fees, each with a label a school office understands, and ticking or
| unticking them for a role takes effect (owner, 2026-10-24).
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $role = fn (string $code, string $name) => Role::firstOrCreate(['code' => $code], ['name' => $name, 'scope' => 'staff']);

    $this->principalRole = $role('principal', 'Principal');
    $this->accountantRole = $role('accountant', 'Accountant');
    $this->teacherRole = $role('teacher', 'Teacher');

    $this->principal = User::factory()->create(['role_id' => $this->principalRole->id]);
    $this->accountant = User::factory()->create(['role_id' => $this->accountantRole->id]);
    $this->teacher = User::factory()->create(['role_id' => $this->teacherRole->id]);
});

const LWTC_PREV_DUES = [
    'students.lwtc' => 'LWTC students (left without TC)',
    'fees.lwtc.collect' => 'Take money from LWTC students',
    'fees.previous_dues' => 'Previous year pending fees',
];

it('lists the three, once each, with their easy labels', function () {
    $rows = collect(Abilities::catalogue())->flatten(1);

    foreach (LWTC_PREV_DUES as $ability => $label) {
        $mine = $rows->where('ability', $ability);

        expect($mine)->toHaveCount(1)
            ->and($mine->first()['label'])->toBe($label)
            ->and($mine->first()['locked'])->toBeFalse();
    }

    $screen = Livewire::actingAs($this->principal)->test(Permissions::class)->set('roleId', $this->teacherRole->id);

    foreach (LWTC_PREV_DUES as $label) {
        $screen->assertSee($label);
    }

    // The hint says what it does and that collecting needs only Collect fees.
    expect($rows->firstWhere('ability', 'fees.previous_dues')['hint'])->toContain('Collect fees');
});

it('starts the accountant with all three and the teacher with none', function () {
    foreach (array_keys(LWTC_PREV_DUES) as $ability) {
        expect(Abilities::allows($this->accountant, $ability))->toBeTrue()
            ->and(Abilities::allows($this->teacher, $ability))->toBeFalse();
    }
});

it('ticks and unticks each one for a role from the screen', function (string $ability) {
    $screen = Livewire::actingAs($this->principal)->test(Permissions::class);

    $screen->set('roleId', $this->accountantRole->id)
        ->call('toggle', $ability)
        ->assertDispatched('toast', variant: 'success');
    expect(Abilities::allows($this->accountant->fresh(), $ability))->toBeFalse();

    $screen->call('toggle', $ability)->assertDispatched('toast', variant: 'success');
    expect(Abilities::allows($this->accountant->fresh(), $ability))->toBeTrue();

    $screen->set('roleId', $this->teacherRole->id)->call('toggle', $ability);
    expect(Abilities::allows($this->teacher->fresh(), $ability))->toBeTrue();
})->with(array_keys(LWTC_PREV_DUES));

it('does not let a teacher open the screen to change them', function () {
    $this->actingAs($this->teacher)->get('/settings/permissions')->assertForbidden();
});
