<?php

use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\LoginControlService;
use App\Support\Access\Abilities;
use App\Support\Access\PhoneTokens;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\License\LicenseModules;
use App\Support\Lookups\LookupCatalogue;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;
use Laravel\Sanctum\PersonalAccessToken;

/*
| Phone tokens and the licence (owner, 2026-11-16): a module switched on or
| off in the License Admin reaches a phone that is already signed in at its
| next request - no sign-out, no new sign-in. A token is minted with what the
| school gave the person before the licence (Abilities::granted), and the
| licence is applied on every request (User::tokenCan). /auth/me still
| answers with the licence applied.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->principal = User::factory()->create([
        'role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal', 'scope' => 'staff'])->id,
        'password' => bcrypt('secret-password'),
    ]);

    $this->licence = function (array $off): void {
        License::fake(new LicenseState(reason: null, modules: array_values(array_diff(LicenseModules::CODES, $off)), catalogue: LicenseModules::CODES));
        app(RoleAbilities::class)->forget();
        app('auth')->forgetGuards();
    };

    $this->signIn = fn (): string => $this->postJson('/api/v1/auth/login', [
        'email' => $this->principal->email, 'password' => 'secret-password', 'device_name' => 'Principal’s phone',
    ])->assertCreated()->json('data.token');
});

afterEach(fn () => License::fake());

it('mints the token before the licence, and lets the E-library in once Smart class is switched on - no new sign-in', function () {
    ($this->licence)(['smart_class', 'smart_elibrary', 'smart_games', 'smart_quiz']);
    $token = ($this->signIn)();

    // What the school gave, on the token; what the licence allows, on /auth/me.
    $stored = PersonalAccessToken::findToken($token)->abilities;
    expect($stored)->toContain('elibrary.view')->toContain('fees.collect')
        ->and($this->withToken($token)->getJson('/api/v1/auth/me')->assertOk()->json('data.abilities'))
        ->not->toContain('elibrary.view')->toContain('fees.collect');

    app('auth')->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/elibrary/home')->assertForbidden();

    // The owner ticks Smart class on; the phone's next request has it.
    ($this->licence)([]);

    $this->withToken($token)->getJson('/api/v1/elibrary/home')->assertOk();
    app('auth')->forgetGuards();
    expect($this->withToken($token)->getJson('/api/v1/auth/me')->assertOk()->json('data.abilities'))->toContain('elibrary.view');
    app('auth')->forgetGuards();
    expect(collect($this->withToken($token)->getJson('/api/v1/smart-class/modules')->assertOk()->json('data.modules'))->pluck('code'))
        ->toContain('elibrary');
});

it('stops a token at once when a module is switched off, and lets it back when it comes on again', function () {
    ($this->licence)([]);
    $token = ($this->signIn)();
    $this->withToken($token)->getJson('/api/v1/elibrary/home')->assertOk();

    ($this->licence)(['smart_elibrary']);
    $this->withToken($token)->getJson('/api/v1/elibrary/home')->assertForbidden();
    app('auth')->forgetGuards();
    expect($this->withToken($token)->getJson('/api/v1/auth/me')->json('data.abilities'))->not->toContain('elibrary.view');

    ($this->licence)([]);
    $this->withToken($token)->getJson('/api/v1/elibrary/home')->assertOk();
});

it('rewrites a token minted before 1.25.1 (licence already stripped) to the full grant on first use', function () {
    ($this->licence)([]);

    // As the old code minted it while Smart class was off, then marked by the update.
    $stripped = LicenseModules::strip(Abilities::granted($this->principal), ['smart_class', 'smart_elibrary', 'smart_games', 'smart_quiz']);
    $old = $this->principal->createToken('Old phone', [...$stripped, PhoneTokens::LICENCE_STRIPPED]);
    expect($old->accessToken->abilities)->not->toContain('elibrary.view');

    $this->withToken($old->plainTextToken)->getJson('/api/v1/elibrary/home')->assertOk();

    $abilities = $old->accessToken->fresh()->abilities;
    expect($abilities)->toContain('elibrary.view')
        ->not->toContain(PhoneTokens::LICENCE_STRIPPED)
        ->and($abilities)->toEqualCanonicalizing(Abilities::granted($this->principal));
});

it('leaves an unmarked narrow token as narrow as it was minted', function () {
    ($this->licence)([]);
    $narrow = $this->principal->createToken('Kiosk', ['students.view']);

    $this->withToken($narrow->plainTextToken)->getJson('/api/v1/elibrary/home')->assertForbidden();
    expect($narrow->accessToken->fresh()->abilities)->toBe(['students.view']);
});

it('still stops a token at once when the login is blocked', function () {
    ($this->licence)([]);
    $token = ($this->signIn)();
    $this->withToken($token)->getJson('/api/v1/elibrary/home')->assertOk();

    $admin = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'admin'], ['name' => 'Administrator'])->id]);
    app(LoginControlService::class)->block($this->principal, 'Left the school', $admin);

    app('auth')->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/elibrary/home')->assertUnauthorized();
});
