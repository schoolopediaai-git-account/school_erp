<?php

use App\Exceptions\DomainRefusal;
use App\Http\Middleware\EnsureAnyAbility;
use App\Livewire\Settings\Permissions;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\School;
use App\Models\User;
use App\Models\UserAbility;
use App\Services\LoginControlService;
use App\Services\PermissionService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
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

it('gives the permissions page to the principal and the super admin, and nobody else', function () {
    foreach ([$this->principal, $this->super] as $may) {
        expect(Gate::forUser($may)->allows('settings.permissions'))->toBeTrue();
    }

    // Since 2026-12-07 (owner) only the principal starts with System: not the admin.
    expect(Gate::forUser($this->admin)->allows('settings.permissions'))->toBeFalse()
        ->and(Gate::forUser($this->teacher)->allows('settings.permissions'))->toBeFalse();
});

it('offers System on Permissions, and shows the group to whoever is given a page of it', function () {
    $offered = collect(Abilities::catalogue(false))->flatten(1)->pluck('ability');
    expect($offered)->toContain('settings.rooms', 'settings.school', 'settings.permissions');

    // Nobody but the principal starts with it.
    $this->actingAs($this->admin)->get('/dashboard')->assertOk()
        ->assertDontSee('href="'.route('settings.rooms').'"', false);
    $this->actingAs($this->principal)->get('/dashboard')->assertOk()
        ->assertSee('href="'.route('settings.rooms').'"', false);

    // Ticked for the teacher: the page opens and the System group shows it.
    $this->permissions->set($this->teacherRole, 'settings.rooms', true, $this->super);
    expect(Abilities::allows($this->teacher, 'settings.rooms'))->toBeTrue();
    $this->actingAs($this->teacher)->get('/settings/rooms')->assertOk();
    $this->actingAs($this->teacher)->get('/dashboard')->assertOk()
        ->assertSee('href="'.route('settings.rooms').'"', false)
        ->assertDontSee('href="'.route('settings.school').'"', false);

    // And a person's own tick, the same.
    UserAbility::create(['user_id' => $this->admin->id, 'ability' => 'settings.school', 'granted' => true]);
    app(RoleAbilities::class)->forget();
    $this->actingAs($this->admin)->get('/settings/school')->assertOk();
});

it('shows and hands out System only for super admin and the principal', function () {
    // The admin is given the Permissions page, with Edit.
    UserAbility::create(['user_id' => $this->admin->id, 'ability' => 'settings.permissions', 'granted' => true]);
    UserAbility::create(['user_id' => $this->admin->id, 'ability' => 'settings.permissions:edit', 'granted' => true]);
    app(RoleAbilities::class)->forget();

    $this->actingAs($this->admin)->get('/settings/permissions?role='.$this->teacherRole->id)->assertOk()
        ->assertDontSee('School details')
        ->assertSee('Students');

    Livewire::actingAs($this->admin)->test(Permissions::class)
        ->set('roleId', $this->teacherRole->id)
        ->call('toggle', 'settings.rooms')
        ->assertDispatched('toast', variant: 'error');
    expect(Abilities::allows($this->teacher, 'settings.rooms'))->toBeFalse();

    // Nor on a person's own Login access.
    expect(fn () => app(LoginControlService::class)->setAbility($this->teacher, 'settings.rooms', true, $this->admin))
        ->toThrow(DomainRefusal::class, 'Only somebody allowed to give System permissions');

    // The principal sees it and gives it.
    $this->actingAs($this->principal)->get('/settings/permissions?role='.$this->teacherRole->id)->assertOk()
        ->assertSee('School details');
    Livewire::actingAs($this->principal)->test(Permissions::class)
        ->set('roleId', $this->teacherRole->id)
        ->call('toggle', 'settings.rooms')
        ->assertDispatched('toast', variant: 'success');
    expect(Abilities::allows($this->teacher, 'settings.rooms'))->toBeTrue();
});

it('keeps eight System pages super admin’s alone, whatever is ticked', function () {
    foreach (Abilities::SUPER_ADMIN_ONLY as $ability) {
        UserAbility::create(['user_id' => $this->principal->id, 'ability' => $ability, 'granted' => true]);
    }
    app(RoleAbilities::class)->forget();

    foreach (Abilities::SUPER_ADMIN_ONLY as $ability) {
        expect(Abilities::allows($this->principal, $ability))->toBeFalse()
            ->and(Abilities::allows($this->super, $ability))->toBeTrue();
    }

    expect(collect(Abilities::catalogue(false))->flatten(1)->pluck('ability')->intersect(Abilities::SUPER_ADMIN_ONLY))->toBeEmpty();

    $this->actingAs($this->principal)->get(route('settings.licence'))->assertForbidden();
    $this->actingAs($this->principal)->get(route('settings.activity'))->assertForbidden();
    $this->actingAs($this->super)->get(route('settings.licence'))->assertOk();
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
        // A page that opens with any one of several abilities (Manage
        // E-library: elibrary.manage or elibrary.general) carries
        // EnsureAnyAbility with the entry's ability among them instead.
        $middleware = $routes->getByName($item['route'])->gatherMiddleware();
        $anyOf = collect($middleware)
            ->filter(fn ($m) => is_string($m) && str_starts_with($m, EnsureAnyAbility::class.':'))
            ->flatMap(fn (string $m) => explode(',', substr($m, strlen(EnsureAnyAbility::class) + 1)))
            ->all();

        expect(in_array('can:'.$item['ability'], $middleware, true) || in_array($item['ability'], $anyOf, true))
            ->toBeTrue("Route {$item['route']} is not guarded by {$item['ability']}");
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
    expect(fn () => $this->permissions->set($this->principalRole, 'settings.permissions', false, $this->principal))
        ->toThrow(RuntimeException::class, 'own role');

    expect(Abilities::allows($this->principal, 'settings.permissions'))->toBeTrue();

    // Somebody else may.
    $this->permissions->set($this->principalRole, 'settings.permissions', false, $this->super);

    expect(Abilities::allows($this->principal, 'settings.permissions'))->toBeFalse();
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

it('gives a page to a role’s phones already signed in, without a new sign-in', function () {
    $minted = $this->teacher->createToken('phone', ['attendance.mark']);
    $token = $minted->accessToken;
    $nobody = User::factory()->create(['role_id' => Role::where('code', 'clerk')->value('id')]);
    $other = $nobody->createToken('phone', ['students.view'])->accessToken;

    $this->permissions->set($this->teacherRole, 'staff.view', true, $this->admin);

    // The teacher's token now holds the whole role as it is - the new page too.
    expect($token->fresh()->abilities)->toContain('staff.view')
        ->and($token->fresh()->abilities)->toEqualCanonicalizing(Abilities::for($this->teacher->fresh()))
        // Somebody of another role is not touched.
        ->and($other->fresh()->abilities)->toBe(['students.view']);

    // And the phone's next call is let in, with no new sign-in.
    $this->withToken($minted->plainTextToken)->getJson('/api/v1/staff')->assertOk();
});

it('refuses an ability the application has never heard of', function () {
    expect(fn () => $this->permissions->set($this->teacherRole, 'launch.missiles', true, $this->admin))
        ->toThrow(RuntimeException::class, 'launch.missiles');
});

// -------------------------------------------------------------- the screen

it('opens the permissions page for the principal and the super admin only', function () {
    foreach ([$this->principal, $this->super] as $may) {
        $this->actingAs($may)->get('/settings/permissions')->assertOk();
    }

    $this->actingAs($this->admin)->get('/settings/permissions')->assertForbidden();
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
        ->call('setGroup', __('Reports'), true);

    expect(Abilities::allows($this->teacher, 'reports.fees.dues'))->toBeTrue()
        ->and(Abilities::allows($this->teacher, 'reports.fees.deleted'))->toBeTrue();
});

it('says why a click was refused, and changes nothing', function () {
    Livewire::actingAs($this->principal)->test(Permissions::class)
        ->set('roleId', $this->principalRole->id)
        ->call('toggle', 'settings.permissions')
        ->assertDispatched('toast', variant: 'error');

    expect(Abilities::allows($this->principal, 'settings.permissions'))->toBeTrue();
});

it('shows super admin as fixed, with no box to untick', function () {
    Livewire::actingAs($this->principal)->test(Permissions::class)
        ->set('roleId', $this->superRole->id)
        ->assertSee('Super admin always has every page and every action')
        ->assertViewHas('editable', false);
});

// ------------------------------------------- a parent's app screens (2026-11-07)

it('offers a parent’s app screens as their own box, one tick each', function () {
    $box = collect(Abilities::catalogue()['Parents’ mobile app'] ?? [])->pluck('ability')->all();

    expect($box)->toEqualCanonicalizing(Abilities::PARENT_APP);
});

it('never gives a parent’s app screen to a staff role, but lets one be taken away with everything else', function () {
    $role = Role::where('code', 'vice_principal')->firstOrFail();
    $permissions = app(PermissionService::class);

    expect(fn () => $permissions->setMany($role, ['fees.child'], true))
        ->toThrow(DomainRefusal::class, 'That is for the parents’ role only.');

    // "Everything off" names the parent screens too: allowed, nothing given.
    $permissions->setMany($role, array_values(array_diff(Abilities::all(), ['fees.setup'])), false);
    app(RoleAbilities::class)->forget();

    expect(RoleAbility::where('role_id', $role->id)->whereIn('ability', Abilities::PARENT_APP)->exists())->toBeFalse();
});

it('gives an edited parent role the new screens and the phones already signed in, once', function () {
    $parentRole = Role::firstOrCreate(['code' => 'parent'], ['name' => 'Parent', 'scope' => 'parent']);
    // The school had edited the parent role before these existed.
    $parentRole->forceFill(['abilities_configured_at' => now()])->save();
    foreach (['students.view', 'homework.view'] as $ability) {
        RoleAbility::create(['role_id' => $parentRole->id, 'ability' => $ability]);
    }
    $parent = User::factory()->create(['role_id' => $parentRole->id]);
    $phone = $parent->createToken('phone', ['students.view', 'homework.view'])->accessToken;
    $teacherPhone = $this->teacher->createToken('phone', ['students.view'])->accessToken;

    $migration = require database_path('migrations/2026_11_07_100000_grant_parent_app_screens.php');
    $migration->up();
    $migration->up();
    // Appointments (appointments-plan.md §8) joined the parent app after it.
    $appointments = require database_path('migrations/2026_11_10_200400_grant_appointment_abilities.php');
    $appointments->up();
    $appointments->up();
    // Admit cards (owner, 2026-11-12) joined the parent app after that.
    $admitCards = require database_path('migrations/2026_11_12_210100_grant_admit_card_release.php');
    $admitCards->up();
    $admitCards->up();
    // Smart class's E-library, Games and Quiz tiles (smart-class-elibrary-plan.md 8) after those.
    $smartClass = require database_path('migrations/2026_11_14_510000_grant_elibrary_abilities.php');
    $smartClass->up();
    $smartClass->up();
    // Fee receipts, their own tick under Fees (owner, 2026-12-21).
    $feeReceipts = require database_path('migrations/2026_12_21_110000_grant_parent_fee_receipts.php');
    $feeReceipts->up();
    $feeReceipts->up();

    expect(RoleAbility::where('role_id', $parentRole->id)->pluck('ability')->all())->toContain(...Abilities::PARENT_APP)
        ->and(RoleAbility::where('role_id', $parentRole->id)->where('ability', 'fees.child')->count())->toBe(1)
        ->and($phone->fresh()->abilities)->toContain(...Abilities::PARENT_APP)
        // ... and the "My next appointment" card that came with Appointments.
        ->and(count($phone->fresh()->abilities))->toBe(2 + count(Abilities::PARENT_APP) + 1)
        // Staff phones get none of the parent screens (Smart class gives
        // them their own reading ticks, not the children's ones).
        ->and(array_intersect($teacherPhone->fresh()->abilities, Abilities::PARENT_APP))->toBe([])
        ->and($teacherPhone->fresh()->abilities)->toContain('students.view', 'elibrary.view');
});

it('leaves an edited parent role alone when the school had taken its children’s screens away', function () {
    $parentRole = Role::firstOrCreate(['code' => 'parent'], ['name' => 'Parent', 'scope' => 'parent']);
    $parentRole->forceFill(['abilities_configured_at' => now()])->save();
    RoleAbility::create(['role_id' => $parentRole->id, 'ability' => 'homework.view']);
    $parent = User::factory()->create(['role_id' => $parentRole->id]);
    $phone = $parent->createToken('phone', ['homework.view'])->accessToken;

    (require database_path('migrations/2026_11_07_100000_grant_parent_app_screens.php'))->up();

    expect(RoleAbility::where('role_id', $parentRole->id)->pluck('ability')->all())->toBe(['homework.view'])
        ->and($phone->fresh()->abilities)->toBe(['homework.view']);
});

it('shows the parents’ own box on the parent role only', function () {
    $parentRole = Role::firstOrCreate(['code' => 'parent'], ['name' => 'Parent', 'scope' => 'parent']);

    expect(Abilities::catalogue(false))->not->toHaveKey('Parents’ mobile app')
        ->and(Abilities::catalogue(true))->toHaveKey('Parents’ mobile app');

    Livewire::actingAs($this->admin)->test(Permissions::class)
        ->set('roleId', $this->teacherRole->id)
        ->assertDontSee('Parents’ mobile app')
        // ("Fees of my children" is also named in a Dashboard card's hint.)
        ->assertDontSee('Attendance of my children')
        // The Mobile app tab lists a teacher's app, never a parent's screens.
        ->call('showHalf', 'app')
        ->assertSee('Teachers’ and staff app')
        ->assertDontSee('Admit card')
        // A parent role: the parents' app, laid out as the app is.
        ->set('roleId', $parentRole->id)
        ->assertSee('Parents’ app')
        ->assertSee('Home tiles')
        ->assertSee('Admit card')
        // ...and only there: the School ERP tab leaves the app's screens out.
        ->call('showHalf', 'web')
        ->assertDontSee('Admit cards of my children');
});

it('lists the same ticks on the School ERP and the Mobile app tabs', function () {
    Livewire::actingAs($this->admin)->test(Permissions::class)
        ->set('roleId', $this->teacherRole->id)
        ->call('showHalf', 'app')
        ->assertSee('Bottom bar (Attendance, Timetable, Notices)')
        ->assertSee('The same tick as “Timetable” on the School ERP tab.');
});

it('will not give a staff role a parent’s app screen, even asked directly', function () {
    expect(fn () => $this->permissions->set($this->teacherRole, 'fees.child', true, $this->admin))
        ->toThrow(DomainRefusal::class);

    expect(Abilities::allows($this->teacher->fresh(), 'fees.child'))->toBeFalse();
});
