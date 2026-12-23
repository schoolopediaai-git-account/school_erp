<?php

use App\Models\AcademicSession;
use App\Models\Chat\Conversation;
use App\Models\Chat\DeliveryMark;
use App\Models\Chat\HiddenMessage;
use App\Models\Chat\Member;
use App\Models\Chat\Message;
use App\Models\ChatSetting;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\Chat\ChatPeople;
use App\Services\Chat\ChatPush;
use App\Services\Chat\ChatService;
use App\Services\LoginControlService;
use App\Support\Access\Abilities;
use App\Support\Chat\ChatScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Push\Push;
use App\Support\Push\PushMessage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/*
| /api/v1/chat for the mobile app (staff-chat-tasks.md C5.1 - C5.3;
| staff-chat-plan.md 8.2, 12): every endpoint behind a staff token with
| chat.use, parents and strangers refused, the same rules as the Chat page
| (one save per client_uuid, edit / delete limits, pages of 50), ticks
| through read and delivered, and the push on a new message - not to the
| sender, not to a muted chat, not to somebody without chat.use.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->teacherRole = Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher', 'scope' => 'staff']);
    $this->parentRole = Role::firstOrCreate(['code' => 'parent'], ['name' => 'Parent', 'scope' => 'parent']);
    $this->admin = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'scope' => 'staff'])->id]);

    $this->staff = function (string $first, string $last): User {
        $user = User::factory()->create(['role_id' => $this->teacherRole->id, 'name' => strtolower($first)]);
        Staff::factory()->create(['user_id' => $user->id, 'first_name' => $first, 'middle_name' => null, 'last_name' => $last]);

        return $user;
    };

    $this->meena = ($this->staff)('Meena', 'Sharma');
    $this->ravi = ($this->staff)('Ravi', 'Kumar');
    $this->anil = ($this->staff)('Anil', 'Verma');

    // A fresh request for each person: memberships and names read afresh.
    $this->as = function (User $user, ?array $abilities = null): void {
        app(ChatScope::class)->forget();
        app(ChatPeople::class)->forget();
        Sanctum::actingAs($user, $abilities ?? ['chat.use']);
    };

    $this->chat = app(ChatService::class);
    $this->direct = fn (User $a, User $b) => $this->chat->openDirect($a, $b->id);
    $this->say = function (User $from, Conversation $to, string $text): Message {
        app(ChatScope::class)->forget();

        return $this->chat->send($from, $to->id, $text, (string) Str::uuid());
    };

    // Push on, with a fake that keeps what would have gone to the phones.
    $this->pushed = new ArrayObject;
    $pushed = $this->pushed;
    app()->instance(Push::class, new class($pushed) extends Push
    {
        public function __construct(private ArrayObject $sent) {}

        public function enabled(): bool
        {
            return true;
        }

        public function queue(array $messages): void
        {
            foreach ($messages as $message) {
                $this->sent->append($message);
            }
        }
    });
});

// ------------------------------------------------------------ who may

it('refuses a request without a token', function () {
    $this->getJson('/api/v1/chat/conversations')->assertUnauthorized();
});

it('refuses a token without chat.use, naming the ability', function () {
    ($this->as)($this->meena, ['students.view']);

    $this->getJson('/api/v1/chat/conversations')->assertForbidden()->assertJsonPath('code', 'missing_ability');
    $this->getJson('/api/v1/chat/poll')->assertForbidden();
    $this->getJson('/api/v1/chat/staff')->assertForbidden();
});

it('refuses a parent, even with a token claiming chat.use', function () {
    $parent = User::factory()->create(['role_id' => $this->parentRole->id]);

    expect(Abilities::for($parent))->not->toContain('chat.use');

    ($this->as)($parent, Abilities::for($parent) ?: ['dashboard.view']);
    $this->getJson('/api/v1/chat/conversations')->assertForbidden();

    ($this->as)($parent, ['chat.use']);
    $this->getJson('/api/v1/chat/conversations')->assertForbidden();
    $this->postJson('/api/v1/chat/conversations/direct', ['user_id' => $this->meena->id])->assertForbidden();
    $this->getJson('/api/v1/chat/poll')->assertForbidden();
});

it('refuses a member of staff whose chat.use was taken away, though the token still says it', function () {
    $c = ($this->direct)($this->meena, $this->ravi);
    app(LoginControlService::class)->setAbility($this->meena, 'chat.use', false, $this->admin);

    ($this->as)($this->meena);
    $this->getJson("/api/v1/chat/conversations/{$c->id}/messages")->assertForbidden();
    $this->postJson("/api/v1/chat/conversations/{$c->id}/messages", ['body' => 'Hi', 'client_uuid' => (string) Str::uuid()])->assertForbidden();
});

it('gives a signed-in teacher a token that holds chat.use', function () {
    expect(Abilities::for($this->meena))->toContain('chat.use');
});

it('refuses every chat endpoint to somebody not in the chat', function () {
    $c = ($this->direct)($this->meena, $this->ravi);
    $m = ($this->say)($this->meena, $c, 'Private');

    ($this->as)($this->anil);
    $this->getJson("/api/v1/chat/conversations/{$c->id}")->assertForbidden();
    $this->getJson("/api/v1/chat/conversations/{$c->id}/messages")->assertForbidden();
    $this->getJson("/api/v1/chat/conversations/{$c->id}/messages?after=0")->assertForbidden();
    $this->postJson("/api/v1/chat/conversations/{$c->id}/messages", ['body' => 'Hi', 'client_uuid' => (string) Str::uuid()])->assertForbidden();
    $this->postJson("/api/v1/chat/conversations/{$c->id}/read", ['up_to' => $m->id])->assertForbidden();
    $this->postJson("/api/v1/chat/conversations/{$c->id}/mute", ['on' => true])->assertForbidden();
    $this->postJson("/api/v1/chat/conversations/{$c->id}/pin", ['on' => true])->assertForbidden();
    $this->postJson("/api/v1/chat/conversations/{$c->id}/unread", ['on' => true])->assertForbidden();
    $this->postJson("/api/v1/chat/conversations/{$c->id}/clear")->assertForbidden();
    $this->getJson("/api/v1/chat/messages/{$m->id}/info")->assertForbidden();
    $this->patchJson("/api/v1/chat/messages/{$m->id}", ['body' => 'Changed'])->assertForbidden();
    $this->deleteJson("/api/v1/chat/messages/{$m->id}?for=me")->assertForbidden();
    $this->deleteJson("/api/v1/chat/messages/{$m->id}?for=everyone")->assertForbidden();

    expect($m->refresh()->body)->toBe('Private')
        ->and(HiddenMessage::query()->count())->toBe(0);

    // Delivered quietly skips a chat the person is not in.
    $this->postJson('/api/v1/chat/delivered', ['deliveries' => [['conversation_id' => $c->id, 'message_id' => $m->id]]])->assertNoContent();
    expect(Member::query()->where('conversation_id', $c->id)->where('user_id', $this->anil->id)->exists())->toBeFalse();
});

// ------------------------------------------------------------ list and direct

it('lists my chats with the last message, unread count and badge, pinned first', function () {
    $withRavi = ($this->direct)($this->meena, $this->ravi);
    $withAnil = ($this->direct)($this->meena, $this->anil);
    ($this->say)($this->ravi, $withRavi, 'First');
    ($this->say)($this->anil, $withAnil, 'Newer');

    ($this->as)($this->meena);
    $list = $this->getJson('/api/v1/chat/conversations')->assertOk()
        ->assertJsonPath('meta.badge', 2)
        ->assertJsonStructure(['data' => [['id', 'type', 'title', 'unread', 'last', 'ticks', 'muted', 'pinned', 'can_send']], 'meta' => ['badge', 'cursor' => ['after', 'ev', 'since']]])
        ->json('data');

    expect(array_column($list, 'id'))->toBe([$withAnil->id, $withRavi->id])
        ->and($list[0]['title'])->toBe('Anil Verma')
        ->and($list[0]['last']['text'])->toBe('Newer')
        ->and($list[0]['unread'])->toBe(1);

    $this->postJson("/api/v1/chat/conversations/{$withRavi->id}/pin", ['on' => true])->assertOk()->assertJsonPath('data.pinned', true);
    expect(array_column($this->getJson('/api/v1/chat/conversations')->json('data'), 'id'))->toBe([$withRavi->id, $withAnil->id]);

    $this->getJson("/api/v1/chat/conversations/{$withRavi->id}")->assertOk()->assertJsonPath('data.title', 'Ravi Kumar');
});

it('opens a direct chat once per pair: 201 the first time, 200 after', function () {
    ($this->as)($this->meena);
    $id = $this->postJson('/api/v1/chat/conversations/direct', ['user_id' => $this->ravi->id])->assertCreated()->assertJsonPath('data.type', 'direct')->json('data.id');

    ($this->as)($this->ravi);
    $this->postJson('/api/v1/chat/conversations/direct', ['user_id' => $this->meena->id])->assertOk()->assertJsonPath('data.id', $id);

    expect(Conversation::query()->count())->toBe(1);
});

it('refuses a direct chat with myself, with nobody, or with somebody without chat', function () {
    app(LoginControlService::class)->setAbility($this->anil, 'chat.use', false, $this->admin);

    ($this->as)($this->meena);
    $this->postJson('/api/v1/chat/conversations/direct', ['user_id' => $this->meena->id])->assertStatus(422)->assertJsonPath('code', 'domain_refusal');
    $this->postJson('/api/v1/chat/conversations/direct', [])->assertStatus(422)->assertJsonValidationErrors('user_id');
    $this->postJson('/api/v1/chat/conversations/direct', ['user_id' => $this->anil->id])->assertStatus(422)->assertJsonPath('message', 'Anil Verma cannot use chat.');

    expect(Conversation::query()->count())->toBe(0);
});

// ------------------------------------------------------------ messages

it('sends once per client_uuid: 201 then 200 with the same message', function () {
    $c = ($this->direct)($this->meena, $this->ravi);
    $uuid = (string) Str::uuid();

    ($this->as)($this->meena);
    $first = $this->postJson("/api/v1/chat/conversations/{$c->id}/messages", ['body' => '  PT marks please  ', 'client_uuid' => $uuid])
        ->assertCreated()
        ->assertJsonPath('data.body', 'PT marks please')
        ->assertJsonPath('data.mine', true)
        ->assertJsonPath('data.client_uuid', $uuid)
        ->json('data.id');

    $this->postJson("/api/v1/chat/conversations/{$c->id}/messages", ['body' => 'PT marks please', 'client_uuid' => $uuid])
        ->assertOk()->assertJsonPath('data.id', $first);

    expect(Message::query()->where('conversation_id', $c->id)->count())->toBe(1);
});

it('refuses a bad send with the reason', function () {
    $c = ($this->direct)($this->meena, $this->ravi);
    ($this->as)($this->meena);
    $url = "/api/v1/chat/conversations/{$c->id}/messages";

    $this->postJson($url, ['body' => '', 'client_uuid' => (string) Str::uuid()])->assertStatus(422)->assertJsonValidationErrors('body');
    $this->postJson($url, ['body' => '   ', 'client_uuid' => (string) Str::uuid()])->assertStatus(422)->assertJsonValidationErrors('body');
    $this->postJson($url, ['body' => str_repeat('a', 4001), 'client_uuid' => (string) Str::uuid()])->assertStatus(422)->assertJsonValidationErrors('body');
    $this->postJson($url, ['body' => 'Hi', 'client_uuid' => 'not-a-uuid'])->assertStatus(422)->assertJsonValidationErrors('client_uuid');
    $this->postJson($url, ['body' => 'Hi'])->assertStatus(422)->assertJsonValidationErrors('client_uuid');
    $this->postJson($url, ['body' => 'Hi', 'client_uuid' => (string) Str::uuid(), 'reply_to_id' => 999999])->assertStatus(422)->assertJsonValidationErrors('reply_to_id');

    expect(Message::query()->count())->toBe(0);
});

it('sends a reply carrying a quote of what it answers', function () {
    $c = ($this->direct)($this->meena, $this->ravi);
    $q = ($this->say)($this->ravi, $c, 'When is the meeting?');

    ($this->as)($this->meena);
    $this->postJson("/api/v1/chat/conversations/{$c->id}/messages", ['body' => 'At 3', 'client_uuid' => (string) Str::uuid(), 'reply_to_id' => $q->id])
        ->assertCreated()
        ->assertJsonPath('data.reply.id', $q->id)
        ->assertJsonPath('data.reply.body', 'When is the meeting?');
});

it('pages messages 50 at a time: newest, before, and after', function () {
    $c = ($this->direct)($this->meena, $this->ravi);
    $ids = [];
    foreach (range(1, 120) as $n) {
        $ids[] = Message::create(['conversation_id' => $c->id, 'sender_id' => $this->ravi->id, 'type' => Message::TEXT, 'body' => "Line {$n}", 'created_at' => now()])->id;
    }
    Conversation::query()->whereKey($c->id)->update(['last_message_id' => end($ids), 'last_message_at' => now()]);

    ($this->as)($this->meena);
    $newest = $this->getJson("/api/v1/chat/conversations/{$c->id}/messages")->assertOk()
        ->assertJsonCount(50, 'data')->assertJsonPath('meta.has_more', true)->json('data');
    expect($newest[0]['id'])->toBe($ids[70])->and(end($newest)['id'])->toBe($ids[119]);

    $older = $this->getJson("/api/v1/chat/conversations/{$c->id}/messages?before={$ids[70]}")->assertOk()
        ->assertJsonCount(50, 'data')->assertJsonPath('meta.has_more', true)->json('data');
    expect($older[0]['id'])->toBe($ids[20])->and(end($older)['id'])->toBe($ids[69]);

    $oldest = $this->getJson("/api/v1/chat/conversations/{$c->id}/messages?before={$ids[20]}")->assertOk()
        ->assertJsonCount(20, 'data')->assertJsonPath('meta.has_more', false);

    $after = $this->getJson("/api/v1/chat/conversations/{$c->id}/messages?after={$ids[9]}")->assertOk()
        ->assertJsonCount(50, 'data')->assertJsonPath('meta.has_more', true)->json('data');
    expect($after[0]['id'])->toBe($ids[10]);

    $this->getJson("/api/v1/chat/conversations/{$c->id}/messages?after={$ids[100]}")->assertOk()
        ->assertJsonCount(19, 'data')->assertJsonPath('meta.has_more', false);

    $this->getJson("/api/v1/chat/conversations/{$c->id}/messages?after=1&before=5")->assertStatus(422);

    // Handed out is received: Ravi's messages are delivered to Meena now.
    expect(Member::query()->where('conversation_id', $c->id)->where('user_id', $this->meena->id)->value('last_delivered_message_id'))->toBe($ids[119]);
});

it('leaves out of "after" what I deleted for me and what came before Clear chat', function () {
    $c = ($this->direct)($this->meena, $this->ravi);
    $a = ($this->say)($this->ravi, $c, 'One');
    $this->chat->clear($this->meena, $c->id);
    $b = ($this->say)($this->ravi, $c, 'Two');
    $d = ($this->say)($this->ravi, $c, 'Three');
    app(ChatScope::class)->forget();
    $this->chat->deleteForMe($this->meena, $b->id);

    ($this->as)($this->meena);
    $got = $this->getJson("/api/v1/chat/conversations/{$c->id}/messages?after=0")->assertOk()->json('data');
    expect(array_column($got, 'id'))->toBe([$d->id]);

    $got = $this->getJson("/api/v1/chat/conversations/{$c->id}/messages")->assertOk()->json('data');
    expect(array_column($got, 'id'))->toBe([$d->id])
        ->and($a->id)->toBeLessThan($d->id);
});

// ------------------------------------------------------------ ticks

it('moves the ticks with delivered and read, and Message info shows who and when', function () {
    $c = ($this->direct)($this->meena, $this->ravi);
    $m = ($this->say)($this->meena, $c, 'Did you get this?');

    ($this->as)($this->meena);
    $this->getJson("/api/v1/chat/messages/{$m->id}/info")->assertOk()
        ->assertJsonCount(0, 'data.read')->assertJsonCount(0, 'data.delivered')
        ->assertJsonPath('data.waiting.0.name', 'Ravi Kumar');
    $this->getJson("/api/v1/chat/conversations/{$c->id}/messages")->assertJsonPath('meta.ticks.delivered', 0);

    // Ravi's phone got a push and says so: ✓✓ grey.
    ($this->as)($this->ravi);
    $this->postJson('/api/v1/chat/delivered', ['deliveries' => [['conversation_id' => $c->id, 'message_id' => $m->id]]])->assertNoContent();
    expect(DeliveryMark::query()->where('user_id', $this->ravi->id)->count())->toBe(1);

    ($this->as)($this->meena);
    $this->getJson("/api/v1/chat/conversations/{$c->id}/messages")->assertJsonPath('meta.ticks.delivered', $m->id)->assertJsonPath('meta.ticks.read', 0);
    $this->getJson("/api/v1/chat/messages/{$m->id}/info")->assertJsonCount(1, 'data.delivered')->assertJsonCount(0, 'data.read');

    // Ravi opens the chat: ✓✓ blue, and his unread is gone.
    ($this->as)($this->ravi);
    $this->getJson('/api/v1/chat/conversations')->assertJsonPath('meta.badge', 1);
    $this->postJson("/api/v1/chat/conversations/{$c->id}/read", ['up_to' => $m->id])->assertOk()
        ->assertJsonPath('data.unread', 0)->assertJsonPath('meta.badge', 0);

    ($this->as)($this->meena);
    $this->getJson("/api/v1/chat/conversations/{$c->id}/messages")->assertJsonPath('meta.ticks.read', $m->id);
    $info = $this->getJson("/api/v1/chat/messages/{$m->id}/info")->assertOk()->json('data');
    expect($info['read'][0]['user_id'])->toBe($this->ravi->id)
        ->and($info['read'][0]['at'])->not->toBeNull()
        ->and($info['waiting'])->toBe([]);

    // Info is for my own messages only.
    ($this->as)($this->ravi);
    $this->getJson("/api/v1/chat/messages/{$m->id}/info")->assertStatus(422);
});

it('validates the delivered report', function () {
    ($this->as)($this->meena);
    $this->postJson('/api/v1/chat/delivered', [])->assertStatus(422)->assertJsonValidationErrors('deliveries');
    $this->postJson('/api/v1/chat/delivered', ['deliveries' => [['conversation_id' => 'x']]])->assertStatus(422);
});

it('polls: new messages, delivered on the way, unread and badge', function () {
    $c = ($this->direct)($this->meena, $this->ravi);

    ($this->as)($this->ravi);
    $cursor = $this->getJson('/api/v1/chat/conversations')->json('meta.cursor');

    $m = ($this->say)($this->meena, $c, 'New one');

    ($this->as)($this->ravi);
    $answer = $this->getJson('/api/v1/chat/poll?'.http_build_query(['after' => $cursor['after'], 'since' => $cursor['since'], 'ev' => $cursor['ev'], 'open' => $c->id]))
        ->assertOk()->json('data');

    expect($answer['after'])->toBe($m->id)
        ->and($answer['messages'][0]['body'])->toBe('New one')
        ->and($answer['badge'])->toBe(1)
        ->and($answer['unread'][(string) $c->id] ?? $answer['unread'][$c->id])->toBe(1)
        ->and($answer['conversations'][0]['id'])->toBe($c->id);

    expect(Member::query()->where('conversation_id', $c->id)->where('user_id', $this->ravi->id)->value('last_delivered_message_id'))->toBe($m->id);

    $this->getJson('/api/v1/chat/poll?after=-1')->assertStatus(422);
});

// ------------------------------------------------------------ edit and delete

it('edits my own message within the limit, and not someone else\'s', function () {
    $c = ($this->direct)($this->meena, $this->ravi);
    $m = ($this->say)($this->meena, $c, 'Meeting at 2');

    ($this->as)($this->ravi);
    $this->patchJson("/api/v1/chat/messages/{$m->id}", ['body' => 'Hacked'])->assertStatus(422);

    ($this->as)($this->meena);
    $this->patchJson("/api/v1/chat/messages/{$m->id}", ['body' => 'Meeting at 3'])->assertOk()
        ->assertJsonPath('data.body', 'Meeting at 3')->assertJsonPath('data.edited', true);
    $this->patchJson("/api/v1/chat/messages/{$m->id}", ['body' => ''])->assertStatus(422)->assertJsonValidationErrors('body');

    $this->travel(16)->minutes();
    ($this->as)($this->meena);
    $this->patchJson("/api/v1/chat/messages/{$m->id}", ['body' => 'Too late'])->assertStatus(422)->assertJsonPath('code', 'domain_refusal');

    expect($m->refresh()->body)->toBe('Meeting at 3');
});

it('deletes for me (204) and for everyone (text gone), within the time limit', function () {
    ChatSetting::current();
    $c = ($this->direct)($this->meena, $this->ravi);
    $mine = ($this->say)($this->meena, $c, 'Oops');
    $theirs = ($this->say)($this->ravi, $c, 'Hello');

    ($this->as)($this->meena);
    $this->deleteJson("/api/v1/chat/messages/{$theirs->id}")->assertStatus(422)->assertJsonValidationErrors('for');
    $this->deleteJson("/api/v1/chat/messages/{$theirs->id}?for=me")->assertNoContent();
    expect(HiddenMessage::query()->where('user_id', $this->meena->id)->where('message_id', $theirs->id)->exists())->toBeTrue();

    $this->deleteJson("/api/v1/chat/messages/{$theirs->id}?for=everyone")->assertStatus(422);

    $this->deleteJson("/api/v1/chat/messages/{$mine->id}", ['for' => 'everyone'])->assertOk()
        ->assertJsonPath('data.deleted', true)->assertJsonPath('data.body', null);

    $late = ($this->say)($this->meena, $c, 'Later');
    $this->travel(61)->minutes();
    ($this->as)($this->meena);
    $this->deleteJson("/api/v1/chat/messages/{$late->id}?for=everyone")->assertStatus(422);
    expect($late->refresh()->isDeleted())->toBeFalse();
});

// ------------------------------------------------------------ own settings

it('mutes, marks unread and clears my own side of a chat', function () {
    $c = ($this->direct)($this->meena, $this->ravi);
    ($this->say)($this->ravi, $c, 'Hi');

    ($this->as)($this->meena);
    $this->postJson("/api/v1/chat/conversations/{$c->id}/mute", ['on' => true])->assertOk()
        ->assertJsonPath('data.muted', true)->assertJsonPath('meta.badge', 0);
    $this->postJson("/api/v1/chat/conversations/{$c->id}/mute", ['on' => false])->assertOk()
        ->assertJsonPath('data.muted', false)->assertJsonPath('meta.badge', 1);
    $this->postJson("/api/v1/chat/conversations/{$c->id}/mute", [])->assertStatus(422);

    $this->postJson("/api/v1/chat/conversations/{$c->id}/clear")->assertOk()
        ->assertJsonPath('data.unread', 0)->assertJsonPath('data.last', null);
    $this->getJson("/api/v1/chat/conversations/{$c->id}/messages")->assertJsonCount(0, 'data');

    $this->postJson("/api/v1/chat/conversations/{$c->id}/unread", ['on' => true])->assertOk()
        ->assertJsonPath('data.marked', true)->assertJsonPath('meta.badge', 1);
    $this->postJson("/api/v1/chat/conversations/{$c->id}/unread", ['on' => false])->assertOk()
        ->assertJsonPath('data.marked', false);

    // Ravi still has the message.
    ($this->as)($this->ravi);
    $this->getJson("/api/v1/chat/conversations/{$c->id}/messages")->assertJsonCount(1, 'data');
});

// ------------------------------------------------------------ staff picker

it('finds staff who may chat, never me or somebody without chat', function () {
    app(LoginControlService::class)->setAbility($this->anil, 'chat.use', false, $this->admin);

    ($this->as)($this->meena);
    $found = $this->getJson('/api/v1/chat/staff')->assertOk()
        ->assertJsonStructure(['data' => [['user_id', 'name', 'role', 'photo_url', 'initials']], 'meta' => ['more', 'roles']])
        ->json('data');

    expect(array_column($found, 'user_id'))->toContain($this->ravi->id)
        ->not->toContain($this->meena->id)
        ->not->toContain($this->anil->id);

    $this->getJson('/api/v1/chat/staff?search=Ravi')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Ravi Kumar');
    $this->getJson('/api/v1/chat/staff?role=teacher')->assertOk()->assertJsonPath('data.0.role', 'Teacher');
    $this->getJson('/api/v1/chat/staff?role=no_such_role')->assertOk()->assertJsonCount(0, 'data');
});

// ------------------------------------------------------------ push

it('pushes a new message to the other person, with the chat to open on tap', function () {
    $c = ($this->direct)($this->meena, $this->ravi);

    ($this->as)($this->meena);
    $id = $this->postJson("/api/v1/chat/conversations/{$c->id}/messages", ['body' => 'Staff meeting at 3', 'client_uuid' => $uuid = (string) Str::uuid()])
        ->assertCreated()->json('data.id');

    expect($this->pushed)->toHaveCount(1);
    /** @var PushMessage $push */
    $push = $this->pushed[0];
    expect($push->userId)->toBe($this->ravi->id)
        ->and($push->title)->toBe('Meena Sharma')
        ->and($push->body)->toBe('Staff meeting at 3')
        ->and($push->data())->toBe(['message_id' => (string) $id, 'route' => ChatPush::ROUTE, 'type' => ChatPush::TYPE, 'for' => 'staff', 'id' => (string) $c->id]);

    // The same send again saves nothing and pushes nothing.
    $this->postJson("/api/v1/chat/conversations/{$c->id}/messages", ['body' => 'Staff meeting at 3', 'client_uuid' => $uuid])->assertOk();
    expect($this->pushed)->toHaveCount(1);
});

it('does not push to somebody who muted the chat', function () {
    $c = ($this->direct)($this->meena, $this->ravi);
    $this->chat->mute($this->ravi, $c->id, true);

    ($this->say)($this->meena, $c, 'Hello');
    expect($this->pushed)->toHaveCount(0);

    app(ChatScope::class)->forget();
    $this->chat->mute($this->ravi, $c->id, false);
    ($this->say)($this->meena, $c, 'Hello again');
    expect($this->pushed)->toHaveCount(1);
});

it('does not push to somebody without chat.use, nor when push is off', function () {
    $c = ($this->direct)($this->meena, $this->ravi);
    $m = Message::create(['conversation_id' => $c->id, 'sender_id' => $this->meena->id, 'type' => Message::TEXT, 'body' => 'x', 'created_at' => now()]);

    app(LoginControlService::class)->setAbility($this->ravi, 'chat.use', false, $this->admin);
    app(ChatPeople::class)->forget();
    expect(app(ChatPush::class)->recipients($m))->toBe([])
        ->and(app(ChatPush::class)->newMessage($m))->toBe(0);

    app(LoginControlService::class)->setAbility($this->ravi, 'chat.use', true, $this->admin);
    app(ChatPeople::class)->forget();
    expect(app(ChatPush::class)->recipients($m))->toBe([$this->ravi->id]);

    app()->forgetInstance(Push::class);
    config(['push.enabled' => false]);
    Push::forget();
    expect(app(ChatPush::class)->newMessage($m))->toBe(0);
});
