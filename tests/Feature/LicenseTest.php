<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Settings\Licence;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentImportService;
use App\Services\StudentService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\License\LicenseModules;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Insidedigit\ErpLicence\Http\Middleware\EnforceLicense;
use Insidedigit\ErpLicence\Http\Middleware\EnforceLicenseApi;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;
use Insidedigit\ErpLicence\Support\AccessCode;
use Insidedigit\ErpLicence\Support\Crockford;
use Insidedigit\ErpLicence\Support\Host;
use Insidedigit\ErpLicence\Support\InstallationKey;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;

/*
| The licence (the insidedigit/erp-licence package): the installation runs
| only on a licence file the License Admin signed for this installation's id
| and the web address the request came to. The school's licence
| administrator signs in on /licence with an Access ID and Access code to
| see the installation key and upload the file.
|
| Never the real network - every file, access code and online answer below
| is signed here with a keypair made for the test, and the licence server is
| Http::fake. The rest of the suite runs on License::fake() (an activated
| install, every module - set in Tests\TestCase), so nothing here changes
| what any other test sees.
|
| Requests go to https://school.test unless a test names another address.
| Sunday 27 September 2026, 11:30 in India.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-27 11:30:00'));
    Http::preventStrayRequests();

    $pair = sodium_crypto_sign_keypair();
    $this->secret = sodium_crypto_sign_secretkey($pair);
    $this->public = sodium_crypto_sign_publickey($pair);
    $this->dir = storage_path('framework/testing/license-'.Str::random(10));

    config(['app.url' => 'https://school.test']);
    URL::forceRootUrl('https://school.test');

    // The package's code-only test seam: real verification, with this test's
    // public key in place of the production one and its own storage. (The
    // rest of the suite runs on License::fake(), from Tests\TestCase.)
    License::useKeysForTesting(base64_encode($this->public), $this->dir);

    // A License of its own for every test: the singleton remembers its
    // instance secret, and each test has a fresh storage directory.
    app()->forgetInstance(License::class);
    $this->id = app(License::class)->installId();

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->six->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'admin'], ['name' => 'Administrator'])->id]);
    $this->teacher = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher'])->id]);

    // What the License Admin puts in a licence file, unless a test says otherwise.
    $this->payload = fn (array $changes = []) => array_merge([
        'licence_id' => 'SE-CA7N-ADP8-PS73-CJZ7',
        'installation_code' => $this->id,
        'domain' => 'school.test',
        'school' => 'Test School',
        'valid_until' => '2027-03-31',
        'warn_from' => '2027-03-24',
        'student_limit' => null,
        'modules' => LicenseModules::CODES,
        'online_check' => false,
        'server_url' => null,
        'support' => ['name' => 'Insidedigit Support', 'phone' => '+91 98300 12345', 'email' => 'help@insidedigit.test'],
        'message' => null,
        'issued_at' => now()->toIso8601String(),
        'status' => 'ACTIVE',
    ], $changes);

    // Signed as the admin signs: detached Ed25519 over the JSON string.
    $this->signed = function (array $payload, ?string $secret = null): array {
        $json = json_encode($payload);

        return [
            'payload' => base64_encode($json),
            'signature' => base64_encode(sodium_crypto_sign_detached($json, $secret ?? $this->secret)),
        ];
    };

    // A licence file's contents.
    $this->file = fn (array $changes = [], ?string $secret = null): string => json_encode(
        ['format' => 'school-erp-licence/1'] + ($this->signed)(($this->payload)($changes), $secret),
    );

    $this->upload = fn (string $contents, string $name = 'test-school.lic') => UploadedFile::fake()->createWithContent($name, $contents);

    // A licence file as if uploaded earlier.
    $this->save = function (array $changes = [], ?string $secret = null): void {
        File::ensureDirectoryExists($this->dir);
        File::put($this->dir.'/license.lic', ($this->file)($changes, $secret));
        app(License::class)->forget();
        app(RoleAbilities::class)->forget();
    };

    // An Access code as the License Admin issues it (contract item 4),
    // encoded with this file's own Crockford, not the package's.
    $this->accessCode = function (string $accessId, ?string $secret = null): string {
        $nonce = random_bytes(8);
        $signature = sodium_crypto_sign_detached('school-erp-access/1|'.$accessId.'|'.bin2hex($nonce), $secret ?? $this->secret);

        return 'AC1-'.licenseTestCrockford($nonce.$signature);
    };

    $this->signIn = fn (string $accessId = 'SE-CA7N-ADP8-PS73-CJZ7', ?string $code = null, string $base = 'https://school.test') => $this
        ->from($base.'/licence')
        ->post($base.'/licence/sign-in', ['access_id' => $accessId, 'access_code' => $code ?? ($this->accessCode)($accessId)]);

    // Opens an IK1 key as the License Admin does, with the secret key.
    $this->openKey = function (string $key): ?array {
        $keypair = sodium_crypto_box_keypair_from_secretkey_and_publickey(
            sodium_crypto_sign_ed25519_sk_to_curve25519($this->secret),
            sodium_crypto_sign_ed25519_pk_to_curve25519($this->public),
        );
        $plain = sodium_crypto_box_seal_open(licenseTestCrockfordDecode(substr($key, 4)), $keypair);

        return $plain === false ? null : json_decode($plain, true);
    };

    // The key on a page, as the Copy button would take it.
    $this->keyOn = function ($response): ?string {
        preg_match('/data-installation-key>\s*(IK1-[0-9A-Z]+)\s*</', $response->getContent(), $m);

        return $m[1] ?? null;
    };

    $this->online = ['online_check' => true, 'server_url' => 'https://licence.test'];

    $this->calls = 0;
    $this->serve = function (array $changes = []): void {
        Http::fake(['https://licence.test/*' => function () use ($changes) {
            $this->calls++;

            return Http::response(($this->signed)(array_merge([
                'key' => 'SE-CA7N-ADP8-PS73-CJZ7',
                'status' => 'ACTIVE',
                'issued_at' => now()->toIso8601String(),
                'check_again_after' => 3600,
            ], $changes)));
        }]);
    };

    $this->studentData = fn (string $first) => [
        'admission_date' => '2026-04-01', 'admission_type_code' => 'NEW',
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'first_name' => $first, 'last_name' => 'Das', 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN', 'status' => 'ACTIVE',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062',
    ];
});

afterEach(function () {
    File::deleteDirectory($this->dir);
    app()->forgetInstance(License::class);
});

// ------------------------------------------------------------ id and key

it('derives the 12-character install id exactly as the contract spells it', function () {
    $stored = json_decode(File::get($this->dir.'/license-instance'), true);
    $secret = (string) hex2bin($stored['secret']);

    expect(strlen($secret))->toBe(32)
        ->and($this->id)->toBe(substr(licenseTestCrockford(hash('sha256', 'school.test|'.$secret, true)), 0, 12))
        ->and($this->id)->toMatch('/^[0-9A-HJKMNP-TV-Z]{12}$/')
        // A fresh object reads the same secret back: never made twice.
        ->and((new License)->installId())->toBe($this->id);

    // The shared vectors the License Admin asserts too.
    expect(InstallationKey::id('erp.stmarys.in', str_repeat("\x01", 32)))->toBe('D1CTJ4NTJ3Z7')
        ->and(Crockford::encode('hello'))->toBe('D1JPRV3F')
        ->and(Crockford::decode('d1jp rv3f'))->toBe('hello');
});

it('makes an IK1 key that opens, with the secret key, to this install id and host - different every time', function () {
    $license = app(License::class);
    $first = $license->installationKey();
    $second = $license->installationKey();

    expect($first)->toStartWith('IK1-')
        ->and($first)->toMatch('/^IK1-[0-9A-HJKMNP-TV-Z]+$/')
        ->and($first)->not->toBe($second)
        ->and($first)->not->toContain('school.test');

    expect(($this->openKey)($first))->toBe(['v' => 1, 'id' => $this->id, 'host' => 'school.test', 'at' => now()->getTimestamp()])
        ->and(($this->openKey)($second)['id'])->toBe($this->id);

    // Nobody without the secret key opens it.
    $other = sodium_crypto_sign_keypair();
    $wrong = sodium_crypto_box_keypair_from_secretkey_and_publickey(
        sodium_crypto_sign_ed25519_sk_to_curve25519(sodium_crypto_sign_secretkey($other)),
        sodium_crypto_sign_ed25519_pk_to_curve25519(sodium_crypto_sign_publickey($other)),
    );
    expect(sodium_crypto_box_seal_open(licenseTestCrockfordDecode(substr($first, 4)), $wrong))->toBeFalse();
});

it('takes the host from the request: www and a port are the same school, localhost is another', function () {
    $keyAt = function (string $base) {
        ($this->signIn)(base: $base);

        return ($this->openKey)(($this->keyOn)($this->get($base.'/licence')->assertOk()));
    };

    $plain = $keyAt('https://school.test');
    $www = $keyAt('https://WWW.School.test:8443');
    $local = $keyAt('http://localhost:8001');
    $other = $keyAt('https://other-school.test');

    expect($plain['host'])->toBe('school.test')->and($plain['id'])->toBe($this->id)
        ->and($www['host'])->toBe('school.test')->and($www['id'])->toBe($this->id)
        ->and($local['host'])->toBe('localhost')->and($local['id'])->not->toBe($this->id)
        ->and($other['host'])->toBe('other-school.test')->and($other['id'])->not->toBe($this->id);

    // Scheme and sub-path never enter into it.
    expect(Host::normalise('https://WWW.School.test:8443/school-erp'))->toBe('school.test')
        ->and(Host::normalise('school.test.'))->toBe('school.test')
        ->and(Host::normalise('[::1]:8000'))->toBe('[::1]');
});

it('uses APP_URL’s host on the command line and never prints the key in status', function () {
    config(['app.url' => 'https://WWW.cli-school.test:8080/erp']);

    expect(Artisan::call('license:code'))->toBe(0);
    $key = trim(Artisan::output());
    expect(($this->openKey)($key)['host'])->toBe('cli-school.test');

    expect(Artisan::call('license:status'))->toBe(1)
        ->and(Artisan::output())->toContain('NOT_ACTIVATED')->toContain('cli-school.test')->not->toContain('IK1-');
});

// ------------------------------------------------------------ not activated

it('sends every address, sign-in included, to the public /licence page, which shows no key', function () {
    foreach (['/', '/login', '/dashboard', '/students', '/students/1/edit', '/settings/licence', '/admission'] as $path) {
        $this->get($path)->assertRedirect(route('licence.show'));
    }
    $this->post('/login', ['email' => $this->admin->email, 'password' => 'password'])->assertRedirect(route('licence.show'));
    $this->actingAs($this->admin)->get('/students')->assertRedirect(route('licence.show'));
    auth()->logout();

    // A page left open: its next Livewire call is refused, and the reload lands on /licence.
    $this->withHeader('X-Livewire', 'true')->postJson('/livewire/update', ['components' => []])->assertStatus(419);

    $this->get('/up')->assertOk();

    $this->get('/licence')
        ->assertOk()
        ->assertSee('This ERP is not active on this web address yet.')
        ->assertSee('Licence administrator sign-in')
        ->assertSee('name="access_id"', false)
        ->assertSee('name="access_code"', false)
        ->assertSee(License::SUPPORT_NAME)
        ->assertSee(License::SUPPORT_EMAIL)
        ->assertDontSee('IK1-')
        ->assertDontSee('name="licence_file"', false)
        ->assertDontSeeText('school.test')
        ->assertDontSee('Test School');
});

it('answers 402 license_inactive on the whole API before activation, sign-in included', function () {
    $this->postJson('/api/v1/auth/login', ['email' => $this->teacher->email, 'password' => 'password', 'device_name' => 'x'])
        ->assertStatus(402)
        ->assertExactJson([
            'message' => 'This school’s ERP is not active. The school must activate it on its website before the app can be used.',
            'code' => 'license_inactive',
            'details' => [
                'reason' => 'NOT_ACTIVATED',
                'support' => ['name' => 'Schoolopedia', 'phone' => null, 'email' => 'schoolopediainfo@gmail.com'],
            ],
        ]);
    $this->getJson('/api/v1/sign-in')->assertStatus(402)->assertJsonPath('details.reason', 'NOT_ACTIVATED');
});

// ------------------------------------------------------------ access sign-in

it('refuses :dataset with one sentence that names nothing', function (Closure $code) {
    [$id, $accessCode] = $code->call($this);

    ($this->signIn)($id, $accessCode)
        ->assertRedirect('https://school.test/licence')
        ->assertSessionHasErrors(['access' => 'Those details are not right. Check the Access ID and code you received from Schoolopedia.'])
        ->assertSessionMissing('erp_licence.access_id');

    $this->get('/licence')->assertOk()->assertDontSee('IK1-')->assertSee('Those details are not right.');
})->with([
    'a made-up code' => [fn () => ['SE-CA7N-ADP8-PS73-CJZ7', 'AC1-'.str_repeat('7', 116)]],
    'a code for another Access ID' => [fn () => ['SE-CA7N-ADP8-PS73-CJZ7', ($this->accessCode)('SE-0000-0000-0000-0000')]],
    'a code signed with another key' => [fn () => ['SE-CA7N-ADP8-PS73-CJZ7', ($this->accessCode)('SE-CA7N-ADP8-PS73-CJZ7', sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()))]],
    'a code with one character changed' => [function () {
        $code = ($this->accessCode)('SE-CA7N-ADP8-PS73-CJZ7');
        $last = substr($code, -5, 1);

        return ['SE-CA7N-ADP8-PS73-CJZ7', substr($code, 0, -5).($last === '0' ? '1' : '0').substr($code, -4)];
    }],
    'a code without its prefix' => [fn () => ['SE-CA7N-ADP8-PS73-CJZ7', substr(($this->accessCode)('SE-CA7N-ADP8-PS73-CJZ7'), 4)]],
    'a truncated code' => [fn () => ['SE-CA7N-ADP8-PS73-CJZ7', substr(($this->accessCode)('SE-CA7N-ADP8-PS73-CJZ7'), 0, 60)]],
]);

it('never flashes the Access code back into the form', function () {
    ($this->signIn)('SE-CA7N-ADP8-PS73-CJZ7', 'AC1-WRONG');

    expect(session()->getOldInput('access_id'))->toBe('SE-CA7N-ADP8-PS73-CJZ7')
        ->and(session()->getOldInput('access_code'))->toBeNull();
});

it('throttles the access sign-in to five a minute per address', function () {
    foreach (range(1, 5) as $i) {
        ($this->signIn)('SE-CA7N-ADP8-PS73-CJZ7', 'AC1-WRONG')->assertSessionHasErrors(['access' => 'Those details are not right. Check the Access ID and code you received from Schoolopedia.']);
    }

    // Even a good code waits now.
    ($this->signIn)()->assertSessionHasErrors(['access' => 'Too many attempts. Wait a minute, then try again.']);
    $this->get('/licence')->assertDontSee('IK1-');

    // Another address is not held up.
    $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9']);
    ($this->signIn)()->assertSessionHasNoErrors();
});

it('shows the key, the steps and the upload to a signed-in licence administrator, and signs out', function () {
    // Pasted as it came: lower case, spaces and a line break.
    $code = ($this->accessCode)('SE-CA7N-ADP8-PS73-CJZ7');
    $pasted = strtolower(substr($code, 0, 40))."\n ".substr($code, 40);

    ($this->signIn)(' se-ca7n-adp8-ps73-cjz7 ', $pasted)->assertRedirect(route('licence.show'))->assertSessionHasNoErrors();

    $page = $this->get('/licence')
        ->assertOk()
        ->assertSee('Licence administrator')
        ->assertSee('SE-CA7N-ADP8-PS73-CJZ7')
        ->assertSee('Installation key')
        ->assertSee('Copy')
        ->assertSeeInOrder(['Copy this key and send it to Schoolopedia.', 'You will receive a licence file.', 'Upload it here.'])
        ->assertSee('name="licence_file"', false)
        ->assertDontSeeText('school.test')
        ->assertDontSee('name="access_code"', false);

    expect(($this->openKey)(($this->keyOn)($page))['id'])->toBe($this->id);

    // Still only /licence: the rest of the ERP is closed to this session.
    $this->get('/dashboard')->assertRedirect(route('licence.show'));

    $this->post('/licence/sign-out')->assertRedirect(route('licence.show'));
    $this->get('/licence')->assertDontSee('IK1-')->assertSee('You have signed out as licence administrator.');
});

it('ends the licence administrator session after 60 idle minutes', function () {
    ($this->signIn)();
    $this->travelTo(now()->addMinutes(59));
    $this->get('/licence')->assertSee('IK1-');

    $this->travelTo(now()->addMinutes(61));
    $this->get('/licence')
        ->assertDontSee('IK1-')
        ->assertSee('You were signed out as licence administrator after 60 minutes without activity.');

    $this->post('/licence/upload', ['licence_file' => ($this->upload)(($this->file)())])
        ->assertRedirect(route('licence.show'))
        ->assertSessionHasErrors('access');
    expect(File::exists($this->dir.'/license.lic'))->toBeFalse();
});

it('accepts only the stored licence’s Access ID once a licence file is stored', function () {
    ($this->save)();

    ($this->signIn)('SE-OTHR-SCHL-0000-0001')->assertSessionHasErrors('access');
    $this->get('/licence')->assertDontSee('IK1-');

    ($this->signIn)()->assertSessionHasNoErrors();
    $this->get('/licence')->assertSee('IK1-');
});

// ------------------------------------------------------------ activating

it('activates on a good file, ends the licence administrator session, and lets staff in from anywhere', function () {
    ($this->signIn)();

    $this->post('/licence/upload', ['licence_file' => ($this->upload)(($this->file)())])
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', 'Licence activated for Test School until 31/03/2027. Staff can now sign in.')
        ->assertSessionMissing('erp_licence.access_id');

    expect(File::exists($this->dir.'/license.lic'))->toBeTrue();

    $this->get('/login')->assertOk()->assertSee('Licence activated for Test School until 31/03/2027. Staff can now sign in.');
    $this->get('/licence')->assertOk()->assertDontSee('IK1-')->assertSee('This ERP’s licence is active until 31/03/2027.');

    // Two people, two networks, one licence.
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
        ->post('/login', ['email' => $this->admin->email, 'password' => 'password'])->assertRedirect(route('dashboard'));
    $this->get('/dashboard')->assertOk();
    $this->post('/logout');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])
        ->post('/login', ['email' => $this->teacher->email, 'password' => 'password'])->assertRedirect(route('dashboard'));
    $this->get('/dashboard')->assertOk();

    // And the app.
    $this->postJson('/api/v1/auth/login', ['email' => $this->teacher->email, 'password' => 'password', 'device_name' => 'x'])->assertCreated();
    $this->getJson('/api/v1/sign-in')->assertOk();

    Http::assertNothingSent();
});

it('blocks the same install again on another web address', function () {
    ($this->save)();
    $this->actingAs($this->admin)->get('/dashboard')->assertOk();

    $this->get('https://other-school.test/dashboard')->assertRedirect();
    expect(app(License::class)->current()->reason)->toBe('DOMAIN_MISMATCH');
    $this->get('https://other-school.test/licence')->assertOk()->assertSee('This ERP is not active on this web address yet.')->assertDontSeeText('school.test');
    $this->getJson('https://other-school.test/api/v1/sign-in')->assertStatus(402)->assertJsonPath('details.reason', 'DOMAIN_MISMATCH');
    $this->getJson('http://localhost/api/v1/sign-in')->assertStatus(402);

    // www. and a port on the licensed address are still the school.
    $this->get('https://www.school.test:8443/dashboard')->assertOk();
});

it('refuses :dataset without naming any web address, and stores nothing', function (Closure $contents, string $sentence) {
    ($this->signIn)();

    $this->post('/licence/upload', ['licence_file' => ($this->upload)($contents->call($this))])
        ->assertRedirect(route('licence.show'))
        ->assertSessionHasErrors(['licence_file' => $sentence]);

    expect(File::exists($this->dir.'/license.lic'))->toBeFalse();

    $this->get('/licence')->assertSee($sentence)->assertDontSeeText('other-school.test')->assertDontSeeText('school.test');
    $this->get('/login')->assertRedirect(route('licence.show'));
})->with([
    'a file for another web address' => [
        fn () => ($this->file)(['domain' => 'other-school.test']),
        'This licence file was made for a different installation or web address. Send the key shown here to Schoolopedia for a new file.',
    ],
    'a file for another installation' => [
        fn () => ($this->file)(['installation_code' => 'ZZZZZZZZZZZZ']),
        'This licence file was made for a different installation or web address. Send the key shown here to Schoolopedia for a new file.',
    ],
    'a file for this install id at another address' => [
        fn () => ($this->file)(['domain' => 'other-school.test', 'installation_code' => $this->id]),
        'This licence file was made for a different installation or web address. Send the key shown here to Schoolopedia for a new file.',
    ],
    'a file signed with another key' => [
        fn () => ($this->file)([], sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())),
        'This licence file was not issued by Schoolopedia or has been changed: its signature does not match. Upload the file exactly as you received it.',
    ],
    'a file edited after signing' => [
        function () {
            $file = json_decode(($this->file)(['valid_until' => '2026-12-31']), true);
            $file['payload'] = base64_encode(str_replace('2026-12-31', '2030-12-31', (string) base64_decode($file['payload'])));

            return json_encode($file);
        },
        'This licence file was not issued by Schoolopedia or has been changed: its signature does not match. Upload the file exactly as you received it.',
    ],
    'a file of another format' => [
        fn () => json_encode(['format' => 'school-erp-licence/2'] + ($this->signed)(($this->payload)())),
        'This is not a licence file for this ERP. Upload the .lic file you received from Schoolopedia.',
    ],
    'something that is not JSON' => [
        fn () => 'not a licence',
        'This is not a licence file for this ERP. Upload the .lic file you received from Schoolopedia.',
    ],
    'a file that is not ACTIVE' => [
        fn () => ($this->file)(['status' => 'BLOCKED']),
        'This licence file is not an active licence. Contact Schoolopedia.',
    ],
    'a file that has already ended' => [
        fn () => ($this->file)(['valid_until' => '2026-09-26', 'warn_from' => '2026-09-19']),
        'This licence file ended on 26/09/2026. Ask Schoolopedia for a renewed file.',
    ],
]);

it('takes an upload only from a signed-in licence administrator, and only a .lic file', function () {
    $this->post('/licence/upload', ['licence_file' => ($this->upload)(($this->file)())])
        ->assertRedirect(route('licence.show'))
        ->assertSessionHasErrors(['access' => 'Your licence administrator session has ended. Sign in again to upload the licence file.']);
    expect(File::exists($this->dir.'/license.lic'))->toBeFalse();

    ($this->signIn)();
    $this->from('/licence')->post('/licence/upload', ['licence_file' => ($this->upload)(($this->file)(), 'licence.txt')])
        ->assertSessionHasErrors(['licence_file' => 'Choose the licence file: its name ends in .lic.']);
    $this->from('/licence')->post('/licence/upload', ['licence_file' => UploadedFile::fake()->create('big.lic', 30)])
        ->assertSessionHasErrors(['licence_file' => 'This file is too large to be a licence file. Upload the .lic file you received from Schoolopedia.']);
    $this->from('/licence')->post('/licence/upload', [])
        ->assertSessionHasErrors(['licence_file' => 'Choose the licence file (.lic) to upload.']);

    expect(File::exists($this->dir.'/license.lic'))->toBeFalse();
});

it('installs from the command line with the same checks, for APP_URL’s host', function () {
    $bad = $this->dir.'/other.lic';
    $good = $this->dir.'/good.lic';
    File::put($bad, ($this->file)(['domain' => 'other-school.test']));
    File::put($good, ($this->file)());

    expect(Artisan::call('license:install', ['path' => $bad]))->toBe(1)
        ->and(Artisan::output())->toContain('made for a different installation or web address')
        ->and(File::exists($this->dir.'/license.lic'))->toBeFalse();

    expect(Artisan::call('license:install', ['path' => $good]))->toBe(0)
        ->and(Artisan::output())->toContain('Licence activated for Test School until 31/03/2027.');

    expect(Artisan::call('license:status'))->toBe(0)
        ->and(Artisan::output())->toContain('2027-03-31')->toContain('SE-CA7N-ADP8-PS73-CJZ7')->toContain($this->id)->not->toContain('IK1-');
});

// ------------------------------------------------------------ the saved file

it('blocks the moment the saved file is edited by hand', function () {
    ($this->save)();

    $saved = json_decode(File::get($this->dir.'/license.lic'), true);
    $payload = json_decode((string) base64_decode($saved['payload']), true);
    $payload['student_limit'] = 100000;
    $saved['payload'] = base64_encode((string) json_encode($payload));
    File::put($this->dir.'/license.lic', (string) json_encode($saved));

    $this->get('/login')->assertRedirect(route('licence.show'));
    expect(app(License::class)->current()->reason)->toBe('UNVERIFIED');
    $this->get('/licence')->assertSee('This ERP’s licence could not be confirmed on this web address.');
});

it('blocks once the date has passed, and a renewal through the access sign-in restores access', function () {
    ($this->save)(['valid_until' => '2026-09-26', 'warn_from' => '2026-09-19']);

    $this->actingAs($this->admin)->get('/dashboard')->assertRedirect(route('licence.show'));
    $this->get('/licence')
        ->assertSee('This ERP’s licence ended on 26/09/2026.')
        ->assertSee('To renew the licence or move it to a new web address.')
        ->assertDontSee('IK1-')
        ->assertDontSee('Check again');
    $this->getJson('/api/v1/sign-in')->assertStatus(402)
        ->assertJsonPath('details.reason', 'EXPIRED')
        ->assertJsonPath('message', 'This school’s ERP licence has ended. The school must renew it on its website before the app can be used.');

    ($this->signIn)()->assertSessionHasNoErrors();
    $this->post('/licence/upload', ['licence_file' => ($this->upload)(($this->file)(['valid_until' => '2027-09-30', 'warn_from' => '2027-09-23']))])
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', 'Licence activated for Test School until 30/09/2027. Staff can now sign in.');

    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    $this->getJson('/api/v1/sign-in')->assertOk();

    // The old file is kept beside the new one.
    expect(File::get($this->dir.'/license.lic.bak'))->not->toBe(File::get($this->dir.'/license.lic'));
});

it('keeps the last day itself a working day', function () {
    ($this->save)(['valid_until' => '2026-09-27', 'warn_from' => '2026-09-20']);

    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
});

it('checks with the compiled-in production key only - config and the environment cannot swap it', function () {
    ($this->save)();
    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    auth()->logout();

    // Back to License::PUBLIC_KEY: a file signed with any other key - here
    // the test's - no longer verifies, whatever config or .env say.
    License::useKeysForTesting(null, $this->dir);
    app()->forgetInstance(License::class);
    config(['license.public_key' => base64_encode($this->public), 'license.enforce' => false]);
    putenv('LICENSE_PUBLIC_KEY='.base64_encode($this->public));
    putenv('LICENSE_ENFORCE=false');

    try {
        expect(strlen((string) base64_decode(License::PUBLIC_KEY, true)))->toBe(32)
            ->and(app(License::class)->isConfigured())->toBeTrue();

        $this->get('/login')->assertRedirect(route('licence.show'));
        expect(app(License::class)->current()->reason)->toBe('UNVERIFIED');
        ($this->signIn)()->assertSessionHasErrors('access');
    } finally {
        putenv('LICENSE_PUBLIC_KEY');
        putenv('LICENSE_ENFORCE');
    }
});

// ------------------------------------------------------------ cannot be switched off

it('puts its own middleware on the web and api groups, whatever bootstrap/app.php says', function () {
    expect(File::get(base_path('bootstrap/app.php')))->not->toContain('EnforceLicense');

    $groups = app('router')->getMiddlewareGroups();
    expect($groups['web'])->toContain(EnforceLicense::class)
        ->and($groups['api'][0])->toBe(EnforceLicenseApi::class);

    $this->get('/dashboard')->assertRedirect(route('licence.show'));
});

it('treats a licence as UNVERIFIED and still refuses when its middleware is taken off', function () {
    ($this->save)();
    $this->actingAs($this->admin)->get('/dashboard')->assertOk();

    $kernel = app(HttpKernel::class);
    $groups = $kernel->getMiddlewareGroups();
    $kernel->setMiddlewareGroups([
        'web' => array_values(array_diff($groups['web'], [EnforceLicense::class])),
        'api' => array_values(array_diff($groups['api'], [EnforceLicenseApi::class])),
    ] + $groups);

    $this->actingAs($this->admin)->get('/dashboard')->assertRedirect(route('licence.show'));
    expect(app(License::class)->current()->reason)->toBe('UNVERIFIED');
    $this->getJson('/api/v1/sign-in')->assertStatus(402)->assertJsonPath('details.reason', 'UNVERIFIED');
    $this->get('/licence')->assertOk();
});

it('refuses a route that skips the licence middleware', function () {
    Route::middleware('web')->withoutMiddleware(EnforceLicense::class)->get('/sneaky', fn () => 'in');

    $this->get('/sneaky')->assertRedirect(route('licence.show'));

    ($this->save)();
    $this->get('/sneaky')->assertOk()->assertSee('in');
});

// ------------------------------------------------------------ the warning

it('warns admin and principal from warn_from, and nobody before it', function () {
    ($this->save)(['valid_until' => '2026-10-04', 'warn_from' => '2026-09-28']);

    $this->actingAs($this->admin)->get('/dashboard')->assertOk()->assertDontSee('data-licence-banner', false);

    $this->travelTo(Carbon::parse('2026-09-28 11:30:00'));

    $this->actingAs($this->admin)->get('/dashboard')
        ->assertOk()
        ->assertSee('data-licence-banner', false)
        ->assertSee('Your licence ends on 4 Oct 2026 — 6 days left. Contact Insidedigit Support (+91 98300 12345, help@insidedigit.test).');

    $this->actingAs($this->teacher)->get('/dashboard')->assertOk()->assertDontSee('data-licence-banner', false);

    Sanctum::actingAs($this->teacher, Abilities::for($this->teacher));
    $this->getJson('/api/v1/dashboard')
        ->assertOk()
        ->assertJsonPath('data.license', ['valid_until' => '2026-10-04', 'days_left' => 6, 'warning' => true]);
});

// ------------------------------------------------------------ online checks

it('treats a licence without any server to ask as unreachable, never calling out', function () {
    ($this->save)();

    // Within the grace period of the file's own issue time.
    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    expect(app(License::class)->lastError())->toContain('No licence server is set');

    // Past it, nothing has ever confirmed the licence.
    $this->travelTo(now()->addHours(73));
    $this->actingAs($this->admin)->get('/dashboard')->assertRedirect(route('licence.show'));
    expect(app(License::class)->current()->reason)->toBe('UNVERIFIED');

    Http::assertNothingSent();
});

it('checks online whatever the file’s online_check says, only at the file’s server_url', function () {
    ($this->save)(['online_check' => false, 'server_url' => 'https://licence.test/']);
    ($this->serve)();

    $this->get('/login')->assertOk();

    expect($this->calls)->toBe(1);
    Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://licence.test/api/license/check');

    // Without one in the file there is nothing to ask - not config, not .env.
    ($this->save)(['server_url' => null]);
    config(['license.server_url' => 'https://licence.test']);
    putenv('LICENSE_SERVER_URL=https://licence.test');

    try {
        expect(app(License::class)->serverUrl())->toBeNull()
            ->and(app(License::class)->checkNow())->toBeFalse()
            ->and(app(License::class)->lastError())->toContain('No licence server is set')
            ->and($this->calls)->toBe(1);
    } finally {
        putenv('LICENSE_SERVER_URL');
    }
});

it('asks the server named in the file with the install id and the host the request came to', function () {
    ($this->save)($this->online);
    ($this->serve)();

    $this->actingAs($this->admin)->get('https://www.school.test/dashboard')->assertOk();
    expect($this->calls)->toBe(1);

    Http::assertSent(function (HttpRequest $request) {
        return $request->url() === 'https://licence.test/api/license/check'
            && $request['key'] === 'SE-CA7N-ADP8-PS73-CJZ7'
            && $request['installation_code'] === $this->id
            && $request['domain'] === 'school.test'
            && $request['app_version'] === trim(File::get(base_path('VERSION')))
            && $request['students_count'] === 0
            && is_string($request['instance']) && strlen($request['instance']) === 32;
    });

    // Fresh: nothing more to ask until check_again_after.
    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    expect($this->calls)->toBe(1);

    $this->travelTo(now()->addMinutes(61));
    $lock = Cache::lock('license:refresh', 30);
    expect($lock->get())->toBeTrue();

    // Another request holds the lock: this one keeps the saved answer.
    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    expect($this->calls)->toBe(1);

    $lock->release();
    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    expect($this->calls)->toBe(2);
});

it('blocks on the licence server’s :dataset', function (string $status, string $words) {
    ($this->save)($this->online);
    ($this->serve)(['status' => $status, 'message' => 'Please clear the renewal invoice.']);

    $this->actingAs($this->admin)->get('/students')->assertRedirect(route('licence.show'));
    $this->get('/licence')->assertSee($words)->assertSee('Insidedigit Support')->assertSee('Check again');

    auth()->logout();
    $this->postJson('/api/v1/auth/login', ['email' => $this->teacher->email, 'password' => 'password', 'device_name' => 'x'])
        ->assertStatus(402)
        ->assertJsonPath('code', 'license_inactive')
        ->assertJsonPath('details.reason', $status)
        ->assertJsonPath('details.support', ['name' => 'Insidedigit Support', 'phone' => '+91 98300 12345', 'email' => 'help@insidedigit.test']);
})->with([
    'BLOCKED' => ['BLOCKED', 'This ERP’s licence has been suspended.'],
    'EXPIRED' => ['EXPIRED', 'This ERP’s licence has ended.'],
    'DOMAIN_MISMATCH' => ['DOMAIN_MISMATCH', 'This ERP is not active on this web address yet.'],
]);

it('ignores an online answer signed with another key or about another licence', function () {
    ($this->save)($this->online);
    Http::fake(['https://licence.test/*' => Http::sequence()
        ->push(($this->signed)(['key' => 'SE-CA7N-ADP8-PS73-CJZ7', 'status' => 'BLOCKED', 'issued_at' => now()->toIso8601String()], sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())))
        ->push(($this->signed)(['key' => 'SE-9999', 'status' => 'BLOCKED', 'issued_at' => now()->toIso8601String()])),
    ]);

    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    expect(app(License::class)->lastError())->toContain('not with a signed licence');

    expect(app(License::class)->checkNow())->toBeFalse();
    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
});

it('keeps working for 72 hours while the server is down, then blocks until Check again succeeds', function () {
    ($this->save)($this->online);

    $this->down = true;
    Http::fake(['https://licence.test/*' => function () {
        $this->calls++;

        return $this->down
            ? Http::response('Service unavailable', 503)
            : Http::response(($this->signed)(['key' => 'SE-CA7N-ADP8-PS73-CJZ7', 'status' => 'ACTIVE', 'issued_at' => now()->toIso8601String()]));
    }]);

    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    expect($this->calls)->toBe(1)->and(app(License::class)->lastError())->toContain('HTTP 503');

    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    expect($this->calls)->toBe(1);

    $this->travelTo(now()->addHours(71));
    $this->actingAs($this->admin)->get('/dashboard')->assertOk();

    $this->travelTo(now()->addHours(2));
    $this->actingAs($this->admin)->get('/dashboard')->assertRedirect(route('licence.show'));
    $this->getJson('/api/v1/sign-in')->assertStatus(402)->assertJsonPath('details.reason', 'UNVERIFIED');

    $this->down = false;
    $this->post('/licence/check')->assertRedirect(route('licence.show'))->assertSessionHas('licence_status', 'The licence is active again. Staff can sign in.');
    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
});

// ------------------------------------------------------------ the check at sign-in

/*
| Every sign-in asks the licence server, once the password is right and
| before the session or token exists. $this->answer is what the fake server
| says next: a status, 'DOWN' (503), 'TIMEOUT' (no connection) or
| 'OTHER_DOMAIN' (a signed ACTIVE answer about another web address).
*/
function licenseTestServer(object $test): void
{
    $test->answer = 'ACTIVE';
    $test->answerMessage = null;
    $test->calls = 0;

    Http::fake(['https://licence.test/*' => function (HttpRequest $request) use ($test) {
        $test->calls++;

        if ($test->answer === 'DOWN') {
            return Http::response('Service unavailable', 503);
        }

        if ($test->answer === 'TIMEOUT') {
            throw new ConnectionException('cURL error 28: Operation timed out after 5001 milliseconds');
        }

        return Http::response(($test->signed)([
            'key' => $request['key'],
            'status' => $test->answer === 'OTHER_DOMAIN' ? 'ACTIVE' : $test->answer,
            'domain' => $test->answer === 'OTHER_DOMAIN' ? 'other-school.test' : $request['domain'],
            'message' => $test->answerMessage,
            'issued_at' => now()->toIso8601String(),
            'check_again_after' => 3600,
        ]));
    }]);
}

/** A licence confirmed ACTIVE online just now; the call counter back at 0. */
function licenseTestConfirmed(object $test): void
{
    ($test->save)($test->online);
    licenseTestServer($test);
    $test->get('/login')->assertOk();
    expect($test->calls)->toBe(1);
    $test->calls = 0;
}

it('signs in on an ACTIVE answer, with exactly one call carrying the contract’s fields', function () {
    licenseTestConfirmed($this);

    $this->from('/login')->post('/login', ['email' => $this->admin->email, 'password' => 'password'])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($this->admin);
    expect($this->calls)->toBe(1);

    Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://licence.test/api/license/check'
        && $request->method() === 'POST'
        && array_keys($request->data()) === ['key', 'installation_code', 'domain', 'app_version', 'students_count', 'instance']
        && $request['key'] === 'SE-CA7N-ADP8-PS73-CJZ7'
        && $request['installation_code'] === $this->id
        && $request['domain'] === 'school.test'
        && $request['students_count'] === 0);

    // Pages after it do not ask again until check_again_after.
    $this->get('/dashboard')->assertOk();
    $this->get('/students')->assertOk();
    expect($this->calls)->toBe(1);
});

it('refuses a sign-in and blocks the whole install when the client was removed in the License Admin', function () {
    licenseTestConfirmed($this);
    $this->answer = 'UNKNOWN_KEY';

    $this->from('/login')->post('/login', ['email' => $this->admin->email, 'password' => 'password'])
        ->assertRedirect('/login')
        ->assertSessionHasErrors(['email' => 'This school’s licence is not active. Please contact Insidedigit Support, +91 98300 12345, help@insidedigit.test.']);
    $this->assertGuest();
    expect($this->calls)->toBe(1);

    // Somebody signed in before it: sent to /licence on the next page.
    $this->actingAs($this->teacher)->get('/dashboard')->assertRedirect(route('licence.show'));
    $this->withHeader('X-Livewire', 'true')->postJson('/livewire/update', ['components' => []])->assertStatus(419);

    // And the app.
    Sanctum::actingAs($this->teacher, Abilities::for($this->teacher));
    $this->getJson('/api/v1/dashboard')->assertStatus(402)
        ->assertJsonPath('code', 'license_inactive')
        ->assertJsonPath('details.reason', 'UNKNOWN_KEY');

    // Nothing more asked of the server by those refusals.
    expect($this->calls)->toBe(1);
});

it('refuses a sign-in on :dataset with the admin’s own message', function (string $status) {
    licenseTestConfirmed($this);
    $this->answer = $status;
    $this->answerMessage = 'Please clear the renewal invoice. Call +91 98300 12345.';

    $this->from('/login')->post('/login', ['email' => $this->teacher->email, 'password' => 'password'])
        ->assertSessionHasErrors(['email' => 'Please clear the renewal invoice. Call +91 98300 12345.']);
    $this->assertGuest();
    expect($this->calls)->toBe(1)
        ->and(app(License::class)->current()->reason)->toBe($status);

    $this->get('/login')->assertRedirect(route('licence.show'));
})->with(['BLOCKED', 'EXPIRED', 'DOMAIN_MISMATCH']);

it('lets a sign-in through while the server is :dataset within 72 hours of the last good answer', function (string $failure) {
    licenseTestConfirmed($this);

    // Not yet due for a periodic check: the sign-in makes the call.
    $this->travelTo(now()->addMinutes(30));
    $this->answer = $failure;

    $this->from('/login')->post('/login', ['email' => $this->admin->email, 'password' => 'password'])
        ->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($this->admin);
    expect($this->calls)->toBe(1)
        ->and(app(License::class)->lastVerifiedAt()?->toIso8601String())->toBe('2026-09-27T11:30:00+05:30');
    $this->post('/logout');

    // 71 hours on: a periodic check on the same request fails first, and the
    // sign-in takes that as its one call.
    $this->travelTo(now()->addHours(71));
    $this->calls = 0;
    $this->from('/login')->post('/login', ['email' => $this->admin->email, 'password' => 'password'])
        ->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($this->admin);
    expect($this->calls)->toBe(1);
})->with(['down (503)' => 'DOWN', 'timing out' => 'TIMEOUT', 'answering about another web address' => 'OTHER_DOMAIN']);

it('refuses a sign-in once the server has been unreachable for more than 72 hours', function () {
    licenseTestConfirmed($this);
    $this->answer = 'DOWN';
    $this->travelTo(now()->addHours(73));

    $this->from('/login')->post('/login', ['email' => $this->admin->email, 'password' => 'password'])
        ->assertRedirect(route('licence.show'));
    $this->assertGuest();
    expect($this->calls)->toBe(1);
    $this->get('/licence')->assertSee('This ERP’s licence could not be confirmed on this web address.')->assertSee('Check again');

    // The sign-in check's own sentence, should it be the one to find out.
    app(License::class)->useConsole();
    expect(app(License::class)->checkAtLogin())
        ->toBe('This school’s licence could not be verified. Please try again later or contact Schoolopedia.');
});

it('makes no call for a wrong password', function () {
    licenseTestConfirmed($this);
    $this->answer = 'UNKNOWN_KEY';

    $this->from('/login')->post('/login', ['email' => $this->admin->email, 'password' => 'wrong-password'])
        ->assertSessionHasErrors(['email' => 'These credentials do not match our records.']);
    $this->postJson('/api/v1/auth/login', ['email' => $this->admin->email, 'password' => 'wrong-password', 'device_name' => 'x'])
        ->assertStatus(422);

    expect($this->calls)->toBe(0);
    $this->get('/login')->assertOk();
});

it('checks the app’s sign-in the same way: ACTIVE, UNKNOWN_KEY, down within and beyond 72 hours', function () {
    licenseTestConfirmed($this);
    $login = fn () => $this->postJson('/api/v1/auth/login', ['email' => $this->teacher->email, 'password' => 'password', 'device_name' => 'Pixel']);

    $login()->assertCreated()->assertJsonPath('data.user.email', $this->teacher->email);
    expect($this->calls)->toBe(1)->and($this->teacher->tokens()->count())->toBe(1);

    // Down, within the grace period.
    $this->answer = 'DOWN';
    $this->travelTo(now()->addHours(2));
    $this->calls = 0;
    $login()->assertCreated();
    expect($this->calls)->toBe(1)->and($this->teacher->tokens()->count())->toBe(2);

    // Down, beyond it.
    $this->travelTo(now()->addHours(72));
    $this->calls = 0;
    $login()->assertStatus(402)->assertJsonPath('code', 'license_inactive')->assertJsonPath('details.reason', 'UNVERIFIED');
    expect($this->calls)->toBe(1)->and($this->teacher->tokens()->count())->toBe(2);

    // Back, and then the client removed.
    $this->answer = 'ACTIVE';
    expect(app(License::class)->checkNow())->toBeTrue();
    $this->answer = 'UNKNOWN_KEY';
    $this->calls = 0;
    $login()->assertStatus(402)
        ->assertJsonPath('code', 'license_inactive')
        ->assertJsonPath('message', 'This school’s licence is not active. Please contact Insidedigit Support, +91 98300 12345, help@insidedigit.test.')
        ->assertJsonPath('details.reason', 'UNKNOWN_KEY');
    expect($this->calls)->toBe(1)->and($this->teacher->tokens()->count())->toBe(2);

    // Every other API call is refused now too.
    $this->getJson('/api/v1/sign-in')->assertStatus(402)->assertJsonPath('details.reason', 'UNKNOWN_KEY');
});

it('refuses the app’s sign-in on BLOCKED, and makes no call for a wrong password', function () {
    licenseTestConfirmed($this);
    $this->answer = 'BLOCKED';
    $this->calls = 0;

    $this->postJson('/api/v1/auth/login', ['email' => $this->teacher->email, 'password' => 'wrong', 'device_name' => 'Pixel'])
        ->assertStatus(422);
    expect($this->calls)->toBe(0);

    $this->postJson('/api/v1/auth/login', ['email' => $this->teacher->email, 'password' => 'password', 'device_name' => 'Pixel'])
        ->assertStatus(402)
        ->assertJsonPath('details.reason', 'BLOCKED');
    expect($this->calls)->toBe(1)->and($this->teacher->tokens()->count())->toBe(0);
});

it('keeps the licence administrator’s access sign-in working while the server says UNKNOWN_KEY', function () {
    licenseTestConfirmed($this);
    $this->answer = 'UNKNOWN_KEY';
    $this->from('/login')->post('/login', ['email' => $this->admin->email, 'password' => 'password'])->assertSessionHasErrors('email');
    $this->calls = 0;

    ($this->signIn)()->assertRedirect(route('licence.show'))->assertSessionHasNoErrors();
    $this->get('/licence')->assertOk()->assertSee('IK1-')->assertSee('name="licence_file"', false);
    expect($this->calls)->toBe(0);
});

// ------------------------------------------------------------ modules

it('takes a switched-off module out of the menu, its routes, the token and Permissions', function () {
    ($this->save)(['modules' => array_values(array_diff(LicenseModules::CODES, ['fees']))]);

    $this->actingAs($this->admin)->get('/dashboard')
        ->assertOk()
        ->assertDontSee(route('fees.collect'), false)
        ->assertSee(route('students.index'), false);

    $this->actingAs($this->admin)->get('/fees/collect')->assertForbidden();
    $this->actingAs($this->admin)->get('/students')->assertOk();

    expect(Abilities::for($this->admin))->not->toContain('fees.collect')
        ->and(Abilities::for($this->admin))->toContain('settings.permissions')
        ->and(collect(Abilities::catalogue())->flatten(1)->pluck('ability'))->not->toContain('fees.collect');

    $login = $this->postJson('/api/v1/auth/login', ['email' => $this->admin->email, 'password' => 'password', 'device_name' => 'x'])
        ->assertCreated();
    expect($login->json('data.user.abilities'))->not->toContain('fees.collect')
        ->and($login->json('data.user.abilities'))->toContain('students.view');

    Sanctum::actingAs($this->admin, ['fees.collect', 'students.view']);
    expect($this->admin->tokenCan('fees.collect'))->toBeFalse()
        ->and($this->admin->tokenCan('students.view'))->toBeTrue();

    ($this->save)();
    expect(Abilities::for($this->admin))->toContain('fees.collect');
});

it('hides the public admission form when admissions are not licensed', function () {
    ($this->save)(['modules' => array_values(array_diff(LicenseModules::CODES, ['admissions']))]);

    $this->get('/admission')->assertNotFound();
    $this->actingAs($this->admin)->get('/admissions')->assertForbidden();
});

it('closes the whole API with module_disabled when the mobile app is not licensed', function () {
    ($this->save)(['modules' => array_values(array_diff(LicenseModules::CODES, ['mobile_app']))]);

    $this->getJson('/api/v1/sign-in')
        ->assertStatus(403)
        ->assertExactJson([
            'message' => 'The mobile app is not part of this school’s licence.',
            'code' => 'module_disabled',
            'details' => ['module' => 'mobile_app'],
        ]);
    $this->postJson('/api/v1/auth/login', ['email' => $this->teacher->email, 'password' => 'password', 'device_name' => 'x'])
        ->assertStatus(403)->assertJsonPath('code', 'module_disabled');

    ($this->save)();
    $this->getJson('/api/v1/sign-in')->assertOk();
    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
});

it('keeps a module newer than an old licence file on', function () {
    // A file from before library, inventory, front desk, accounts, payroll and
    // the assistant were on sale: no catalogue, and its list cannot name them.
    ($this->save)(['modules' => array_values(array_diff(LicenseState::FIRST_MODULES, ['fees']))]);

    expect(Abilities::for($this->admin))->toContain('library.counter')
        ->toContain('inventory.view')
        ->toContain('chatbot.use')
        ->toContain('payroll.view')
        ->not->toContain('fees.collect')
        // Accounts still go with fees.
        ->not->toContain('accounts.entry')
        // The paid add-ons (Smart class, Gallery) are the exception: off unless named.
        ->and(app(License::class)->current()->disabledModules())
        ->toBe(['fees', 'smart_class', 'smart_elibrary', 'smart_games', 'smart_quiz', 'gallery']);
});

it('switches a new module off when a file that knows it leaves it out', function () {
    ($this->save)([
        'catalogue' => LicenseModules::CODES,
        'modules' => array_values(array_diff(LicenseModules::CODES, ['library', 'accounts', 'payroll'])),
    ]);

    expect(Abilities::for($this->admin))->not->toContain('library.counter')
        ->not->toContain('accounts.entry')
        ->not->toContain('payroll.view')
        ->toContain('fees.collect')
        ->toContain('staff.view');
    $this->actingAs($this->admin)->get('/library/counter')->assertForbidden();
});

/*
| Modules from the licence server: the owner ticks a module off in the
| License Admin and the school gets it at its next check - no new file. The
| fake server below answers with $this->serverModules; $this->down makes it
| answer 503.
*/
function licenseTestModuleServer(object $test): void
{
    $test->down = false;
    $test->calls = 0;

    Http::fake(['https://licence.test/*' => function () use ($test) {
        $test->calls++;

        if ($test->down) {
            return Http::response('Service unavailable', 503);
        }

        return Http::response(($test->signed)([
            'key' => 'SE-CA7N-ADP8-PS73-CJZ7',
            'status' => 'ACTIVE',
            'domain' => 'school.test',
            'modules' => $test->serverModules,
            'catalogue' => LicenseModules::CODES,
            'issued_at' => now()->toIso8601String(),
            'check_again_after' => 3600,
        ]));
    }]);
}

it('switches modules off and on from the licence server, with no new file', function () {
    // An old file: every module it knew is on, and it knows nothing of
    // inventory or staff chat - so on the file alone they would stay on.
    ($this->save)($this->online + ['modules' => LicenseState::FIRST_MODULES]);
    $this->serverModules = array_values(array_diff(LicenseModules::CODES, ['inventory', 'staff_chat']));
    licenseTestModuleServer($this);

    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    expect($this->calls)->toBe(1)
        ->and(app(License::class)->current()->disabledModules())->toBe(['inventory', 'staff_chat'])
        ->and(Abilities::for($this->admin))->not->toContain('inventory.view')
        ->not->toContain('chat.use')
        ->toContain('fees.collect');
    $this->actingAs($this->admin)->get('/inventory')->assertForbidden();

    Livewire::actingAs($this->admin)->test(Licence::class)
        ->assertViewHas('modules', fn (array $modules) => $modules['inventory']['on'] === false
            && $modules['staff_chat']['on'] === false
            && $modules['library']['on'] === true);

    // The owner ticks them back on; the next check brings them back.
    $this->serverModules = LicenseModules::CODES;
    expect(app(License::class)->checkNow())->toBeTrue();
    app(RoleAbilities::class)->forget();

    expect(app(License::class)->current()->disabledModules())->toBe([])
        ->and(Abilities::for($this->admin))->toContain('inventory.view')->toContain('chat.use');
});

it('keeps the server’s last module list while the server cannot be reached', function () {
    ($this->save)($this->online);
    $this->serverModules = array_values(array_diff(LicenseModules::CODES, ['inventory', 'staff_chat']));
    licenseTestModuleServer($this);

    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    expect(app(License::class)->current()->disabledModules())->toBe(['inventory', 'staff_chat']);

    // The internet goes: a day later the file (every module on) does not
    // take over - the modules switched off stay off.
    $this->down = true;
    $this->travelTo(now()->addDay());
    app(License::class)->forget();

    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    expect($this->calls)->toBe(2)
        ->and(app(License::class)->lastError())->toContain('HTTP 503')
        ->and(app(License::class)->current()->disabledModules())->toBe(['inventory', 'staff_chat']);
    $this->actingAs($this->admin)->get('/inventory')->assertForbidden();
});

it('goes by the file’s modules until the server has answered, and again after a new upload', function () {
    ($this->save)($this->online + ['modules' => array_values(array_diff(LicenseModules::CODES, ['library'])), 'catalogue' => LicenseModules::CODES]);

    expect(app(License::class)->current()->disabledModules())->toBe(['library']);

    $this->serverModules = array_values(array_diff(LicenseModules::CODES, ['inventory']));
    licenseTestModuleServer($this);
    app(License::class)->checkNow();

    expect(app(License::class)->current()->disabledModules())->toBe(['inventory']);

    // A new file drops the saved answer: its list counts until the next check.
    app(License::class)->install(($this->file)($this->online + ['modules' => array_values(array_diff(LicenseModules::CODES, ['payroll'])), 'catalogue' => LicenseModules::CODES]));

    expect(app(License::class)->current()->disabledModules())->toBe(['payroll']);
});

it('keeps Smart class off when the licence server does not know it yet, and on once it is ticked', function () {
    $smart = LicenseState::OPT_IN_MODULES;
    ($this->save)($this->online + ['modules' => LicenseModules::CODES, 'catalogue' => LicenseModules::CODES]);

    // A License server not yet updated: its list and catalogue leave the
    // smart codes out - the ERP must not switch them on for free.
    $old = array_values(array_diff(LicenseModules::CODES, $smart));
    $this->answer = ['modules' => $old, 'catalogue' => $old];
    Http::fake(['https://licence.test/*' => fn () => Http::response(($this->signed)([
        'key' => 'SE-CA7N-ADP8-PS73-CJZ7', 'status' => 'ACTIVE', 'domain' => 'school.test',
        'issued_at' => now()->toIso8601String(), 'check_again_after' => 3600,
    ] + $this->answer))]);

    expect(app(License::class)->checkNow())->toBeTrue()
        ->and(app(License::class)->current()->disabledModules())->toBe($smart)
        ->and(app(License::class)->current()->hasModule('library'))->toBeTrue();

    Livewire::actingAs($this->admin)->test(Licence::class)
        ->assertViewHas('modules', fn (array $modules) => $modules['smart_class']['on'] === false
            && $modules['smart_class']['label'] === 'Smart class'
            && $modules['smart_elibrary']['on'] === false);

    // The updated server, with the school ticked for Smart class + E-library.
    $this->answer = [
        'modules' => array_values(array_diff(LicenseModules::CODES, ['smart_games', 'smart_quiz'])),
        'catalogue' => LicenseModules::CODES,
    ];

    expect(app(License::class)->checkNow())->toBeTrue()
        ->and(app(License::class)->current()->disabledModules())->toBe(['smart_games', 'smart_quiz']);
});

it('ignores a module list in an answer signed with another key', function () {
    ($this->save)($this->online);
    $this->serverModules = [];
    $other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());

    Http::fake(['https://licence.test/*' => fn () => Http::response(($this->signed)([
        'key' => 'SE-CA7N-ADP8-PS73-CJZ7', 'status' => 'ACTIVE', 'modules' => [],
        'catalogue' => LicenseModules::CODES, 'issued_at' => now()->toIso8601String(),
    ], $other))]);

    expect(app(License::class)->checkNow())->toBeFalse()
        ->and(app(License::class)->current()->disabledModules())->toBe([]);
});

// ------------------------------------------------------------ refresh ping

/** POST /licence/refresh as the License Admin sends it: signed over the host and the time. */
function licenseTestPing(object $test, array $changes = [], ?string $secret = null, string $host = 'school.test', ?int $ts = null)
{
    $ts ??= time();
    $signature = base64_encode(sodium_crypto_sign_detached(License::REFRESH_PING.'|'.$host.'|'.$ts, $secret ?? $test->secret));

    return $test->postJson('/licence/refresh', array_merge(['ts' => $ts, 'signature' => $signature], $changes));
}

it('takes a signed refresh ping without calling the server, and the next request brings the module switched on', function () {
    ($this->save)($this->online);
    $this->serverModules = array_values(array_diff(LicenseModules::CODES, ['inventory']));
    licenseTestModuleServer($this);

    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    expect($this->calls)->toBe(1)
        ->and(app(License::class)->current()->disabledModules())->toBe(['inventory']);

    // The owner ticks Inventory on; the License Admin pings the school.
    $this->serverModules = LicenseModules::CODES;
    auth()->logout();
    licenseTestPing($this)->assertNoContent();

    // The ping itself asked nobody - the next request does, once.
    expect($this->calls)->toBe(1)
        ->and(app(License::class)->isMarkedDue())->toBeTrue();

    app(License::class)->forget();
    app(RoleAbilities::class)->forget();
    $this->actingAs($this->admin)->get('/inventory')->assertOk();
    expect($this->calls)->toBe(2)
        ->and(app(License::class)->isMarkedDue())->toBeFalse()
        ->and(app(License::class)->current()->disabledModules())->toBe([])
        ->and(Abilities::for($this->admin))->toContain('inventory.view');

    // Back to check_again_after: the request after it does not ask again.
    app(License::class)->forget();
    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    expect($this->calls)->toBe(2);
});

it('takes the ping while the licence is blocked, so an unblock lands at the next request', function () {
    ($this->save)($this->online);
    licenseTestServer($this);
    $this->answer = 'BLOCKED';

    $this->actingAs($this->admin)->get('/dashboard')->assertRedirect(route('licence.show'));
    expect($this->calls)->toBe(1);
    auth()->logout();

    $this->answer = 'ACTIVE';
    licenseTestPing($this)->assertNoContent();
    expect($this->calls)->toBe(1);

    app(License::class)->forget();
    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    expect($this->calls)->toBe(2);
});

it('keeps asking at the next requests while the server cannot be reached after a ping, within the retry pause', function () {
    ($this->save)($this->online);
    licenseTestServer($this);
    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    auth()->logout();

    $this->answer = 'DOWN';
    licenseTestPing($this)->assertNoContent();
    app(License::class)->forget();
    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    expect($this->calls)->toBe(2)->and(app(License::class)->isMarkedDue())->toBeTrue();

    // Within the five-minute pause nobody asks again; after it, the next request does.
    app(License::class)->forget();
    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    expect($this->calls)->toBe(2);

    // The pause is kept against the real clock (time()), which travelTo
    // does not move: end it the way five minutes passing would.
    $this->answer = 'ACTIVE';
    Cache::forget('license:retry-at');
    app(License::class)->forget();
    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    expect($this->calls)->toBe(3)->and(app(License::class)->isMarkedDue())->toBeFalse();
});

it('ignores a ping that is :dataset, and calls nobody', function (Closure $send) {
    ($this->save)($this->online);
    licenseTestServer($this);

    $send($this)->assertForbidden();

    expect(app(License::class)->isMarkedDue())->toBeFalse()
        ->and($this->calls)->toBe(0);
})->with([
    'unsigned' => [fn (object $test) => $test->postJson('/licence/refresh', ['ts' => time()])],
    'signed with another key' => [fn (object $test) => licenseTestPing($test, secret: sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()))],
    'made for another school' => [fn (object $test) => licenseTestPing($test, host: 'other-school.test')],
    'eleven minutes old' => [fn (object $test) => licenseTestPing($test, ts: time() - 660)],
    'a signature for another time' => [fn (object $test) => licenseTestPing($test, ['ts' => time() - 5])],
]);

it('needs no session or CSRF token, and takes six pings a minute per address', function () {
    ($this->save)($this->online);
    licenseTestServer($this);

    // A plain form post with no token and no cookie: the web group is not on this route.
    for ($i = 0; $i < 6; $i++) {
        licenseTestPing($this)->assertNoContent()->assertCookieMissing(config('session.cookie'));
    }

    licenseTestPing($this)->assertTooManyRequests();
    expect($this->calls)->toBe(0);
});

// ------------------------------------------------------------ student limit

it('refuses an admission beyond the student limit', function () {
    ($this->save)(['student_limit' => 1]);
    $this->actingAs($this->admin);
    $students = app(StudentService::class);

    $students->admit(($this->studentData)('Tushar'), $this->admin->id);

    expect(fn () => $students->admit(($this->studentData)('Riya'), $this->admin->id))
        ->toThrow(DomainRefusal::class, 'Your licence covers 1 student. Contact Insidedigit Support (+91 98300 12345, help@insidedigit.test) to add more.');

    expect(Student::count())->toBe(1);

    Student::query()->update(['status' => 'LEFT']);
    $students->admit(($this->studentData)('Riya'), $this->admin->id);
    expect(Student::count())->toBe(2);
});

it('stops an import at the student limit, with the reason on each row left out', function () {
    Storage::fake('local');
    ($this->save)(['student_limit' => 2]);
    $this->actingAs($this->admin);

    app(StudentService::class)->admit(($this->studentData)('Tushar'), $this->admin->id);

    $path = tempnam(sys_get_temp_dir(), 'sheet').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues(['Admission no', 'First name', 'Last name', 'Class', 'Section']));
    foreach ([['', 'Riya', 'Sen', 'VI', 'A'], ['', 'Anu', 'Roy', 'VI', 'A'], ['', 'Mitu', 'Pal', 'VI', 'A']] as $row) {
        $writer->addRow(Row::fromValues($row));
    }
    $writer->close();

    $import = app(StudentImportService::class)
        ->start(new UploadedFile($path, 'students.xlsx', null, null, true), $this->admin, $this->session->id)
        ->fresh();

    expect($import->created_count)->toBe(1)
        ->and($import->rejected_count)->toBe(2)
        ->and(Student::count())->toBe(2);

    $reader = new Reader;
    $reader->open(Storage::disk($import->disk)->path($import->rejects_path));
    $cells = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $cells = [...$cells, ...$row->toArray()];
        }
        break;
    }
    $reader->close();

    expect(collect($cells)->filter(fn ($cell) => is_string($cell) && str_contains($cell, 'Your licence covers 2 students.'))->count())->toBe(2);
});

// ------------------------------------------------------------ the settings page

it('clears the cache from Settings -> Licence after asking, keeping bootstrap/cache', function () {
    ($this->save)(['student_limit' => 500]);
    $this->actingAs($this->admin);

    \Illuminate\Support\Facades\Artisan::shouldReceive('call')
        ->once()
        ->with('optimize:clear', ['--except' => 'compiled'])
        ->andReturn(0);

    Livewire::test(Licence::class)
        ->assertSee('Clear cache')
        // Asks first, in the app's own box; Cancel clears nothing.
        ->call('askClearCache')
        ->assertSet('confirmingClear', true)
        ->assertSee('Clear cache?')
        ->call('cancelClearCache')
        ->assertSet('confirmingClear', false)
        ->call('askClearCache')
        ->call('clearCache')
        ->assertSet('confirmingClear', false)
        ->assertDispatched('toast');

    // Somebody without School details cannot press it.
    Livewire::actingAs($this->teacher)->test(Licence::class)->assertForbidden();
});


it('shows Settings -> Licence with the key but not the address, and renews from an upload', function () {
    ($this->save)(['student_limit' => 500]);

    $page = $this->actingAs($this->admin)->get('/settings/licence')
        ->assertOk()
        ->assertSee('0 / 500')
        ->assertSee('31/03/2027')
        ->assertSee('SE-CA7N-ADP8-PS73-CJZ7')
        ->assertDontSee('Online check')
        ->assertSee('Last confirmed with Schoolopedia')
        ->assertSee('No licence server is set')
        ->assertSee('Upload licence file')
        ->assertDontSee('Web address')
        ->assertSee('Check now');
    expect(($this->openKey)(($this->keyOn)($page)))->toMatchArray(['id' => $this->id, 'host' => 'school.test']);

    $this->actingAs($this->teacher)->get('/settings/licence')->assertForbidden();

    $this->actingAs($this->admin);

    Livewire::test(Licence::class)
        ->set('licenceFile', ($this->upload)(($this->file)(['domain' => 'other-school.test'])))
        ->call('install')
        ->assertHasErrors(['licenceFile' => 'This licence file was made for a different installation or web address. Send the key shown here to Schoolopedia for a new file.']);

    Livewire::test(Licence::class)
        ->set('licenceFile', ($this->upload)(($this->file)(['student_limit' => 800])))
        ->call('install')
        ->assertHasNoErrors()
        ->assertDispatched('toast')
        ->assertSee('0 / 800');

    Http::assertNothingSent();
});

it('asks the licence server on Check now for a file with online checks', function () {
    ($this->save)($this->online + ['student_limit' => 500]);
    ($this->serve)();

    $this->actingAs($this->admin)->get('/settings/licence')->assertOk()->assertSee('Check now')
        ->assertSee('Answered: licence active')
        ->assertSee('27/09/2026 11:30');
    expect($this->calls)->toBe(1);

    Livewire::test(Licence::class)->call('checkNow')->assertDispatched('toast');
    expect($this->calls)->toBe(2);
});

// ------------------------------------------------------------ switched off

it('is enforced whatever APP_ENV, APP_DEBUG, config or the environment say', function () {
    config(['app.env' => 'local', 'app.debug' => true, 'license.enforce' => false]);
    putenv('LICENSE_ENFORCE=false');
    $_ENV['LICENSE_ENFORCE'] = $_SERVER['LICENSE_ENFORCE'] = 'false';
    app()->forgetInstance(License::class);
    app(RoleAbilities::class)->forget();

    try {
        $this->get('http://localhost/login')->assertRedirect(route('licence.show'));
        $this->get('/dashboard')->assertRedirect(route('licence.show'));
        $this->getJson('/api/v1/sign-in')->assertStatus(402)->assertJsonPath('details.reason', 'NOT_ACTIVATED');
        expect(app(License::class)->current()->reason)->toBe('NOT_ACTIVATED');
    } finally {
        putenv('LICENSE_ENFORCE');
        unset($_ENV['LICENSE_ENFORCE'], $_SERVER['LICENSE_ENFORCE']);
    }

    Http::assertNothingSent();
});

it('keeps its test seam in code: no env or config read, refused outside the command line', function () {
    expect(PHP_SAPI)->toBe('cli');

    $source = File::get(base_path('vendor/insidedigit/erp-licence/src/License.php'));
    expect($source)->toContain("if (PHP_SAPI !== 'cli')")
        ->not->toContain('env(')
        ->not->toContain("config('license.");
    expect(File::get(base_path('vendor/insidedigit/erp-licence/config/license.php')))->not->toContain('env(');
});

it('verifies an access code with the package the same way the License Admin signs it', function () {
    $code = ($this->accessCode)('SE-CA7N-ADP8-PS73-CJZ7');

    expect(strlen($code))->toBe(120)
        ->and(AccessCode::verify('SE-CA7N-ADP8-PS73-CJZ7', $code, $this->public))->toBeTrue()
        ->and(AccessCode::verify('SE-CA7N-ADP8-PS73-CJZ8', $code, $this->public))->toBeFalse();
});

/** Crockford base32 as the contract spells it: MSB first, no padding. */
function licenseTestCrockford(string $bytes): string
{
    $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    $bits = implode('', array_map(fn (string $b) => str_pad(decbin(ord($b)), 8, '0', STR_PAD_LEFT), str_split($bytes)));

    return implode('', array_map(fn (string $c) => $alphabet[bindec(str_pad($c, 5, '0'))], str_split($bits, 5)));
}

/** The reverse, independent of the package: whole bytes only. */
function licenseTestCrockfordDecode(string $text): string
{
    $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    $bits = implode('', array_map(fn (string $c) => str_pad(decbin((int) strpos($alphabet, $c)), 5, '0', STR_PAD_LEFT), str_split($text)));

    return implode('', array_map(fn (string $byte) => chr((int) bindec($byte)), array_filter(str_split($bits, 8), fn (string $b) => strlen($b) === 8)));
}
