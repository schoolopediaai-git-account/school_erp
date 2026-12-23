<?php

use App\Livewire\Attendance\HolidayList;
use App\Livewire\Settings\AcademicSessionMaster;
use App\Livewire\Settings\BoardProfile;
use App\Livewire\Settings\ClassMaster;
use App\Livewire\Settings\LookupMaster;
use App\Livewire\Settings\Permissions;
use App\Livewire\Settings\RoleMaster;
use App\Livewire\Settings\SchoolProfile;
use App\Livewire\Settings\SectionMaster;
use App\Livewire\Settings\SubjectMaster;
use App\Livewire\Timetable\BellTimings;
use App\Livewire\Timetable\RoomList;
use App\Models\AcademicSession;
use App\Models\Holiday;
use App\Models\Role;
use App\Models\Room;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use App\Services\PermissionService;
use App\Support\Access\PageActions;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use Livewire\Livewire;

/*
| Whatever a person may not do on a settings page, they do not see: a role with
| View but no Add, Edit or Delete gets the page without its buttons, and admin
| gets the buttons. The server refuses the calls anyway (PageActionsTest); this
| is about not offering them.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();

    $this->class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->subject = Subject::create(['school_id' => $this->school->id, 'code' => 'MATH', 'name' => 'Mathematics', 'category' => 'SCHOLASTIC']);
    $this->room = Room::create(['school_id' => $this->school->id, 'name' => 'Lab 1']);
    Holiday::create(['school_id' => $this->school->id, 'date' => '2026-11-10', 'name' => 'Diwali']);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    // View on every page here, and not one Add, Edit or Delete.
    $role = Role::where('code', 'vice_principal')->firstOrFail();
    $permissions = app(PermissionService::class);
    $pages = ['settings.holidays', 'classes.manage', 'sections.manage', 'subjects.manage', 'settings.sessions',
        'settings.lists', 'settings.roles', 'settings.permissions', 'settings.school', 'settings.board',
        'settings.bell-timings', 'settings.rooms'];
    $permissions->setMany($role, $pages, true);
    $actions = collect($pages)->flatMap(fn ($p) => PageActions::forPages([$p]))->all();
    $permissions->setMany($role, $actions, false);
    app(RoleAbilities::class)->forget();

    $this->viewer = User::factory()->create(['role_id' => $role->id]);
});

// Each page, and what only somebody holding its actions should see.
dataset('pages', [
    'holidays' => [HolidayList::class, ['Add holiday', 'confirmingDelete']],
    'classes' => [ClassMaster::class, ['New class', 'editClass(', 'confirmingClass']],
    'sections' => [SectionMaster::class, ['New section', 'wire:click="edit(', 'confirmingDelete']],
    'subjects' => [SubjectMaster::class, ['Add subject', 'wire:click="edit(', 'confirmingDelete', 'setResult(']],
    'sessions' => [AcademicSessionMaster::class, ['New session', 'Add session', 'wire:click="edit(', 'confirmingDelete']],
    'lists' => [LookupMaster::class, ['Add value', 'toggleActive(']],
    'roles' => [RoleMaster::class, ['Add role', 'wire:click="edit(']],
    'permissions' => [Permissions::class, ['wire:click="toggle(', 'setGroup(']],
    'school' => [SchoolProfile::class, ['Save details', 'type="file"']],
    'board' => [BoardProfile::class, ['Start these rules']],
    'bell timings' => [BellTimings::class, ['New timing', 'Create timing', 'addRow(']],
    'rooms' => [RoomList::class, ['Add room', 'wire:click="edit(']],
]);

it('shows admin the add, edit and delete controls', function (string $component, array $controls) {
    $page = Livewire::actingAs($this->admin)->test($component)->assertOk();

    foreach ($controls as $control) {
        $page->assertSee($control, false);
    }
})->with('pages');

it('hides them from a role with View only', function (string $component, array $controls) {
    $page = Livewire::actingAs($this->viewer)->test($component)->assertOk();

    foreach ($controls as $control) {
        $page->assertDontSee($control, false);
    }
})->with('pages');

it('leaves the holiday list the whole width without Add', function () {
    Livewire::actingAs($this->viewer)->test(HolidayList::class)
        ->assertSee('Diwali')
        ->assertDontSee('Add a holiday')
        ->assertDontSee('lg:grid-cols-[minmax(0,1fr)_22rem]', false);

    Livewire::actingAs($this->admin)->test(HolidayList::class)
        ->assertSee('lg:grid-cols-[minmax(0,1fr)_22rem]', false);
});

it('shows the class sections and the subject classes as read-only ticks without Edit', function () {
    Livewire::actingAs($this->viewer)->test(ClassMaster::class)
        ->assertSee('The sections this class runs.', false)
        ->assertSee('<fieldset disabled', false);

    Livewire::actingAs($this->viewer)->test(SubjectMaster::class)
        ->call('select', $this->subject->id)
        ->assertSee('The classes that teach it.')
        ->assertDontSee('toggleClass(', false);

    Livewire::actingAs($this->admin)->test(SubjectMaster::class)
        ->call('select', $this->subject->id)
        ->assertSee('toggleClass(', false);
});

it('shows School details read-only without Edit', function () {
    Livewire::actingAs($this->viewer)->test(SchoolProfile::class)
        ->assertSee('Test School')
        ->assertSee('<fieldset disabled', false);

    Livewire::actingAs($this->admin)->test(SchoolProfile::class)
        ->assertDontSee('<fieldset disabled', false);
});

it('tells a role without Edit on Permissions that it can only look', function () {
    Livewire::actingAs($this->viewer)->test(Permissions::class)
        ->assertSee('You can see what each role can open, but you cannot change it.')
        ->assertDontSee('Put back as it came');
});
