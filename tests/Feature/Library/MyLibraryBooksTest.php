<?php

use App\Livewire\Library\MyBooks;
use App\Models\Family;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\User;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryMembershipService;
use App\Services\PermissionService;
use App\Support\Access\Abilities;
use App\Support\Access\AppCatalogue;
use App\Support\Access\LibraryScope;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Concerns\SetsUpLibrary;

/*
| The library button is for library members only (owner, 2026-12-31): the
| app's by `is_member` on /library/my-issues, the website's My library books
| by the same rule - and each has its tick on Settings -> Permissions.
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->setUpLibrary();
    $this->library = $this->makeLibrary('Primary Library', 'P', ['V'], [], ['auto_membership' => false]);
    $this->members = app(LibraryMembershipService::class);

    $this->asha = $this->libraryStaff('Asha');
    $this->teacher = $this->libraryUser('teacher', $this->asha);
    app(LibraryScope::class)->forget();

    $this->mine = function () {
        Sanctum::actingAs($this->teacher, Abilities::for($this->teacher));

        return $this->getJson('/api/v1/library/my-issues');
    };
});

it('tells the app which children are library members', function () {
    $family = Family::create(['school_id' => $this->school->id]);
    $riya = $this->libraryStudent('V', 'Riya', ['family_id' => $family->id, 'admission_no' => 'ADM-101']);
    $arjun = $this->libraryStudent('V', 'Arjun', ['family_id' => $family->id, 'admission_no' => 'ADM-102']);
    $parent = User::factory()->create(['role_id' => Role::query()->where('code', 'parent')->value('id')]);
    Guardian::create(['school_id' => $this->school->id, 'family_id' => $family->id, 'name' => 'Subodh', 'user_id' => $parent->id]);
    app(ParentScope::class)->forget();
    $this->members->memberFor($this->library, $riya);

    Sanctum::actingAs($parent, Abilities::for($parent));
    $said = fn () => $this->getJson('/api/v1/library/my-issues')->assertOk()->collect('data')->pluck('is_member', 'id')->all();

    expect($said())->toBe([$arjun->id => false, $riya->id => true]);

    // Everybody of the class once the library takes them by itself.
    $this->library->update(['auto_membership' => true]);
    expect($said())->toBe([$arjun->id => true, $riya->id => true]);

    // A library switched off has no members.
    $this->library->update(['is_active' => false]);
    expect($said())->toBe([$arjun->id => false, $riya->id => false]);
});

it('tells the app whether a member of staff is a library member', function () {
    ($this->mine)()->assertOk()->assertJsonPath('data.0.is_member', false);

    $member = $this->members->memberFor($this->library, $this->asha);
    ($this->mine)()->assertJsonPath('data.0.is_member', true);

    // Stopped from taking books, they still have the button: books come back.
    $this->members->block($member, 'Lost two books');
    ($this->mine)()->assertJsonPath('data.0.is_member', true);
});

it('refuses a phone without the tick', function () {
    $this->members->memberFor($this->library, $this->asha);
    app(PermissionService::class)->set($this->teacher->role, 'library.own', false);
    app(RoleAbilities::class)->forget();

    ($this->mine)()->assertForbidden()->assertJsonPath('code', 'missing_ability');
});

it('shows My library books on the website to a member only', function () {
    $link = 'href="'.route('library.mine').'"';
    $this->actingAs($this->teacher)->get('/library/mine')->assertOk()
        ->assertSee('You are not a library member yet.')->assertDontSee($link, false);

    $copy = $this->bookWithCopies($this->library, 'Panchatantra', 1)->first();
    $issue = app(LibraryCirculationService::class)->issue($this->members->memberFor($this->library, $this->asha), [$copy])->first();
    $issue->forceFill(['issued_at' => now()->subDays(20), 'due_on' => today()->subDays(3)->toDateString()])->save();

    $this->actingAs($this->teacher->fresh())->get('/library/mine')->assertOk()
        ->assertSee($link, false)->assertSee('Panchatantra')->assertSee('3 days late');
});

it('closes the page and the menu without the tick', function () {
    $this->members->memberFor($this->library, $this->asha);
    app(PermissionService::class)->set($this->teacher->role, 'library.own', false);
    app(RoleAbilities::class)->forget();
    $this->actingAs($this->teacher->fresh());

    $this->get('/library/mine')->assertForbidden();
    $this->get('/dashboard')->assertDontSee('href="'.route('library.mine').'"', false);
    Livewire::test(MyBooks::class)->assertForbidden();
});

it('offers the tick on both tabs for staff, and the parents’ own on theirs', function () {
    $staff = Abilities::catalogue(false);
    $web = collect(AppCatalogue::web($staff))->flatten(1)->pluck('ability');
    $app = collect(AppCatalogue::app($staff, false))->flatten(1)->pluck('ability');
    $parent = collect(AppCatalogue::app(Abilities::catalogue(true), true))->flatten(1)->pluck('ability');

    expect($web)->toContain('library.own')
        ->and($app)->toContain('library.own')
        ->and($parent)->toContain('library.child')->not->toContain('library.own');
});

it('starts with every staff role and no parent or student', function () {
    foreach (Role::query()->where('scope', '!=', 'system')->get() as $role) {
        expect(in_array('library.own', Abilities::defaults($role->code), true))
            ->toBe(! in_array($role->scope, ['parent', 'student'], true), $role->code);
    }
});

it('gives edited staff roles the tick once, and renews staff phones', function () {
    $migration = require database_path('migrations/2026_12_31_120000_grant_own_library_books.php');
    $parentRole = Role::query()->where('code', 'parent')->first();
    foreach ([$this->teacher->role, $parentRole] as $role) {
        $role->forceFill(['abilities_configured_at' => now()])->save();
        RoleAbility::query()->where('role_id', $role->id)->delete();
    }
    $this->teacher->createToken('phone', ['notices.view']);
    User::factory()->create(['role_id' => $parentRole->id])->createToken('phone', ['notices.view']);

    $migration->up();
    $migration->up();

    expect(RoleAbility::query()->where('role_id', $this->teacher->role_id)->pluck('ability')->all())->toBe(['library.own'])
        ->and(RoleAbility::query()->where('role_id', $parentRole->id)->count())->toBe(0)
        ->and(DB::table('personal_access_tokens')->orderBy('id')->pluck('abilities')->map(fn ($a) => json_decode($a, true))->all())
        ->toBe([['notices.view', 'licence:stripped'], ['notices.view']]);
});
