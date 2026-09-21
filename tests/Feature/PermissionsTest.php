<?php

use App\Livewire\Settings\Permissions;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\School;
use App\Models\User;
use App\Services\PermissionService;
use App\Support\Access\Abilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Navigation\Menu;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

/*
| Settings → Permissions (M01-09): which pages each role may open, decided by
| the school - and the three places that must obey the decision at once: the
| page's route, its sidebar entry, and a phone's token.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->permissions = app(PermissionService::class);

    $role = fn (string $code, string $name) => Role::firstOrCreate(
        ['code' => $code],
        ['name' => $name, 'scope' => $code === 'super_admin' ? 'system' : 'staff'],
    );

    $this->teacherRole = $role('teacher', 'Teacher');
    $this->adminRole = $role('admin', 'Administrator');
    $this->principalRole = $role('principal', 'Principal');
    $this->superRole = $role('super_admin', 'Super admin');

    $this->teacher = User::factory()->create(['role_id' => $this->teacherRole->id]);
    $this->admin = User::factory()->create(['role_id' => $this->adminRole->id]);
    $this->principal = User::factory()->create(['role_id' => $this->principalRole->id]);
    $this->super = User::factory()->create(['role_id' => $this->superRole->id]);
});

// ------------------------------------------------------------ the defaults

it('lets a role nobody has touched follow the shipped defaults', function () {
    expect($this->permissions->followsDefaults($this->teacherRole))->toBeTrue()
        ->and(Abilities::allows($this->teacher, 'attendance.mark'))->toBeTrue()
        ->and(Abilities::allows($this->teacher, 'settings.permissions'))->toBeFalse()
        // Nothing is copied into the table until somebody changes something.
        ->and(RoleAbility::count())->toBe(0);
});

it('gives the permissions page to the admin, the principal and the super admin, and nobody else', function () {
    foreach ([$this->admin, $this->principal, $this->super] as $may) {
        expect(Gate::forUser($may)->allows('settings.permissions'))->toBeTrue();
    }

    expect(Gate::forUser($this->teacher)->allows('settings.permissions'))->toBeFalse();
});

it('offers exactly the sidebar’s pages, and guards each page’s route with the same name', function () {
    $routes = Route::getRoutes();
    $routes->refreshNameLookups();

    foreach (collect(Menu::sections())->flatten(1)->where('ready', true) as $item) {
        expect(Abilities::all())->toContain($item['ability']);

        if (in_array($item['ability'], Abilities::ALWAYS, true)) {
            continue;
        }

        // A permission that hid the menu entry but left the address open
        // would be decoration. Every page's route carries its own ability.
        expect($routes->getByName($item['route'])->gatherMiddleware())
            ->toContain('can:'.$item['ability']);
    }
});

// ------------------------------------------------------------- changing it

it('never lets super admin be changed, so the school cannot be locked out', function () {
    expect(fn () => $this->permissions->set($this->superRole, 'students.view', false, $this->admin))
        ->toThrow(RuntimeException::class, 'Super admin');

    expect(Abilities::for($this->super))->toEqualCanonicalizing(Abilities::all());
});

it('keeps everything a role had by default when one more page is ticked', function () {
    $this->permissions->set($this->teacherRole, 'staff.view', true, $this->admin);

    expect(Abilities::allows($this->teacher, 'staff.view'))->toBeTrue()
        // The first edit writes the role's whole set, or ticking one box
        // would silently drop everything it had by default.
        ->and(Abilities::allows($this->teacher, 'attendance.mark'))->toBeTrue()
        ->and($this->permissions->followsDefaults($this->teacherRole->fresh()))->toBeFalse();
});

it('takes a page away at once: the route refuses it and the sidebar stops offering it', function () {
    $link = 'href="'.route('attendance.index').'"';

    $this->actingAs($this->teacher)->get('/attendance')->assertOk();
    $this->actingAs($this->teacher)->get('/dashboard')->assertSee($link, false);

    $this->permissions->set($this->teacherRole, 'attendance.mark', false, $this->admin);

    $this->actingAs($this->teacher)->get('/attendance')->assertForbidden();
    $this->actingAs($this->teacher)->get('/dashboard')->assertOk()->assertDontSee($link, false);
});

it('respects a role that has been left with nothing at all', function () {
    $this->permissions->setMany($this->teacherRole, Abilities::defaults('teacher'), false, $this->admin);

    // Empty is an answer, not "never touched" - the defaults do not come back.
    expect($this->permissions->followsDefaults($this->teacherRole->fresh()))->toBeFalse()
        ->and(Abilities::for($this->teacher))->toBe(Abilities::ALWAYS);
});

it('keeps the dashboard on whatever is unticked, because every sign-in lands there', function () {
    expect($this->permissions->set($this->teacherRole, 'dashboard.view', false, $this->admin))->toBe(0);

    $this->actingAs($this->teacher)->get('/dashboard')->assertOk();
});

it('will not let anybody take Permissions away from their own role', function () {
    expect(fn () => $this->permissions->set($this->adminRole, 'settings.permissions', false, $this->admin))
        ->toThrow(RuntimeException::class, 'own role');

    expect(Abilities::allows($this->admin, 'settings.permissions'))->toBeTrue();

    // Somebody else may.
    $this->permissions->set($this->adminRole, 'settings.permissions', false, $this->principal);

    expect(Abilities::allows($this->admin, 'settings.permissions'))->toBeFalse();
});

it('puts a role back to the defaults', function () {
    $this->permissions->set($this->teacherRole, 'staff.view', true, $this->admin);
    $this->permissions->reset($this->teacherRole, $this->admin);

    expect($this->permissions->followsDefaults($this->teacherRole->fresh()))->toBeTrue()
        ->and(Abilities::allows($this->teacher, 'staff.view'))->toBeFalse()
        ->and(RoleAbility::count())->toBe(0);
});

it('signs out a role’s phones when it loses something, and not when it gains', function () {
    $this->teacher->createToken('phone', ['attendance.mark']);

    $this->permissions->set($this->teacherRole, 'staff.view', true, $this->admin);
    expect($this->teacher->tokens()->count())->toBe(1);

    // A token carries the abilities it was minted with; losing one must not
    // leave it working on a phone until somebody happens to sign out.
    $this->permissions->set($this->teacherRole, 'attendance.mark', false, $this->admin);
    expect($this->teacher->tokens()->count())->toBe(0);
});

it('refuses an ability the application has never heard of', function () {
    expect(fn () => $this->permissions->set($this->teacherRole, 'launch.missiles', true, $this->admin))
        ->toThrow(RuntimeException::class, 'launch.missiles');
});

// -------------------------------------------------------------- the screen

it('opens the permissions page for the admin, the principal and the super admin only', function () {
    foreach ([$this->principal, $this->admin, $this->super] as $may) {
        $this->actingAs($may)->get('/settings/permissions')->assertOk();
    }

    $this->actingAs($this->teacher)->get('/settings/permissions')->assertForbidden();
});

it('ticks a page from the screen', function () {
    Livewire::actingAs($this->principal)->test(Permissions::class)
        ->set('roleId', $this->teacherRole->id)
        ->call('toggle', 'staff.view')
        ->assertDispatched('toast', variant: 'success');

    expect(Abilities::allows($this->teacher, 'staff.view'))->toBeTrue();
});

it('ticks a whole menu group at once', function () {
    Livewire::actingAs($this->principal)->test(Permissions::class)
        ->set('roleId', $this->teacherRole->id)
        ->call('setGroup', __('System'), true);

    expect(Abilities::allows($this->teacher, 'settings.rooms'))->toBeTrue()
        ->and(Abilities::allows($this->teacher, 'settings.lists'))->toBeTrue();
});

it('says why a click was refused, and changes nothing', function () {
    Livewire::actingAs($this->admin)->test(Permissions::class)
        ->set('roleId', $this->adminRole->id)
        ->call('toggle', 'settings.permissions')
        ->assertDispatched('toast', variant: 'error');

    expect(Abilities::allows($this->admin, 'settings.permissions'))->toBeTrue();
});

it('shows super admin as fixed, with no box to untick', function () {
    Livewire::actingAs($this->principal)->test(Permissions::class)
        ->set('roleId', $this->superRole->id)
        ->assertSee('Super admin always has every page and every action')
        ->assertViewHas('editable', false);
});
