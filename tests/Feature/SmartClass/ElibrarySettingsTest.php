<?php

use App\Livewire\Settings\ElibrarySettings as ElibrarySettingsPage;
use App\Models\AcademicSession;
use App\Models\ElibrarySetting;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\SmartClass\ElibrarySettings;
use Livewire\Livewire;

/*
| Settings -> E-library settings (docs/design/smart-class-elibrary-plan.md
| 7, 9.4; E8.1): the biggest PDF (default 20 MB) - never saved above the
| server's own upload limit, which the page shows - and allow download
| (default off). Only elibrary.settings opens it.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(RoleAbilities::class)->forget();

    $role = fn (string $code) => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => 'staff']);
    $this->admin = User::factory()->create(['role_id' => $role('admin')->id]);
    $this->teacher = User::factory()->create(['role_id' => $role('teacher')->id]);
});

/** A server whose PHP takes uploads up to this many MB. */
function elibraryServerLimit(int $mb): void
{
    test()->partialMock(ElibrarySettings::class, fn ($mock) => $mock
        ->shouldReceive('serverUploadLimitBytes')->andReturn($mb * 1024 * 1024));
}

it('starts at 20 MB with download off', function () {
    $settings = app(ElibrarySettings::class);

    expect($settings->maxUploadMb())->toBe(20)
        ->and($settings->allowDownload())->toBeFalse()
        ->and(ElibrarySetting::query()->count())->toBe(1);
});

it('saves the biggest PDF and allow download', function () {
    Livewire::actingAs($this->admin)->test(ElibrarySettingsPage::class)
        ->assertSet('max_upload_mb', '20')
        ->assertSet('allow_download', false)
        ->set('max_upload_mb', '35')
        ->set('allow_download', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast');

    $settings = app(ElibrarySettings::class);
    expect($settings->maxUploadMb())->toBe(35)
        ->and($settings->allowDownload())->toBeTrue()
        ->and($settings->maxUploadBytes())->toBe(35 * 1024 * 1024);
});

it('cannot save more than the server takes, and shows the server limit', function () {
    elibraryServerLimit(8);

    Livewire::actingAs($this->admin)->test(ElibrarySettingsPage::class)
        ->assertSee('This website takes files up to 8 MB. The most you can set here is 8 MB.')
        ->set('max_upload_mb', '9')
        ->call('save')
        ->assertHasErrors(['max_upload_mb' => 'max'])
        ->assertSee('This website takes files up to 8 MB, so the biggest PDF can be at most 8 MB.')
        ->set('max_upload_mb', '8')
        ->call('save')
        ->assertHasNoErrors();

    expect(ElibrarySetting::current()->max_upload_mb)->toBe(8);
});

it('caps the biggest PDF by the server even when an older setting is higher', function () {
    ElibrarySetting::current()->forceFill(['max_upload_mb' => 50])->save();
    elibraryServerLimit(8);

    expect(app(ElibrarySettings::class)->maxUploadBytes())->toBe(8 * 1024 * 1024);
});

it('refuses an empty, zero or non-number size', function (string $value) {
    Livewire::actingAs($this->admin)->test(ElibrarySettingsPage::class)
        ->set('max_upload_mb', $value)
        ->call('save')
        ->assertHasErrors('max_upload_mb');

    expect(ElibrarySetting::current()->max_upload_mb)->toBe(20);
})->with(['', '0', 'abc', '-5']);

it('is closed to somebody without elibrary.settings, on the route and the component', function () {
    $this->actingAs($this->teacher)->get(route('settings.elibrary'))->assertForbidden();
    Livewire::actingAs($this->teacher)->test(ElibrarySettingsPage::class)->assertForbidden();

    $this->actingAs($this->admin)->get(route('settings.elibrary'))->assertOk()->assertSee('Biggest PDF (MB)');
});

// ------------------------------------------------------------ book zips (elibrary-flipbook-plan.md 4)

it('starts the book limits at 1024 KB a page and 500 pages, and saves new ones', function () {
    Livewire::actingAs($this->admin)->test(ElibrarySettingsPage::class)
        ->assertSet('max_book_page_kb', '1024')
        ->assertSet('max_book_pages', '500')
        ->assertSee('Biggest flip book page (KB)')
        ->assertSee('Most pages in a flip book')
        ->set('max_book_page_kb', '2048')
        ->set('max_book_pages', '800')
        ->call('save')
        ->assertHasNoErrors();

    $settings = app(ElibrarySettings::class);
    expect($settings->maxBookPageBytes())->toBe(2048 * 1024)
        ->and($settings->maxBookPages())->toBe(800)
        // The PDF settings are untouched.
        ->and($settings->maxUploadMb())->toBe(20);
});

it('takes the edges of the book limits', function () {
    Livewire::actingAs($this->admin)->test(ElibrarySettingsPage::class)
        ->set('max_book_page_kb', '100')->set('max_book_pages', '1')
        ->call('save')->assertHasNoErrors()
        ->set('max_book_page_kb', '5120')->set('max_book_pages', '1000')
        ->call('save')->assertHasNoErrors();

    expect(ElibrarySetting::current()->max_book_page_kb)->toBe(5120)
        ->and(ElibrarySetting::current()->max_book_pages)->toBe(1000);
});

it('refuses a book page size outside 100 to 5120 KB, with the reason', function (string $value, string $message) {
    Livewire::actingAs($this->admin)->test(ElibrarySettingsPage::class)
        ->set('max_book_page_kb', $value)
        ->call('save')
        ->assertHasErrors('max_book_page_kb')
        ->assertSee($message);

    expect(ElibrarySetting::current()->max_book_page_kb)->toBe(1024);
})->with([
    ['99', 'The biggest flip book page must be 100 KB or more.'],
    ['5121', 'The biggest flip book page can be at most 5120 KB (5 MB).'],
    ['', 'required'],
    ['abc', 'must be an integer'],
]);

it('refuses a page count outside 1 to 1000, with the reason', function (string $value, string $message) {
    Livewire::actingAs($this->admin)->test(ElibrarySettingsPage::class)
        ->set('max_book_pages', $value)
        ->call('save')
        ->assertHasErrors('max_book_pages')
        ->assertSee($message);

    expect(ElibrarySetting::current()->max_book_pages)->toBe(500);
})->with([
    ['0', 'A flip book must be allowed at least 1 page.'],
    ['1001', 'A flip book can have at most 1000 pages.'],
    ['2.5', 'must be an integer'],
]);
