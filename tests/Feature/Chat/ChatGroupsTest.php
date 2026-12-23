<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Chat\ChatPage;
use App\Models\AcademicSession;
use App\Models\Chat\Conversation;
use App\Models\Chat\Event;
use App\Models\Chat\Member;
use App\Models\Chat\Message;
use App\Models\ChatSetting;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\Chat\ChatFeed;
use App\Services\Chat\ChatPeople;
use App\Services\Chat\ChatService;
use App\Services\Chat\GroupService;
use App\Services\PermissionService;
use App\Support\Access\RoleAbilities;
use App\Support\Chat\ChatScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
| Groups on the web (staff-chat-tasks.md Phase 3, C3.1 - C3.8;
| staff-chat-plan.md 6.2, 7): making a group needs chat.create_group, the
| maker is admin, the size limit holds, only admins change a group, the last
| admin leaving hands it on, new members see only what comes after joining,
| people who left read up to leaving and send nothing, every change is a grey
| line and a chat_events row, blue ticks only when everybody in it now has
| read, and "only admins can send".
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
    $this->clerkRole = Role::firstOrCreate(['code' => 'clerk'], ['name' => 'Clerk', 'scope' => 'staff']);
    $this->admin = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'scope' => 'staff'])->id]);

    $this->staff = function (string $first, string $last, ?Role $role = null): User {
        $user = User::factory()->create(['role_id' => ($role ?? $this->teacherRole)->id, 'name' => strtolower($first)]);
        Staff::factory()->create(['user_id' => $user->id, 'first_name' => $first, 'middle_name' => null, 'last_name' => $last]);

        return $user;
    };

    $this->meena = ($this->staff)('Meena', 'Sharma');
    $this->ravi = ($this->staff)('Ravi', 'Kumar');
    $this->anil = ($this->staff)('Anil', 'Verma');
    $this->sita = ($this->staff)('Sita', 'Rao');

    $this->groups = app(GroupService::class);
    $this->chat = app(ChatService::class);
    $this->feed = app(ChatFeed::class);

    // Each person's request reads names and memberships afresh.
    $this->fresh = function () {
        app(ChatScope::class)->forget();
        app(ChatPeople::class)->forget();
    };

    $this->send = function (User $from, Conversation $to, string $text) {
        ($this->fresh)();

        return $this->chat->send($from, $to->id, $text, (string) Str::uuid());
    };

    $this->texts = function (User $who, Conversation $group): array {
        ($this->fresh)();

        return array_column($this->feed->messages($who, $group->id)['messages'], 'body');
    };

    $this->makeGroup = fn (?array $people = null) => $this->groups->create($this->meena, 'Class 6 Teachers', array_map(fn (User $u) => $u->id, $people ?? [$this->ravi, $this->anil]));
});

it('makes a group with its maker as admin, one grey line and a log row per person', function () {
    $group = ($this->makeGroup)();

    expect($group->type)->toBe(Conversation::GROUP)
        ->and($group->title)->toBe('Class 6 Teachers')
        ->and($group->created_by)->toBe($this->meena->id);

    $members = Member::query()->where('conversation_id', $group->id)->get()->keyBy('user_id');
    expect($members)->toHaveCount(3)
        ->and($members[$this->meena->id]->role)->toBe(Member::ADMIN)
        ->and($members[$this->ravi->id]->role)->toBe(Member::MEMBER);

    $events = Event::query()->where('conversation_id', $group->id)->orderBy('id')->get();
    expect($events->pluck('event')->all())->toBe([Event::GROUP_CREATED, Event::MEMBER_ADDED, Event::MEMBER_ADDED])
        ->and($events->where('event', Event::MEMBER_ADDED)->pluck('target_user_id')->sort()->values()->all())->toBe(collect([$this->ravi->id, $this->anil->id])->sort()->values()->all());

    $line = Message::query()->where('conversation_id', $group->id)->sole();
    expect($line->type)->toBe(Message::SYSTEM)
        ->and($line->body)->toBe('Meena Sharma made the group “Class 6 Teachers”')
        ->and($events->first()->message_id)->toBe($line->id)
        ->and($group->last_message_id)->toBe($line->id);

    // Each reader sees it in their own words.
    expect(($this->texts)($this->meena, $group))->toBe(['You made the group “Class 6 Teachers”'])
        ->and(($this->texts)($this->ravi, $group))->toBe(['Meena Sharma made the group “Class 6 Teachers”']);

    // A grey line is never unread.
    expect($this->feed->unreadCounts($this->ravi->id))->toBe([]);

    ($this->fresh)();
    $summary = $this->feed->conversations($this->ravi, [$group->id])[0];
    expect($summary['type'])->toBe('group')
        ->and($summary['members'])->toBe(3)
        ->and($summary['admin'])->toBeFalse()
        ->and($summary['last']['text'])->toBe('Meena Sharma made the group “Class 6 Teachers”');
});

it('needs chat.create_group to make a group, on the service and the page', function () {
    app(PermissionService::class)->set($this->teacherRole, 'chat.create_group', false, $this->admin);
    app(RoleAbilities::class)->forget();

    expect(fn () => ($this->makeGroup)())->toThrow(HttpException::class);
    expect(Conversation::query()->where('type', 'group')->count())->toBe(0);

    $this->actingAs($this->meena);
    Livewire::test(ChatPage::class)->call('startGroup')->assertForbidden();
    Livewire::test(ChatPage::class)->set('groupTitle', 'X')->set('groupPicked', [$this->ravi->id])->call('createGroup')->assertForbidden();
    Livewire::test(ChatPage::class)->call('startNew')->assertDontSee('data-pick-mode="group"', false);
});

it('refuses a group with no name, nobody in it, somebody who cannot chat, or too many people', function () {
    expect(fn () => $this->groups->create($this->meena, '   ', [$this->ravi->id]))->toThrow(DomainRefusal::class, 'Give the group a name.');
    expect(fn () => $this->groups->create($this->meena, 'Team', []))->toThrow(DomainRefusal::class, 'Pick at least one staff member');
    expect(fn () => $this->groups->create($this->meena, 'Team', [$this->meena->id]))->toThrow(DomainRefusal::class, 'Pick at least one staff member');
    expect(fn () => $this->groups->create($this->meena, str_repeat('a', 101), [$this->ravi->id]))->toThrow(DomainRefusal::class, 'at most 100 characters');

    app(PermissionService::class)->set($this->clerkRole, 'chat.use', false, $this->admin);
    app(RoleAbilities::class)->forget();
    $clerk = ($this->staff)('Kamal', 'Das', $this->clerkRole);
    expect(fn () => $this->groups->create($this->meena, 'Team', [$this->ravi->id, $clerk->id]))->toThrow(DomainRefusal::class, 'Kamal Das cannot use chat');

    ChatSetting::current()->forceFill(['max_group_members' => 3])->save();
    expect(fn () => $this->groups->create($this->meena, 'Team', [$this->ravi->id, $this->anil->id, $this->sita->id]))
        ->toThrow(DomainRefusal::class, 'at most 3 people');

    $group = ($this->makeGroup)();
    ($this->fresh)();
    expect(fn () => $this->groups->addMembers($this->meena, $group->id, [$this->sita->id]))->toThrow(DomainRefusal::class, 'at most 3 people');

    expect(Conversation::query()->where('type', 'group')->count())->toBe(1);
});

it('lets only admins change a group', function () {
    $group = ($this->makeGroup)();
    ($this->fresh)();

    foreach ([
        fn () => $this->groups->addMembers($this->ravi, $group->id, [$this->sita->id]),
        fn () => $this->groups->removeMember($this->ravi, $group->id, $this->anil->id),
        fn () => $this->groups->makeAdmin($this->ravi, $group->id, $this->anil->id),
        fn () => $this->groups->rename($this->ravi, $group->id, 'Mine now'),
        fn () => $this->groups->setOnlyAdminsSend($this->ravi, $group->id, true),
        fn () => $this->groups->changePhoto($this->ravi, $group->id, null),
    ] as $change) {
        expect($change)->toThrow(DomainRefusal::class, 'Only the group admins can change the group.');
    }

    // Somebody never in it: a 403, not a refusal.
    expect(fn () => $this->groups->rename($this->sita, $group->id, 'X'))->toThrow(HttpException::class);
    expect(fn () => $this->groups->details($this->sita, $group->id))->toThrow(HttpException::class);
});

it('shows new members only what is sent after they join, and nothing old as unread', function () {
    $group = ($this->makeGroup)();
    ($this->send)($this->ravi, $group, 'Before Sita came');

    $this->travel(2)->seconds();
    ($this->fresh)();
    expect($this->groups->addMembers($this->meena, $group->id, [$this->sita->id, $this->ravi->id]))->toBe([$this->sita->id]);

    $this->travel(2)->seconds();
    ($this->send)($this->anil, $group, 'Welcome Sita');

    expect(($this->texts)($this->sita, $group))->toBe(['Meena Sharma added you', 'Welcome Sita'])
        ->and(($this->texts)($this->meena, $group))->toContain('You added Sita Rao')
        ->and($this->feed->unreadCounts($this->sita->id))->toBe([$group->id => 1]);

    $event = Event::query()->where('conversation_id', $group->id)->where('event', Event::MEMBER_ADDED)->latest('id')->first();
    expect($event->actor_id)->toBe($this->meena->id)
        ->and($event->target_user_id)->toBe($this->sita->id)
        ->and($event->message_id)->not->toBeNull();

    // Message info of the old message does not list her.
    ($this->fresh)();
    $old = Message::query()->where('body', 'Before Sita came')->sole();
    $info = $this->chat->info($this->ravi, $old->id);
    expect(collect([...$info['read'], ...$info['delivered'], ...$info['waiting']])->pluck('user_id')->unique()->all())->not->toContain($this->sita->id);
});

it('lets a removed member read up to their removal, and nothing after; they cannot send', function () {
    $group = ($this->makeGroup)();
    ($this->send)($this->ravi, $group, 'Hello all');

    $this->travel(2)->seconds();
    ($this->fresh)();
    $this->groups->removeMember($this->meena, $group->id, $this->anil->id);

    $this->travel(2)->seconds();
    ($this->send)($this->ravi, $group, 'After Anil left');

    expect(($this->texts)($this->anil, $group))->toBe(['Meena Sharma made the group “Class 6 Teachers”', 'Hello all', 'Meena Sharma removed you'])
        ->and(Member::query()->where('conversation_id', $group->id)->where('user_id', $this->anil->id)->value('left_at'))->not->toBeNull();

    ($this->fresh)();
    expect(fn () => $this->chat->send($this->anil, $group->id, 'Can I?', (string) Str::uuid()))->toThrow(HttpException::class);

    ($this->fresh)();
    $summary = $this->feed->conversations($this->anil, [$group->id])[0];
    expect($summary['can_send'])->toBeFalse()
        ->and($summary['current'])->toBeFalse()
        ->and($summary['why_not'])->toBe('You are no longer in this chat.');

    expect(Event::query()->where('conversation_id', $group->id)->where('event', Event::MEMBER_REMOVED)->sole()->target_user_id)->toBe($this->anil->id);
});

it('hands the group to the member there longest when the last admin leaves', function () {
    $group = ($this->makeGroup)([$this->ravi]);
    $this->travel(5)->seconds();
    ($this->fresh)();
    $this->groups->addMembers($this->meena, $group->id, [$this->anil->id]);

    $this->travel(5)->seconds();
    ($this->fresh)();
    $heir = $this->groups->leave($this->meena, $group->id);

    expect($heir)->toBe($this->ravi->id)
        ->and(Member::query()->where('conversation_id', $group->id)->where('user_id', $this->ravi->id)->value('role'))->toBe(Member::ADMIN)
        ->and(Member::query()->where('conversation_id', $group->id)->where('user_id', $this->meena->id)->value('role'))->toBe(Member::MEMBER);

    $handover = Event::query()->where('conversation_id', $group->id)->where('event', Event::MADE_ADMIN)->sole();
    expect($handover->actor_id)->toBeNull()
        ->and($handover->target_user_id)->toBe($this->ravi->id)
        ->and($handover->details)->toBe(['reason' => 'last_admin_left']);

    $texts = ($this->texts)($this->ravi, $group);
    expect(array_slice($texts, -2))->toBe(['Meena Sharma left', 'You are now an admin']);
    expect(Event::query()->where('conversation_id', $group->id)->where('event', Event::MEMBER_LEFT)->sole()->actor_id)->toBe($this->meena->id);

    // The one who left keeps reading up to leaving, and sends nothing.
    ($this->fresh)();
    expect(fn () => $this->chat->send($this->meena, $group->id, 'Still here?', (string) Str::uuid()))->toThrow(HttpException::class);
    expect(($this->texts)($this->meena, $group))->toContain('You left');
});

it('does not hand anything on when another admin stays, and keeps one admin always', function () {
    $group = ($this->makeGroup)();
    ($this->fresh)();

    expect(fn () => $this->groups->removeAdmin($this->meena, $group->id, $this->meena->id))->toThrow(DomainRefusal::class, 'A group needs at least one admin');

    $this->groups->makeAdmin($this->meena, $group->id, $this->anil->id);
    ($this->fresh)();
    expect($this->groups->leave($this->meena, $group->id))->toBeNull();
    expect(Member::query()->where('conversation_id', $group->id)->whereNull('left_at')->where('role', Member::ADMIN)->pluck('user_id')->all())->toBe([$this->anil->id]);

    ($this->fresh)();
    $this->groups->makeAdmin($this->anil, $group->id, $this->ravi->id);
    ($this->fresh)();
    $this->groups->removeAdmin($this->anil, $group->id, $this->ravi->id);

    expect(Event::query()->where('conversation_id', $group->id)->whereIn('event', [Event::MADE_ADMIN, Event::REMOVED_AS_ADMIN])->orderBy('id')->pluck('event')->all())
        ->toBe([Event::MADE_ADMIN, Event::MADE_ADMIN, Event::REMOVED_AS_ADMIN])
        ->and(array_slice(($this->texts)($this->ravi, $group), -2))->toBe(['Anil Verma made you an admin', 'Anil Verma removed you as admin']);
});

it('logs a rename, a photo and the send rule, each with a grey line', function () {
    $group = ($this->makeGroup)();
    ($this->fresh)();

    $this->groups->rename($this->meena, $group->id, '  Class 6   Staff ');
    $this->groups->rename($this->meena, $group->id, 'Class 6 Staff'); // no change, no line
    $this->groups->changePhoto($this->meena, $group->id, UploadedFile::fake()->image('team.jpg', 800, 600));
    $this->groups->setOnlyAdminsSend($this->meena, $group->id, true);

    $group->refresh();
    expect($group->title)->toBe('Class 6 Staff')
        ->and($group->only_admins_send)->toBeTrue()
        ->and($group->photo_path)->toStartWith('chat/groups/')
        ->and($group->photo_path)->toEndWith('.webp');
    Storage::disk('local')->assertExists($group->photo_path);

    $renamed = Event::query()->where('conversation_id', $group->id)->where('event', Event::RENAMED)->sole();
    expect($renamed->details)->toBe(['old' => 'Class 6 Teachers', 'new' => 'Class 6 Staff']);

    expect(array_slice(($this->texts)($this->ravi, $group), 1))->toBe([
        'Meena Sharma changed the group name to “Class 6 Staff”',
        'Meena Sharma changed the group photo',
        'Meena Sharma changed this group so only admins can send messages',
    ]);

    // A picture that is not one is refused.
    ($this->fresh)();
    expect(fn () => $this->groups->changePhoto($this->meena, $group->id, UploadedFile::fake()->create('virus.jpg', 10, 'application/x-dosexec')))
        ->toThrow(DomainRefusal::class, 'must be a picture');

    // The photo is shown to members only.
    $this->actingAs($this->ravi)->get(ChatFeed::groupPhotoUrl($group))->assertOk()->assertHeader('Content-Type', 'image/webp');
    $this->actingAs($this->sita)->get(ChatFeed::groupPhotoUrl($group))->assertForbidden();
});

it('lets only admins send when the group says so', function () {
    $group = ($this->makeGroup)();
    ($this->fresh)();
    $this->groups->setOnlyAdminsSend($this->meena, $group->id, true);

    ($this->fresh)();
    expect(fn () => $this->chat->send($this->ravi, $group->id, 'Me too', (string) Str::uuid()))->toThrow(DomainRefusal::class, 'Only the group admins can send');
    expect(($this->send)($this->meena, $group, 'Notice: holiday on Monday')->body)->toBe('Notice: holiday on Monday');

    ($this->fresh)();
    expect($this->feed->conversations($this->ravi, [$group->id])[0]['can_send'])->toBeFalse();

    // Made admin, Ravi may write.
    $this->groups->makeAdmin($this->meena, $group->id, $this->ravi->id);
    expect(($this->send)($this->ravi, $group, 'Noted')->body)->toBe('Noted');

    ($this->fresh)();
    $this->groups->setOnlyAdminsSend($this->meena, $group->id, false);
    expect(($this->send)($this->anil, $group, 'Thanks')->body)->toBe('Thanks');
});

it('turns the ticks blue only when everybody in the group now has read', function () {
    $group = ($this->makeGroup)();
    $sent = ($this->send)($this->meena, $group, 'Please check the PT marks');

    $ticks = fn () => ($this->fresh)() ?? $this->feed->ticks($this->meena, [$group->id])[$group->id];

    ($this->fresh)();
    $this->chat->markRead($this->ravi, $group->id, $sent->id);
    expect($ticks()['read'])->toBeLessThan($sent->id);

    ($this->fresh)();
    $this->chat->markDelivered($this->anil, [$group->id => $sent->id]);
    expect($ticks()['delivered'])->toBeGreaterThanOrEqual($sent->id)
        ->and($ticks()['read'])->toBeLessThan($sent->id);

    ($this->fresh)();
    $this->chat->markRead($this->anil, $group->id, $sent->id);
    expect($ticks()['read'])->toBeGreaterThanOrEqual($sent->id);

    // Somebody added later never holds the ticks back on what came before.
    ($this->fresh)();
    $this->groups->addMembers($this->meena, $group->id, [$this->sita->id]);
    expect($ticks()['read'])->toBeGreaterThanOrEqual($sent->id);

    // Somebody who has not read it, once removed, no longer counts either.
    $next = ($this->send)($this->meena, $group, 'One more');
    ($this->fresh)();
    $this->chat->markRead($this->ravi, $group->id, $next->id);
    $this->chat->markRead($this->sita, $group->id, $next->id);
    expect($ticks()['read'])->toBeLessThan($next->id);

    ($this->fresh)();
    $this->groups->removeMember($this->meena, $group->id, $this->anil->id);
    expect($ticks()['read'])->toBeGreaterThanOrEqual($next->id);
});

it('brings somebody back who left, seeing only what comes after', function () {
    $group = ($this->makeGroup)();
    ($this->fresh)();
    $this->groups->leave($this->ravi, $group->id);

    $this->travel(2)->seconds();
    ($this->send)($this->anil, $group, 'While Ravi was away');

    $this->travel(2)->seconds();
    ($this->fresh)();
    $this->groups->addMembers($this->meena, $group->id, [$this->ravi->id]);

    $row = Member::query()->where('conversation_id', $group->id)->where('user_id', $this->ravi->id)->sole();
    expect($row->left_at)->toBeNull()->and($row->role)->toBe(Member::MEMBER);
    expect(($this->texts)($this->ravi, $group))->toBe(['Meena Sharma added you']);
});

it('passes every group change through the poll as a grey line with the new list entry', function () {
    $group = ($this->makeGroup)();
    ($this->fresh)();
    $cursor = $this->feed->cursor($this->ravi);

    ($this->fresh)();
    $this->groups->rename($this->meena, $group->id, 'Renamed');

    ($this->fresh)();
    $answer = $this->feed->poll($this->ravi, $cursor['after'], $cursor['since'], $cursor['ev'], $group->id);

    expect(collect($answer['messages'])->pluck('body')->all())->toBe(['Meena Sharma changed the group name to “Renamed”'])
        ->and($answer['messages'][0]['type'])->toBe('system')
        ->and(collect($answer['conversations'])->firstWhere('id', $group->id)['title'])->toBe('Renamed');
});

// ------------------------------------------------------------ the page

it('makes a group from + New and opens it', function () {
    $this->actingAs($this->meena);

    Livewire::test(ChatPage::class)
        ->call('startGroup')
        ->assertSet('pickMode', 'group')
        ->assertSee('New group')
        ->call('createGroup')
        ->assertHasErrors(['groupTitle', 'groupPicked'])
        ->set('groupTitle', 'Sports Day')
        ->call('togglePicked', $this->ravi->id)
        ->call('togglePicked', $this->anil->id)
        ->call('togglePicked', $this->anil->id)
        ->assertSet('groupPicked', [$this->ravi->id])
        ->assertSee('Ravi Kumar')
        ->call('createGroup')
        ->assertHasNoErrors()
        ->assertSet('picking', false)
        ->assertDispatched('chat-start');

    $group = Conversation::query()->where('title', 'Sports Day')->sole();
    expect(Member::query()->where('conversation_id', $group->id)->pluck('user_id')->sort()->values()->all())
        ->toBe(collect([$this->meena->id, $this->ravi->id])->sort()->values()->all());
});

it('shows Group info and lets the admin add, make admin, remove and rename', function () {
    $group = ($this->makeGroup)();
    $this->actingAs($this->meena);

    $page = Livewire::test(ChatPage::class)
        ->call('showGroup', $group->id)
        ->assertSee('Group info')
        ->assertSee('Ravi Kumar')
        ->assertSee('Make admin')
        ->call('startAdding')
        ->assertSee('Sita Rao')
        ->call('toggleAdd', $this->sita->id)
        ->call('addPeople')
        ->assertDispatched('chat-changed')
        ->call('makeAdmin', $this->ravi->id)
        ->call('removePerson', $this->anil->id)
        ->call('startRename')
        ->assertSet('renameTo', 'Class 6 Teachers')
        ->set('renameTo', '')
        ->call('saveRename')
        ->assertHasErrors(['renameTo'])
        ->set('renameTo', 'Class 6')
        ->call('saveRename')
        ->assertHasNoErrors()
        ->assertSee('Class 6');

    expect(Event::query()->where('conversation_id', $group->id)->orderBy('id')->pluck('event')->all())->toBe([
        Event::GROUP_CREATED, Event::MEMBER_ADDED, Event::MEMBER_ADDED,
        Event::MEMBER_ADDED, Event::MADE_ADMIN, Event::MEMBER_REMOVED, Event::RENAMED,
    ]);

    // A member sees Group info without the admin's buttons.
    ($this->fresh)();
    $this->actingAs($this->sita);
    Livewire::test(ChatPage::class)
        ->call('showGroup', $group->id)
        ->assertSee('Class 6')
        ->assertDontSee('Make admin')
        ->assertDontSee('Add people');

    // Somebody never in it cannot open it.
    ($this->fresh)();
    $this->actingAs($this->anil);
    Livewire::test(ChatPage::class)->call('showGroup', $group->id)->assertSet('groupId', $group->id)->assertSee('You are no longer in this group');

    $outsider = ($this->staff)('Om', 'Prakash');
    ($this->fresh)();
    $this->actingAs($outsider);
    Livewire::test(ChatPage::class)->call('showGroup', $group->id)->assertForbidden();
});

it('leaves a group from the page and says who took over', function () {
    $group = ($this->makeGroup)();
    $this->actingAs($this->meena);

    Livewire::test(ChatPage::class)
        ->call('leaveGroup', $group->id)
        ->assertDispatched('chat-changed')
        ->assertDispatched('toast');

    expect(Member::query()->where('conversation_id', $group->id)->where('user_id', $this->meena->id)->value('left_at'))->not->toBeNull()
        ->and(Member::query()->where('conversation_id', $group->id)->whereNull('left_at')->where('role', Member::ADMIN)->count())->toBe(1);
});
