<?php

use App\Livewire\Settings\Permissions;
use App\Livewire\Timetable\RoomList;
use App\Models\Role;
use App\Models\Room;
use App\Models\School;
use App\Models\User;
use App\Services\LoginControlService;
use App\Services\PermissionService;
use App\Support\Access\Abilities;
use App\Support\Access\PageActions;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Dashboard\DashboardSections;
use Livewire\Livewire;

/*
| Settings -> Permissions: every page is View, and - where the page has them -
| Add, Edit and Delete. Admin and principal start with all of them; every other
| role, staff or parent, with View and the everyday work (owner, 2026-09-22).
*/

beforeEach(function () {
    School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    app(SchoolContext::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
});

function roleNamed(string $code): Role
{
    return Role::where('code', $code)->firstOrFail();
}

it('gives admin and principal every Add, Edit and Delete of their pages', function () {
    foreach (['admin', 'principal'] as $code) {
        $abilities = Abilities::defaults($code);

        expect($abilities)->toContain('students.view', 'students.view:add', 'students.view:edit', 'students.view:delete',
            'settings.rooms:add', 'settings.rooms:delete');
    }
});

it('gives every other role View only, besides the everyday work', function () {
    $teacher = Abilities::defaults('teacher');

    expect($teacher)->toContain('students.view', 'attendance.mark', 'attendance.mark:edit', 'exam.marks.enter:edit', 'todo.use:add')
        ->not->toContain('students.view:add', 'students.view:edit', 'students.view:delete');

    $clerk = Abilities::defaults('clerk');
    expect($clerk)->toContain('staff.view')
        ->not->toContain('staff.view:add', 'staff.view:edit', 'staff.view:delete');

    // A parent reads their children's homework, and notices addressed to
    // them; setting either is staff work.
    // Their dashboard's sections come with it (DashboardSections::PARENT),
    // and sending a leave request for their own child from the app, and the
    // school assistant about their own children (owner, 2026-10-16).
    expect(Abilities::defaults('parent'))->toBe(['students.view', 'homework.view', 'notices.view', 'attendance.child-leave.ask', ...Abilities::PARENT_APP, 'chatbot.use', ...DashboardSections::PARENT]);

    expect($teacher)->toContain('homework.view', 'homework.view:add', 'homework.view:edit', 'homework.view:delete');
});

it('lists only the actions a page actually has', function () {
    // Aadhaar and Contact: seeing those fields unmasked (the chatbot, 3.1).
    expect(PageActions::of('students.view'))->toBe(['add', 'edit', 'quick-edit', 'delete', 'aadhaar', 'contact'])
        ->and(PageActions::of('attendance.mark'))->toBe(['edit'])
        ->and(PageActions::of('settings.holidays'))->toBe(['add', 'delete'])
        ->and(PageActions::of('timetable.view'))->toBe([])
        ->and(PageActions::of('reports.attendance.students'))->toBe([]);
});

it('gives the full Aadhaar to the office, and phone and address to the office and teachers', function () {
    foreach (['admin', 'principal', 'clerk', 'receptionist'] as $code) {
        expect(Abilities::defaults($code))->toContain('students.view:aadhaar', 'students.view:contact');
    }

    foreach (['teacher', 'class_teacher', 'accountant'] as $code) {
        expect(Abilities::defaults($code))->toContain('students.view:contact')
            ->not->toContain('students.view:aadhaar');
    }

    // Not a parent, not somebody without the Students page.
    expect(Abilities::defaults('parent'))->not->toContain('students.view:aadhaar', 'students.view:contact')
        ->and(Abilities::defaults('security'))->not->toContain('students.view:contact')
        ->and(PageActions::actionLabel('students.view:aadhaar'))->toBe('See full Aadhaar')
        ->and(PageActions::actionLabel('students.view:contact'))->toBe('See phone and address');
});

it('lets every member of staff ask the assistant, trains it only as admin or principal, and parents ask too', function () {
    foreach (['teacher', 'clerk', 'accountant', 'security', 'admin', 'principal'] as $code) {
        expect(Abilities::defaults($code))->toContain('chatbot.use');
    }

    // Parents ask about their own children (owner, 2026-10-16); they never train it.
    expect(Abilities::defaults('parent'))->toContain('chatbot.use')->not->toContain('chatbot.train')
        ->and(Abilities::defaults('admin'))->toContain('chatbot.train', 'chatbot.train:edit')
        ->and(Abilities::defaults('principal'))->toContain('chatbot.train', 'chatbot.train:edit')
        ->and(Abilities::defaults('teacher'))->not->toContain('chatbot.train')
        ->and(Abilities::defaults('clerk'))->not->toContain('chatbot.train');
});

it('shows View with Add, Edit and Delete under each page on the permissions screen', function () {
    Livewire::actingAs($this->admin)->test(Permissions::class)
        ->set('roleId', roleNamed('clerk')->id)
        ->assertSee('Staff directory')
        ->assertSee('What Staff directory lets them change', false);
});

it('ticks Edit for one page of a role, and refuses it before View', function () {
    $clerk = roleNamed('clerk');

    Livewire::actingAs($this->admin)->test(Permissions::class)
        ->set('roleId', $clerk->id)
        ->call('toggle', 'staff.view:edit')
        ->assertDispatched('toast', variant: 'success');

    app(RoleAbilities::class)->forget();
    expect(app(RoleAbilities::class)->forRole($clerk->fresh()))->toContain('staff.view:edit');

    // Holidays is not a clerk's page: its Add means nothing without View.
    Livewire::actingAs($this->admin)->test(Permissions::class)
        ->set('roleId', $clerk->id)
        ->call('toggle', 'settings.holidays:add')
        ->assertDispatched('toast', variant: 'error');

    app(RoleAbilities::class)->forget();
    expect(app(RoleAbilities::class)->forRole($clerk->fresh()))->not->toContain('settings.holidays:add');
});

it('takes a page’s Add, Edit and Delete away with the page', function () {
    $role = roleNamed('vice_principal');
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, ['settings.rooms', 'settings.rooms:add', 'settings.rooms:delete'], true, $this->admin);

    Livewire::actingAs($this->admin)->test(Permissions::class)
        ->set('roleId', $role->id)
        ->call('toggle', 'settings.rooms');

    app(RoleAbilities::class)->forget();
    expect(app(RoleAbilities::class)->forRole($role->fresh()))
        ->not->toContain('settings.rooms', 'settings.rooms:add', 'settings.rooms:delete');
});

it('opens a page on View, and refuses Add, Edit and Delete without them', function () {
    $role = roleNamed('vice_principal');
    app(PermissionService::class)->setMany($role, ['settings.rooms'], true, $this->admin);
    $viewer = User::factory()->create(['role_id' => $role->id]);
    $room = Room::create(['school_id' => School::first()->id, 'name' => 'Lab 1']);

    $this->actingAs($viewer)->get(route('settings.rooms'))->assertOk();

    Livewire::actingAs($viewer)->test(RoomList::class)
        ->set('form.name', 'Library')
        ->call('save')
        ->assertDispatched('toast', variant: 'error')
        ->set('confirmingDelete', $room->id)
        ->call('delete')
        ->assertDispatched('toast', variant: 'error');

    expect(Room::where('name', 'Library')->exists())->toBeFalse()
        ->and(Room::find($room->id))->not->toBeNull();

    // Given Add, adding works; Delete is still refused.
    app(PermissionService::class)->setMany($role, ['settings.rooms:add'], true, $this->admin);
    app(RoleAbilities::class)->forget();

    Livewire::actingAs($viewer->fresh())->test(RoomList::class)
        ->set('form.name', 'Library')
        ->call('save');

    expect(Room::where('name', 'Library')->exists())->toBeTrue();
});

it('never lets you take Permissions · Edit from your own role', function () {
    Livewire::actingAs($this->admin)->test(Permissions::class)
        ->set('roleId', $this->admin->role_id)
        ->call('toggle', 'settings.permissions:edit')
        ->assertDispatched('toast', variant: 'error');

    app(RoleAbilities::class)->forget();
    expect(Abilities::allows($this->admin->fresh(), 'settings.permissions:edit'))->toBeTrue();
});

it('lets a page’s Edit be given to one person only', function () {
    $teacher = User::factory()->create(['role_id' => roleNamed('teacher')->id]);
    $service = app(LoginControlService::class);

    $service->setAbility($teacher, 'students.view:edit', true, $this->admin);

    expect(Abilities::allows($teacher->fresh(), 'students.view:edit'))->toBeTrue();

    $other = User::factory()->create(['role_id' => roleNamed('teacher')->id]);
    expect(Abilities::allows($other, 'students.view:edit'))->toBeFalse();
});

it('leaves Marks entry off the permission screens, while a teacher who has it still opens it', function () {
    expect(collect(Abilities::catalogue())->flatten(1)->pluck('ability'))->not->toContain('exam.marks.enter')
        ->and(Abilities::all())->toContain('exam.marks.enter', 'exam.marks.enter:edit');

    Livewire::actingAs($this->admin)->test(Permissions::class)
        ->set('roleId', roleNamed('teacher')->id)
        // No tick for it ("On Marks entry" in another tick's hint is fine).
        ->assertDontSeeHtml("'exam.marks.enter'")
        ->assertSee('Marks register');

    $teacher = User::factory()->create(['role_id' => roleNamed('teacher')->id]);
    expect($teacher->can('exam.marks.enter'))->toBeTrue();
});
