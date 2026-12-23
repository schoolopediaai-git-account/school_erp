<?php

use App\Livewire\Chat\ChatPage;
use App\Models\AcademicSession;
use App\Models\Chat\Conversation;
use App\Models\Chat\Member;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\Chat\ChatFeed;
use App\Services\Chat\ChatPeople;
use App\Services\Chat\ChatService;
use App\Services\Chat\GroupService;
use App\Services\LoginControlService;
use App\Support\Access\RoleAbilities;
use App\Support\Chat\ChatScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Push\Push;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| From a group, a one-to-one chat with a member (staff-chat-plan.md 15,
| owner 2026-11-13): Message beside a member in Group info, and "Message
| privately" on somebody's message. Both open the chat through
| ChatService::openDirect - the one there is, or a new one - and the
| server refuses somebody who cannot use chat.
*/

beforeEach(function () {
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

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

    $this->fresh = function () {
        app(ChatScope::class)->forget();
        app(ChatPeople::class)->forget();
    };

    $this->group = app(GroupService::class)->create($this->meena, 'Class 6 Teachers', [$this->ravi->id, $this->anil->id]);

    $this->direct = fn (User $a, User $b) => Conversation::query()->where('direct_key', Conversation::directKey((int) $a->id, (int) $b->id))->first();

    app()->instance(Push::class, new class extends Push
    {
        public function enabled(): bool
        {
            return false;
        }
    });
});

it('opens a new one-to-one chat from Message in Group info and closes the drawer', function () {
    ($this->fresh)();
    $this->actingAs($this->meena);

    Livewire::test(ChatPage::class)
        ->call('showGroup', $this->group->id)
        ->assertSeeHtml('data-message-member="'.$this->ravi->id.'"')
        ->assertDontSeeHtml('data-message-member="'.$this->meena->id.'"')
        ->call('messageMember', $this->ravi->id)
        ->assertSet('groupId', null)
        ->assertSet('open', fn ($id) => $id === ($this->direct)($this->meena, $this->ravi)?->id)
        ->assertDispatched('chat-start');

    $direct = ($this->direct)($this->meena, $this->ravi);
    expect($direct)->not->toBeNull()
        ->and($direct->type)->toBe(Conversation::DIRECT)
        ->and(Member::query()->where('conversation_id', $direct->id)->pluck('user_id')->sort()->values()->all())
        ->toBe(collect([$this->meena->id, $this->ravi->id])->sort()->values()->all());
});

it('reuses the one-to-one chat there is already', function () {
    $existing = app(ChatService::class)->openDirect($this->ravi, $this->meena->id);

    ($this->fresh)();
    $this->actingAs($this->meena);

    Livewire::test(ChatPage::class)
        ->call('showGroup', $this->group->id)
        ->call('messageMember', $this->ravi->id)
        ->assertSet('open', $existing->id)
        ->assertDispatched('chat-start', id: $existing->id);

    expect(Conversation::query()->where('type', Conversation::DIRECT)->count())->toBe(1);
});

it('refuses a member without chat.use: no button, a toast, no chat made, the drawer stays', function () {
    app(LoginControlService::class)->setAbility($this->anil, 'chat.use', false, $this->admin);
    app(RoleAbilities::class)->forget();

    ($this->fresh)();
    $this->actingAs($this->meena);

    Livewire::test(ChatPage::class)
        ->call('showGroup', $this->group->id)
        ->assertDontSeeHtml('data-message-member="'.$this->anil->id.'"')
        ->assertSeeHtml('data-no-chat="'.$this->anil->id.'"')
        ->assertSee('Cannot use chat')
        // Called anyway (an old page): the server says no.
        ->call('messageMember', $this->anil->id)
        ->assertDispatched('toast')
        ->assertNotDispatched('chat-start')
        ->assertSet('groupId', $this->group->id);

    expect(($this->direct)($this->meena, $this->anil))->toBeNull();
});

it('opens a one-to-one chat with the sender from Message privately', function () {
    ($this->fresh)();
    app(ChatService::class)->send($this->ravi, $this->group->id, 'PT marks by Friday please', (string) Str::uuid());

    ($this->fresh)();
    $this->actingAs($this->meena);

    // The message tells the page whether its sender can still chat.
    $messages = collect(app(ChatFeed::class)->messages($this->meena, $this->group->id)['messages']);
    expect($messages->firstWhere('type', 'text')['sender_can_chat'])->toBeTrue()
        ->and($messages->firstWhere('type', 'system')['sender_can_chat'])->toBeFalse();

    Livewire::test(ChatPage::class)
        ->assertSeeHtml('data-message-privately')
        ->call('startChat', $this->ravi->id)
        ->assertReturned(true)
        ->assertDispatched('chat-start');

    expect(($this->direct)($this->meena, $this->ravi))->not->toBeNull();

    // My own message never offers it.
    ($this->fresh)();
    app(ChatService::class)->send($this->meena, $this->group->id, 'Noted', (string) Str::uuid());
    ($this->fresh)();
    $mine = collect(app(ChatFeed::class)->messages($this->meena, $this->group->id)['messages'])->firstWhere('body', 'Noted');
    expect($mine['sender_can_chat'])->toBeFalse();
});

it('marks a sender or member who lost chat.use, and the API carries both flags', function () {
    ($this->fresh)();
    app(ChatService::class)->send($this->anil, $this->group->id, 'Hello', (string) Str::uuid());
    app(LoginControlService::class)->setAbility($this->anil, 'chat.use', false, $this->admin);
    app(RoleAbilities::class)->forget();

    ($this->fresh)();
    Sanctum::actingAs($this->meena, ['chat.use', 'chat.create_group', 'chat.send_files']);

    $members = collect($this->getJson("/api/v1/chat/conversations/{$this->group->id}/members")->assertOk()->json('data.members'))->keyBy('user_id');
    expect($members[$this->anil->id]['has_chat'])->toBeFalse()
        ->and($members[$this->anil->id]['left'])->toBeFalse()
        ->and($members[$this->ravi->id]['has_chat'])->toBeTrue();

    ($this->fresh)();
    $hello = collect($this->getJson("/api/v1/chat/conversations/{$this->group->id}/messages")->assertOk()->json('data'))->firstWhere('body', 'Hello');
    expect($hello['sender_can_chat'])->toBeFalse();

    ($this->fresh)();
    $this->postJson('/api/v1/chat/conversations/direct', ['user_id' => $this->anil->id])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Anil Verma cannot use chat.');
});
