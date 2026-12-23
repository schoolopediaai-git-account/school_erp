<?php

use App\Livewire\Dashboard;
use App\Livewire\NotificationBell;
use App\Livewire\TodoList;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\Todo;
use App\Models\User;
use App\Notifications\TaskAssigned;
use App\Notifications\TaskStatusChanged;
use App\Services\TaskService;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    // Staff belong to a school; the directory the picker reads is this one.
    School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    app(SchoolContext::class)->forget();
});

function userWithRole(string $code, string $name = 'Someone'): User
{
    $scope = $code === 'super_admin' ? 'system' : 'staff';

    return User::factory()->create([
        'name' => $name,
        'role_id' => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope])->id,
    ]);
}

/** The staff record behind a login - what "Give to" lists. */
function staffOf(User $user, array $attributes = []): Staff
{
    [$first, $last] = array_pad(explode(' ', $user->name, 2), 2, '');

    return Staff::factory()->create($attributes + [
        'user_id' => $user->id,
        'role_id' => $user->role_id,
        'first_name' => $first,
        'last_name' => $last,
    ]);
}

it('lets the principal give a task to a teacher, who is notified', function () {
    Notification::fake();
    $principal = userWithRole('principal', 'Maria Thomas');
    $teacher = userWithRole('teacher', 'Anita Sharma');
    $staff = staffOf($teacher);

    Livewire::actingAs($principal)
        ->test(TodoList::class)
        ->set('form.assign_to', (string) $staff->id)
        ->set('form.title', 'Submit the Class VII report cards')
        ->set('form.due_on', today()->addDays(2)->toDateString())
        ->set('form.note', 'Staff room, by 2 pm')
        ->call('add')
        ->assertHasNoErrors()
        ->assertSet('view', 'assigned')
        ->assertSet('form.assign_to', '0')
        ->assertSee('Submit the Class VII report cards')
        ->assertSee('Anita Sharma');

    $todo = $teacher->todos()->sole();

    expect($todo->assigned_by)->toBe($principal->id)
        ->and($todo->staff_id)->toBe($staff->id)
        ->and($todo->status)->toBe(Todo::PENDING)
        ->and($todo->note)->toBe('Staff room, by 2 pm')
        ->and($principal->todos()->count())->toBe(0);

    Notification::assertSentTo($teacher, TaskAssigned::class, function (TaskAssigned $n) use ($teacher) {
        $data = $n->toDatabase($teacher);

        return $data['title'] === 'Maria Thomas gave you a task'
            && str_contains($data['body'], 'Submit the Class VII report cards');
    });
});

it('still adds a task to your own list when "Give to" is left on yourself', function () {
    $principal = userWithRole('principal');

    Livewire::actingAs($principal)
        ->test(TodoList::class)
        ->set('form.title', 'Read the circular')
        ->call('add')
        ->assertHasNoErrors();

    expect($principal->todos()->sole()->assigned_by)->toBeNull();
});

it('does not let a teacher give tasks to anybody', function () {
    $teacher = userWithRole('teacher');
    $other = userWithRole('clerk');

    Livewire::actingAs($teacher)
        ->test(TodoList::class)
        ->assertDontSee('Give to')
        ->assertDontSee('Given by you')
        ->set('form.assign_to', (string) staffOf($other)->id)
        ->set('form.title', 'Not allowed')
        ->call('add')
        ->assertHasErrors('form.assign_to');

    expect(Todo::count())->toBe(0);
});

it('offers staff but never the admin, the principal or yourself', function () {
    $principal = userWithRole('principal', 'Principal Person');
    $admin = userWithRole('admin', 'Admin Person');
    $teacher = userWithRole('teacher', 'Teacher Person');
    $clerk = userWithRole('clerk', 'Clerk Person');

    $ownStaff = staffOf($principal);
    $adminStaff = staffOf($admin);
    $teacherStaff = staffOf($teacher);
    $clerkStaff = staffOf($clerk);
    $gone = Staff::factory()->create(['status' => 'RELIEVED']);

    $ids = app(TaskService::class)->assignees($principal)->pluck('id')->all();

    expect($ids)->toContain($teacherStaff->id, $clerkStaff->id)
        ->not->toContain($ownStaff->id, $adminStaff->id, $gone->id);

    Livewire::actingAs($principal)
        ->test(TodoList::class)
        ->set('form.assign_to', (string) $adminStaff->id)
        ->set('form.title', 'Nope')
        ->call('add')
        ->assertHasErrors('form.assign_to');
});

it('offers a teacher from the staff directory who has no login yet, and hands the task over once they get one', function () {
    Notification::fake();
    $principal = userWithRole('principal', 'Maria Thomas');
    $jyoti = Staff::factory()->create(['first_name' => 'Jyoti', 'last_name' => 'Verma', 'user_id' => null]);

    expect(app(TaskService::class)->assignees($principal)->pluck('id')->all())->toContain($jyoti->id);

    Livewire::actingAs($principal)
        ->test(TodoList::class)
        ->assertSee('Jyoti Verma')
        ->set('form.assign_to', (string) $jyoti->id)
        ->set('form.title', 'Set the Unit Test paper')
        ->call('add')
        ->assertHasNoErrors()
        ->assertSet('view', 'assigned')
        ->assertSee('Set the Unit Test paper')
        ->assertSee('No login yet');

    $todo = Todo::sole();
    expect($todo->staff_id)->toBe($jyoti->id)
        ->and($todo->user_id)->toBeNull();
    Notification::assertNothingSent();

    // The day she is given a login, the task is on her list.
    $login = userWithRole('teacher', 'Jyoti Verma');
    $jyoti->update(['user_id' => $login->id]);

    expect($login->todos()->sole()->id)->toBe($todo->id);

    Livewire::withQueryParams(['view' => 'received'])
        ->actingAs($login)
        ->test(TodoList::class)
        ->assertSet('view', 'received')
        ->assertSee('Set the Unit Test paper');
});

it('puts a task given to a teacher on their dashboard, dated or not, and in their bell', function () {
    $principal = userWithRole('principal', 'Maria Thomas');
    $teacher = userWithRole('teacher', 'Anita Sharma');

    app(TaskService::class)->assign($principal, staffOf($teacher)->id, ['title' => 'Prepare the assembly talk']);
    Todo::factory()->for($teacher)->create(['title' => 'Own task next week', 'due_on' => today()->addWeek()]);

    Livewire::actingAs($teacher)
        ->test(Dashboard::class)
        ->assertSee('Prepare the assembly talk')
        ->assertSee('From Maria Thomas')
        ->assertDontSee('Own task next week');

    Livewire::actingAs($teacher)
        ->test(NotificationBell::class)
        ->assertSee('Maria Thomas gave you a task')
        ->assertSee('Prepare the assembly talk');

    expect($teacher->unreadNotifications()->count())->toBe(1);
});

it('lets the teacher start and finish a given task, and tells the principal each time', function () {
    Notification::fake();
    $principal = userWithRole('principal');
    $teacher = userWithRole('teacher', 'Anita Sharma');
    $todo = Todo::factory()->for($teacher)->assignedBy($principal)->create(['title' => 'Lab inventory']);

    $component = Livewire::actingAs($teacher)
        ->test(TodoList::class)
        ->assertSee('Given to you')
        ->call('editStatus', $todo->id)
        ->assertSet('updating', $todo->id)
        ->set('statusForm.status', Todo::IN_PROGRESS)
        ->set('statusForm.note', 'Half the shelves counted')
        ->call('saveStatus')
        ->assertHasNoErrors()
        ->assertSet('updating', null);

    $todo->refresh();
    expect($todo->status)->toBe(Todo::IN_PROGRESS)
        ->and($todo->status_note)->toBe('Half the shelves counted')
        ->and($todo->isDone())->toBeFalse()
        ->and($todo->status_changed_at)->not->toBeNull();

    Notification::assertSentTo($principal, TaskStatusChanged::class, fn (TaskStatusChanged $n) => $n->toDatabase($principal)['title'] === 'Anita Sharma started “Lab inventory”'
        && $n->toDatabase($principal)['body'] === 'Half the shelves counted');

    $component->call('editStatus', $todo->id)
        ->set('statusForm.status', Todo::DONE)
        ->set('statusForm.note', 'List is on your desk')
        ->call('saveStatus');

    $todo->refresh();
    expect($todo->isDone())->toBeTrue()
        ->and($todo->status)->toBe(Todo::DONE)
        ->and($todo->status_note)->toBe('List is on your desk');

    Notification::assertSentToTimes($principal, TaskStatusChanged::class, 2);
});

it('ticks a given task off with the box, and reopening it tells the principal too', function () {
    Notification::fake();
    $principal = userWithRole('principal');
    $teacher = userWithRole('teacher');
    $todo = Todo::factory()->for($teacher)->assignedBy($principal)->create();

    $component = Livewire::actingAs($teacher)->test(TodoList::class)->call('toggle', $todo->id);
    expect($todo->fresh()->status)->toBe(Todo::DONE);

    $component->call('toggle', $todo->id);
    expect($todo->fresh()->status)->toBe(Todo::PENDING)
        ->and($todo->fresh()->completed_at)->toBeNull();

    Notification::assertSentToTimes($principal, TaskStatusChanged::class, 2);
});

it('refuses an unknown status', function () {
    $principal = userWithRole('principal');
    $teacher = userWithRole('teacher');
    $todo = Todo::factory()->for($teacher)->assignedBy($principal)->create();

    Livewire::actingAs($teacher)
        ->test(TodoList::class)
        ->call('editStatus', $todo->id)
        ->set('statusForm.status', 'cancelled')
        ->call('saveStatus')
        ->assertHasErrors('statusForm.status');

    expect($todo->fresh()->status)->toBe(Todo::PENDING);
});

it('does not let the teacher delete a task somebody gave them', function () {
    $principal = userWithRole('principal');
    $teacher = userWithRole('teacher');
    $todo = Todo::factory()->for($teacher)->assignedBy($principal)->create();

    Livewire::actingAs($teacher)
        ->test(TodoList::class)
        ->set('confirmingDelete', $todo->id)
        ->call('delete')
        ->assertDispatched('toast', variant: 'error');

    expect(Todo::find($todo->id))->not->toBeNull();
});

it('does not let a teacher update somebody else\'s task', function () {
    $principal = userWithRole('principal');
    $todo = Todo::factory()->for(userWithRole('teacher'))->assignedBy($principal)->create();

    Livewire::actingAs(userWithRole('clerk'))
        ->test(TodoList::class)
        ->call('editStatus', $todo->id);
})->throws(ModelNotFoundException::class);

it('shows the principal where each given task stands, and lets them take one back', function () {
    $principal = userWithRole('principal');
    $teacher = userWithRole('teacher', 'Anita Sharma');
    $started = Todo::factory()->for($teacher)->assignedBy($principal)->create([
        'title' => 'Started one', 'status' => Todo::IN_PROGRESS, 'status_note' => 'On it',
    ]);
    Todo::factory()->for($teacher)->assignedBy($principal)->done()->create(['title' => 'Finished one']);
    Todo::factory()->for($teacher)->create(['title' => 'Teacher private task']);

    Livewire::actingAs($principal)
        ->test(TodoList::class)
        ->call('show', 'assigned')
        ->assertSet('view', 'assigned')
        ->assertSee('Started one')
        ->assertSee('In progress')
        ->assertSee('On it')
        ->assertSee('Finished one')
        ->assertDontSee('Teacher private task')
        ->set('confirmingWithdraw', $started->id)
        ->call('withdraw')
        ->assertSet('confirmingWithdraw', null);

    expect(Todo::find($started->id))->toBeNull();
});

it('does not let one principal take back a task another person gave', function () {
    $todo = Todo::factory()->for(userWithRole('teacher'))->assignedBy(userWithRole('principal'))->create();
    $admin = userWithRole('admin');

    Livewire::actingAs($admin)
        ->test(TodoList::class)
        ->set('confirmingWithdraw', $todo->id)
        ->call('withdraw');
})->throws(ModelNotFoundException::class);

it('keeps the "given by you" view away from someone who cannot hand tasks out', function () {
    Livewire::withQueryParams(['view' => 'assigned'])
        ->actingAs(userWithRole('teacher'))
        ->test(TodoList::class)
        ->assertSet('view', 'mine')
        ->call('show', 'assigned')
        ->assertSet('view', 'mine');
});

it('splits a teacher\'s list into "My list" and "Given to you"', function () {
    $principal = userWithRole('principal');
    $teacher = userWithRole('teacher');
    Todo::factory()->for($teacher)->assignedBy($principal)->create(['title' => 'Handed over task']);
    Todo::factory()->for($teacher)->create(['title' => 'Written by me']);

    Livewire::actingAs($teacher)
        ->test(TodoList::class)
        ->assertSet('view', 'mine')
        ->assertSee('My list')
        ->assertSee('Given to you')
        ->assertDontSee('Given by you')
        ->assertSee('Written by me')
        ->assertDontSee('Handed over task')
        ->call('show', 'received')
        ->assertSet('view', 'received')
        ->assertSee('Handed over task')
        ->assertDontSee('Written by me');
});

it('opens straight on "Given to you" from the notification link', function () {
    $principal = userWithRole('principal');
    $teacher = userWithRole('teacher');
    app(TaskService::class)->assign($principal, staffOf($teacher)->id, ['title' => 'From the bell']);

    expect($teacher->notifications()->sole()->data['url'])->toContain('view=received');

    Livewire::withQueryParams(['view' => 'received'])
        ->actingAs($teacher)
        ->test(TodoList::class)
        ->assertSet('view', 'received')
        ->assertSee('From the bell');
});

it('gives the principal no "Given to you" tab', function () {
    Livewire::withQueryParams(['view' => 'received'])
        ->actingAs(userWithRole('principal'))
        ->test(TodoList::class)
        ->assertSet('view', 'mine')
        ->assertSee('Given by you')
        ->assertDontSee('Given to you');
});

// ------------------------------------------------------ figures as links

it('opens the tasks behind each figure, in all three views', function () {
    $principal = userWithRole('principal', 'Maria Thomas');
    $teacher = userWithRole('teacher', 'Anita Sharma');
    $staff = staffOf($teacher);

    $given = fn (string $title, array $extra = []) => Todo::factory()->for($teacher)->create($extra + [
        'title' => $title, 'assigned_by' => $principal->id, 'staff_id' => $staff->id, 'due_on' => today(),
    ]);
    $given('Waiting one');
    $given('Started one', ['status' => Todo::IN_PROGRESS]);
    $given('Finished one', ['status' => Todo::DONE, 'completed_at' => now()]);

    $own = fn (string $title, array $extra = []) => Todo::factory()->for($teacher)->create($extra + ['title' => $title, 'due_on' => today()]);
    $own('Late own', ['due_on' => today()->subDays(2)]);
    $own('Today own');
    $own('Ticked own', ['status' => Todo::DONE, 'completed_at' => now()]);

    $link = fn (array $query) => 'href="'.e(route('todos.index', $query)).'" wire:navigate';

    // Given by you: each figure opens its own slice of what was handed out.
    $screen = Livewire::actingAs($principal)->withQueryParams(['view' => 'assigned'])->test(TodoList::class)
        ->assertSeeHtml($link(['view' => 'assigned', 'only' => 'waiting']))
        ->assertSeeHtml($link(['view' => 'assigned', 'only' => 'started']))
        ->assertSeeHtml($link(['view' => 'assigned', 'only' => 'done']));

    $screen->set('only', 'waiting')->assertSee('Waiting one')->assertDontSee('Started one')->assertDontSee('Finished one')
        ->assertSee('Only the tasks not started yet');
    $screen->set('only', 'started')->assertSee('Started one')->assertDontSee('Waiting one')->assertDontSee('Finished one');
    $screen->set('only', 'done')->assertSee('Finished one')->assertDontSee('Waiting one')->assertDontSee('Started one');

    // Given to you.
    Livewire::actingAs($teacher)->withQueryParams(['view' => 'received'])->test(TodoList::class)
        ->assertSeeHtml($link(['view' => 'received']))
        ->assertSeeHtml($link(['view' => 'received', 'only' => 'started']))
        ->assertSeeHtml($link(['view' => 'received', 'only' => 'done_today']));

    Livewire::actingAs($teacher)->withQueryParams(['view' => 'received', 'only' => 'started'])->test(TodoList::class)
        ->assertSet('only', 'started')
        ->assertSee('Started one')->assertDontSee('Waiting one')->assertDontSee('Finished one')
        ->assertSee('Only the tasks in progress');

    Livewire::actingAs($teacher)->withQueryParams(['view' => 'received', 'only' => 'done_today'])->test(TodoList::class)
        ->assertSee('Finished one')->assertDontSee('Waiting one')->assertDontSee('Ticked own');

    // My list. withQueryParams() stays set for every screen tested after it
    // in this case, so the plain view is asked for by name.
    Livewire::actingAs($teacher)->withQueryParams(['view' => 'mine'])->test(TodoList::class)
        ->assertSeeHtml($link(['view' => 'mine']))
        ->assertSeeHtml($link(['view' => 'mine', 'only' => 'overdue']))
        ->assertSeeHtml($link(['view' => 'mine', 'only' => 'done_today']))
        ->assertDontSee('Only the overdue tasks');

    $mine = Livewire::actingAs($teacher)->withQueryParams(['view' => 'mine', 'only' => 'overdue'])->test(TodoList::class)
        ->assertSee('Late own')->assertDontSee('Today own')->assertDontSee('Ticked own')
        ->assertSee('Only the overdue tasks')->assertSee('Show all');

    // The way back, and a slice never follows you to another view.
    $mine->call('$set', 'only', '')->assertSee('Late own')->assertSee('Today own');
    $mine->set('only', 'overdue')->call('show', 'received')->assertSet('only', '');

    Livewire::actingAs($teacher)->withQueryParams(['view' => 'mine', 'only' => 'done_today'])->test(TodoList::class)
        ->assertSee('Ticked own')->assertDontSee('Late own')->assertDontSee('Finished one');
});

it('ignores a slice the view does not have', function () {
    $teacher = userWithRole('teacher', 'Anita Sharma');
    Todo::factory()->for($teacher)->create(['title' => 'Today own', 'due_on' => today()]);

    Livewire::actingAs($teacher)->withQueryParams(['view' => 'mine', 'only' => 'waiting'])->test(TodoList::class)
        ->assertSet('only', '')
        ->assertSee('Today own');
});
