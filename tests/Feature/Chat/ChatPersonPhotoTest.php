<?php

use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\Chat\ChatFeed;
use App\Services\Chat\ChatFiles;
use App\Services\Chat\ChatPeople;
use App\Services\Chat\ChatService;
use App\Services\PermissionService;
use App\Services\StaffService;
use App\Support\Chat\ChatScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Push\Push;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/*
| A staff member's photo in chat (fix 2026-11-13): served by the chat's own
| door, GET /chat/people/{user}/photo (web) and /api/v1/chat/people/{user}/photo
| (token), for anybody with chat.use - not the staff file route, which needs
| staff.view and a session. Every photo_url of a person in a chat answer
| points at the door of the surface that asked.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    Storage::fake(config('uploads.disk', 'local'));
    Storage::fake(ChatFiles::DISK);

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

    // Ravi has a photograph; Meena does not.
    app(StaffService::class)->attachDocument(
        Staff::query()->where('user_id', $this->ravi->id)->firstOrFail(),
        app(LookupCatalogue::class)->firstMappedTo('staff_document_type', 'PHOTO'),
        UploadedFile::fake()->image('ravi.jpg', 300, 375),
    );

    $this->as = function (User $user, ?array $abilities = null): void {
        app(ChatScope::class)->forget();
        app(ChatPeople::class)->forget();
        Sanctum::actingAs($user, $abilities ?? ['chat.use', 'chat.create_group', 'chat.send_files']);
    };

    app()->instance(Push::class, new class extends Push
    {
        public function enabled(): bool
        {
            return false;
        }
    });
});

it('lets a teacher without staff.view see another staffs photo through the chat, web and app', function () {
    expect(Gate::forUser($this->meena)->allows('staff.view'))->toBeFalse();

    // The staff file route is shut to her - the reason for the chat door.
    $staffFile = Staff::query()->where('user_id', $this->ravi->id)->firstOrFail()->photo;
    $this->actingAs($this->meena)->get(route('files.staff', ['document' => $staffFile]))->assertForbidden();

    $web = $this->actingAs($this->meena)->get("/chat/people/{$this->ravi->id}/photo")->assertOk();
    expect($web->headers->get('Cache-Control'))->toContain('private')
        ->and($web->headers->get('Content-Type'))->toStartWith('image/');

    ($this->as)($this->meena);
    $api = $this->get("/api/v1/chat/people/{$this->ravi->id}/photo")->assertOk();
    expect($api->headers->get('Cache-Control'))->toContain('private');
});

it('refuses the photo without chat.use, on the web and through a token', function () {
    app(PermissionService::class)->set($this->teacherRole, 'chat.use', false, $this->admin);

    $this->actingAs($this->meena)->get("/chat/people/{$this->ravi->id}/photo")->assertForbidden();

    // A token that predates chat.use going: the role decides.
    ($this->as)($this->meena, ['chat.use']);
    $this->getJson("/api/v1/chat/people/{$this->ravi->id}/photo")->assertForbidden();

    // A token that never carried it.
    ($this->as)($this->ravi, ['students.view']);
    $this->getJson("/api/v1/chat/people/{$this->meena->id}/photo")->assertForbidden()->assertJsonPath('code', 'missing_ability');
});

it('refuses a parent token', function () {
    $parent = User::factory()->create(['role_id' => $this->parentRole->id]);

    ($this->as)($parent, ['chat.use']);
    $this->getJson("/api/v1/chat/people/{$this->ravi->id}/photo")->assertForbidden();
});

it('answers 404 for a parent, a login without a staff record, no photo, or nobody', function () {
    $parent = User::factory()->create(['role_id' => $this->parentRole->id]);
    $noStaff = User::factory()->create(['role_id' => $this->teacherRole->id]);

    ($this->as)($this->meena);

    $this->getJson("/api/v1/chat/people/{$parent->id}/photo")->assertNotFound();
    $this->getJson("/api/v1/chat/people/{$noStaff->id}/photo")->assertNotFound();
    $this->getJson("/api/v1/chat/people/{$this->meena->id}/photo")->assertNotFound();
    $this->getJson('/api/v1/chat/people/999999/photo')->assertNotFound();

    $this->actingAs($this->meena)->get("/chat/people/{$parent->id}/photo")->assertNotFound();
});

it('points every person photo_url at the web door on the website and the api door on the app', function () {
    $chat = app(ChatService::class);
    $direct = $chat->openDirect($this->meena, $this->ravi->id);
    $chat->send($this->ravi, $direct->id, 'PT marks by Friday', (string) Str::uuid());
    app(ChatScope::class)->forget();
    $mine = $chat->send($this->meena, $direct->id, 'Sending now', (string) Str::uuid());

    $webDoor = url("/chat/people/{$this->ravi->id}/photo");
    $apiDoor = url("/api/v1/chat/people/{$this->ravi->id}/photo");

    // The website: what the Chat page draws from (not an /api request).
    app(ChatPeople::class)->forget();
    $entry = app(ChatFeed::class)->conversations($this->meena, [$direct->id])[0];
    expect($entry['photo_url'])->toStartWith($webDoor.'?v=')
        ->and(app(ChatPeople::class)->get($this->meena->id)['photo_url'])->toBeNull();

    // The app: the list, the staff picker, message info, group members.
    ($this->as)($this->meena);
    expect($this->getJson('/api/v1/chat/conversations')->assertOk()->json('data.0.photo_url'))->toStartWith($apiDoor.'?v=');
    expect($this->getJson("/api/v1/chat/conversations/{$direct->id}")->json('data.photo_url'))->toStartWith($apiDoor.'?v=');

    $picked = collect($this->getJson('/api/v1/chat/staff')->assertOk()->json('data'))->firstWhere('user_id', $this->ravi->id);
    expect($picked['photo_url'])->toStartWith($apiDoor.'?v=');

    // Ravi read it, so he is under "read" in the info.
    app(ChatScope::class)->forget();
    $chat->markRead($this->ravi, $direct->id, $mine->id);
    ($this->as)($this->meena);
    $info = $this->getJson("/api/v1/chat/messages/{$mine->id}/info")->assertOk();
    expect($info->json('data.read.0.photo_url'))->toStartWith($apiDoor.'?v=');

    $group = (int) $this->postJson('/api/v1/chat/conversations/group', [
        'title' => 'Class X teachers', 'members' => [$this->ravi->id],
    ])->assertCreated()->json('data.id');
    $ravi = collect($this->getJson("/api/v1/chat/conversations/{$group}/members")->json('data.members'))->firstWhere('user_id', $this->ravi->id);
    expect($ravi['photo_url'])->toStartWith($apiDoor.'?v=');

    // The address it hands out opens.
    $this->get((string) $picked['photo_url'])->assertOk();
});

it('makes a group from the app as multipart: members[], only_admins_send=1 and a photo', function () {
    ($this->as)($this->meena);

    $response = $this->post('/api/v1/chat/conversations/group', [
        'title' => 'Exam duty',
        'members' => [(string) $this->ravi->id],
        'only_admins_send' => '1',
        'photo' => UploadedFile::fake()->image('group.jpg', 400, 400),
    ], ['Accept' => 'application/json'])->assertCreated();

    $id = (int) $response->json('data.id');
    expect($response->json('data.type'))->toBe('group')
        ->and($response->json('data.only_admins_send'))->toBeTrue()
        ->and($response->json('data.members'))->toBe(2);

    $info = $this->getJson("/api/v1/chat/conversations/{$id}/members")->assertOk();
    expect($info->json('data.has_photo'))->toBeTrue()
        ->and($info->json('data.only_admins_send'))->toBeTrue();

    $this->get("/api/v1/chat/conversations/{$id}/photo")->assertOk();

    // only_admins_send=0 the same way.
    $off = $this->post('/api/v1/chat/conversations/group', [
        'title' => 'Staff room', 'members' => [(string) $this->ravi->id], 'only_admins_send' => '0',
    ], ['Accept' => 'application/json'])->assertCreated();
    expect($off->json('data.only_admins_send'))->toBeFalse();
});
