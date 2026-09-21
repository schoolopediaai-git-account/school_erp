<?php

use App\Livewire\Communication\Notices;
use App\Livewire\NotificationBell;
use App\Livewire\NotificationCenter;
use App\Models\Role;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Navigation\Menu;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use Livewire\Livewire;

/** A notification row straight in the table, as any module's would be. */
function notice(User $user, string $title, array $extra = [], ?string $readAt = null, ?string $at = null): DatabaseNotification
{
    return DatabaseNotification::create([
        'id' => (string) Str::uuid(),
        'type' => 'App\\Notifications\\TaskAssigned',
        'notifiable_type' => $user->getMorphClass(),
        'notifiable_id' => $user->id,
        'data' => ['title' => $title, 'body' => 'Body of '.$title, 'accent' => 'amber'] + $extra,
        'read_at' => $readAt,
        'created_at' => $at ?? now(),
        'updated_at' => $at ?? now(),
    ]);
}

it('sends a guest to sign in', function () {
    $this->get('/notifications')->assertRedirect('/login');
});

it('opens for any signed-in user, even one with no role', function () {
    $user = User::factory()->create();
    notice($user, 'Welcome aboard');

    $this->actingAs($user)->get('/notifications')
        ->assertOk()
        ->assertSee('Notifications')
        ->assertSee('Welcome aboard');
});

it('shows only unread notifications in the bell, and links to the page', function () {
    $user = User::factory()->create();
    notice($user, 'Still unread');
    notice($user, 'Already read', readAt: now()->toDateTimeString());

    Livewire::actingAs($user)
        ->test(NotificationBell::class)
        ->assertSee('Still unread')
        ->assertDontSee('Already read')
        ->assertSee('See all notifications')
        ->assertSee(route('notifications.index'));
});

it('takes a notification off the bell once it is marked read', function () {
    $user = User::factory()->create();
    $n = notice($user, 'Tick me');

    Livewire::actingAs($user)
        ->test(NotificationBell::class)
        ->assertSee('Tick me')
        ->call('markRead', $n->id)
        ->assertDontSee('Tick me')
        ->assertSee('You are all caught up.')
        ->assertViewHas('unread', 0);
});

it('keeps read ones on the page, and filters to unread', function () {
    $user = User::factory()->create();
    notice($user, 'Fresh one');
    notice($user, 'Old one', readAt: now()->toDateTimeString());

    Livewire::actingAs($user)
        ->test(NotificationCenter::class)
        ->assertSee('Fresh one')
        ->assertSee('Old one')
        ->assertViewHas('total', 2)
        ->assertViewHas('unread', 1)
        ->call('filter', 'unread')
        ->assertSet('show', 'unread')
        ->assertSee('Fresh one')
        ->assertDontSee('Old one');
});

it('marks read, unread and all read from the page', function () {
    $user = User::factory()->create();
    $a = notice($user, 'First');
    $b = notice($user, 'Second');

    $page = Livewire::actingAs($user)->test(NotificationCenter::class);

    $page->call('markRead', $a->id);
    expect($a->fresh()->read_at)->not->toBeNull();

    $page->call('markUnread', $a->id);
    expect($a->fresh()->read_at)->toBeNull();

    $page->call('markAllRead')->assertViewHas('unread', 0);
    expect($user->unreadNotifications()->count())->toBe(0);
});

it('opens a notification, marking it read and going where it points', function () {
    $user = User::factory()->create();
    $n = notice($user, 'Go somewhere', ['url' => '/todos?view=received']);

    Livewire::actingAs($user)
        ->test(NotificationCenter::class)
        ->call('open', $n->id)
        ->assertRedirect('/todos?view=received');

    expect($n->fresh()->read_at)->not->toBeNull();
});

it('removes one, and clears only the read ones', function () {
    $user = User::factory()->create();
    $gone = notice($user, 'Remove me');
    notice($user, 'Read A', readAt: now()->toDateTimeString());
    notice($user, 'Read B', readAt: now()->toDateTimeString());
    $kept = notice($user, 'Unread stays');

    Livewire::actingAs($user)
        ->test(NotificationCenter::class)
        ->call('delete', $gone->id)
        ->set('confirmingClear', true)
        ->call('clearRead')
        ->assertSet('confirmingClear', false)
        ->assertSee('Unread stays')
        ->assertDontSee('Read A');

    expect($user->notifications()->pluck('id')->all())->toBe([$kept->id]);
});

it('groups the page by day', function () {
    $user = User::factory()->create();
    notice($user, 'From today');
    notice($user, 'From yesterday', at: now()->subDay()->toDateTimeString());

    Livewire::actingAs($user)
        ->test(NotificationCenter::class)
        ->assertSeeInOrder(['Today', 'From today', 'Yesterday', 'From yesterday']);
});

it('never touches somebody else\'s notification', function () {
    $owner = User::factory()->create();
    $n = notice($owner, 'Private');

    Livewire::actingAs(User::factory()->create())
        ->test(NotificationCenter::class)
        ->assertDontSee('Private')
        ->call('markRead', $n->id)
        ->call('delete', $n->id);

    expect($n->fresh())->not->toBeNull()
        ->and($n->fresh()->read_at)->toBeNull();
});

it('puts Notifications in the sidebar where Notices was', function () {
    $teacher = User::factory()->create([
        'role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher', 'scope' => 'staff'])->id,
    ]);

    $sections = collect(Menu::sections())->flatten(1);

    expect($sections->pluck('route'))->toContain('notifications.index')
        ->not->toContain('notices.index')
        ->and($sections->firstWhere('route', 'notifications.index')['label'])->toBe('Notifications')
        ->and(Abilities::for($teacher))->toContain('notifications.view', 'notices.view');

    $this->actingAs($teacher)->get('/dashboard')
        ->assertOk()
        ->assertSee(route('notifications.index'));
});

it('shows the notice board on a Notices tab', function () {
    $teacher = User::factory()->create([
        'role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher', 'scope' => 'staff'])->id,
    ]);

    Livewire::actingAs($teacher)
        ->test(NotificationCenter::class)
        ->assertSee('Notices')
        ->call('filter', 'notices')
        ->assertSet('show', 'notices')
        ->assertSeeLivewire(Notices::class)
        ->assertDontSee('Mark all read');

    $this->actingAs($teacher)->get('/notifications?show=notices')
        ->assertOk()
        ->assertSee('On the board');
});

it('hides the Notices tab from a role that may not read notices', function () {
    // No role: nothing but the always-on pages.
    Livewire::withQueryParams(['show' => 'notices'])
        ->actingAs(User::factory()->create())
        ->test(NotificationCenter::class)
        ->assertSet('show', 'all')
        ->assertDontSeeLivewire(Notices::class);
});
