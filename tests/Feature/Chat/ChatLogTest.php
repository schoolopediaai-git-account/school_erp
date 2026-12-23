<?php

use App\Livewire\Settings\ChatLog;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\Chat\Conversation;
use App\Models\Chat\File;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\Chat\ChatFiles;
use App\Services\Chat\ChatLog as ChatLogService;
use App\Services\Chat\ChatPeople;
use App\Services\Chat\ChatService;
use App\Services\Chat\GroupService;
use App\Support\Access\RoleAbilities;
use App\Support\Chat\ChatScope;
use App\Support\Context\SchoolContext;
use App\Support\License\LicenseModules;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;
use Livewire\Livewire;

/*
| Settings -> Chat log (staff-chat-tasks.md Phase 7, C7.1 - C7.4;
| staff-chat-plan.md 10.3, 14 Q3): only chat.view_logs opens the page and
| its file door, deleted and edited messages are shown with the text they
| had, group changes and the change list, opening a chat or a file is
| written to the activity log, the page cannot change anything, and staff
| on the Chat page are told chats may be checked.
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

    $role = fn (string $code, string $scope = 'staff') => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope]);

    $this->principal = User::factory()->create(['role_id' => $role('principal')->id]);
    $this->superAdmin = User::factory()->create(['role_id' => $role('super_admin', 'system')->id]);
    $this->adminUser = User::factory()->create(['role_id' => $role('admin')->id]);
    $this->parent = User::factory()->create(['role_id' => $role('parent', 'parent')->id]);

    $this->staff = function (string $first, string $last): User {
        $user = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id') ?? Role::create(['code' => 'teacher', 'name' => 'Teacher', 'scope' => 'staff'])->id, 'name' => strtolower($first)]);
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

    $this->chat = app(ChatService::class);
    $this->direct = $this->chat->openDirect($this->meena, $this->ravi->id);

    $this->send = function (User $from, Conversation $to, string $text) {
        ($this->fresh)();

        return $this->chat->send($from, $to->id, $text, (string) Str::uuid());
    };
});

/** Every module but staff chat (named apart from ChatAccessTest's helper). */
function chatLogLicenceOff(): void
{
    License::fake(new LicenseState(
        reason: null,
        modules: array_values(array_diff(LicenseModules::CODES, ['staff_chat'])),
        catalogue: LicenseModules::CODES,
    ));
    app(RoleAbilities::class)->forget();
}

// ------------------------------------------------------------ who may open

it('opens for the principal and the super admin, and turns everybody else away', function () {
    $this->actingAs($this->principal)->get(route('settings.chat-log'))->assertOk()->assertSee(__('Chat log'));
    $this->actingAs($this->superAdmin)->get(route('settings.chat-log'))->assertOk();

    $this->actingAs($this->meena)->get(route('settings.chat-log'))->assertForbidden();
    $this->actingAs($this->adminUser)->get(route('settings.chat-log'))->assertForbidden();
    $this->actingAs($this->parent)->get(route('settings.chat-log'))->assertForbidden();

    Livewire::actingAs($this->meena)->test(ChatLog::class)->assertForbidden();
});

it('shows Chat log in the principal’s menu, and not to a teacher', function () {
    $link = 'href="'.route('settings.chat-log').'"';

    $this->actingAs($this->principal)->get('/dashboard')->assertOk()->assertSee($link, false);
    $this->actingAs($this->meena)->get('/dashboard')->assertOk()->assertDontSee($link, false);
});

it('is hidden and closed when the licence has no staff chat', function () {
    chatLogLicenceOff();
    $link = 'href="'.route('settings.chat-log').'"';

    $this->actingAs($this->principal)->get(route('settings.chat-log'))->assertForbidden();
    $this->actingAs($this->principal)->get('/dashboard')->assertOk()->assertDontSee($link, false);
});

it('lets only chat.view_logs open a chat file through the log’s own door', function () {
    ($this->fresh)();
    [$message] = app(ChatFiles::class)->send($this->meena, $this->direct->id, [UploadedFile::fake()->create('PT-marks.pdf', 20, 'application/pdf')], [(string) Str::uuid()]);
    $url = route('settings.chat-log.file', ['file' => $message->file_id]);

    $this->actingAs($this->principal)->get($url)->assertOk()->assertDownload('PT-marks.pdf');
    $this->actingAs($this->meena)->get($url)->assertForbidden();
    $this->actingAs($this->anil)->get($url)->assertForbidden();
    $this->actingAs($this->parent)->get($url)->assertForbidden();

    // The principal is not in the chat: the Chat page's door stays shut to them.
    $this->actingAs($this->principal)->get(route('chat.file', ['file' => $message->file_id]))->assertForbidden();

    $this->actingAs($this->principal)->get(route('settings.chat-log.file', ['file' => 999999]))->assertNotFound();
});

// ------------------------------------------------------------- what it shows

it('lists a staff member’s chats, groups, and narrows by dates', function () {
    ($this->send)($this->meena, $this->direct, 'Hello Ravi');
    ($this->fresh)();
    $group = app(GroupService::class)->create($this->meena, 'Class 6 Teachers', [$this->anil->id]);
    ($this->send)($this->anil, $group, 'Morning');

    $service = app(ChatLogService::class);

    expect($service->staffOptions())->toContain('Meena Sharma', 'Ravi Kumar', 'Anil Verma')
        ->and($service->groupOptions())->toBe([$group->id => 'Class 6 Teachers']);

    $ravisChats = collect($service->conversations($this->ravi->id, null, null, null)->items());
    expect($ravisChats->pluck('title')->all())->toBe(['Meena Sharma and Ravi Kumar']);

    $meenasChats = collect($service->conversations($this->meena->id, null, null, null)->items());
    expect($meenasChats)->toHaveCount(2);

    $onlyGroup = collect($service->conversations(null, $group->id, null, null)->items());
    expect($onlyGroup->pluck('title')->all())->toBe(['Class 6 Teachers']);

    [$from, $to] = ChatLogService::range(now()->addDay()->format('Y-m-d'), now()->addDays(2)->format('Y-m-d'));
    expect($service->conversations($this->meena->id, null, $from, $to)->total())->toBe(0);

    [$from, $to] = ChatLogService::range(now()->format('Y-m-d'), now()->format('Y-m-d'));
    expect($service->conversations($this->meena->id, null, $from, $to)->total())->toBe(2);

    // Not-a-date in a box is no limit, not an error.
    expect(ChatLogService::range('nonsense', ''))->toBe([null, null]);
});

it('shows a deleted message with its text and who deleted it, and an edited one with its old text', function () {
    $deleted = ($this->send)($this->meena, $this->direct, 'Fees list is wrong');
    $edited = ($this->send)($this->ravi, $this->direct, 'Meeting at 10');

    ($this->fresh)();
    $this->chat->deleteForEveryone($this->meena, $deleted->id);
    ($this->fresh)();
    $this->chat->edit($this->ravi, $edited->id, 'Meeting at 11');

    Livewire::actingAs($this->principal)->test(ChatLog::class)
        ->call('open', $this->direct->id)
        ->assertSet('openId', $this->direct->id)
        ->assertSee('Fees list is wrong')
        ->assertSee(__('Deleted by :name at :time', ['name' => 'Meena Sharma', 'time' => $deleted->fresh()->deleted_at->format('d/m/Y H:i')]))
        ->assertSee('Meeting at 11')
        ->assertSee('Meeting at 10')
        ->assertSee(__('Edited at :time', ['time' => $edited->fresh()->edited_at->format('d/m/Y H:i')]))
        ->call('showTab', 'changes')
        ->assertSee(__(':actor deleted a message for everyone', ['actor' => 'Meena Sharma']))
        ->assertSee(__(':actor changed a message', ['actor' => 'Ravi Kumar']))
        ->call('showTab', 'people')
        ->assertSee('Meena Sharma')
        ->assertSee('Ravi Kumar');
});

it('shows group changes as grey lines with both names, and files through the log’s door', function () {
    ($this->fresh)();
    $group = app(GroupService::class)->create($this->meena, 'Class 6 Teachers', [$this->ravi->id]);
    ($this->fresh)();
    app(GroupService::class)->addMembers($this->meena, $group->id, [$this->anil->id]);
    ($this->fresh)();
    [$photo] = app(ChatFiles::class)->send($this->ravi, $group->id, [UploadedFile::fake()->image('board.jpg', 800, 600)], [(string) Str::uuid()]);

    $page = app(ChatLogService::class)->messages($group->id, null, null);
    $lines = collect($page->items())->where('system', true)->pluck('text')->all();

    expect($lines)->toContain('Meena Sharma made the group “Class 6 Teachers”', 'Meena Sharma added Anil Verma');

    $file = collect($page->items())->firstWhere('id', $photo->id)['file'];
    expect($file['url'])->toBe(route('settings.chat-log.file', ['file' => $photo->file_id]))
        ->and($file['thumb_url'])->toContain('/settings/chat-log/files/');
});

it('pages a big chat 50 messages at a time', function () {
    foreach (range(1, 55) as $i) {
        ($this->send)($this->meena, $this->direct, "Line {$i}");
    }

    $page = app(ChatLogService::class)->messages($this->direct->id, null, null);

    expect($page->total())->toBe(55)
        ->and($page->count())->toBe(ChatLogService::PAGE)
        ->and($page->lastPage())->toBe(2);
});

// --------------------------------------------------------- activity log

it('writes opening a chat and opening a file to the activity log, not a preview', function () {
    ($this->send)($this->meena, $this->direct, 'Hello');

    Livewire::actingAs($this->principal)->test(ChatLog::class)->call('open', $this->direct->id);

    $row = ActivityLog::query()->where('action', ChatLogService::ACTION_OPENED)->sole();
    expect($row->user_id)->toBe($this->principal->id)
        ->and($row->subject_type)->toBe('Conversation')
        ->and($row->subject_id)->toBe($this->direct->id)
        ->and($row->summary)->toContain('Meena Sharma and Ravi Kumar');

    ($this->fresh)();
    [$message] = app(ChatFiles::class)->send($this->meena, $this->direct->id, [UploadedFile::fake()->image('a.jpg', 600, 400)], [(string) Str::uuid()]);

    $this->actingAs($this->principal)->get(route('settings.chat-log.file', ['file' => $message->file_id, 'thumb' => 1]))->assertOk();
    expect(ActivityLog::query()->where('action', ChatLogService::ACTION_FILE)->count())->toBe(0);

    $this->actingAs($this->principal)->get(route('settings.chat-log.file', ['file' => $message->file_id]))->assertOk();
    $file = ActivityLog::query()->where('action', ChatLogService::ACTION_FILE)->sole();
    expect($file->subject_type)->toBe('File')
        ->and($file->subject_label)->toBe('a.jpg');
});

// ------------------------------------------------------------- read-only

it('has no way to send, change or delete anything', function () {
    // Its own methods - not the paging ones WithPagination brings.
    $fromTraits = collect(class_uses_recursive(ChatLog::class))
        ->flatMap(fn (string $trait) => array_map(fn (ReflectionMethod $m) => $m->name, (new ReflectionClass($trait))->getMethods()))
        ->all();

    $public = collect((new ReflectionClass(ChatLog::class))->getMethods(ReflectionMethod::IS_PUBLIC))
        ->filter(fn (ReflectionMethod $m) => $m->class === ChatLog::class && ! in_array($m->name, $fromTraits, true))
        ->map(fn (ReflectionMethod $m) => $m->name)
        ->sort()->values()->all();

    expect($public)->toBe(['clearFilters', 'close', 'mount', 'open', 'render', 'showTab', 'updated']);

    $message = ($this->send)($this->meena, $this->direct, 'Keep me');

    $html = Livewire::actingAs($this->principal)->test(ChatLog::class)->call('open', $this->direct->id)->html();
    expect($html)->not->toContain('wire:submit')
        ->and($html)->not->toContain('deleteForEveryone')
        ->and($html)->not->toContain('type="file"');

    expect($message->fresh()->body)->toBe('Keep me')
        ->and($message->fresh()->deleted_at)->toBeNull();
});

it('refuses a teacher who calls open from the browser', function () {
    Livewire::actingAs($this->meena)->test(ChatLog::class)->assertForbidden();
    expect(ActivityLog::query()->where('action', ChatLogService::ACTION_OPENED)->count())->toBe(0);
});

// ------------------------------------------------------------- the notice

it('tells staff on the Chat page that chats may be checked', function () {
    $this->actingAs($this->meena)->get(route('chat.index'))->assertOk()
        ->assertSee(__('Chats are saved and may be checked by the school.'));
});
