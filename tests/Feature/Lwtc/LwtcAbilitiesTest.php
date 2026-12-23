<?php

use App\Models\Role;
use App\Models\School;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\DB;

/*
| Who works the LWTC list (owner, 2026-10-24): students.lwtc for the list,
| fees.lwtc.collect for taking the money. Roles on the shipped defaults read
| them from Abilities; roles the school already edited get them from the
| grant migration.
*/

beforeEach(function () {
    School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    app(SchoolContext::class)->forget();
    app(RoleAbilities::class)->forget();
});

it('knows both abilities and offers them on Permissions', function () {
    expect(Abilities::all())->toContain('students.lwtc')->toContain('fees.lwtc.collect');

    $offered = collect(Abilities::catalogue())->flatten(1)->pluck('ability')->all();
    expect($offered)->toContain('students.lwtc')->toContain('fees.lwtc.collect');
});

it('gives the list to the office and the money to whoever takes fees', function () {
    foreach (['admin', 'principal', 'accountant', 'clerk'] as $role) {
        expect(Abilities::defaults($role))->toContain('students.lwtc');
    }

    foreach (['admin', 'principal', 'accountant'] as $role) {
        expect(Abilities::defaults($role))->toContain('fees.lwtc.collect')->toContain('fees.collect');
    }

    expect(Abilities::defaults('clerk'))->not->toContain('fees.lwtc.collect');

    foreach (['teacher', 'class_teacher', 'parent', 'auditor'] as $role) {
        expect(Abilities::defaults($role))->not->toContain('students.lwtc')->not->toContain('fees.lwtc.collect');
    }
});

it('grants them to roles the school already edited, and to any role that takes fees', function () {
    $edited = fn (string $code) => tap(Role::query()->where('code', $code)->firstOrFail())->forceFill(['abilities_configured_at' => now()])->save();

    $edited('accountant');
    $edited('clerk');
    $edited('teacher');

    $cashier = Role::query()->forceCreate(['code' => 'cashier', 'name' => 'Cashier', 'scope' => 'staff', 'is_system' => false, 'abilities_configured_at' => now()]);
    DB::table('role_abilities')->insertOrIgnore(['role_id' => $cashier->id, 'ability' => 'fees.collect', 'created_at' => now(), 'updated_at' => now()]);

    $migration = require database_path('migrations/2026_10_24_100100_add_lwtc_status_and_abilities.php');
    $migration->up();
    $migration->up(); // twice: nothing is added twice

    $held = fn (string $code) => DB::table('role_abilities')
        ->join('roles', 'roles.id', '=', 'role_abilities.role_id')
        ->where('roles.code', $code)->whereIn('ability', ['students.lwtc', 'fees.lwtc.collect'])
        ->orderBy('ability')->pluck('ability')->all();

    expect($held('accountant'))->toBe(['fees.lwtc.collect', 'students.lwtc'])
        ->and($held('clerk'))->toBe(['students.lwtc'])
        ->and($held('cashier'))->toBe(['fees.lwtc.collect'])
        ->and($held('teacher'))->toBe([])
        ->and(DB::table('lookups')->where(['school_id' => 0, 'type' => 'student_status', 'code' => 'LWTC'])->count())->toBe(1);
});
