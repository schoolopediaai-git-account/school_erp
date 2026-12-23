<?php

use App\Livewire\Dashboard;
use App\Livewire\TodoList;
use App\Models\Role;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Livewire;

it('sends a guest to sign in', function () {
    $this->get('/todos')->assertRedirect('/login');
});

it('renders the list for a signed-in user', function () {
    // A role, because an account with none may open nothing but the dashboard.
    $user = User::factory()->create([
        'role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher', 'scope' => 'staff'])->id,
    ]);
    Todo::factory()->for($user)->create(['title' => 'Staff briefing']);

    $this->actingAs($user)
        ->get('/todos')
        ->assertOk()
        ->assertSee('To-do')
        ->assertSee('Staff briefing');
});

it('adds a task with a date, a time and a note', function () {
    $user = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher', 'scope' => 'staff'])->id]);

    Livewire::actingAs($user)
        ->test(TodoList::class)
        ->set('form.title', '  Transport committee ')
        ->set('form.due_on', today()->toDateString())
        ->set('form.due_at', '14:30')
        ->set('form.note', "Principal's office")
        ->call('add')
        ->assertHasNoErrors()
        ->assertSet('form.title', '');

    $todo = $user->todos()->sole();

    expect($todo->title)->toBe('Transport committee')
        ->and($todo->due_on->isToday())->toBeTrue()
        ->and($todo->time())->toBe('14:30')
        ->and($todo->note)->toBe("Principal's office")
        ->and($todo->isDone())->toBeFalse();
});

it('adds a task with nothing but a title', function () {
    $user = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher', 'scope' => 'staff'])->id]);

    Livewire::actingAs($user)
        ->test(TodoList::class)
        ->set('form.title', 'Call the bus vendor')
        ->set('form.due_on', '')
        ->call('add')
        ->assertHasNoErrors();

    expect($user->todos()->sole()->due_on)->toBeNull();
});

it('refuses a task without a title', function () {
    Livewire::actingAs(User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher', 'scope' => 'staff'])->id]))
        ->test(TodoList::class)
        ->set('form.title', '')
        ->call('add')
        ->assertHasErrors(['form.title' => 'required']);
});

it('refuses a time with no date', function () {
    Livewire::actingAs(User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher', 'scope' => 'staff'])->id]))
        ->test(TodoList::class)
        ->set('form.title', 'Meeting')
        ->set('form.due_on', '')
        ->set('form.due_at', '10:00')
        ->call('add')
        ->assertHasErrors(['form.due_on']);
});

it('marks a task done and back again', function () {
    $user = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher', 'scope' => 'staff'])->id]);
    $todo = Todo::factory()->for($user)->create();

    $component = Livewire::actingAs($user)->test(TodoList::class);

    $component->call('toggle', $todo->id);
    expect($todo->fresh()->isDone())->toBeTrue();

    $component->call('toggle', $todo->id);
    expect($todo->fresh()->isDone())->toBeFalse();
});

it('removes a task once confirmed', function () {
    $user = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher', 'scope' => 'staff'])->id]);
    $todo = Todo::factory()->for($user)->create();

    Livewire::actingAs($user)
        ->test(TodoList::class)
        ->set('confirmingDelete', $todo->id)
        ->call('delete')
        ->assertSet('confirmingDelete', null);

    expect(Todo::find($todo->id))->toBeNull();
});

it('never touches somebody else\'s task', function () {
    $other = Todo::factory()->create(['title' => 'Not yours']);

    Livewire::actingAs(User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher', 'scope' => 'staff'])->id]))
        ->test(TodoList::class)
        ->assertDontSee('Not yours')
        ->call('toggle', $other->id);

    expect($other->fresh()->isDone())->toBeFalse();
})->throws(ModelNotFoundException::class);

it('shows today\'s open tasks on the dashboard, and nothing else', function () {
    $user = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher', 'scope' => 'staff'])->id]);
    Todo::factory()->for($user)->create(['title' => 'Due today', 'due_at' => '10:30']);
    Todo::factory()->for($user)->create(['title' => 'Already late', 'due_on' => today()->subDays(2)]);
    Todo::factory()->for($user)->create(['title' => 'Next week', 'due_on' => today()->addWeek()]);
    Todo::factory()->for($user)->done()->create(['title' => 'Finished']);
    Todo::factory()->create(['title' => 'Someone else']);

    Livewire::actingAs($user)
        ->test(Dashboard::class)
        ->assertSee('Due today')
        ->assertSee('10:30')
        ->assertSee('Already late')
        ->assertDontSee('Next week')
        ->assertDontSee('Finished')
        ->assertDontSee('Someone else')
        ->assertSee(route('todos.index'));
});
