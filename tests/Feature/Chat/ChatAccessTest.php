<?php

use App\Exceptions\DomainRefusal;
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
use App\Support\License\LicenseModules;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Gate;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;
use Livewire\Livewire;

/*
| Who may chat (docs/design/staff-chat-plan.md 3.1, 3.2; C1.6, C1.7, C1.9,
| C1.13): the four chat abilities with the owner's defaults, the sidebar's
| Chat entry, the route's 403, a person's own block, parents never, and the
| staff_chat licence module switching all of it off together.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $role = fn (string $code, string $scope = 'staff') => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope]);

    $this->roles = [];
    foreach (['teacher', 'class_teacher', 'accountant', 'principal', 'admin', 'clerk', 'security', 'support_staff'] as $code) {
        $this->roles[$code] = $role($code);
    }
    $this->roles['super_admin'] = $role('super_admin', 'system');
    $this->roles['parent'] = $role('parent', 'parent');

    $this->user = fn (string $code) => User::factory()->create(['role_id' => $this->roles[$code]->id]);

    $this->admin = ($this->user)('admin');
    $this->teacher = ($this->user)('teacher');
    $this->chatLink = 'href="'.route('chat.index').'"';
});

/** The licence with every module except staff chat, issued knowing staff chat. */
function licenceWithoutChat(): void
{
    License::fake(new LicenseState(
        reason: null,
        modules: array_values(array_diff(LicenseModules::CODES, ['staff_chat'])),
        catalogue: LicenseModules::CODES,
    ));
    app(RoleAbilities::class)->forget();
}

// ------------------------------------------------------------ the defaults

it('gives Chat and sending files to every staff role, and never to a parent', function () {
    foreach (['teacher', 'class_teacher', 'accountant', 'principal', 'admin', 'clerk', 'security', 'support_staff',
        'vice_principal', 'coordinator', 'head_of_department', 'librarian', 'counsellor', 'lab_assistant',
        'receptionist', 'transport_incharge', 'hostel_warden', 'nurse', 'store_keeper', 'auditor'] as $code) {
        expect(Abilities::defaults($code))->toContain('chat.use', 'chat.send_files');
    }

    expect(Abilities::defaults('parent'))->not->toContain('chat.use')
        ->and(collect(Abilities::defaults('parent'))->filter(fn ($a) => str_starts_with($a, 'chat.'))->all())->toBe([]);
});

it('lets the principal, class teacher, teacher and accountant make groups, and only the principal read the log', function () {
    foreach (['principal', 'class_teacher', 'teacher', 'accountant'] as $code) {
        expect(Abilities::defaults($code))->toContain('chat.create_group');
    }

    foreach (['admin', 'clerk', 'security', 'librarian', 'nurse', 'auditor'] as $code) {
        expect(Abilities::defaults($code))->not->toContain('chat.create_group');
    }

    expect(Abilities::all())->toContain('chat.use', 'chat.create_group', 'chat.send_files', 'chat.view_logs', 'chat.settings')
        ->and(Abilities::defaults('principal'))->toContain('chat.view_logs', 'chat.settings')
        ->and(Abilities::defaults('admin'))->not->toContain('chat.view_logs')
        ->and(Abilities::defaults('teacher'))->not->toContain('chat.view_logs');

    $super = ($this->user)('super_admin');
    foreach (['chat.use', 'chat.create_group', 'chat.send_files', 'chat.view_logs', 'chat.settings'] as $ability) {
        expect(Gate::forUser($super)->allows($ability))->toBeTrue();
    }
});

it('boxes the five chat ticks together on the permission screen, each with a plain line', function () {
    $chat = Abilities::catalogue(false)['Chat'] ?? [];

    expect(collect($chat)->pluck('ability')->sort()->values()->all())
        ->toBe(['chat.create_group', 'chat.send_files', 'chat.settings', 'chat.use', 'chat.view_logs']);

    foreach ($chat as $row) {
        expect($row['hint'])->not->toBeEmpty()
            ->and($row['ready'])->toBeTrue();
    }

    // Nowhere else: not under Communication, System or Actions inside pages.
    $elsewhere = collect(Abilities::catalogue(false))->except('Chat')->flatten(1)->pluck('ability');
    expect($elsewhere->filter(fn ($a) => str_starts_with($a, 'chat.'))->all())->toBe([]);
});

// ------------------------------------------------------------ the sidebar and the page

it('shows Chat in the sidebar and opens the page for staff with chat.use', function () {
    $this->actingAs($this->teacher)->get('/dashboard')->assertOk()->assertSee($this->chatLink, false);
    $this->actingAs($this->teacher)->get(route('chat.index'))->assertOk()->assertSee('Search chats');
});

it('hides Chat and refuses the page when the role has no chat.use', function () {
    app(PermissionService::class)->set($this->roles['teacher'], 'chat.use', false, $this->admin);

    expect(Gate::forUser($this->teacher)->allows('chat.use'))->toBeFalse();

    $this->actingAs($this->teacher)->get('/dashboard')->assertOk()->assertDontSee($this->chatLink, false);
    $this->actingAs($this->teacher)->get(route('chat.index'))->assertForbidden();
});

it('blocks one person apart from their role, and lets them back in', function () {
    $other = ($this->user)('teacher');
    $control = app(LoginControlService::class);

    $control->setAbility($this->teacher, 'chat.use', false, $this->admin);
    app(RoleAbilities::class)->forget();

    $this->actingAs($this->teacher)->get(route('chat.index'))->assertForbidden();
    $this->actingAs($this->teacher)->get('/dashboard')->assertOk()->assertDontSee($this->chatLink, false);
    // The rest of the role is untouched.
    $this->actingAs($other)->get(route('chat.index'))->assertOk();

    $control->setAbility($this->teacher, 'chat.use', true, $this->admin);
    app(RoleAbilities::class)->forget();

    $this->actingAs($this->teacher)->get(route('chat.index'))->assertOk();
});

it('never lets a parent chat, whatever is stored or asked', function () {
    $parentRole = $this->roles['parent'];
    $parent = ($this->user)('parent');

    // Even rows written straight into the tables give a parent nothing.
    $parentRole->forceFill(['abilities_configured_at' => now()])->save();
    RoleAbility::create(['role_id' => $parentRole->id, 'ability' => 'students.view']);
    RoleAbility::create(['role_id' => $parentRole->id, 'ability' => 'chat.use']);
    UserAbility::create(['user_id' => $parent->id, 'ability' => 'chat.send_files', 'granted' => true]);
    app(RoleAbilities::class)->forget();

    expect(Gate::forUser($parent)->allows('chat.use'))->toBeFalse()
        ->and(Gate::forUser($parent)->allows('chat.send_files'))->toBeFalse()
        ->and(Abilities::for($parent))->not->toContain('chat.use');

    $this->actingAs($parent)->get(route('chat.index'))->assertForbidden();

    // The permission screens neither offer it nor take it.
    expect(Abilities::catalogue(true))->not->toHaveKey('Chat')
        ->and(Abilities::catalogue(false))->toHaveKey('Chat')
        ->and(fn () => app(PermissionService::class)->set($parentRole, 'chat.create_group', true, $this->admin))->toThrow(DomainRefusal::class)
        ->and(fn () => app(LoginControlService::class)->setAbility($parent, 'chat.use', true, $this->admin))->toThrow(DomainRefusal::class);

    Livewire::actingAs($this->admin)->test(Permissions::class)
        ->set('roleId', $parentRole->id)
        ->assertDontSee('Make chat groups')
        ->set('roleId', $this->roles['teacher']->id)
        ->assertSee('Make chat groups');
});

it('gives the chat settings page to the principal, and turns a teacher away', function () {
    $principal = ($this->user)('principal');
    $settingsLink = 'href="'.route('settings.chat').'"';

    $this->actingAs($principal)->get(route('settings.chat'))->assertOk()->assertSee('Chat settings');
    $this->actingAs($principal)->get('/dashboard')->assertSee($settingsLink, false);

    $this->actingAs($this->teacher)->get(route('settings.chat'))->assertForbidden();
    $this->actingAs($this->teacher)->get('/dashboard')->assertDontSee($settingsLink, false);
});

// ------------------------------------------------------------ the licence

it('switches every chat door off with the staff_chat licence module', function () {
    $principal = ($this->user)('principal');

    licenceWithoutChat();

    foreach (['chat.use', 'chat.create_group', 'chat.send_files', 'chat.view_logs', 'chat.settings'] as $ability) {
        expect(Gate::forUser($principal)->allows($ability))->toBeFalse();
    }

    $this->actingAs($this->teacher)->get(route('chat.index'))->assertForbidden();
    $this->actingAs($this->teacher)->get('/dashboard')->assertOk()->assertDontSee($this->chatLink, false);
    $this->actingAs($principal)->get(route('settings.chat'))->assertForbidden();

    // No tick boxes for a module the school does not have.
    expect(Abilities::catalogue(false))->not->toHaveKey('Chat');

    // What the school had ticked stays stored, ready for the day it is back.
    expect(app(RoleAbilities::class)->forRole($this->roles['teacher']))->toContain('chat.use');
});

it('keeps chat on for a licence issued before chat was on sale', function () {
    License::fake(new LicenseState(reason: null, modules: LicenseState::FIRST_MODULES));
    app(RoleAbilities::class)->forget();

    expect(Gate::forUser($this->teacher)->allows('chat.use'))->toBeTrue();
});
