<?php

use App\Livewire\Dashboard;
use App\Livewire\NotificationBell;
use App\Livewire\TodoList;
use App\Models\Role;
use App\Models\Todo;
use App\Models\User;
use App\Notifications\TaskAssigned;
use App\Notifications\TaskStatusChanged;
use App\Services\TaskService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

function userWithRole(string $code, string $name = 'Someone'): User
{
    $scope = $code === 'super_admin' ? 'system' : 'staff';

    return User::factory()->create([
        'name' => $name,
        'role_id' => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope])->id,
    ]);
}

it('lets the principal give a task to a teacher, who is notified', function () {
    Notification::fake();
    $principal = userWithRole('principal', 'Maria Thomas');
    $teacher = userWithRole('teacher', 'Anita Sharma');

    Livewire::actingAs($principal)
        ->test(TodoList::class)
        ->set('form.assign_to', (string) $teacher->id)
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
        ->set('form.assign_to', (string) $other->id)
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
    $student = User::factory()->create([
        'role_id' => Role::firstOrCreate(['code' => 'student'], ['name' => 'Student', 'scope' => 'student'])->id,
    ]);

    $ids = app(TaskService::class)->assignees($principal)->pluck('id')->all();

    expect($ids)->toContain($teacher->id, $clerk->id)
        ->not->toContain($principal->id, $admin->id, $student->id);

    Livewire::actingAs($principal)
        ->test(TodoList::class)
        ->set('form.assign_to', (string) $admin->id)
        ->set('form.title', 'Nope')
        ->call('add')
        ->assertHasErrors('form.assign_to');
});

it('puts a task given to a teacher on their dashboard, dated or not, and in their bell', function () {
    $principal = userWithRole('principal', 'Maria Thomas');
    $teacher = userWithRole('teacher', 'Anita Sharma');

    app(TaskService::class)->assign($principal, $teacher->id, ['title' => 'Prepare the assembly talk']);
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
    app(TaskService::class)->assign($principal, $teacher->id, ['title' => 'From the bell']);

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
