<?php

use App\Models\AcademicSession;
use App\Models\Chat\Conversation;
use App\Models\Chat\Member;
use App\Models\Chat\Message;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\Chat\ChatFiles;
use App\Services\Chat\ChatPeople;
use App\Services\Chat\ChatService;
use App\Services\LoginControlService;
use App\Support\Chat\ChatScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Push\Push;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/*
| /api/v1/chat groups and files for the mobile app (staff-chat-tasks.md
| C5.1, C5.3; staff-chat-plan.md 7, 9, 12): making a group needs
| chat.create_group, only admins change it, leaving hands the group on, and
| files need chat.send_files, are checked by ChatFiles and download only for
| the people in the chat. The rules themselves are GroupService's and
| ChatFiles' - these tests check the API reaches them and answers in its
| envelope.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    Storage::fake(ChatFiles::DISK);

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
    $this->clerk = ($this->staff)('Kiran', 'Das', $this->clerkRole);

    $this->tokenFor = [
        'teacher' => ['chat.use', 'chat.create_group', 'chat.send_files'],
        'clerk' => ['chat.use', 'chat.send_files'],
    ];

    $this->as = function (User $user, ?array $abilities = null): void {
        app(ChatScope::class)->forget();
        app(ChatPeople::class)->forget();
        Sanctum::actingAs($user, $abilities ?? ['chat.use', 'chat.create_group', 'chat.send_files']);
    };

    // A group of three made by Meena, through the API.
    $this->group = function (): int {
        ($this->as)($this->meena);

        return (int) $this->postJson('/api/v1/chat/conversations/group', [
            'title' => 'Class X teachers',
            'members' => [$this->ravi->id, $this->anil->id],
        ])->assertCreated()->json('data.id');
    };

    // Push on, recording nothing to anywhere real.
    app()->instance(Push::class, new class extends Push
    {
        public function enabled(): bool
        {
            return false;
        }
    });
});

// ------------------------------------------------------------ groups

it('makes a group with chat.create_group, the maker its admin', function () {
    $id = ($this->group)();

    $this->getJson("/api/v1/chat/conversations/{$id}")->assertOk()
        ->assertJsonPath('data.type', 'group')
        ->assertJsonPath('data.title', 'Class X teachers')
        ->assertJsonPath('data.members', 3)
        ->assertJsonPath('data.admin', true);

    $info = $this->getJson("/api/v1/chat/conversations/{$id}/members")->assertOk()
        ->assertJsonPath('data.me.admin', true)
        ->assertJsonCount(3, 'data.members')
        ->json('data');
    expect($info['members'][0]['user_id'])->toBe($this->meena->id);

    // The others see it in their list, with the grey line.
    ($this->as)($this->ravi);
    $this->getJson('/api/v1/chat/conversations')->assertOk()->assertJsonPath('data.0.id', $id);
    $this->getJson("/api/v1/chat/conversations/{$id}/messages")->assertOk()->assertJsonPath('data.0.type', Message::SYSTEM);
});

it('refuses to make a group without chat.create_group', function () {
    ($this->as)($this->clerk, $this->tokenFor['clerk']);
    $this->postJson('/api/v1/chat/conversations/group', ['title' => 'Office', 'members' => [$this->ravi->id]])
        ->assertForbidden()->assertJsonPath('code', 'missing_ability');

    // A token claiming it does not help: the role decides.
    ($this->as)($this->clerk, ['chat.use', 'chat.create_group']);
    $this->postJson('/api/v1/chat/conversations/group', ['title' => 'Office', 'members' => [$this->ravi->id]])->assertForbidden();

    expect(Conversation::query()->where('type', Conversation::GROUP)->count())->toBe(0);
});

it('validates a new group', function () {
    ($this->as)($this->meena);
    $this->postJson('/api/v1/chat/conversations/group', [])->assertStatus(422)->assertJsonValidationErrors(['title', 'members']);
    $this->postJson('/api/v1/chat/conversations/group', ['title' => str_repeat('x', 101), 'members' => [$this->ravi->id]])->assertStatus(422)->assertJsonValidationErrors('title');

    app(LoginControlService::class)->setAbility($this->anil, 'chat.use', false, $this->admin);
    ($this->as)($this->meena);
    $this->postJson('/api/v1/chat/conversations/group', ['title' => 'T', 'members' => [$this->anil->id]])->assertStatus(422);
});

it('lets only an admin add, remove, rename and change the send rule (others: 422)', function () {
    $id = ($this->group)();
    $sunita = ($this->staff)('Sunita', 'Rao');

    ($this->as)($this->ravi);
    $this->postJson("/api/v1/chat/conversations/{$id}/members", ['user_ids' => [$sunita->id]])->assertStatus(422)->assertJsonPath('message', 'Only the group admins can change the group.');
    $this->deleteJson("/api/v1/chat/conversations/{$id}/members/{$this->anil->id}")->assertStatus(422);
    $this->patchJson("/api/v1/chat/conversations/{$id}", ['title' => 'Mine now'])->assertStatus(422);
    $this->getJson("/api/v1/chat/conversations/{$id}/candidates")->assertStatus(422);

    ($this->as)($this->meena);
    $this->getJson("/api/v1/chat/conversations/{$id}/candidates")->assertOk()
        ->assertJsonFragment(['user_id' => $sunita->id])
        ->assertJsonMissing(['user_id' => $this->ravi->id]);

    $this->postJson("/api/v1/chat/conversations/{$id}/members", ['user_ids' => [$sunita->id]])->assertOk()->assertJsonCount(4, 'data.members');
    $this->postJson("/api/v1/chat/conversations/{$id}/members", [])->assertStatus(422)->assertJsonValidationErrors('user_ids');
    $this->deleteJson("/api/v1/chat/conversations/{$id}/members/{$this->anil->id}")->assertOk()->assertJsonCount(3, 'data.members');

    $this->patchJson("/api/v1/chat/conversations/{$id}", ['title' => 'Class X', 'only_admins_send' => true])->assertOk()
        ->assertJsonPath('data.title', 'Class X')->assertJsonPath('data.only_admins_send', true);
    $this->patchJson("/api/v1/chat/conversations/{$id}", [])->assertStatus(422);

    // Only admins send now: Ravi is refused.
    ($this->as)($this->ravi);
    $this->postJson("/api/v1/chat/conversations/{$id}/messages", ['body' => 'Hi', 'client_uuid' => (string) Str::uuid()])->assertStatus(422);

    // Anil, removed, still reads the group up to then, and cannot send.
    ($this->as)($this->anil);
    $this->getJson("/api/v1/chat/conversations/{$id}")->assertOk()->assertJsonPath('data.can_send', false)->assertJsonPath('data.current', false);
    $this->postJson("/api/v1/chat/conversations/{$id}/messages", ['body' => 'Hi', 'client_uuid' => (string) Str::uuid()])->assertForbidden();
});

it('makes and unmakes admins, never leaving a group without one', function () {
    $id = ($this->group)();

    $this->deleteJson("/api/v1/chat/conversations/{$id}/admins/{$this->meena->id}")->assertStatus(422)->assertJsonPath('code', 'domain_refusal');

    $info = $this->postJson("/api/v1/chat/conversations/{$id}/admins/{$this->ravi->id}")->assertOk()->json('data.members');
    expect(collect($info)->firstWhere('user_id', $this->ravi->id)['admin'])->toBeTrue();

    $info = $this->deleteJson("/api/v1/chat/conversations/{$id}/admins/{$this->ravi->id}")->assertOk()->json('data.members');
    expect(collect($info)->firstWhere('user_id', $this->ravi->id)['admin'])->toBeFalse();
});

it('hands the group to the longest member when the last admin leaves', function () {
    $id = ($this->group)();

    $heir = $this->postJson("/api/v1/chat/conversations/{$id}/leave")->assertOk()->json('data.new_admin_user_id');

    expect($heir)->toBeIn([$this->ravi->id, $this->anil->id])
        ->and(Member::query()->where('conversation_id', $id)->where('user_id', $heir)->value('role'))->toBe(Member::ADMIN);

    ($this->as)($this->meena);
    $this->getJson("/api/v1/chat/conversations/{$id}")->assertOk()->assertJsonPath('data.current', false);
    $this->postJson("/api/v1/chat/conversations/{$id}/leave")->assertForbidden();
});

it('changes, shows and removes the group photo', function () {
    $id = ($this->group)();

    $this->getJson("/api/v1/chat/conversations/{$id}/photo")->assertNotFound();
    $this->post("/api/v1/chat/conversations/{$id}/photo", [], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('photo');

    $this->post("/api/v1/chat/conversations/{$id}/photo", ['photo' => UploadedFile::fake()->image('team.jpg', 400, 400)], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.has_photo', true);

    $this->get("/api/v1/chat/conversations/{$id}/photo")->assertOk()->assertHeader('Content-Type', 'image/webp');

    ($this->as)($this->clerk, $this->tokenFor['clerk']);
    $this->get("/api/v1/chat/conversations/{$id}/photo")->assertForbidden();

    ($this->as)($this->ravi);
    $this->deleteJson("/api/v1/chat/conversations/{$id}/photo")->assertStatus(422);

    ($this->as)($this->meena);
    $this->deleteJson("/api/v1/chat/conversations/{$id}/photo")->assertOk()->assertJsonPath('data.has_photo', false);
});

// ------------------------------------------------------------ files

it('sends files, one message each, once per client_uuid, and downloads them for members only', function () {
    $c = app(ChatService::class)->openDirect($this->meena, $this->ravi->id);
    $uuids = [(string) Str::uuid(), (string) Str::uuid()];

    ($this->as)($this->meena);
    $sent = $this->post("/api/v1/chat/conversations/{$c->id}/files", [
        'files' => [UploadedFile::fake()->create('report.pdf', 40, 'application/pdf'), UploadedFile::fake()->image('photo.jpg', 600, 400)],
        'client_uuids' => $uuids,
    ], ['Accept' => 'application/json'])->assertCreated()->assertJsonCount(2, 'data')->json('data');

    expect($sent[0]['file']['name'])->toBe('report.pdf')
        ->and($sent[1]['file']['is_image'])->toBeTrue()
        ->and(Message::query()->where('conversation_id', $c->id)->count())->toBe(2);

    // The same send again saves nothing more.
    $this->post("/api/v1/chat/conversations/{$c->id}/files", [
        'files' => [UploadedFile::fake()->create('report.pdf', 40, 'application/pdf'), UploadedFile::fake()->image('photo.jpg', 600, 400)],
        'client_uuids' => $uuids,
    ], ['Accept' => 'application/json'])->assertCreated();
    expect(Message::query()->where('conversation_id', $c->id)->count())->toBe(2);

    $pdf = $sent[0]['file']['id'];
    $photo = $sent[1]['file']['id'];

    ($this->as)($this->ravi);
    $this->get("/api/v1/chat/files/{$pdf}")->assertOk()->assertDownload('report.pdf');
    $this->get("/api/v1/chat/files/{$photo}?thumb=1")->assertOk()->assertHeader('Content-Type', 'image/webp');

    ($this->as)($this->anil);
    $this->get("/api/v1/chat/files/{$pdf}")->assertForbidden();

    // Deleted for everyone: gone for everybody.
    ($this->as)($this->meena);
    $this->deleteJson("/api/v1/chat/messages/{$sent[0]['id']}?for=everyone")->assertOk()->assertJsonPath('data.file', null);
    ($this->as)($this->ravi);
    $this->get("/api/v1/chat/files/{$pdf}")->assertNotFound();
});

it('refuses program files, too many files and a missing uuid, sending none', function () {
    $c = app(ChatService::class)->openDirect($this->meena, $this->ravi->id);
    ($this->as)($this->meena);
    $url = "/api/v1/chat/conversations/{$c->id}/files";

    $this->post($url, [
        'files' => [UploadedFile::fake()->create('ok.pdf', 10, 'application/pdf'), UploadedFile::fake()->create('setup.exe', 10)],
        'client_uuids' => [(string) Str::uuid(), (string) Str::uuid()],
    ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('code', 'domain_refusal')->assertJsonValidationErrors('files');

    $this->post($url, ['files' => [UploadedFile::fake()->create('ok.pdf', 10, 'application/pdf')]], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors('client_uuids');

    $eleven = array_map(fn ($i) => UploadedFile::fake()->create("f{$i}.pdf", 1, 'application/pdf'), range(1, 11));
    $this->post($url, ['files' => $eleven, 'client_uuids' => array_map(fn () => (string) Str::uuid(), $eleven)], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors('files');

    expect(Message::query()->where('conversation_id', $c->id)->count())->toBe(0);
});

it('refuses files without chat.send_files, and to somebody not in the chat', function () {
    $c = app(ChatService::class)->openDirect($this->meena, $this->ravi->id);
    $file = fn () => ['files' => [UploadedFile::fake()->create('ok.pdf', 10, 'application/pdf')], 'client_uuids' => [(string) Str::uuid()]];

    ($this->as)($this->meena, ['chat.use']);
    $this->post("/api/v1/chat/conversations/{$c->id}/files", $file(), ['Accept' => 'application/json'])->assertForbidden()->assertJsonPath('code', 'missing_ability');

    ($this->as)($this->anil);
    $this->post("/api/v1/chat/conversations/{$c->id}/files", $file(), ['Accept' => 'application/json'])->assertForbidden();

    expect(Message::query()->count())->toBe(0);
});

it('tells the app what it may send', function () {
    ($this->as)($this->meena);
    $this->getJson('/api/v1/chat/limits')->assertOk()
        ->assertJsonPath('data.max_length', 4000)
        ->assertJsonPath('data.can_send_files', true)
        ->assertJsonPath('data.can_create_group', true)
        ->assertJsonStructure(['data' => ['edit_minutes', 'delete_minutes', 'files' => ['max_bytes', 'max_label', 'extensions', 'max_per_send']]]);

    ($this->as)($this->clerk, $this->tokenFor['clerk']);
    $this->getJson('/api/v1/chat/limits')->assertOk()->assertJsonPath('data.can_create_group', false);
});
