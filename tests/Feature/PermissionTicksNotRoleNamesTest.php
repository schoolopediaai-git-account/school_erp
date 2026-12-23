<?php

use App\Models\Role;
use App\Models\Staff;
use App\Models\User;
use App\Models\UserAbility;
use App\Services\FeeReliefApprovalService;
use App\Services\LeaveService;
use App\Services\TaskService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Navigation\MenuOrder;
use Tests\Concerns\SetsUpAccounts;

/*
| Permissions follow the ticks, not the role's name (owner, 2026-12-11):
| whatever is ticked for a role or a person on Settings -> Permissions or
| Login access works for that login, whichever role it is.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->setUpAccounts();

    $this->login = fn (string $code) => User::factory()->create([
        'role_id' => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => 'staff'])->id,
    ]);

    $this->tick = function (User $user, string $ability, bool $granted = true): void {
        UserAbility::create(['user_id' => $user->id, 'ability' => $ability, 'granted' => $granted]);
        app(RoleAbilities::class)->forget();
    };
});

it('lets a coordinator or an accountant decide waive offs once ticked', function () {
    $coordinator = ($this->login)('coordinator');
    $accountant = ($this->login)('accountant');

    expect(FeeReliefApprovalService::isApprover($coordinator))->toBeFalse()
        ->and(FeeReliefApprovalService::isApprover($accountant))->toBeFalse();

    ($this->tick)($coordinator, FeeReliefApprovalService::ABILITY);
    ($this->tick)($accountant, FeeReliefApprovalService::ABILITY);

    $approvers = app(FeeReliefApprovalService::class)->approvers()->pluck('id');

    expect(FeeReliefApprovalService::isApprover($coordinator))->toBeTrue()
        ->and(FeeReliefApprovalService::isApprover($accountant))->toBeTrue()
        ->and($approvers)->toContain($coordinator->id)->toContain($accountant->id);

    $this->actingAs($coordinator)->get(route('fees.relief-requests'))->assertOk();
});

it('tells whoever holds the leave tick about a new leave, not four roles by name', function () {
    $teacher = ($this->login)('teacher');
    $admin = ($this->login)('admin');

    expect(app(LeaveService::class)->approvers()->pluck('id'))->not->toContain($teacher->id);

    ($this->tick)($teacher, LeaveService::APPROVE);
    ($this->tick)($admin, LeaveService::APPROVE, false);

    $approvers = app(LeaveService::class)->approvers()->pluck('id');

    expect($approvers)->toContain($teacher->id)
        ->and($approvers)->not->toContain($admin->id);
});

it('gives every accounts company to whoever holds the tick', function () {
    $admin = ($this->login)('admin');
    $accountant = ($this->login)('accountant');

    expect(Abilities::seesEveryCompany($admin))->toBeTrue()
        ->and(Abilities::seesEveryCompany($accountant))->toBeFalse();

    ($this->tick)($accountant, Abilities::ALL_COMPANIES);
    ($this->tick)($admin, Abilities::ALL_COMPANIES, false);

    expect(Abilities::seesEveryCompany($accountant))->toBeTrue()
        ->and(Abilities::seesEveryCompany($admin))->toBeFalse();
});

it('lets To-do tasks go to whoever holds the tick, admin and principal included', function () {
    $assigner = ($this->login)('admin');
    $teacher = ($this->login)('teacher');
    $principal = ($this->login)('principal');
    $tasks = app(TaskService::class);
    $staffOf = fn (User $user) => Staff::factory()->create(['user_id' => $user->id, 'role_id' => $user->role_id, 'status' => 'ACTIVE']);

    $teacherStaff = $staffOf($teacher);
    $principalStaff = $staffOf($principal);

    expect($tasks->mayReceive($teacherStaff->fresh()))->toBeTrue()
        ->and($tasks->mayReceive($principalStaff->fresh()))->toBeFalse();

    ($this->tick)($principal, TaskService::RECEIVE);
    ($this->tick)($teacher, TaskService::RECEIVE, false);

    $ids = $tasks->assignees($assigner)->pluck('id');

    expect($ids)->toContain($principalStaff->id)
        ->and($ids)->not->toContain($teacherStaff->id);
});

it('lets whoever holds the System tick hand out System pages and Menu order', function () {
    $principal = ($this->login)('principal');
    $admin = ($this->login)('admin');

    expect(Abilities::managesSystem($principal))->toBeTrue()
        ->and(Abilities::managesSystem($admin))->toBeFalse()
        ->and(Abilities::isSystemTick(Abilities::SYSTEM_GRANT))->toBeTrue()
        ->and(Abilities::isSystemTick(MenuOrder::ABILITY))->toBeTrue();

    ($this->tick)($admin, Abilities::SYSTEM_GRANT);

    expect(Abilities::managesSystem($admin))->toBeTrue();
});
