<?php

use App\Livewire\Settings\AcademicSessionMaster;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\License\LicenseModules;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\Support\Crockford;
use Livewire\Livewire;

/*
| A brand-new school: the ERP installed on an empty database (migrations only,
| no seeders), activated with the licence file, and signed in to with the
| email and password Schoolopedia sent - the licence file names that first
| administrator (`first_admin`, with the password's bcrypt hash).
|
| The licence is verified for real with a keypair made for the test
| (useKeysForTesting), as in LicenseTest. The files carry no server_url, so
| the sign-in's online check never calls out (unreachable, within the first
| 72 hours after install).
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-27 11:30:00'));
    Http::preventStrayRequests();

    $pair = sodium_crypto_sign_keypair();
    $this->secret = sodium_crypto_sign_secretkey($pair);
    $this->dir = storage_path('framework/testing/license-'.Str::random(10));

    config(['app.url' => 'https://school.test']);
    URL::forceRootUrl('https://school.test');

    License::useKeysForTesting(base64_encode(sodium_crypto_sign_publickey($pair)), $this->dir);
    app()->forgetInstance(License::class);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    // What the License Admin generated: the plain password goes to the
    // school by email, only its hash into the file - at the admin's cost,
    // not this server's BCRYPT_ROUNDS.
    $this->password = 'Kx7-mPq2-Rt9w';
    $this->firstAdmin = [
        'name' => 'Anita Sharma',
        'email' => 'office@greenfield.test',
        'password_hash' => password_hash($this->password, PASSWORD_BCRYPT, ['cost' => 10]),
    ];

    $this->file = function (array $changes = []): string {
        $json = json_encode(array_merge([
            'licence_id' => 'SE-CA7N-ADP8-PS73-CJZ7',
            'installation_code' => app(License::class)->installId(),
            'domain' => 'school.test',
            'school' => 'Greenfield Public School',
            'valid_until' => '2027-03-31',
            'warn_from' => '2027-03-24',
            'student_limit' => null,
            'modules' => LicenseModules::CODES,
            'server_url' => null,
            'issued_at' => now()->toIso8601String(),
            'status' => 'ACTIVE',
            'first_admin' => $this->firstAdmin,
        ], $changes));

        return json_encode([
            'format' => 'school-erp-licence/1',
            'payload' => base64_encode($json),
            'signature' => base64_encode(sodium_crypto_sign_detached($json, $this->secret)),
        ]);
    };

    // The licence administrator's access sign-in, then the upload.
    $this->activate = function (array $changes = []) {
        $accessId = 'SE-CA7N-ADP8-PS73-CJZ7';
        $nonce = random_bytes(8);
        $code = 'AC1-'.Crockford::encode($nonce.sodium_crypto_sign_detached('school-erp-access/1|'.$accessId.'|'.bin2hex($nonce), $this->secret));

        $this->from('/licence')->post('/licence/sign-in', ['access_id' => $accessId, 'access_code' => $code])->assertSessionHasNoErrors();

        return $this->post('/licence/upload', [
            'licence_file' => UploadedFile::fake()->createWithContent('greenfield.lic', ($this->file)($changes)),
        ]);
    };
});

afterEach(function () {
    File::deleteDirectory($this->dir);
    app()->forgetInstance(License::class);
});

it('starts from migrations alone: roles, but no school, session or user', function () {
    expect(User::query()->count())->toBe(0)
        ->and(School::query()->count())->toBe(0)
        ->and(AcademicSession::query()->count())->toBe(0)
        ->and(Role::query()->where('code', 'super_admin')->exists())->toBeTrue();
});

it('makes exactly one super admin and the school on the first upload, and they sign in with the plain password', function () {
    ($this->activate)()
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', 'Licence activated for Greenfield Public School. Sign in with the login details Schoolopedia sent you.');

    $this->get('/login')->assertOk()->assertSee('Sign in with the login details Schoolopedia sent you.');

    expect(User::query()->count())->toBe(1)
        ->and(School::query()->count())->toBe(1);

    $admin = User::query()->sole();
    $school = School::query()->sole();

    expect($admin->name)->toBe('Anita Sharma')
        ->and($admin->email)->toBe('office@greenfield.test')
        ->and($admin->isSuperAdmin())->toBeTrue()
        ->and($admin->getRawOriginal('password'))->toBe($this->firstAdmin['password_hash'])
        ->and(Hash::check($this->password, $admin->password))->toBeTrue()
        ->and($school->name)->toBe('Greenfield Public School')
        ->and($school->email)->toBe('office@greenfield.test');

    $this->post('/login', ['email' => 'office@greenfield.test', 'password' => 'wrong-password'])->assertSessionHasErrors('email');
    $this->assertGuest();

    $this->post('/login', ['email' => 'office@greenfield.test', 'password' => $this->password])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($admin);

    // And the app, with the same details.
    $this->postJson('/api/v1/auth/login', ['email' => 'office@greenfield.test', 'password' => $this->password, 'device_name' => 'phone'])->assertCreated();

    Http::assertNothingSent();
});

it('never makes a second administrator when the file is uploaded again', function () {
    ($this->activate)()->assertSessionHasNoErrors();

    ($this->activate)(['first_admin' => ['name' => 'Someone Else', 'email' => 'other@greenfield.test', 'password_hash' => $this->firstAdmin['password_hash']]])
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', 'Licence activated for Greenfield Public School until 31/03/2027. Staff can now sign in.');

    expect(User::query()->pluck('email')->all())->toBe(['office@greenfield.test'])
        ->and(School::query()->count())->toBe(1);
});

it('leaves an installation that already has users untouched', function () {
    $school = School::create(['name' => 'Existing School']);
    $existing = User::factory()->create(['role_id' => Role::query()->where('code', 'admin')->value('id')]);

    ($this->activate)()
        ->assertSessionHas('status', 'Licence activated for Greenfield Public School until 31/03/2027. Staff can now sign in.');

    expect(User::query()->pluck('id')->all())->toBe([$existing->id])
        ->and(User::query()->where('email', 'office@greenfield.test')->exists())->toBeFalse()
        ->and(School::query()->sole()->name)->toBe('Existing School')
        ->and($school->fresh()->email)->toBeNull();
});

it('activates a file without first_admin on an empty install, and makes no account', function () {
    ($this->activate)(['first_admin' => null])
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', 'Licence activated for Greenfield Public School until 31/03/2027. Staff can now sign in.');

    expect(File::exists($this->dir.'/license.lic'))->toBeTrue()
        ->and(User::query()->count())->toBe(0)
        ->and(School::query()->count())->toBe(0);

    // The sign-in page still renders on an install with no school.
    $this->get('/login')->assertOk();
});

it('ignores a first_admin it cannot use, and still activates', function (array $given) {
    ($this->activate)(['first_admin' => $given])
        ->assertSessionHas('status', 'Licence activated for Greenfield Public School until 31/03/2027. Staff can now sign in.');

    expect(User::query()->count())->toBe(0);
})->with([
    'no email' => [['name' => 'Anita', 'email' => '', 'password_hash' => '$2y$10$'.str_repeat('a', 53)]],
    'a bad email' => [['name' => 'Anita', 'email' => 'not-an-email', 'password_hash' => '$2y$10$'.str_repeat('a', 53)]],
    'no name' => [['name' => ' ', 'email' => 'a@b.test', 'password_hash' => '$2y$10$'.str_repeat('a', 53)]],
    'a plain password' => [['name' => 'Anita', 'email' => 'a@b.test', 'password_hash' => 'Kx7-mPq2-Rt9w']],
    'an argon hash' => [['name' => 'Anita', 'email' => 'a@b.test', 'password_hash' => password_hash('x', PASSWORD_ARGON2ID)]],
]);

it('stores the email in lower case, as the sign-in looks it up', function () {
    $this->firstAdmin['email'] = 'Office@GreenField.test';

    ($this->activate)()->assertSessionHasNoErrors();

    expect(User::query()->sole()->email)->toBe('office@greenfield.test');

    $this->post('/login', ['email' => 'office@greenfield.test', 'password' => $this->password])->assertRedirect(route('dashboard'));
});

it('makes the first administrator from license:install too', function () {
    $path = $this->dir.'/greenfield.lic';
    File::ensureDirectoryExists($this->dir);
    File::put($path, ($this->file)());

    expect(Artisan::call('license:install', ['path' => $path]))->toBe(0)
        ->and(Artisan::output())->toContain('First administrator created for Greenfield Public School.');

    expect(User::query()->sole()->isSuperAdmin())->toBeTrue();

    expect(Artisan::call('license:install', ['path' => $path]))->toBe(0)
        ->and(Artisan::output())->not->toContain('First administrator created');

    expect(User::query()->count())->toBe(1);
});

it('keeps the licence administrator signed in to try again when the account cannot be made', function () {
    // The super admin role gone: nothing to attach the account to.
    Role::query()->where('code', 'super_admin')->forceDelete();

    ($this->activate)()
        ->assertRedirect(route('licence.show'))
        ->assertSessionHasErrors(['licence_file' => 'The licence is active, but the school’s first administrator could not be created. Upload the licence file again. If this keeps happening, contact Schoolopedia.'])
        ->assertSessionHas('erp_licence.access_id');

    expect(File::exists($this->dir.'/license.lic'))->toBeTrue()
        ->and(User::query()->count())->toBe(0)
        // One transaction: the school did not stay behind either.
        ->and(School::query()->count())->toBe(0);
});

it('lets the new super admin open every Settings page without a session set up', function () {
    ($this->activate)()->assertSessionHasNoErrors();
    $this->post('/login', ['email' => 'office@greenfield.test', 'password' => $this->password])->assertRedirect(route('dashboard'));

    app(SchoolContext::class)->forget();

    // The test client asks for HTML, as a browser does: the first page is
    // Settings -> Academic sessions (see the next test).
    $this->get('/dashboard')->assertRedirect(route('settings.sessions'));

    foreach (['school', 'licence', 'classes', 'sections', 'subjects', 'sessions', 'roles', 'permissions',
        'appearance', 'lists', 'activity', 'content', 'board', 'holidays', 'bell-timings', 'rooms'] as $page) {
        app(SchoolContext::class)->forget();
        $response = $this->get('/settings/'.$page);

        expect($response->status())->toBe(200, "/settings/{$page} answered {$response->status()}");
    }
});

it('sends the new super admin to Settings -> Academic sessions until a session exists, and no further', function () {
    ($this->activate)()->assertSessionHasNoErrors();
    $this->post('/login', ['email' => 'office@greenfield.test', 'password' => $this->password])->assertRedirect(route('dashboard'));

    $page = ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8'];

    // Every page opened in the browser goes to Sessions first ...
    foreach (['/dashboard', '/students', '/fees/collect', '/attendance'] as $path) {
        app(SchoolContext::class)->forget();
        $this->get($path, $page)->assertRedirect(route('settings.sessions'));
    }

    // ... which says why, while the rest of Settings stays open.
    app(SchoolContext::class)->forget();
    $this->get('/settings/sessions', $page)->assertOk()->assertSee('Add the current academic session to get started.');
    app(SchoolContext::class)->forget();
    $this->get('/settings/school', $page)->assertOk();

    // Not the logo, a file or the API.
    app(SchoolContext::class)->forget();
    expect($this->get('/school-logo', ['Accept' => 'image/avif,image/webp,*/*'])->status())->not->toBe(302);

    Livewire::actingAs(User::query()->sole())
        ->test(AcademicSessionMaster::class)
        ->set('form.name', '2026-27')
        ->set('form.starts_on', '2026-04-01')
        ->set('form.ends_on', '2027-03-31')
        ->set('form.is_current', true)
        ->call('save')
        ->assertHasNoErrors();

    expect(AcademicSession::query()->sole()->school_id)->toBe(School::query()->sole()->id);

    app(SchoolContext::class)->forget();
    $this->get('/dashboard', $page)->assertOk();
    app(SchoolContext::class)->forget();
    $this->get('/settings/sessions', $page)->assertOk()->assertDontSee('Add the current academic session to get started.');
});

it('does not send anyone without settings.sessions anywhere', function () {
    School::create(['name' => 'Existing School']);
    $teacher = User::factory()->create(['role_id' => Role::query()->where('code', 'teacher')->value('id')]);

    // An activated install, as for the rest of the suite.
    License::fake();

    $this->actingAs($teacher)->get('/dashboard', ['Accept' => 'text/html'])->assertOk();
});
