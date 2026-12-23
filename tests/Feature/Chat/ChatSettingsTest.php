<?php

use App\Livewire\Settings\ChatSettings;
use App\Models\AcademicSession;
use App\Models\ChatSetting;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\Chat\ChatSettingsService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| Settings -> Chat settings (staff-chat-plan.md 2 item 13, 9; C1.10): the
| owner's defaults, the file types from the `chat_file_type` list, program
| files never allowed, the server's real upload limit shown, and only
| chat.settings may change it (its own tick since 2026-11-13).
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->principal = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal', 'scope' => 'staff'])->id]);
    $this->teacher = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher', 'scope' => 'staff'])->id]);
    $this->settings = app(ChatSettingsService::class);
});

it('starts with the owner’s defaults: 5 MB, every listed file type, 100 people, 15 and 60 minutes', function () {
    $setting = $this->settings->current();

    expect($setting->max_file_mb)->toBe(5)
        ->and($setting->max_group_members)->toBe(100)
        ->and($setting->edit_minutes)->toBe(15)
        ->and($setting->delete_minutes)->toBe(60)
        ->and($this->settings->allowedFileTypes($setting))
        ->toBe(['jpg', 'png', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'zip']);
});

it('takes the file types from the list, and never offers a program file added to it', function () {
    DB::table('lookups')->insert([
        'school_id' => 0, 'type' => 'chat_file_type', 'code' => 'exe', 'name' => 'Program', 'sort_order' => 999,
        'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(LookupCatalogue::class)->forget();

    expect($this->settings->fileTypeOptions())->not->toHaveKey('exe')
        ->and(ChatSettingsService::isBlocked('EXE'))->toBeTrue()
        ->and(ChatSettingsService::isBlocked('pdf'))->toBeFalse();

    Livewire::actingAs($this->principal)->test(ChatSettings::class)
        ->set('allowed_file_types', ['pdf', 'exe'])
        ->call('save')
        ->assertHasErrors('allowed_file_types.1');
});

it('saves what the principal sets, in the list’s order', function () {
    Livewire::actingAs($this->principal)->test(ChatSettings::class)
        ->assertSet('max_file_mb', '5')
        ->set('max_file_mb', 10)
        ->set('allowed_file_types', ['pdf', 'jpg'])
        ->set('max_group_members', 40)
        ->set('edit_minutes', 0)
        ->set('delete_minutes', 30)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('allowed_file_types', ['jpg', 'pdf']);

    $row = ChatSetting::query()->sole();

    expect($row->max_file_mb)->toBe(10)
        ->and($row->allowed_file_types)->toBe(['jpg', 'pdf'])
        ->and($row->max_group_members)->toBe(40)
        ->and($row->edit_minutes)->toBe(0)
        ->and($row->delete_minutes)->toBe(30)
        ->and($row->updated_by)->toBe($this->principal->id);
});

it('lets the principal allow no files at all - text only', function () {
    Livewire::actingAs($this->principal)->test(ChatSettings::class)
        ->set('allowed_file_types', [])
        ->call('save')
        ->assertHasNoErrors();

    expect($this->settings->allowedFileTypes())->toBe([]);
});

it('refuses numbers out of range, empty boxes and words', function (string $field, mixed $value) {
    Livewire::actingAs($this->principal)->test(ChatSettings::class)
        ->set($field, $value)
        ->call('save')
        ->assertHasErrors($field);

    expect(ChatSetting::query()->first()?->max_file_mb ?? 5)->toBe(5);
})->with([
    'file size 0' => ['max_file_mb', 0],
    'file size 51' => ['max_file_mb', 51],
    'file size empty' => ['max_file_mb', ''],
    'file size words' => ['max_file_mb', 'five'],
    'group of 2' => ['max_group_members', 2],
    'group of 501' => ['max_group_members', 501],
    'edit -1' => ['edit_minutes', -1],
    'delete a day and more' => ['delete_minutes', 1441],
]);

it('shows the server’s real upload limit, and warns when the setting is above it', function () {
    $server = $this->settings->serverUploadLimitBytes();

    expect(ChatSettingsService::iniBytes('8M'))->toBe(8 * 1024 * 1024)
        ->and(ChatSettingsService::iniBytes('512K'))->toBe(512 * 1024)
        ->and(ChatSettingsService::iniBytes('1G'))->toBe(1024 ** 3)
        ->and(ChatSettingsService::iniBytes('0'))->toBe(0)
        ->and(ChatSettingsService::iniBytes(''))->toBe(0);

    $page = Livewire::actingAs($this->principal)->test(ChatSettings::class);

    if ($server === null) {
        $page->assertSee('This server sets no upload limit of its own.');

        return;
    }

    $page->assertSee('This server takes files up to')
        ->assertDontSee('Above the server limit');

    // One MB above what this server takes (capped at the setting's own most).
    $above = intdiv($server, 1024 * 1024) + 1;

    if ($above <= ChatSettingsService::MAX_FILE_MB) {
        $page->set('max_file_mb', $above)->assertSee('Above the server limit');
        expect($this->settings->effectiveMaxFileBytes(new ChatSetting(['max_file_mb' => $above])))->toBe($server);
    }
});

it('turns away anybody without chat.settings, on the page and on save', function () {
    $this->actingAs($this->teacher)->get(route('settings.chat'))->assertForbidden();

    Livewire::actingAs($this->teacher)->test(ChatSettings::class)->assertForbidden();
});
