<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Settings\Appearance;
use App\Livewire\ThemeToggle;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\AppearanceService;
use App\Support\Access\Abilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| Theme & fonts: each person's own colour theme, font sizes and light or dark.
| What one person picks changes nobody else's screen (owner, 2026-09-14).
*/

beforeEach(function () {
    $school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->principal = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal', 'scope' => 'staff'])->id]);
    $this->teacher = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher', 'scope' => 'staff'])->id]);
    $this->look = app(AppearanceService::class);
});

it('starts everybody in copper, light, at the sizes the app was built with', function () {
    expect($this->look->current($this->teacher)['brand'])->toBe('copper')
        ->and($this->look->current($this->teacher)['sizes']['body'])->toBe(15)
        ->and($this->look->cssVariables($this->teacher))->toBe('');

    $this->actingAs($this->teacher)->get('/settings/appearance')
        ->assertOk()
        ->assertSee('data-brand="copper"', false)
        ->assertSee('data-mode="light"', false);
});

it('keeps one person’s theme and sizes to that person', function () {
    $this->look->save($this->teacher, 'forest', ['body' => '17', 'display' => 40]);

    expect($this->teacher->fresh()->appearance)->toBe(['brand' => 'forest', 'sizes' => ['body' => 17]])
        ->and($this->look->cssVariables($this->teacher->fresh()))->toBe('--fs-body: 17px')
        ->and($this->principal->fresh()->appearance)->toBeNull();

    $this->actingAs($this->teacher)->get(route('notifications.index'))
        ->assertSee('data-brand="forest"', false)
        ->assertSee('--fs-body: 17px', false);

    // The principal's screen is exactly as it was.
    $this->actingAs($this->principal)->get(route('notifications.index'))
        ->assertSee('data-brand="copper"', false)
        ->assertDontSee('--fs-body', false);

    // Back to how it shipped stores nothing at all.
    $this->look->save($this->teacher, 'copper', []);
    expect($this->teacher->fresh()->appearance)->toBeNull();
});

it('refuses a theme it does not have and a size out of range', function (string $brand, array $sizes, string $field) {
    try {
        $this->look->save($this->teacher, $brand, $sizes);
        $this->fail('It was saved.');
    } catch (DomainRefusal $e) {
        expect($e->field)->toBe($field);
    }
})->with([
    'unknown theme' => ['purple', [], 'brand'],
    'below the 14px floor' => ['copper', ['body' => '12'], 'sizes.body'],
    'too big' => ['copper', ['display' => '90'], 'sizes.display'],
    'not a number' => ['copper', ['label' => 'big'], 'sizes.label'],
]);

it('lets each person pick light or dark for themselves', function () {
    Livewire::actingAs($this->teacher)->test(ThemeToggle::class)
        ->assertSet('mode', 'light')
        ->call('save', 'dark');

    expect($this->teacher->fresh()->theme_mode)->toBe('dark');

    $this->actingAs($this->teacher)->get(route('notifications.index'))->assertSee('data-mode="dark"', false);
    $this->actingAs($this->principal)->get(route('notifications.index'))->assertSee('data-mode="light"', false);
});

it('opens Theme & fonts for everybody, and it cannot be taken away', function () {
    expect(Abilities::ALWAYS)->toContain('settings.appearance')
        ->and(Abilities::for($this->teacher))->toContain('settings.appearance');

    $this->actingAs($this->teacher)->get('/settings/appearance')->assertOk();

    $this->actingAs($this->teacher)->get(route('notifications.index'))
        ->assertOk()
        ->assertSee('Theme &amp; fonts', false)
        ->assertSee('Light or dark');
});

it('previews, refuses, saves and undoes on the screen - for the one using it', function () {
    Livewire::actingAs($this->teacher)->test(Appearance::class)
        ->set('brand', 'royal')
        ->set('sizes.body', '12')
        ->call('save')
        ->assertHasErrors('sizes.body');

    expect($this->teacher->fresh()->appearance)->toBeNull();

    Livewire::actingAs($this->teacher)->test(Appearance::class)
        ->set('brand', 'royal')
        ->set('sizes.label', '16')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('appearance-saved')
        ->call('defaults')
        ->assertSet('sizes.label', 14)
        ->call('discard')
        ->assertSet('sizes.label', 16)
        ->assertSet('brand', 'royal');

    expect($this->look->current($this->principal)['brand'])->toBe('copper');

    Livewire::actingAs($this->principal)->test(Appearance::class)
        ->assertSet('brand', 'copper')
        ->assertSet('sizes.label', 14);
});

it('reads and sets a person’s own look from the app', function () {
    Sanctum::actingAs($this->teacher, ['dashboard.view']);

    $this->getJson('/api/v1/appearance')
        ->assertOk()
        ->assertJsonPath('data.brand', 'copper')
        ->assertJsonPath('data.brands', ['copper', 'forest', 'royal'])
        ->assertJsonPath('data.mode', 'light')
        ->assertJsonPath('data.sizes.body', 15);

    // Only what is sent changes.
    $this->putJson('/api/v1/appearance', ['sizes' => ['small' => 16]])->assertOk()->assertJsonPath('data.sizes.small', 16);
    $this->putJson('/api/v1/appearance', ['brand' => 'forest'])
        ->assertOk()
        ->assertJsonPath('data.brand', 'forest')
        ->assertJsonPath('data.sizes.small', 16);

    $this->putJson('/api/v1/appearance', ['sizes' => ['body' => 3]])->assertStatus(422)->assertJsonPath('code', 'domain_refusal');

    $this->putJson('/api/v1/appearance/mode', ['mode' => 'dark'])->assertOk()->assertJsonPath('data.mode', 'dark');
    $this->putJson('/api/v1/appearance/mode', ['mode' => 'purple'])->assertStatus(422);

    expect($this->teacher->fresh()->theme_mode)->toBe('dark')
        ->and($this->principal->fresh()->appearance)->toBeNull();
});

// ------------------------------------------------------------ for everyone

function appearanceAdmin(): User
{
    return User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'admin'], ['name' => 'Administrator', 'scope' => 'staff'])->id]);
}

it('gives "set the look for everyone" to the admin and super admin only', function () {
    $admin = appearanceAdmin();
    $super = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'super_admin'], ['name' => 'Super admin', 'scope' => 'system'])->id]);

    expect(Abilities::all())->toContain(AppearanceService::EVERYONE)
        ->and(Abilities::defaults('admin'))->toContain(AppearanceService::EVERYONE)
        ->and(Abilities::defaults('principal'))->not->toContain(AppearanceService::EVERYONE)
        ->and(Abilities::defaults('teacher'))->not->toContain(AppearanceService::EVERYONE)
        ->and(Gate::forUser($admin)->allows(AppearanceService::EVERYONE))->toBeTrue()
        ->and(Gate::forUser($super)->allows(AppearanceService::EVERYONE))->toBeTrue()
        ->and(Gate::forUser($this->teacher)->allows(AppearanceService::EVERYONE))->toBeFalse();

    // It is offered on the Permissions screen like the other in-page actions.
    expect(collect(Abilities::catalogue())->flatten(1)->pluck('ability'))->toContain(AppearanceService::EVERYONE);
});

it('makes one look everyone’s, clearing what each person chose, from the screen', function () {
    $admin = appearanceAdmin();
    $other = School::create(['name' => 'Another School', 'board_code' => 'ICSE']);

    $this->look->save($this->teacher, 'royal', ['body' => 18]);
    $this->look->setMode($this->teacher, 'light');
    $this->look->save($this->principal, 'copper', ['label' => 16]);

    Livewire::actingAs($admin)->test(Appearance::class)
        ->assertSee('For everyone')
        ->set('brand', 'forest')
        ->set('sizes.body', '17') // not saved first - what is on the page is what applies
        ->set('everyoneMode', 'dark')
        ->call('applyToEveryone')
        ->assertHasNoErrors()
        ->assertDispatched('appearance-saved', mode: 'dark')
        ->assertDispatched('toast', variant: 'success', message: 'Applied to 3 people.')
        ->assertSet('brand', 'forest');

    foreach ([$this->teacher, $this->principal, $admin] as $person) {
        $person = $person->fresh();

        expect($person->appearance)->toBeNull()
            ->and($person->theme_mode)->toBeNull()
            ->and($this->look->current($person)['brand'])->toBe('forest')
            ->and($this->look->current($person)['sizes']['body'])->toBe(17)
            ->and($this->look->current($person)['sizes']['label'])->toBe(14)
            ->and($this->look->modeFor($person))->toBe('dark');
    }

    expect(School::query()->orderBy('id')->first()->default_appearance)->toBe(['brand' => 'forest', 'sizes' => ['body' => 17], 'mode' => 'dark'])
        ->and($other->fresh()->default_appearance)->toBeNull();

    $this->actingAs($this->teacher->fresh())->get(route('notifications.index'))
        ->assertSee('data-brand="forest"', false)
        ->assertSee('data-mode="dark"', false)
        ->assertSee('--fs-body: 17px', false);

    // The sign-in page is not the school's: a browser that remembers nobody
    // opens in the look the app was built with.
    auth()->logout();
    $this->get('/login')->assertSee('data-brand="copper"', false)->assertSee('data-mode="light"', false);
});

it('still lets a person choose their own afterwards, for themselves only, and starts new people on the school’s look', function () {
    $this->look->applyToEveryone(appearanceAdmin(), 'forest', ['body' => 17], 'dark');

    $this->look->save($this->teacher->fresh(), 'royal', []);
    $this->look->setMode($this->teacher->fresh(), 'light');

    expect($this->look->current($this->teacher->fresh())['brand'])->toBe('royal')
        ->and($this->look->modeFor($this->teacher->fresh()))->toBe('light')
        ->and($this->look->current($this->principal->fresh())['brand'])->toBe('forest')
        ->and($this->look->modeFor($this->principal->fresh()))->toBe('dark');

    // Choosing exactly the shipped look is a choice of its own while the
    // school looks different - it is kept, not read as "follow the school".
    $this->look->save($this->principal->fresh(), 'copper', []);
    expect($this->principal->fresh()->appearance)->not->toBeNull()
        ->and($this->look->current($this->principal->fresh())['brand'])->toBe('copper')
        ->and($this->look->current($this->principal->fresh())['sizes']['body'])->toBe(15);

    $newcomer = User::factory()->create(['role_id' => $this->teacher->role_id]);

    expect($this->look->current($newcomer)['brand'])->toBe('forest')
        ->and($this->look->current($newcomer)['sizes']['body'])->toBe(17)
        ->and($this->look->modeFor($newcomer))->toBe('dark');
});

it('shows the sign-in page in the look last used on this browser, else copper', function () {
    $this->look->applyToEveryone(appearanceAdmin(), 'forest', [], 'light');
    $this->look->save($this->teacher->fresh(), 'royal', ['body' => 17]);
    $this->look->setMode($this->teacher->fresh(), 'dark');

    // A browser nobody has signed in on yet: copper, whatever the school chose.
    $this->get('/login')->assertSee('data-brand="copper"', false)->assertSee('data-mode="light"', false);

    $kept = json_encode(['brand' => 'royal', 'sizes' => ['body' => 17], 'mode' => 'dark']);

    $this->actingAs($this->teacher->fresh())->get(route('notifications.index'))
        ->assertCookie(AppearanceService::DEVICE_COOKIE, $kept);

    auth()->logout();

    $this->withCookie(AppearanceService::DEVICE_COOKIE, $kept)->get('/login')
        ->assertSee('data-brand="royal"', false)
        ->assertSee('data-mode="dark"', false)
        ->assertSee('--fs-body: 17px', false);

    // A cookie that makes no sense is read as the defaults, not an error.
    $this->withCookie(AppearanceService::DEVICE_COOKIE, '{"brand":"purple","sizes":"big","mode":"grey"}')->get('/login')
        ->assertOk()
        ->assertSee('data-brand="copper"', false)
        ->assertSee('data-mode="light"', false);
});

it('refuses a teacher on the screen and the API, and shows them no card', function () {
    $this->look->save($this->principal, 'royal', []);

    Livewire::actingAs($this->teacher)->test(Appearance::class)
        ->assertDontSee('For everyone')
        ->assertDontSee('Apply to everyone')
        ->set('brand', 'forest')
        ->call('applyToEveryone')
        ->assertForbidden();

    Sanctum::actingAs($this->teacher, Abilities::for($this->teacher));

    $this->putJson('/api/v1/appearance/everyone', ['brand' => 'forest', 'mode' => 'dark'])
        ->assertForbidden()
        ->assertJsonPath('code', 'missing_ability');

    expect(School::query()->first()->default_appearance)->toBeNull()
        ->and($this->principal->fresh()->appearance)->toBe(['brand' => 'royal', 'sizes' => []]);
});

it('refuses a bad theme, size or mode for everyone and writes nothing', function (string $brand, array $sizes, string $mode, string $field) {
    $this->look->save($this->teacher, 'royal', ['body' => 18]);
    $this->look->setMode($this->teacher, 'dark');

    try {
        $this->look->applyToEveryone(appearanceAdmin(), $brand, $sizes, $mode);
        $this->fail('It was applied.');
    } catch (DomainRefusal $e) {
        expect($e->field)->toBe($field);
    }

    expect(School::query()->first()->default_appearance)->toBeNull()
        ->and($this->teacher->fresh()->appearance)->toBe(['brand' => 'royal', 'sizes' => ['body' => 18]])
        ->and($this->teacher->fresh()->theme_mode)->toBe('dark');
})->with([
    'unknown theme' => ['purple', [], 'dark', 'brand'],
    'below the floor' => ['forest', ['body' => '12'], 'dark', 'sizes.body'],
    'not a number' => ['forest', ['label' => 'big'], 'dark', 'sizes.label'],
    'unknown mode' => ['forest', [], 'grey', 'mode'],
]);

it('puts a refused mode under the light/dark choice on the screen', function () {
    Livewire::actingAs(appearanceAdmin())->test(Appearance::class)
        ->set('everyoneMode', 'grey')
        ->call('applyToEveryone')
        ->assertHasErrors('everyoneMode')
        ->assertDispatched('toast', variant: 'error');

    expect(School::query()->first()->default_appearance)->toBeNull();
});

it('applies the school’s look for everyone over the API', function () {
    $admin = appearanceAdmin();
    $this->look->save($this->teacher, 'royal', []);

    Sanctum::actingAs($admin, Abilities::for($admin));

    $this->putJson('/api/v1/appearance/everyone', ['brand' => 'forest', 'sizes' => ['body' => 17], 'mode' => 'dark'])
        ->assertOk()
        ->assertJsonPath('data.brand', 'forest')
        ->assertJsonPath('data.mode', 'dark')
        ->assertJsonPath('data.sizes.body', 17)
        ->assertJsonPath('data.sizes.display', 40)
        ->assertJsonPath('data.users_updated', 3);

    expect($this->look->current($this->teacher->fresh())['brand'])->toBe('forest');

    $this->getJson('/api/v1/appearance')->assertJsonPath('data.brand', 'forest')->assertJsonPath('data.mode', 'dark');

    $this->putJson('/api/v1/appearance/everyone', ['brand' => 'forest', 'mode' => 'grey'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'domain_refusal');

    $this->putJson('/api/v1/appearance/everyone', ['sizes' => ['body' => 3]])->assertStatus(422);

    expect(School::query()->first()->default_appearance)->toBe(['brand' => 'forest', 'sizes' => ['body' => 17], 'mode' => 'dark']);
});
