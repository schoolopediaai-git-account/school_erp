<?php

use App\Livewire\Settings\ElibrarySettings as ElibrarySettingsPage;
use App\Livewire\Settings\GameSettings as GameSettingsPage;
use App\Models\GameSetting;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\SmartClass\GameSettings;
use Livewire\Livewire;

/*
| Settings -> Games settings (docs/design/smart-class-games-plan.md 7a,
| 7 Q10): its own page, tick (games.settings) and table (game_settings),
| apart from E-library settings. The biggest game file starts at 2 MB, is at
| least 1 MB, and is never saved above the server's own upload limit, which
| the page shows.
*/

beforeEach(function () {
    School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    app(SchoolContext::class)->forget();
    app(RoleAbilities::class)->forget();

    $role = fn (string $code) => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => 'staff']);
    $this->admin = User::factory()->create(['role_id' => $role('admin')->id]);
    $this->principal = User::factory()->create(['role_id' => $role('principal')->id]);
    $this->teacher = User::factory()->create(['role_id' => $role('teacher')->id]);
});

/** A server whose PHP takes uploads up to this many MB. */
function gameServerLimit(int $mb): void
{
    test()->partialMock(GameSettings::class, fn ($mock) => $mock
        ->shouldReceive('serverUploadLimitBytes')->andReturn($mb * 1024 * 1024));
}

it('opens for games.settings only - admin and principal by default - and is a menu entry under Settings', function () {
    expect(Abilities::allows($this->admin, 'games.settings'))->toBeTrue()
        ->and(Abilities::allows($this->principal, 'games.settings'))->toBeTrue()
        ->and(Abilities::allows($this->teacher, 'games.settings'))->toBeFalse()
        ->and(collect(Abilities::catalogue(false)['System'] ?? [])->pluck('ability'))->toContain('games.settings');

    $this->actingAs($this->admin)->get(route('settings.games'))->assertOk()->assertSee('Biggest game file (MB)');
    $this->actingAs($this->teacher)->get(route('settings.games'))->assertForbidden();
    Livewire::actingAs($this->teacher)->test(GameSettingsPage::class)->assertForbidden();
});

it('starts at 2 MB, shows the server limit and saves a new size', function () {
    gameServerLimit(40);

    Livewire::actingAs($this->admin)->test(GameSettingsPage::class)
        ->assertSet('max_game_mb', '2')
        ->assertSee('This website takes files up to 40 MB, so you can set 1 to 40 MB.')
        ->set('max_game_mb', '5')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast');

    expect(app(GameSettings::class)->maxGameMb())->toBe(5)
        ->and(app(GameSettings::class)->maxGameBytes())->toBe(5 * 1024 * 1024)
        ->and(GameSetting::query()->count())->toBe(1)
        ->and(GameSetting::current()->updated_by)->toBe($this->admin->id);
});

it('refuses below 1 MB or above the server limit, with the reason', function (string $value, string $message) {
    gameServerLimit(8);

    Livewire::actingAs($this->admin)->test(GameSettingsPage::class)
        ->set('max_game_mb', $value)
        ->call('save')
        ->assertHasErrors('max_game_mb')
        ->assertSee($message);

    expect(GameSetting::current()->max_game_mb)->toBe(2);
})->with([
    ['0', 'The biggest game file must be 1 MB or more.'],
    ['9', 'This website takes files up to 8 MB, so the biggest game file can be at most 8 MB.'],
    ['', 'required'],
    ['abc', 'must be an integer'],
]);

it('caps the bytes at the server limit when the setting is above it', function () {
    GameSetting::current()->forceFill(['max_game_mb' => 50])->save();
    gameServerLimit(8);

    expect(app(GameSettings::class)->maxGameBytes())->toBe(8 * 1024 * 1024);
});

it('has no Games card on E-library settings any more', function () {
    Livewire::actingAs($this->admin)->test(ElibrarySettingsPage::class)
        ->assertDontSee('Biggest game file');
});
