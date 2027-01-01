<?php

use App\Livewire\Settings\Licence;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\License\LicenseModules;
use Illuminate\Support\Facades\DB;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;

/*
| Gallery and the licence (gallery-plan.md 1, 7 Q5): module `gallery` owns
| gallery.*; it is a paid add-on like Smart class - on only when the licence
| names it, so a licence (file or online answer) that does not know it leaves
| it off. Admin and principal start with both abilities, every other staff
| role and the parent and student roles with gallery.view.
*/

afterEach(fn () => License::fake());

function galleryLicence(array $modules, ?array $catalogue = LicenseModules::CODES): void
{
    License::fake(new LicenseState(reason: null, modules: $modules, catalogue: $catalogue));
    app(License::class)->forget();
    app(RoleAbilities::class)->forget();
}

beforeEach(function () {
    $role = fn (string $code, string $scope = 'staff') => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope]);
    $this->admin = User::factory()->create(['role_id' => $role('admin')->id]);
    $this->principal = User::factory()->create(['role_id' => $role('principal')->id]);
    $this->teacher = User::factory()->create(['role_id' => $role('teacher')->id]);
    $this->parent = User::factory()->create(['role_id' => $role('parent', 'parent')->id]);
    $this->student = User::factory()->create(['role_id' => $role('student', 'student')->id]);
    app(RoleAbilities::class)->forget();
});

it('owns gallery.* in the module map and the package lists', function () {
    expect(LicenseState::MODULES)->toContain('gallery')
        ->and(LicenseState::OPT_IN_MODULES)->toContain('gallery')
        ->and(LicenseState::MODULE_PARENTS)->not->toHaveKey('gallery')
        ->and(LicenseModules::MAP['gallery'])->toBe(['gallery.*'])
        ->and(Licence::moduleLabel('gallery'))->toBe('Gallery')
        ->and(LicenseModules::isOff('gallery.view', ['gallery']))->toBeTrue()
        ->and(LicenseModules::isOff('gallery.manage', ['gallery']))->toBeTrue()
        ->and(LicenseModules::isOff('notices.view', ['gallery']))->toBeFalse()
        ->and(Abilities::all())->toContain('gallery.view', 'gallery.manage');
});

it('gives admin and principal both, every other app user gallery.view only', function () {
    foreach ([$this->admin, $this->principal] as $user) {
        expect(Abilities::for($user))->toContain('gallery.view', 'gallery.manage');
    }

    foreach ([$this->teacher, $this->parent, $this->student] as $user) {
        expect(Abilities::for($user))->toContain('gallery.view')->not->toContain('gallery.manage');
    }
});

it('takes every gallery ability away when the module is off, and nothing else', function () {
    galleryLicence(array_values(array_diff(LicenseModules::CODES, ['gallery'])));

    foreach ([$this->admin, $this->teacher, $this->parent, $this->student] as $user) {
        expect(collect(Abilities::for($user))->filter(fn (string $a) => str_starts_with($a, 'gallery.'))->all())->toBe([]);
    }

    expect(Abilities::for($this->admin))->toContain('notices.manage')
        // What the school gave stays on the phone token; the licence takes it off on each request.
        ->and(Abilities::granted($this->admin))->toContain('gallery.view', 'gallery.manage')
        ->and($this->admin->can('gallery.view'))->toBeFalse()
        // The permission screens stop offering it too.
        ->and(collect(Abilities::catalogue())->flatten(1)->pluck('ability')->all())->not->toContain('gallery.view');

    galleryLicence(LicenseModules::CODES);

    expect(Abilities::for($this->admin))->toContain('gallery.view', 'gallery.manage');
});

it('is off when the licence does not name it - an older file or answer never switches it on', function () {
    // Issued before Gallery was on sale: neither the list nor the catalogue knows it.
    $older = array_values(array_diff(LicenseModules::CODES, ['gallery']));
    galleryLicence($older, $older);

    expect(app(License::class)->current()->hasModule('gallery'))->toBeFalse()
        ->and(app(License::class)->current()->disabledModules())->toBe(['gallery'])
        ->and(Abilities::for($this->parent))->not->toContain('gallery.view');

    // Older still: a file with no catalogue at all (FIRST_MODULES) - library and the others stay on, gallery does not.
    galleryLicence(LicenseState::FIRST_MODULES, null);

    expect(app(License::class)->current()->hasModule('library'))->toBeTrue()
        ->and(app(License::class)->current()->hasModule('gallery'))->toBeFalse();

    galleryLicence(['students', 'gallery']);
    expect(app(License::class)->current()->hasModule('gallery'))->toBeTrue();
});

it('lists both ticks together under Front desk on the permission screens, as in the menu', function () {
    $staff = Abilities::catalogue(false);
    $parents = Abilities::catalogue(true);

    $desk = collect($staff['Front desk'])->pluck('ability')->values();
    $at = $desk->search('gallery.view');

    expect($at)->not->toBeFalse()
        ->and($desk[$at + 1])->toBe('gallery.manage')
        ->and(collect($staff['Front desk'])->firstWhere('ability', 'gallery.manage')['inside'])->toBe('Gallery')
        ->and(collect($parents['Front desk'])->pluck('ability'))->toContain('gallery.view')
        ->and($staff)->not->toHaveKey('Gallery')
        ->and($parents)->not->toHaveKey('Gallery');
});

it('grants the abilities to roles the school already edited, and to signed-in phones, once', function () {
    $migration = require database_path('migrations/2026_11_26_610000_grant_gallery_abilities.php');

    $edited = fn (User $user) => tap(Role::query()->find($user->role_id))->update(['abilities_configured_at' => now()]);
    $edited($this->principal);
    $edited($this->parent);
    $own = Role::query()->create(['code' => 'own_role', 'name' => 'Own role', 'scope' => 'staff']);
    $ownUser = User::factory()->create(['role_id' => $own->id]);

    $token = $this->teacher->createToken('phone', ['notices.view'])->accessToken;
    $ownToken = $ownUser->createToken('phone', ['notices.view'])->accessToken;

    $migration->up();
    $migration->up();

    $stored = fn (User $user) => RoleAbility::query()->where('role_id', $user->role_id)->where('ability', 'like', 'gallery.%')->pluck('ability')->sort()->values()->all();

    expect($stored($this->principal))->toBe(['gallery.manage', 'gallery.view'])
        ->and($stored($this->parent))->toBe(['gallery.view'])
        // A role still on the defaults reads them from the code, nothing stored.
        ->and($stored($this->teacher))->toBe([])
        ->and(DB::table('personal_access_tokens')->where('id', $token->id)->value('abilities'))->toBe(json_encode(['notices.view', 'gallery.view']))
        // A role the school made and never edited gets nothing.
        ->and(DB::table('personal_access_tokens')->where('id', $ownToken->id)->value('abilities'))->toBe(json_encode(['notices.view']));
});
