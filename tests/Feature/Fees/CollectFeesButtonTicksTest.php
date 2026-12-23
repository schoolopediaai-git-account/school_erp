<?php

use App\Livewire\Settings\Permissions;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| The three buttons on a student's Collect fees panel - Pay monthly, Previous
| year fees, Transport fees - are each a tick on Settings -> Permissions,
| listed right under Collect fees (owner, 2026-12-22). Transport fees got a
| tick of its own, fees.transport; it went with Fee setup's Add before.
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
    $this->principal = User::factory()->create(['role_id' => $this->principalRole->id]);
});

const COLLECT_BUTTON_TICKS = [
    'fees.split' => 'Pay monthly instead of quarterly',
    'fees.previous_dues' => 'Previous year pending fees',
    'fees.transport' => 'Transport fees button',
];

it('lists the three right under Collect fees, in its group', function () {
    foreach (Abilities::catalogue() as $heading => $rows) {
        $at = collect($rows)->search(fn (array $row) => $row['ability'] === 'fees.collect');

        if ($at === false) {
            continue;
        }

        // The page, then everything listed inside it.
        $inside = collect(array_slice($rows, $at + 1))->takeWhile(fn (array $row) => ($row['inside'] ?? null) === $rows[$at]['label']);

        foreach (COLLECT_BUTTON_TICKS as $ability => $label) {
            $row = $inside->firstWhere('ability', $ability);
            expect($row)->not->toBeNull($ability)
                ->and($row['label'])->toBe($label);
        }

        return;
    }

    $this->fail('Collect fees is not on the permission list.');
});

it('lists each once, and shows them on the Permissions screen', function () {
    $rows = collect(Abilities::catalogue())->flatten(1);

    foreach (COLLECT_BUTTON_TICKS as $ability => $label) {
        expect($rows->where('ability', $ability))->toHaveCount(1);
    }

    $screen = Livewire::actingAs($this->principal)->test(Permissions::class)
        ->set('roleId', Role::firstOrCreate(['code' => 'accountant'], ['name' => 'Accountant', 'scope' => 'staff'])->id);

    foreach (COLLECT_BUTTON_TICKS as $label) {
        $screen->assertSee($label);
    }
});

it('starts admin and principal with Transport fees, as with Fee setup Add before', function () {
    expect(Abilities::defaults('admin'))->toContain('fees.transport', 'fees.setup:add')
        ->and(Abilities::defaults('principal'))->toContain('fees.transport')
        ->and(Abilities::defaults('accountant'))->not->toContain('fees.transport')
        ->and(Abilities::defaults('accountant'))->not->toContain('fees.setup:add')
        ->and(Abilities::defaults('teacher'))->not->toContain('fees.transport');
});

it('gives the new tick to whoever holds Fee setup Add, and to nobody else', function () {
    $now = now();
    $edited = Role::create(['code' => 'office_fees', 'name' => 'Office fees', 'scope' => 'staff', 'abilities_configured_at' => $now]);
    $withoutAdd = Role::create(['code' => 'office_view', 'name' => 'Office view', 'scope' => 'staff', 'abilities_configured_at' => $now]);
    DB::table('role_abilities')->insert([
        ['role_id' => $edited->id, 'ability' => 'fees.setup:add', 'created_at' => $now, 'updated_at' => $now],
        ['role_id' => $withoutAdd->id, 'ability' => 'fees.setup', 'created_at' => $now, 'updated_at' => $now],
    ]);

    $given = User::factory()->create(['role_id' => $withoutAdd->id]);
    $taken = User::factory()->create(['role_id' => $edited->id]);
    DB::table('user_abilities')->insert([
        ['user_id' => $given->id, 'ability' => 'fees.setup:add', 'granted' => true, 'created_at' => $now, 'updated_at' => $now],
        ['user_id' => $taken->id, 'ability' => 'fees.setup:add', 'granted' => false, 'created_at' => $now, 'updated_at' => $now],
    ]);

    $migration = require database_path('migrations/2026_12_22_100000_grant_transport_fees_tick.php');
    $migration->up();
    // A second run adds nothing twice.
    $migration->up();

    $roleTicks = fn (Role $role) => DB::table('role_abilities')->where('role_id', $role->id)->where('ability', 'fees.transport')->count();
    $userTick = fn (User $user) => DB::table('user_abilities')->where('user_id', $user->id)->where('ability', 'fees.transport')->first();

    expect($roleTicks($edited))->toBe(1)
        ->and($roleTicks($withoutAdd))->toBe(0)
        ->and((bool) $userTick($given)->granted)->toBeTrue()
        ->and((bool) $userTick($taken)->granted)->toBeFalse();

    expect(Abilities::allows($given->fresh(), 'fees.transport'))->toBeTrue()
        ->and(Abilities::allows($taken->fresh(), 'fees.transport'))->toBeFalse();
});
