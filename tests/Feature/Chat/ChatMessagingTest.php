<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Chat\ChatPage;
use App\Livewire\NotificationBell;
use App\Models\AcademicSession;
use App\Models\Chat\Conversation;
use App\Models\Chat\DeliveryMark;
use App\Models\Chat\Event;
use App\Models\Chat\HiddenMessage;
use App\Models\Chat\Member;
use App\Models\Chat\Message;
use App\Models\Chat\ReadMark;
use App\Models\ChatSetting;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\Chat\ChatDirectory;
use App\Services\Chat\ChatFeed;
use App\Services\Chat\ChatPeople;
use App\Services\Chat\ChatService;
use App\Services\Chat\ChatTyping;
use App\Services\LoginControlService;
use App\Support\Chat\ChatScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
| One-to-one chat on the web (staff-chat-tasks.md Phase 2, C2.1 - C2.17;
| staff-chat-plan.md 5, 6, 8, 10.1): one direct chat per pair, sending with
| no double save, ticks, unread and the top bar's count (muted left out),
| delete and edit within the school's limits, the person's own settings on
| a chat, Message info, the poll, the staff picker, the bell's chat part,
| and 403 for anybody not in the chat or without chat.use.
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

    $this->teacherRole = Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher', 'scope' => 'staff']);
    $this->admin = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'scope' => 'staff'])->id]);

    $this->staff = function (string $first, string $last): User {
        $user = User::factory()->create(['role_id' => $this->teacherRole->id, 'name' => strtolower($first)]);
        Staff::factory()->create(['user_id' => $user->id, 'first_name' => $first, 'middle_name' => null, 'last_name' => $last]);

        return $user;
    };

    $this->meena = ($this->staff)('Meena', 'Sharma');
    $this->ravi = ($this->staff)('Ravi', 'Kumar');
    $this->anil = ($this->staff)('Anil', 'Verma');

    $this->chat = app(ChatService::class);
    $this->feed = app(ChatFeed::class);

    $this->send = fn (User $from, Conversation $to, string $text, ?string $uuid = null) => $this->chat->send($from, $to->id, $text, $uuid ?? (string) Str::uuid());

    // Each person's request reads names and memberships afresh.
    $this->fresh = function () {
        app(ChatScope::class)->forget();
        app(ChatPeople::class)->forget();
    };
});

it('keeps two people to one direct chat, whoever opens it', function () {
    $one = $this->chat->openDirect($this->meena, $this->ravi->id);
    $two = $this->chat->openDirect($this->ravi, $this->meena->id);

    expect($two->id)->toBe($one->id)
        ->and($one->type)->toBe(Conversation::DIRECT)
        ->and($one->direct_key)->toBe(Conversation::directKey($this->meena->id, $this->ravi->id))
        ->and(Member::query()->where('conversation_id', $one->id)->pluck('user_id')->sort()->values()->all())
        ->toBe(collect([$this->meena->id, $this->ravi->id])->sort()->values()->all());

    expect(fn () => $this->chat->openDirect($this->meena, $this->meena->id))->toThrow(DomainRefusal::class);
});

it('will not start a chat with somebody without chat.use', function () {
    app(LoginControlService::class)->setAbility($this->ravi, 'chat.use', false, $this->admin);
    ($this->fresh)();

    expect(fn () => $this->chat->openDirect($this->meena, $this->ravi->id))->toThrow(DomainRefusal::class, 'cannot use chat');
    expect(Conversation::query()->count())->toBe(0);
});

it('sends a message once, however often the same send arrives', function () {
    $c = $this->chat->openDirect($this->meena, $this->ravi->id);
    $uuid = (string) Str::uuid();

    $first = ($this->send)($this->meena, $c, '  Please send the PT marks  ', $uuid);
    $again = ($this->send)($this->meena, $c, 'Please send the PT marks', $uuid);

    expect($again->id)->toBe($first->id)
        ->and($first->body)->toBe('Please send the PT marks')
        ->and(Message::query()->where('conversation_id', $c->id)->count())->toBe(1)
        ->and($c->refresh()->last_message_id)->toBe($first->id);

    // The sender has read their own chat up to their message.
    $mine = Member::query()->where('conversation_id', $c->id)->where('user_id', $this->meena->id)->first();
    expect($mine->last_read_message_id)->toBe($first->id);
});

it('refuses an empty message and one over 4,000 characters', function () {
    $c = $this->chat->openDirect($this->meena, $this->ravi->id);

    expect(fn () => ($this->send)($this->meena, $c, '   '))->toThrow(DomainRefusal::class)
        ->and(fn () => ($this->send)($this->meena, $c, str_repeat('a', 4001)))->toThrow(DomainRefusal::class)
        ->and(($this->send)($this->meena, $c, str_repeat('a', 4000))->id)->toBeInt();
});

it('answers 403 to somebody not in the chat', function () {
    $c = $this->chat->openDirect($this->meena, $this->ravi->id);
    $m = ($this->send)($this->meena, $c, 'Hello');

    expect(fn () => ($this->send)($this->anil, $c, 'Me too'))->toThrow(HttpException::class)
        ->and(fn () => $this->feed->messages($this->anil, $c->id))->toThrow(HttpException::class)
        ->and(fn () => $this->chat->markRead($this->anil, $c->id, $m->id))->toThrow(HttpException::class)
        ->and(fn () => $this->chat->deleteForMe($this->anil, $m->id))->toThrow(HttpException::class);

    Livewire::actingAs($this->anil)->test(ChatPage::class)->call('openChat', $c->id)->assertForbidden();
});

it('shows one grey tick, then two grey, then two blue', function () {
    $c = $this->chat->openDirect($this->meena, $this->ravi->id);
    $m = ($this->send)($this->meena, $c, 'Hello Ravi');
    $tick = fn () => $this->feed->ticks($this->meena, [$c->id])[$c->id];

    // Sent: Ravi has nothing yet.
    expect($m->id > $tick()['delivered'])->toBeTrue();

    // Ravi's page polls: delivered.
    ($this->fresh)();
    $this->feed->poll($this->ravi, 0, null, 0);
    expect($tick()['delivered'])->toBe($m->id)
        ->and($m->id > $tick()['read'])->toBeTrue()
        ->and(DeliveryMark::query()->where('user_id', $this->ravi->id)->value('up_to_message_id'))->toBe($m->id);

    // Ravi opens the chat: read, with the time noted.
    $this->chat->markRead($this->ravi, $c->id, $m->id);
    expect($tick()['read'])->toBe($m->id)
        ->and(ReadMark::query()->where('user_id', $this->ravi->id)->value('up_to_message_id'))->toBe($m->id);

    // Message info says so, with times.
    $info = $this->chat->info($this->meena, $m->id);
    expect($info['read'])->toHaveCount(1)
        ->and($info['read'][0]['user_id'])->toBe($this->ravi->id)
        ->and($info['read'][0]['at'])->not->toBeNull()
        ->and(array_column($info['delivered'], 'user_id'))->toBe([$this->ravi->id])
        ->and($info['delivered'][0]['at'])->not->toBeNull()
        ->and($info['waiting'])->toBe([]);

    // Only for one's own messages.
    expect(fn () => $this->chat->info($this->ravi, $m->id))->toThrow(DomainRefusal::class);
});

it('counts unread per chat and in the top bar, leaving muted chats out of the top bar', function () {
    $withMeena = $this->chat->openDirect($this->meena, $this->ravi->id);
    $withAnil = $this->chat->openDirect($this->anil, $this->ravi->id);

    ($this->send)($this->meena, $withMeena, 'One');
    ($this->send)($this->meena, $withMeena, 'Two');
    $last = ($this->send)($this->anil, $withAnil, 'Three');
    ($this->send)($this->ravi, $withAnil, 'My own never counts');

    expect($this->feed->unreadCounts($this->ravi->id))->toBe([$withMeena->id => 2])
        // Ravi's reply moved his own read pointer past Anil's message.
        ->and($this->feed->badgeCount($this->ravi->id))->toBe(2);

    $this->chat->mute($this->ravi, $withMeena->id, true);
    expect($this->feed->badgeCount($this->ravi->id))->toBe(0)
        // Still unread (bold) in the list.
        ->and(collect($this->feed->conversations($this->ravi))->firstWhere('id', $withMeena->id)['unread'])->toBe(2);

    $this->chat->mute($this->ravi, $withMeena->id, false);
    $this->chat->markRead($this->ravi, $withMeena->id, PHP_INT_MAX);
    expect($this->feed->badgeCount($this->ravi->id))->toBe(0);

    // Mark as unread counts as one until the chat is opened again.
    $this->chat->markUnread($this->ravi, $withAnil->id);
    expect($this->feed->badgeCount($this->ravi->id))->toBe(1);
    $this->chat->markRead($this->ravi, $withAnil->id, $last->id);
    expect($this->feed->badgeCount($this->ravi->id))->toBe(0);
});

it('deletes for everyone only the sender\'s own message, within the hour, keeping the text for the log', function () {
    $c = $this->chat->openDirect($this->meena, $this->ravi->id);
    $m = ($this->send)($this->meena, $c, 'Wrong chat, sorry');

    expect(fn () => $this->chat->deleteForEveryone($this->ravi, $m->id))->toThrow(DomainRefusal::class);

    $this->chat->deleteForEveryone($this->meena, $m->id);
    $m->refresh();

    expect($m->isDeleted())->toBeTrue()
        ->and($m->body)->toBe('Wrong chat, sorry')
        ->and(Event::query()->where('message_id', $m->id)->value('event'))->toBe(Event::MESSAGE_DELETED);

    // The screen never gets the text back.
    ($this->fresh)();
    $shown = $this->feed->messages($this->ravi, $c->id)['messages'][0];
    expect($shown['deleted'])->toBeTrue()->and($shown['body'])->toBeNull();

    // Past the hour: refused.
    $late = ($this->send)($this->meena, $c, 'Old news');
    $this->travel(61)->minutes();
    expect(fn () => $this->chat->deleteForEveryone($this->meena, $late->id))->toThrow(DomainRefusal::class, 'within 1 hour');
});

it('turns delete for everyone off when the school sets it to 0', function () {
    ChatSetting::current()->forceFill(['delete_minutes' => 0])->save();
    $c = $this->chat->openDirect($this->meena, $this->ravi->id);
    $m = ($this->send)($this->meena, $c, 'Hello');

    expect(fn () => $this->chat->deleteForEveryone($this->meena, $m->id))->toThrow(DomainRefusal::class, 'turned off');
});

it('deletes for me only from my own screen', function () {
    $c = $this->chat->openDirect($this->meena, $this->ravi->id);
    $m = ($this->send)($this->meena, $c, 'Private note');

    $this->chat->deleteForMe($this->ravi, $m->id);
    $this->chat->deleteForMe($this->ravi, $m->id); // twice is one row

    expect(HiddenMessage::query()->count())->toBe(1)
        ->and($this->feed->messages($this->ravi, $c->id)['messages'])->toBe([])
        ->and($this->feed->messages($this->meena, $c->id)['messages'])->toHaveCount(1)
        ->and($m->refresh()->isDeleted())->toBeFalse();
});

it('changes a message within 15 minutes, with the old text in the log', function () {
    $c = $this->chat->openDirect($this->meena, $this->ravi->id);
    $m = ($this->send)($this->meena, $c, 'Meeting at 10');

    expect(fn () => $this->chat->edit($this->ravi, $m->id, 'Hacked'))->toThrow(DomainRefusal::class);

    $this->chat->edit($this->meena, $m->id, 'Meeting at 11');

    expect($m->refresh()->body)->toBe('Meeting at 11')
        ->and($m->edited_at)->not->toBeNull()
        ->and(Event::query()->where('message_id', $m->id)->where('event', Event::MESSAGE_EDITED)->first()->details)->toBe(['old' => 'Meeting at 10']);

    $this->travel(16)->minutes();
    expect(fn () => $this->chat->edit($this->meena, $m->id, 'Meeting at 12'))->toThrow(DomainRefusal::class, 'within 15 minutes');
});

it('clears a chat from my screen only, and pins it', function () {
    $c = $this->chat->openDirect($this->meena, $this->ravi->id);
    ($this->send)($this->meena, $c, 'One');
    ($this->send)($this->ravi, $c, 'Two');

    $this->chat->clear($this->ravi, $c->id);
    expect($this->feed->messages($this->ravi, $c->id)['messages'])->toBe([])
        ->and($this->feed->messages($this->meena, $c->id)['messages'])->toHaveCount(2);

    $after = ($this->send)($this->meena, $c, 'Three');
    expect(array_column($this->feed->messages($this->ravi, $c->id)['messages'], 'id'))->toBe([$after->id]);

    $this->chat->pin($this->ravi, $c->id, true);
    expect(collect($this->feed->conversations($this->ravi))->firstWhere('id', $c->id)['pinned'])->toBeTrue();
});

it('loads 50 messages at a time, oldest first, with a reply quoting its message', function () {
    $c = $this->chat->openDirect($this->meena, $this->ravi->id);
    $ids = [];
    foreach (range(1, 60) as $i) {
        $ids[] = ($this->send)($this->meena, $c, "Message {$i}")->id;
    }
    $reply = $this->chat->send($this->ravi, $c->id, 'Got it', (string) Str::uuid(), $ids[0]);

    $page = $this->feed->messages($this->ravi, $c->id);
    expect($page['messages'])->toHaveCount(50)
        ->and($page['has_more'])->toBeTrue()
        ->and(end($page['messages'])['id'])->toBe($reply->id)
        ->and(end($page['messages'])['reply']['body'])->toBe('Message 1');

    $older = $this->feed->messages($this->ravi, $c->id, $page['messages'][0]['id']);
    expect($older['messages'])->toHaveCount(11)->and($older['has_more'])->toBeFalse();

    // A reply must quote a message of the same chat.
    $other = $this->chat->openDirect($this->anil, $this->ravi->id);
    expect(fn () => $this->chat->send($this->ravi, $other->id, 'Hmm', (string) Str::uuid(), $ids[1]))->toThrow(DomainRefusal::class);
});

it('answers the poll with new messages, ticks, unread and typing', function () {
    $c = $this->chat->openDirect($this->meena, $this->ravi->id);
    $cursor = $this->feed->cursor($this->ravi);
    $m = ($this->send)($this->meena, $c, 'Are you there?');
    app(ChatTyping::class)->typing($c->id, $this->meena->id);

    $answer = $this->actingAs($this->ravi)->getJson(route('chat.poll', [
        'after' => $cursor['after'], 'since' => $cursor['since'], 'ev' => $cursor['ev'], 'open' => $c->id,
    ]))->assertOk()->json();

    expect($answer['after'])->toBe($m->id)
        ->and(array_column($answer['messages'], 'body'))->toBe(['Are you there?'])
        ->and($answer['unread'][(string) $c->id])->toBe(1)
        ->and($answer['badge'])->toBe(1)
        ->and($answer['typing'])->toBe(['Meena Sharma'])
        ->and(array_column($answer['conversations'], 'id'))->toBe([$c->id]);

    // Asking was receiving: Meena now sees two grey ticks.
    expect(Member::query()->where('conversation_id', $c->id)->where('user_id', $this->ravi->id)->value('last_delivered_message_id'))->toBe($m->id);

    // An edit reaches the other side through the log cursor.
    $this->chat->edit($this->meena, $m->id, 'Are you free?');
    $next = $this->actingAs($this->ravi)->getJson(route('chat.poll', [
        'after' => $answer['after'], 'since' => $answer['now'], 'ev' => $answer['ev'], 'open' => $c->id,
    ]))->assertOk()->json();
    expect($next['messages'])->toBe([])
        ->and($next['updated'][0]['body'])->toBe('Are you free?')
        ->and($next['updated'][0]['edited'])->toBeTrue();
});

it('says 403 on the page and the poll without chat.use', function () {
    app(LoginControlService::class)->setAbility($this->ravi, 'chat.use', false, $this->admin);

    $this->actingAs($this->ravi)->get(route('chat.index'))->assertForbidden();
    $this->actingAs($this->ravi)->getJson(route('chat.poll'))->assertForbidden();
});

it('sends from the Chat page, saves once, and opens a chat as read', function () {
    $c = $this->chat->openDirect($this->meena, $this->ravi->id);
    ($this->send)($this->meena, $c, 'Hello');
    $uuid = (string) Str::uuid();

    $page = Livewire::actingAs($this->ravi)->test(ChatPage::class)->assertSee('Search chats');

    $opened = $page->call('openChat', $c->id, true)->effects['returns'][0];
    expect($opened['messages'][0]['body'])->toBe('Hello')
        ->and($opened['badge'])->toBe(0)
        ->and($opened['conversation']['title'])->toBe('Meena Sharma');

    $sent = $page->call('send', $c->id, 'Hi Meena', $uuid, null)->effects['returns'][0];
    $page->call('send', $c->id, 'Hi Meena', $uuid, null);

    expect($sent['message']['body'])->toBe('Hi Meena')
        ->and($sent['message']['mine'])->toBeTrue()
        ->and(Message::query()->where('sender_id', $this->ravi->id)->count())->toBe(1);

    $tooLong = $page->call('send', $c->id, str_repeat('x', 4001), (string) Str::uuid(), null)->effects['returns'][0];
    expect($tooLong['error'])->toContain('4,000');
});

it('opens a new chat from the staff picker, which lists only staff who may chat', function () {
    app(LoginControlService::class)->setAbility($this->anil, 'chat.use', false, $this->admin);
    ($this->fresh)();

    $found = app(ChatDirectory::class)->search($this->meena);
    expect(array_column($found['people'], 'name'))->toBe(['Ravi Kumar']);

    $blocked = ($this->staff)('Bina', 'Rao');
    $blocked->forceFill(['blocked_at' => now()])->save();
    ($this->fresh)();
    expect(array_column(app(ChatDirectory::class)->search($this->meena, 'bina')['people'], 'name'))->toBe([]);

    Livewire::actingAs($this->meena)->test(ChatPage::class)
        ->call('startNew')
        ->assertSee('Ravi Kumar')
        ->assertDontSee('Anil Verma')
        ->call('startChat', $this->ravi->id)
        ->assertDispatched('chat-start')
        ->assertSet('picking', false);

    expect(Conversation::query()->where('direct_key', Conversation::directKey($this->meena->id, $this->ravi->id))->exists())->toBeTrue();
});

it('shows Message info in a drawer for one\'s own message', function () {
    $c = $this->chat->openDirect($this->meena, $this->ravi->id);
    $m = ($this->send)($this->meena, $c, 'Seen?');
    $this->chat->markRead($this->ravi, $c->id, $m->id);

    Livewire::actingAs($this->meena)->test(ChatPage::class)
        ->call('showInfo', $m->id)
        ->assertSet('infoId', $m->id)
        ->assertSee('Read by')
        ->assertSee('Ravi Kumar');
});

it('gives the bell the chat count and a popup for a new message', function () {
    $c = $this->chat->openDirect($this->meena, $this->ravi->id);

    $bell = Livewire::actingAs($this->ravi)->test(NotificationBell::class);
    ($this->send)($this->meena, $c, 'Fees meeting at 3');

    $bell->call('check')
        ->assertDispatched('chat-unread', count: 1)
        ->assertDispatched('bell-popups', fn ($name, $params) => $params['items'][0]['kind'] === 'chat'
            && $params['items'][0]['title'] === 'Meena Sharma'
            && $params['items'][0]['body'] === 'Fees meeting at 3');

    // Muted: no popup, and not in the count.
    $this->chat->mute($this->ravi, $c->id, true);
    ($this->send)($this->meena, $c, 'Again');
    $bell->call('check')
        ->assertDispatched('chat-unread', count: 0)
        ->assertNotDispatched('bell-popups');
});

it('shows the top bar chat icon only with chat.use', function () {
    $this->actingAs($this->ravi)->get('/dashboard')->assertOk()->assertSee('data-topbar-chat', false);

    app(LoginControlService::class)->setAbility($this->ravi, 'chat.use', false, $this->admin);
    $this->actingAs($this->ravi)->get('/dashboard')->assertOk()->assertDontSee('data-topbar-chat', false);
});

it('never hands out another pair\'s chat through the poll, whatever chat id is asked for', function () {
    $c = $this->chat->openDirect($this->meena, $this->ravi->id);
    ($this->send)($this->meena, $c, 'Between us two');

    $answer = $this->actingAs($this->anil)->getJson(route('chat.poll', ['after' => 0, 'open' => $c->id, 'typing' => $c->id]))
        ->assertOk()->json();

    expect($answer['messages'])->toBe([])
        ->and($answer['conversations'])->toBe([])
        ->and($answer['badge'])->toBe(0)
        ->and(app(ChatTyping::class)->who($c->id, 0))->toBe([]);
});

it('refuses every Chat page action once chat.use is taken away mid-session', function () {
    $c = $this->chat->openDirect($this->meena, $this->ravi->id);
    $m = ($this->send)($this->meena, $c, 'Hello');

    $page = Livewire::actingAs($this->ravi)->test(ChatPage::class);
    app(LoginControlService::class)->setAbility($this->ravi, 'chat.use', false, $this->admin);
    ($this->fresh)();

    $page->call('send', $c->id, 'Still here?', (string) Str::uuid(), null)->assertForbidden();
    expect(Message::query()->where('sender_id', $this->ravi->id)->count())->toBe(0);

    ($this->fresh)();
    expect(fn () => $this->chat->markRead($this->ravi, $c->id, $m->id))->toThrow(HttpException::class);
});
