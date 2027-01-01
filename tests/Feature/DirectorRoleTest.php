<?php

use App\Models\Role;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Access\AppCatalogue;
use App\Support\Access\RoleAbilities;
use Tests\Concerns\SetsUpAccounts;

/*
| The Director role and the fees.relief.approve tick (owner, 2026-12-11,
| docs/design/director-app-contract.md 1 and 4).
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->setUpAccounts();
});

/** Exactly the contract's list, §1. */
function directorTicks(): array
{
    return [
        ...Abilities::ALWAYS,
        'notices.view', 'chat.use', 'chat.send_files', 'library.own',
        'fees.dues', 'reports.fees.dues', 'reports.fees.defaulters', 'accounts.dashboard',
        'reports.attendance.staff', 'students.incomplete', 'fees.relief.approve',
        'dashboard.welcome', 'dashboard.quick-services', 'dashboard.notices',
        // Every staff role but admin and principal can be given tasks (2026-12-11).
        'todo.receive',
    ];
}

it('ships the director as a staff role with exactly the contract’s ticks', function () {
    $role = Role::query()->where('code', 'director')->sole();

    // On the shipped defaults, like every shipped role: nothing copied
    // into role_abilities until the school changes something.
    expect($role->name)->toBe('Director')
        ->and($role->scope)->toBe('staff')
        ->and($role->abilities_configured_at)->toBeNull()
        ->and($role->abilities()->count())->toBe(0);

    $expected = directorTicks();
    sort($expected);

    $defaults = Abilities::defaults('director');
    sort($defaults);
    $live = app(RoleAbilities::class)->forRole($role);
    sort($live);

    expect($defaults)->toBe($expected)
        ->and($live)->toBe($expected);
});

it('gives fees.relief.approve to the principal by default and to no other shipped role', function () {
    expect(Abilities::defaults('principal'))->toContain('fees.relief.approve');

    foreach (['admin', 'vice_principal', 'accountant', 'clerk', 'teacher', 'class_teacher', 'auditor', 'parent'] as $code) {
        expect(Abilities::defaults($code))->not->toContain('fees.relief.approve');
    }
});

it('offers the tick on the School ERP tab, in Student fees', function () {
    $web = AppCatalogue::web(Abilities::catalogue(false));
    $row = collect($web['Student fees'] ?? [])->firstWhere('ability', 'fees.relief.approve');

    expect($row)->not->toBeNull()
        ->and($row['label'])->toBe('Approve waive off and concession')
        ->and($row['locked'])->toBeFalse();
});

it('lists the Reports and approvals group on the Mobile app tab, after the Home tiles', function () {
    $app = AppCatalogue::app(Abilities::catalogue(false), false);
    $headings = array_keys($app);

    $at = array_search('Reports and approvals', $headings, true);
    expect($at)->toBe(array_search('Home tiles and the More list', $headings, true) + 1);

    expect(array_column($app['Reports and approvals'], 'ability'))->toBe([
        'fees.dues', 'reports.fees.dues', 'reports.fees.defaulters', 'accounts.dashboard',
        'reports.attendance.staff', 'students.incomplete', 'fees.relief.approve',
    ]);
    expect(collect($app['Reports and approvals'])->every(fn (array $row) => $row['ready'] === true))->toBeTrue();

    $chat = collect($app['Chat (on the More list)'])->firstWhere('ability', 'chat.use');
    expect($chat['hint'])->toContain('Also a Chat tile on Home.');
});

it('opens Waive off approvals for the director without Collect fees, and not for a login with neither', function () {
    $director = User::factory()->create(['role_id' => Role::query()->where('code', 'director')->value('id')]);

    expect(Abilities::allows($director, 'fees.collect'))->toBeFalse();

    $this->actingAs($director)->get('/fees/approvals')->assertOk()->assertSee('Waive off approvals');
    $this->actingAs($director)->get('/fees/collect')->assertForbidden();

    $teacher = $this->userWithRole('teacher');
    $this->actingAs($teacher)->get('/fees/approvals')->assertForbidden();

    // The accountant keeps the page through Collect fees.
    $this->actingAs($this->userWithRole('accountant'))->get('/fees/approvals')->assertOk();
});
