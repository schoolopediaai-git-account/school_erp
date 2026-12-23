<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Settings\ChatLog;
use App\Livewire\Settings\ChatSettings;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Models\UserAbility;
use App\Services\Chat\ChatPeople;
use App\Services\Chat\ChatService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Chat\ChatScope;
use App\Support\Context\SchoolContext;
use App\Support\License\LicenseModules;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;
use Livewire\Livewire;

/*
| Chat settings is a menu item and a permission of its own, chat.settings,
| apart from Chat log, chat.view_logs (owner, 2026-11-13; staff-chat-plan.md
| 3.1, 15). The edit and delete-for-everyone windows come only from Chat
| settings: 0 is not allowed, any other number is the window in minutes.
|
| Since 2026-12-07 (owner) Chat settings is super admin's alone, whatever is
| ticked, and not offered on Permissions. Chat log stays a tick.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(ChatScope::class)->forget();
    app(ChatPeople::class)->forget();

    $this->role = fn (string $code, string $scope = 'staff') => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope]);

    /** A role the school edited on Settings -> Permissions to hold exactly these. */
    $this->editedRole = function (string $code, array $abilities, string $scope = 'staff'): Role {
        $role = ($this->role)($code, $scope);
        $role->forceFill(['abilities_configured_at' => now()])->save();

        foreach ($abilities as $ability) {
            RoleAbility::create(['role_id' => $role->id, 'ability' => $ability]);
        }

        app(RoleAbilities::class)->forget();

        return $role;
    };

    $this->principal = User::factory()->create(['role_id' => ($this->role)('principal')->id]);
    $this->super = User::factory()->create(['role_id' => ($this->role)('super_admin', 'system')->id]);
    $this->settingsLink = 'href="'.route('settings.chat').'"';
    $this->logLink = 'href="'.route('settings.chat-log').'"';
});

// ------------------------------------------------------------ the ability

it('is an ability of its own, super admin’s alone and not a tick; Chat log is a tick', function () {
    expect(Abilities::all())->toContain('chat.settings', 'chat.view_logs')
        ->and(Abilities::defaults('principal'))->toContain('chat.settings', 'chat.view_logs')
        ->and(Abilities::defaults('admin'))->not->toContain('chat.settings')
        ->and(Abilities::defaults('teacher'))->not->toContain('chat.settings')
        ->and(Abilities::isStaffOnly('chat.settings'))->toBeTrue();

    $offered = collect(Abilities::catalogue(false))->flatten(1)->pluck('ability');
    expect($offered)->not->toContain('chat.settings')
        ->and($offered)->toContain('chat.view_logs');

    expect(Gate::forUser($this->super)->allows('chat.settings'))->toBeTrue()
        ->and(Gate::forUser($this->principal)->allows('chat.settings'))->toBeFalse()
        ->and(Gate::forUser($this->principal)->allows('chat.view_logs'))->toBeTrue();
});

// ------------------------------------------------------------ who opens which page

it('opens both for super admin, and only Chat log for the principal', function () {
    $this->actingAs($this->super)->get(route('settings.chat'))->assertOk()
        ->assertSee('Edit a message for (minutes)')
        ->assertSee('Delete for everyone for (minutes)')
        ->assertSee('0 = not allowed');
    $this->actingAs($this->super)->get(route('settings.chat-log'))->assertOk();
    $this->actingAs($this->super)->get('/dashboard')->assertOk()
        ->assertSee($this->settingsLink, false)
        ->assertSee($this->logLink, false);

    $this->actingAs($this->principal)->get(route('settings.chat'))->assertForbidden();
    $this->actingAs($this->principal)->get(route('settings.chat-log'))->assertOk();
    $this->actingAs($this->principal)->get('/dashboard')->assertOk()
        ->assertDontSee($this->settingsLink, false)
        ->assertSee($this->logLink, false);
});

it('gives another role the Chat log when ticked, never Chat settings', function () {
    $auditor = User::factory()->create(['role_id' => ($this->editedRole)('auditor', ['chat.view_logs', 'chat.settings'])->id]);
    $admin = User::factory()->create(['role_id' => ($this->role)('admin')->id]);
    UserAbility::create(['user_id' => $admin->id, 'ability' => 'chat.settings', 'granted' => true]);
    UserAbility::create(['user_id' => $admin->id, 'ability' => 'chat.view_logs', 'granted' => true]);
    app(RoleAbilities::class)->forget();

    foreach ([$auditor, $admin] as $user) {
        $this->actingAs($user)->get(route('settings.chat-log'))->assertOk();
        $this->actingAs($user)->get(route('settings.chat'))->assertForbidden();
        Livewire::actingAs($user)->test(ChatSettings::class)->assertForbidden();

        $this->actingAs($user)->get('/dashboard')->assertOk()
            ->assertSee($this->logLink, false)
            ->assertDontSee($this->settingsLink, false);
    }

    // Not ticked: no Chat log.
    $plain = User::factory()->create(['role_id' => ($this->role)('admin')->id]);
    $this->actingAs($plain)->get(route('settings.chat-log'))->assertForbidden();
    Livewire::actingAs($plain)->test(ChatLog::class)->assertForbidden();
});

it('never opens either page for a parent, whatever is stored', function () {
    $parentRole = ($this->editedRole)('parent', ['students.view', 'chat.settings', 'chat.view_logs'], 'parent');
    $parent = User::factory()->create(['role_id' => $parentRole->id]);
    UserAbility::create(['user_id' => $parent->id, 'ability' => 'chat.settings', 'granted' => true]);
    app(RoleAbilities::class)->forget();

    expect(Gate::forUser($parent)->allows('chat.settings'))->toBeFalse();

    $this->actingAs($parent)->get(route('settings.chat'))->assertForbidden();
    $this->actingAs($parent)->get(route('settings.chat-log'))->assertForbidden();
});

it('hides and closes both pages when the licence has no staff chat', function () {
    License::fake(new LicenseState(
        reason: null,
        modules: array_values(array_diff(LicenseModules::CODES, ['staff_chat'])),
        catalogue: LicenseModules::CODES,
    ));
    app(RoleAbilities::class)->forget();

    expect(Gate::forUser($this->principal)->allows('chat.settings'))->toBeFalse();

    $this->actingAs($this->principal)->get(route('settings.chat'))->assertForbidden();
    $this->actingAs($this->principal)->get(route('settings.chat-log'))->assertForbidden();
    $this->actingAs($this->principal)->get('/dashboard')->assertOk()
        ->assertDontSee($this->settingsLink, false)
        ->assertDontSee($this->logLink, false);
});

// ------------------------------------------------------------ the grant migration

it('gives chat.settings to every role and person holding chat.view_logs, and is safe twice', function () {
    $migration = fn () => (require database_path('migrations/2026_11_13_300800_grant_chat_settings_ability.php'))->up();

    $principalRole = ($this->editedRole)('principal', ['students.view', 'chat.view_logs']);
    $teacherRole = ($this->editedRole)('teacher', ['students.view', 'chat.use']);
    $parentRole = ($this->editedRole)('parent', ['students.view', 'chat.view_logs'], 'parent');

    $allowed = User::factory()->create(['role_id' => $teacherRole->id]);
    $blocked = User::factory()->create(['role_id' => $principalRole->id]);
    $alreadySet = User::factory()->create(['role_id' => $teacherRole->id]);
    $parent = User::factory()->create(['role_id' => $parentRole->id]);

    UserAbility::create(['user_id' => $allowed->id, 'ability' => 'chat.view_logs', 'granted' => true]);
    UserAbility::create(['user_id' => $blocked->id, 'ability' => 'chat.view_logs', 'granted' => false]);
    UserAbility::create(['user_id' => $alreadySet->id, 'ability' => 'chat.view_logs', 'granted' => true]);
    UserAbility::create(['user_id' => $alreadySet->id, 'ability' => 'chat.settings', 'granted' => false]);
    UserAbility::create(['user_id' => $parent->id, 'ability' => 'chat.view_logs', 'granted' => true]);

    $migration();
    $migration();

    $roleHas = fn (Role $role) => RoleAbility::where('role_id', $role->id)->where('ability', 'chat.settings')->count();
    $userChoice = fn (User $user) => UserAbility::where('user_id', $user->id)->where('ability', 'chat.settings')->pluck('granted')->map(fn ($g) => (bool) $g)->all();

    expect($roleHas($principalRole))->toBe(1)
        ->and($roleHas($teacherRole))->toBe(0)
        ->and($roleHas($parentRole))->toBe(0)
        ->and($userChoice($allowed))->toBe([true])
        ->and($userChoice($blocked))->toBe([false])
        ->and($userChoice($alreadySet))->toBe([false])
        ->and($userChoice($parent))->toBe([]);

    // The rows stay, but Chat settings is super admin's alone since 2026-12-07.
    app(RoleAbilities::class)->forget();
    expect(Gate::forUser(User::factory()->create(['role_id' => $principalRole->id]))->allows('chat.settings'))->toBeFalse()
        ->and(Gate::forUser($blocked)->allows('chat.settings'))->toBeFalse();
});

// ------------------------------------------------------------ the windows come from Chat settings

describe('edit and delete windows', function () {
    beforeEach(function () {
        $teacherRole = ($this->role)('teacher');
        $staff = function (string $first, string $last) use ($teacherRole): User {
            $user = User::factory()->create(['role_id' => $teacherRole->id, 'name' => strtolower($first)]);
            Staff::factory()->create(['user_id' => $user->id, 'first_name' => $first, 'middle_name' => null, 'last_name' => $last]);

            return $user;
        };

        $this->meena = $staff('Meena', 'Sharma');
        $this->ravi = $staff('Ravi', 'Kumar');
        $this->chat = app(ChatService::class);
        $this->direct = $this->chat->openDirect($this->meena, $this->ravi->id);
        $this->send = fn (string $text) => $this->chat->send($this->meena, $this->direct->id, $text, (string) Str::uuid());

        // Set on the Chat settings page, as super admin does.
        $this->setWindows = function (int $edit, int $delete): void {
            Livewire::actingAs($this->super)->test(ChatSettings::class)
                ->set('edit_minutes', $edit)
                ->set('delete_minutes', $delete)
                ->call('save')
                ->assertHasNoErrors();
        };
    });

    it('allows no edit and no delete for everyone at 0', function () {
        ($this->setWindows)(0, 0);
        $m = ($this->send)('Hello');

        expect(fn () => $this->chat->edit($this->meena, $m->id, 'Hello all'))->toThrow(DomainRefusal::class, 'turned off')
            ->and(fn () => $this->chat->deleteForEveryone($this->meena, $m->id))->toThrow(DomainRefusal::class, 'turned off')
            ->and($this->chat->editableUntil($m))->toBeNull()
            ->and($this->chat->deletableUntil($m))->toBeNull();
    });

    it('allows an edit after 90 minutes when set to 120, and refuses it after 120', function () {
        ($this->setWindows)(120, 0);
        $m = ($this->send)('Meeting at 10');

        $this->travelTo(now()->addMinutes(90));
        $this->chat->edit($this->meena, $m->id, 'Meeting at 11');
        expect($m->refresh()->body)->toBe('Meeting at 11');

        $this->travelTo(now()->addMinutes(31));
        expect(fn () => $this->chat->edit($this->meena, $m->id, 'Meeting at 12'))->toThrow(DomainRefusal::class, 'within 2 hours');
    });

    it('allows delete for everyone after 90 minutes when set to 120, and refuses it after 120', function () {
        ($this->setWindows)(0, 120);
        $early = ($this->send)('Wrong chat');
        $late = ($this->send)('Old news');

        $this->travelTo(now()->addMinutes(90));
        $this->chat->deleteForEveryone($this->meena, $early->id);
        expect($early->refresh()->isDeleted())->toBeTrue();

        $this->travelTo(now()->addMinutes(31));
        expect(fn () => $this->chat->deleteForEveryone($this->meena, $late->id))->toThrow(DomainRefusal::class, 'within 2 hours');
    });
});
