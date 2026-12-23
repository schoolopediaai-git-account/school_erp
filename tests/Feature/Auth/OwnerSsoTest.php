<?php

use App\Models\User;
use App\Support\Auth\OwnerSsoToken;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Insidedigit\ErpLicence\License;

/*
| One-click sign-in from the Owner Portal (POST /sso/owner). Tokens are built
| here exactly as the contract says the portal builds them: v1.<P>.<S>,
| base64url without padding, Ed25519 detached signature over "v1.<P>".
*/

const OWNER_SSO_REFUSED = 'This one-click sign-in did not work. Open the school again from the Owner Portal.';

function ownerSsoB64Url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/**
 * @param  array<string, mixed>  $overrides
 */
function ownerSsoToken(string $secretKey, array $overrides = []): string
{
    $now = time();

    $payload = array_merge([
        'iss' => 'owner-portal',
        // This ERP's own address, written the way the portal writes it.
        'aud' => OwnerSsoToken::audience(url('/')),
        'sub' => 'owner@school.test',
        'iat' => $now,
        'exp' => $now + 60,
        'jti' => bin2hex(random_bytes(16)),
    ], $overrides);

    $signed = 'v1.'.ownerSsoB64Url((string) json_encode($payload));

    return $signed.'.'.ownerSsoB64Url(sodium_crypto_sign_detached($signed, $secretKey));
}

beforeEach(function () {
    $pair = sodium_crypto_sign_keypair();
    $this->secretKey = sodium_crypto_sign_secretkey($pair);
    config(['owner_sso.public_key' => base64_encode(sodium_crypto_sign_publickey($pair))]);

    $this->owner = User::factory()->create(['email' => 'owner@school.test']);
});

it('signs the owner in and lands on the dashboard', function () {
    $this->post('/sso/owner', ['token' => ownerSsoToken($this->secretKey)])
        ->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($this->owner);
    expect(DB::table('owner_sso_tokens')->where('user_id', $this->owner->id)->count())->toBe(1);
});

it('matches the email without caring about capitals', function () {
    $this->post('/sso/owner', ['token' => ownerSsoToken($this->secretKey, ['sub' => 'Owner@School.TEST'])])
        ->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($this->owner);
});

it('replaces whoever was signed in on this browser', function () {
    $other = User::factory()->create();

    $this->actingAs($other)
        ->post('/sso/owner', ['token' => ownerSsoToken($this->secretKey)])
        ->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($this->owner);
});

it('does not exist while no public key is set', function (?string $key) {
    config(['owner_sso.public_key' => $key]);

    $this->post('/sso/owner', ['token' => ownerSsoToken($this->secretKey)])->assertNotFound();
    $this->assertGuest();
})->with([
    'missing' => null,
    'empty' => '',
    'not base64' => '***not-a-key***',
    'wrong length' => base64_encode('too-short'),
]);

it('refuses a token signed with another key', function () {
    $otherSecret = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
    Log::spy();

    $this->post('/sso/owner', ['token' => ownerSsoToken($otherSecret)])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => OWNER_SSO_REFUSED]);

    $this->assertGuest();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'bad signature'));
});

it('refuses a token whose payload was changed after signing', function () {
    $token = ownerSsoToken($this->secretKey, ['sub' => 'someone@school.test']);
    [$v, , $s] = explode('.', $token);
    $forged = $v.'.'.ownerSsoB64Url((string) json_encode([
        'iss' => 'owner-portal', 'aud' => OwnerSsoToken::audience(url('/')), 'sub' => 'owner@school.test',
        'iat' => time(), 'exp' => time() + 60, 'jti' => bin2hex(random_bytes(16)),
    ])).'.'.$s;

    $this->post('/sso/owner', ['token' => $forged])->assertSessionHasErrors(['email' => OWNER_SSO_REFUSED]);
    $this->assertGuest();
});

it('refuses a token for another school', function () {
    $this->post('/sso/owner', ['token' => ownerSsoToken($this->secretKey, ['aud' => 'other-school.example.com'])])
        ->assertSessionHasErrors(['email' => OWNER_SSO_REFUSED]);

    $this->assertGuest();
});

it('accepts the audience written from APP_URL', function () {
    $here = url('/sso/owner');
    config(['app.url' => 'https://Patan.Example.com/']);

    $this->post($here, ['token' => ownerSsoToken($this->secretKey, ['aud' => 'patan.example.com'])])
        ->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($this->owner);
});

it('refuses an expired token', function () {
    $this->post('/sso/owner', ['token' => ownerSsoToken($this->secretKey, ['iat' => time() - 120, 'exp' => time() - 60])])
        ->assertSessionHasErrors(['email' => OWNER_SSO_REFUSED]);

    $this->assertGuest();
});

it('allows thirty seconds of clock difference', function () {
    $this->post('/sso/owner', ['token' => ownerSsoToken($this->secretKey, ['iat' => time() + 20, 'exp' => time() + 80])])
        ->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($this->owner);
});

it('refuses a token issued in the future', function () {
    $this->post('/sso/owner', ['token' => ownerSsoToken($this->secretKey, ['iat' => time() + 300, 'exp' => time() + 360])])
        ->assertSessionHasErrors(['email' => OWNER_SSO_REFUSED]);

    $this->assertGuest();
});

it('refuses a token that claims to live longer than two minutes', function () {
    $this->post('/sso/owner', ['token' => ownerSsoToken($this->secretKey, ['exp' => time() + 121])])
        ->assertSessionHasErrors(['email' => OWNER_SSO_REFUSED]);

    $this->assertGuest();
});

it('refuses the same token twice', function () {
    $token = ownerSsoToken($this->secretKey);

    $this->post('/sso/owner', ['token' => $token])->assertRedirect(route('dashboard'));
    $this->post('/logout');
    $this->assertGuest();

    Log::spy();
    $this->post('/sso/owner', ['token' => $token])->assertSessionHasErrors(['email' => OWNER_SSO_REFUSED]);

    $this->assertGuest();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'already used'));
});

it('refuses an email with no login', function () {
    $this->post('/sso/owner', ['token' => ownerSsoToken($this->secretKey, ['sub' => 'nobody@school.test'])])
        ->assertSessionHasErrors(['email' => OWNER_SSO_REFUSED]);

    $this->assertGuest();
});

it('refuses a blocked login and a phone-app-only login', function (array $attributes) {
    $this->owner->forceFill($attributes)->save();

    $this->post('/sso/owner', ['token' => ownerSsoToken($this->secretKey)])
        ->assertSessionHasErrors(['email' => OWNER_SSO_REFUSED]);

    $this->assertGuest();
})->with([
    'blocked' => [['blocked_at' => now()]],
    'phone app only' => [['web_access' => false]],
]);

it('shows the licence sentence when the licence refuses the sign-in', function () {
    $this->partialMock(License::class, function ($mock) {
        $mock->shouldReceive('checkAtLogin')->andReturn('This ERP’s licence has ended.');
    });

    $this->post('/sso/owner', ['token' => ownerSsoToken($this->secretKey)])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => 'This ERP’s licence has ended.']);

    $this->assertGuest();
});

it('refuses tokens of the wrong shape', function (string $token) {
    $this->post('/sso/owner', ['token' => $token])->assertSessionHasErrors(['email' => OWNER_SSO_REFUSED]);
    $this->assertGuest();
})->with([
    'empty' => '',
    'one part' => 'v1',
    'wrong version' => 'v2.abc.def',
    'not base64url' => 'v1.a+b/c.d=e',
    'not json' => 'v1.'.ownerSsoB64Url('hello').'.'.ownerSsoB64Url(str_repeat('x', 64)),
]);

it('refuses a token with the wrong issuer, a bad jti or a string time', function (array $overrides) {
    $this->post('/sso/owner', ['token' => ownerSsoToken($this->secretKey, $overrides)])
        ->assertSessionHasErrors(['email' => OWNER_SSO_REFUSED]);

    $this->assertGuest();
})->with([
    'issuer' => [['iss' => 'someone-else']],
    'jti uppercase' => [['jti' => strtoupper(bin2hex(random_bytes(16)))]],
    'jti short' => [['jti' => 'abc']],
    'iat string' => [['iat' => (string) time()]],
]);

it('answers only POST', function () {
    $this->get('/sso/owner?token='.ownerSsoToken($this->secretKey))->assertStatus(405);
    $this->assertGuest();
});

it('needs no CSRF token', function () {
    // The test client never checks CSRF, so ask the real middleware directly.
    $csrf = app(ValidateCsrfToken::class);
    $exempt = new ReflectionMethod($csrf, 'inExceptArray');

    expect($exempt->invoke($csrf, Request::create('/sso/owner', 'POST')))->toBeTrue()
        ->and($exempt->invoke($csrf, Request::create('/login', 'POST')))->toBeFalse();
});

it('throws away used ids a day past their end when a token is used', function () {
    DB::table('owner_sso_tokens')->insert([
        ['jti' => str_repeat('a', 32), 'expires_at' => now()->subDays(2), 'created_at' => now(), 'updated_at' => now()],
        ['jti' => str_repeat('b', 32), 'expires_at' => now()->subHours(2), 'created_at' => now(), 'updated_at' => now()],
    ]);

    $this->post('/sso/owner', ['token' => ownerSsoToken($this->secretKey)])->assertRedirect(route('dashboard'));

    expect(DB::table('owner_sso_tokens')->pluck('jti')->all())
        ->not->toContain(str_repeat('a', 32))
        ->toContain(str_repeat('b', 32));
});

it('writes the school address the way the portal does', function (string $url, string $audience) {
    expect(OwnerSsoToken::audience($url))->toBe($audience);
})->with([
    ['https://Patan.Example.com/', 'patan.example.com'],
    ['http://localhost:8001', 'localhost:8001'],
    ['https://insidedigit.com/school-erp/', 'insidedigit.com/school-erp'],
    ['http://example.com:80/', 'example.com'],
    ['https://example.com:443/erp', 'example.com/erp'],
]);
