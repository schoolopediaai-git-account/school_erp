<?php

use App\Livewire\NotificationBell;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
| Every new notification pops up once (owner, 2026-11-10 - appointments-plan
| section 6.1): the bell's check() emits what arrived since the page opened,
| never what was already waiting.
*/

function popupNotice(User $user, string $title, array $extra = [], ?Carbon $at = null, ?string $readAt = null): DatabaseNotification
{
    $at ??= now();

    return DatabaseNotification::create([
        'id' => (string) Str::uuid(),
        'type' => 'App\\Notifications\\TaskAssigned',
        'notifiable_type' => $user->getMorphClass(),
        'notifiable_id' => $user->id,
        'data' => ['title' => $title, 'body' => 'Body of '.$title, 'accent' => 'success', 'icon' => 'leave'] + $extra,
        'read_at' => $readAt,
        'created_at' => $at,
        'updated_at' => $at,
    ]);
}

/** The items of the last bell-popups event, or null when none was sent. */
function poppedItems($component): ?array
{
    $found = null;

    foreach ($component->effects['dispatches'] ?? [] as $event) {
        if ($event['name'] === 'bell-popups') {
            $found = $event['params']['items'];
        }
    }

    return $found;
}

afterEach(fn () => Carbon::setTestNow());

it('pops up nothing for unread notifications that were there when the page opened', function () {
    Carbon::setTestNow('2026-11-10 10:00:00');
    $user = User::factory()->create();
    popupNotice($user, 'Yesterday leave', at: now()->subDay());
    popupNotice($user, 'Same second as page load');

    $bell = Livewire::actingAs($user)->test(NotificationBell::class);

    Carbon::setTestNow('2026-11-10 10:00:30');
    $bell->call('check')->assertNotDispatched('bell-popups');

    // A quiet check sends no HTML back - that is what keeps a 30-second poll cheap.
    expect($bell->effects)->not->toHaveKey('html');

    // Still in the panel and the badge, just not popped up.
    Livewire::actingAs($user)->test(NotificationBell::class)
        ->assertSee('Yesterday leave')
        ->assertViewHas('unread', 2);
});

it('pops up a notification that arrives after the page opened, with what the card shows', function () {
    Carbon::setTestNow('2026-11-10 10:00:00');
    $user = User::factory()->create();
    popupNotice($user, 'Old one', at: now()->subHour());

    $bell = Livewire::actingAs($user)->test(NotificationBell::class);

    Carbon::setTestNow('2026-11-10 10:00:20');
    $new = popupNotice($user, 'Asha asked for leave', ['url' => '/leave']);

    $bell->call('check')->assertDispatched('bell-popups');
    $items = poppedItems($bell);

    expect($items)->toHaveCount(1)
        ->and($items[0]['id'])->toBe($new->id)
        ->and($items[0]['title'])->toBe('Asha asked for leave')
        ->and($items[0]['body'])->toBe('Body of Asha asked for leave')
        ->and($items[0]['accent'])->toBe('success')
        ->and($items[0]['url'])->toBeTrue()
        ->and($items[0]['icon'])->toContain('<svg');

    // The badge moved with it.
    $bell->assertSee('Asha asked for leave')->assertViewHas('unread', 2);

    // Once popped, the next check does not pop it again.
    Carbon::setTestNow('2026-11-10 10:00:50');
    $bell->call('check')->assertNotDispatched('bell-popups');
});

it('pops up at most three, the newest, and never a read one', function () {
    Carbon::setTestNow('2026-11-10 10:00:00');
    $user = User::factory()->create();
    $bell = Livewire::actingAs($user)->test(NotificationBell::class);

    foreach (range(1, 5) as $i) {
        popupNotice($user, "Notice {$i}", at: now()->addSeconds($i));
    }
    popupNotice($user, 'Read already', at: now()->addSeconds(9), readAt: now()->toDateTimeString());

    Carbon::setTestNow('2026-11-10 10:00:30');
    $bell->call('check');

    expect(array_column(poppedItems($bell), 'title'))->toBe(['Notice 5', 'Notice 4', 'Notice 3']);
});

it('pops up a second notice from the same second as one already popped', function () {
    Carbon::setTestNow('2026-11-10 10:00:00');
    $user = User::factory()->create();
    $bell = Livewire::actingAs($user)->test(NotificationBell::class);

    Carbon::setTestNow('2026-11-10 10:00:10');
    popupNotice($user, 'First');
    $bell->call('check');
    expect(array_column(poppedItems($bell), 'title'))->toBe(['First']);

    popupNotice($user, 'Second, same second');
    $bell->call('check');
    expect(array_column(poppedItems($bell), 'title'))->toBe(['Second, same second']);
});

it('marks a popped notice read and goes to its page on Open', function () {
    Carbon::setTestNow('2026-11-10 10:00:00');
    $user = User::factory()->create();
    $bell = Livewire::actingAs($user)->test(NotificationBell::class);

    Carbon::setTestNow('2026-11-10 10:00:20');
    $new = popupNotice($user, 'Open me', ['url' => '/notifications']);
    $bell->call('check');

    $bell->call('open', $new->id)->assertRedirect('/notifications');

    expect($new->fresh()->read_at)->not->toBeNull();
});

it('does not open or mark somebody else\'s notice', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $theirs = popupNotice($other, 'Not yours', ['url' => '/notifications']);

    Livewire::actingAs($user)->test(NotificationBell::class)
        ->call('open', $theirs->id)
        ->assertNoRedirect();

    expect($theirs->fresh()->read_at)->toBeNull();
});

it('catches up a notice that landed between two pages, but never one from long ago', function () {
    Carbon::setTestNow('2026-11-10 10:00:00');
    $user = User::factory()->create();
    popupNotice($user, 'Long ago', at: now()->subMinutes(30));
    $between = popupNotice($user, 'Between pages', at: now()->subSeconds(20));

    $bell = Livewire::actingAs($user)->test(NotificationBell::class);

    // The browser asks from a day ago: clamped to two minutes back.
    $bell->call('catchUp', now()->subDay()->toIso8601String());

    expect(array_column(poppedItems($bell), 'id'))->toBe([$between->id]);
});

it('ignores a catch-up time it cannot read', function () {
    $user = User::factory()->create();
    popupNotice($user, 'Waiting', at: now()->subSeconds(5));

    Livewire::actingAs($user)->test(NotificationBell::class)
        ->call('catchUp', 'not a date')
        ->assertNotDispatched('bell-popups');
});

it('keeps the cursor out of the browser\'s hands', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)->test(NotificationBell::class)
        ->set('seenAt', '2000-01-01 00:00:00');
})->throws(CannotUpdateLockedPropertyException::class);

it('wires the popup and the desktop-alert button into the bell', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)->test(NotificationBell::class)
        ->assertSeeHtml('bellWatch(')
        ->assertSeeHtml('@bell-popups.window')
        ->assertSee('Turn on desktop alerts')
        ->assertSee('New notification')
        ->assertSee('Cancel')
        ->assertSee('Open')
        ->assertDontSeeHtml('wire:poll');
});
