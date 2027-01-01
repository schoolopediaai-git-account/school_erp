<?php

use App\Models\Role;
use App\Models\User;
use App\Support\Access\Abilities;
use Illuminate\Support\Facades\DB;

/*
| Opening a submitted marks list again (exam.marks.reopen) is the principal's
| and the super admin's only (owner, 2026-12-30).
*/

it('starts with the principal and with no other role', function () {
    $roles = ['admin', 'principal', 'director', 'vice_principal', 'coordinator', 'head_of_department', 'class_teacher', 'teacher', 'librarian', 'accountant', 'clerk', 'receptionist'];
    $with = array_values(array_filter($roles, fn (string $code) => in_array('exam.marks.reopen', Abilities::defaults($code), true)));

    expect($with)->toBe(['principal']);
});

it('is taken off every edited role and person but the principal', function () {
    $role = fn (string $code) => Role::query()->firstOrCreate(['code' => $code], ['name' => $code]);
    $tick = fn (Role $r) => DB::table('role_abilities')->insertOrIgnore(['role_id' => $r->id, 'ability' => 'exam.marks.reopen', 'created_at' => now(), 'updated_at' => now()]);
    $has = fn (Role $r) => DB::table('role_abilities')->where('role_id', $r->id)->where('ability', 'exam.marks.reopen')->exists();

    [$principal, $vice, $admin] = [$role('principal'), $role('vice_principal'), $role('admin')];
    DB::table('roles')->whereIn('id', [$principal->id, $vice->id, $admin->id])->update(['abilities_configured_at' => now()]);
    $tick($vice);
    $tick($admin);

    $person = fn (Role $r) => tap(User::factory()->create(['role_id' => $r->id]), fn (User $u) => DB::table('user_abilities')->insert(['user_id' => $u->id, 'ability' => 'exam.marks.reopen', 'granted' => true, 'created_at' => now(), 'updated_at' => now()]));
    [$head, $teacher] = [$person($principal), $person($vice)];

    $migration = require database_path('migrations/2026_12_30_100000_reopen_marks_for_principal_only.php');
    $migration->up();
    $migration->up();

    expect($has($principal))->toBeTrue()
        ->and($has($vice))->toBeFalse()
        ->and($has($admin))->toBeFalse()
        ->and(DB::table('user_abilities')->where('ability', 'exam.marks.reopen')->pluck('user_id')->all())->toBe([$head->id]);
});
