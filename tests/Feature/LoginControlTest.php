<?php

use App\Http\Middleware\EnsureLoginAllowed;
use App\Livewire\Staff\LoginAccess;
use App\Livewire\StaffList;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Models\UserAbility;
use App\Services\LoginControlService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->login = User::factory()->create([
        'email' => 'jyoti@school.test',
        'password' => 'chalk-and-duster',
        'role_id' => Role::where('code', 'teacher')->value('id'),
    ]);
    $this->jyoti = Staff::factory()->create(['first_name' => 'Jyoti', 'last_name' => 'Verma', 'user_id' => $this->login->id]);
});

/** The admin on Jyoti's Login access page. */
function loginAccessPage(): Testable
{
    return Livewire::actingAs(test()->admin)->test(LoginAccess::class, ['staff' => test()->jyoti]);
}

// ------------------------------------------------------------------ block

it('blocks a login: the sign-in is refused, the phone is signed out, nothing is deleted', function () {
    $this->login->createToken('Jyoti’s phone');

    loginAccessPage()->set('blocking', true)
        ->set('blockReason', 'Notice period')
        ->call('block')
        ->assertSee('Blocked')
        ->assertSee('Notice period');

    $this->login->refresh();
    expect($this->login->isBlocked())->toBeTrue()
        ->and($this->login->blocked_by)->toBe($this->admin->id)
        ->and($this->login->tokens()->count())->toBe(0)
        ->and($this->jyoti->fresh()->user_id)->toBe($this->login->id);

    auth()->guard('web')->logout();
    $this->post(route('login.store'), ['email' => 'jyoti@school.test', 'password' => 'chalk-and-duster'])
        ->assertSessionHasErrors(['email' => 'This login has been blocked. Ask the school office.']);
    $this->assertGuest();

    $this->postJson('/api/v1/auth/login', ['email' => 'jyoti@school.test', 'password' => 'chalk-and-duster', 'device_name' => 'phone'])
        ->assertStatus(422);
});

it('signs a blocked login out of a website session already open, on the next click', function () {
    $this->actingAs($this->login)->get(route('dashboard'))->assertOk();

    $this->login->forceFill(['blocked_at' => now()])->save();

    $this->actingAs($this->login)->get(route('dashboard'))->assertRedirect(route('login'));
    $this->assertGuest();
});

it('unblocks a login, and it signs in again', function () {
    $this->login->forceFill(['blocked_at' => now(), 'blocked_reason' => 'Suspended'])->save();

    loginAccessPage()->call('unblock')->assertSee('Can sign in');

    expect($this->login->fresh()->isBlocked())->toBeFalse();

    auth()->guard('web')->logout();
    $this->post(route('login.store'), ['email' => 'jyoti@school.test', 'password' => 'chalk-and-duster']);
    $this->assertAuthenticatedAs($this->login->fresh());
});

it('will not block your own login or a super admin', function () {
    $this->jyoti->update(['user_id' => $this->admin->id]);

    loginAccessPage()->call('block')->assertDispatched('toast', variant: 'error');
    expect($this->admin->fresh()->isBlocked())->toBeFalse();

    $super = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->jyoti->update(['user_id' => $super->id]);

    loginAccessPage()->call('block')->assertDispatched('toast', variant: 'error');
    expect($super->fresh()->isBlocked())->toBeFalse();
});

// ------------------------------------------------------------ where from

it('keeps a login to the phone app only, and to the website only', function () {
    $this->login->createToken('phone');

    loginAccessPage()->set('webAccess', false)->call('saveChannels')->assertHasNoErrors()->assertSee('App only');

    auth()->guard('web')->logout();
    $this->post(route('login.store'), ['email' => 'jyoti@school.test', 'password' => 'chalk-and-duster'])
        ->assertSessionHasErrors('email');
    $this->assertGuest();

    $this->postJson('/api/v1/auth/login', ['email' => 'jyoti@school.test', 'password' => 'chalk-and-duster', 'device_name' => 'phone'])
        ->assertCreated();

    loginAccessPage()->set('webAccess', true)->set('appAccess', false)->call('saveChannels')->assertSee('School ERP only');

    expect($this->login->tokens()->count())->toBe(0);
    $this->postJson('/api/v1/auth/login', ['email' => 'jyoti@school.test', 'password' => 'chalk-and-duster', 'device_name' => 'phone'])
        ->assertStatus(422);
});

it('will not let you turn the website off for your own login', function () {
    $this->jyoti->update(['user_id' => $this->admin->id]);

    loginAccessPage()->set('webAccess', false)->call('saveChannels')->assertDispatched('toast', variant: 'error');

    expect($this->admin->fresh()->web_access)->toBeTrue();
});

// ---------------------------------------------------------------- pages

it('gives one person a page their role lacks, and takes away one it has', function () {
    expect(Abilities::allows($this->login, 'fees.collect'))->toBeFalse()
        ->and(Abilities::allows($this->login, 'attendance.mark'))->toBeTrue();

    loginAccessPage()->call('show', 'pages')
        ->assertSet('tab', 'pages')
        ->call('setAbility', 'fees.collect', true)
        ->call('setAbility', 'attendance.mark', false)
        ->assertSee('Added for them')
        ->assertSee('Taken away');

    app(RoleAbilities::class)->forget();
    $fresh = $this->login->fresh();

    expect(Abilities::allows($fresh, 'fees.collect'))->toBeTrue()
        ->and(Abilities::allows($fresh, 'attendance.mark'))->toBeFalse();

    // Only this person: another teacher is untouched.
    $other = User::factory()->create(['role_id' => $this->login->role_id]);
    expect(Abilities::allows($other, 'fees.collect'))->toBeFalse()
        ->and(Abilities::allows($other, 'attendance.mark'))->toBeTrue();

    // The route itself follows it.
    $this->actingAs($fresh)->get(route('attendance.index'))->assertForbidden();
});

it('forgets a choice that agrees with the role, and goes back to the role in one click', function () {
    loginAccessPage()->call('show', 'pages')
        ->call('setAbility', 'fees.collect', true)
        ->call('setAbility', 'fees.collect', false);

    expect(UserAbility::count())->toBe(0);

    loginAccessPage()->call('show', 'pages')
        ->call('setAbility', 'fees.collect', true)
        ->call('setAbility', 'students.view', false)
        ->call('resetAbilities');

    expect(UserAbility::count())->toBe(0);
});

it('signs the phone out when a page is taken away, since its token still carries it', function () {
    $this->login->createToken('phone', Abilities::for($this->login));

    loginAccessPage()->call('show', 'pages')->call('setAbility', 'students.view', false);

    expect($this->login->tokens()->count())->toBe(0);
});

it('gives the phone a page given to one person, without a new sign-in', function () {
    $token = $this->login->createToken('phone', Abilities::for($this->login))->accessToken;
    expect($token->abilities)->not->toContain('staff.view');

    loginAccessPage()->call('show', 'pages')->call('setAbility', 'staff.view', true);

    expect($this->login->tokens()->count())->toBe(1)
        ->and($token->fresh()->abilities)->toContain('staff.view');
});

it('keeps a parent’s app screens off a staff member’s pages', function () {
    loginAccessPage()->call('show', 'pages')
        ->assertDontSee('Parents’ mobile app')
        ->call('setAbility', 'fees.child', true)
        ->assertDispatched('toast', variant: 'error');

    expect(UserAbility::where('ability', 'fees.child')->exists())->toBeFalse();
});

it('keeps the pages tab for those who may set permissions, and never lets you edit your own', function () {
    $clerk = User::factory()->create(['role_id' => Role::where('code', 'clerk')->value('id')]);
    UserAbility::create(['user_id' => $clerk->id, 'ability' => 'staff.logins', 'granted' => true]);
    app(RoleAbilities::class)->forget();

    Livewire::actingAs($clerk)->test(LoginAccess::class, ['staff' => $this->jyoti])
        ->call('show', 'pages')
        ->assertSet('tab', 'sign-in')
        ->call('setAbility', 'fees.collect', true)
        ->assertForbidden();

    $this->jyoti->update(['user_id' => $this->admin->id]);
    loginAccessPage()->call('show', 'pages')->call('setAbility', 'fees.collect', true)->assertDispatched('toast', variant: 'error');
    expect(UserAbility::where('user_id', $this->admin->id)->count())->toBe(0);
});

// ------------------------------------------------------------- signed in

it('lists browsers and phones signed in, and signs one out', function () {
    config(['session.driver' => 'database']);
    DB::table('sessions')->insert([
        'id' => 'browser-session-1',
        'user_id' => $this->login->id,
        'ip_address' => '192.168.1.20',
        'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0 Safari/537.36',
        'payload' => '',
        'last_activity' => now()->subMinutes(5)->getTimestamp(),
    ]);
    $token = $this->login->createToken('Redmi Note 12')->accessToken;

    loginAccessPage()->call('show', 'sessions')
        ->assertSee('Chrome on Windows')
        ->assertSee('192.168.1.20')
        ->assertSee('Redmi Note 12')
        // The button itself names the session - not the raw "@js(...)" a
        // component attribute would print, which signed nobody out.
        ->assertSeeHtml("endSignIn('web', 'browser-session-1')")
        ->call('endSignIn', 'web', 'browser-session-1')
        ->assertDontSee('Chrome on Windows')
        ->call('endSignIn', 'app', (string) $token->id)
        ->assertDontSee('Redmi Note 12')
        ->assertSee('not signed in anywhere');

    expect(DB::table('sessions')->where('id', 'browser-session-1')->exists())->toBeFalse()
        ->and($this->login->tokens()->count())->toBe(0);
});

it('signs someone out everywhere - every browser, every phone, and remember me', function () {
    config(['session.driver' => 'database']);
    foreach (['browser-a', 'browser-b'] as $id) {
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $this->login->id, 'ip_address' => '10.0.0.1',
            'user_agent' => 'Mozilla/5.0', 'payload' => '', 'last_activity' => now()->getTimestamp(),
        ]);
    }
    $this->login->createToken('phone');
    $this->login->createToken('tablet');
    $remember = $this->login->fresh()->remember_token;

    loginAccessPage()->call('show', 'sessions')
        ->assertSee('Sign out everywhere')
        ->call('signOutEverywhere')
        ->assertDispatched('toast')
        ->assertSee('not signed in anywhere');

    expect($this->login->tokens()->count())->toBe(0)
        ->and(DB::table('sessions')->where('user_id', $this->login->id)->count())->toBe(0)
        ->and($this->login->fresh()->remember_token)->not->toBe($remember);
});

/** One request through EnsureLoginAllowed on a browser session with this id, signed in as $user. */
function throughLoginCheck(string $sessionId, User $user, bool $json = false)
{
    $request = Request::create('/dashboard');
    if ($json) {
        $request->headers->set('Accept', 'application/json');
    }
    $session = app('session')->driver();
    $session->start();
    $request->setLaravelSession($session);
    // Signing in gives the session a new id, so the browser's id goes on after.
    Auth::guard('web')->login($user);
    $session->setId($sessionId);

    return app(EnsureLoginAllowed::class)->handle($request, fn () => response('page'));
}

it('remembers a browser it signed out, so that browser is sent to the sign-in page even if its session comes back', function () {
    config(['session.driver' => 'database']);
    $sessionId = str_repeat('a', 40);
    DB::table('sessions')->insert([
        'id' => $sessionId, 'user_id' => $this->login->id, 'ip_address' => '10.0.0.1',
        'user_agent' => 'Mozilla/5.0', 'payload' => '', 'last_activity' => now()->getTimestamp(),
    ]);
    $remember = $this->login->fresh()->remember_token;

    loginAccessPage()->call('show', 'sessions')
        ->call('endSignIn', 'web', $sessionId)
        ->assertDispatched('toast');

    expect(LoginControlService::sessionEnded($sessionId))->toBeTrue()
        // "Remember me" cannot sign that browser straight back in.
        ->and($this->login->fresh()->remember_token)->not->toBe($remember);

    $response = throughLoginCheck($sessionId, $this->login);

    expect($response->isRedirect(route('login')))->toBeTrue()
        ->and(Auth::guard('web')->check())->toBeFalse()
        ->and(LoginControlService::sessionEnded($sessionId))->toBeFalse();
});

it('answers an open page or a Livewire click from a signed-out browser with a 401', function () {
    $sessionId = str_repeat('b', 40);
    Cache::put('login-control:ended-session:'.$sessionId, true, now()->addHour());

    $response = throughLoginCheck($sessionId, $this->login, json: true);

    expect($response->getStatusCode())->toBe(401)
        ->and(Auth::guard('web')->check())->toBeFalse();
});

it('lets a browser nobody signed out carry on', function () {
    expect(throughLoginCheck(str_repeat('c', 40), $this->login)->getContent())->toBe('page');
});

it('tells an open page whether it is still signed in', function () {
    $this->getJson(route('session.check'))->assertStatus(401)->assertJson(['signed_in' => false]);
    $this->actingAs($this->login)->getJson(route('session.check'))->assertOk()->assertJson(['signed_in' => true]);
});

it('has only the sign-in tab for somebody with no login yet', function () {
    $this->jyoti->update(['user_id' => null]);

    Livewire::withQueryParams(['tab' => 'sessions'])
        ->actingAs($this->admin)
        ->test(LoginAccess::class, ['staff' => $this->jyoti])
        ->assertSet('tab', 'sign-in')
        ->assertSee('Give a login');
});

it('still lists "Login access" in the staff menu', function () {
    Livewire::actingAs($this->admin)->test(StaffList::class)->assertSee('Login access');
});

it('splits one person’s pages into the School ERP and the Mobile app, laid out as their app is', function () {
    $principal = User::factory()->create(['role_id' => Role::where('code', 'principal')->value('id')]);

    Livewire::actingAs($principal)->test(LoginAccess::class, ['staff' => $this->jyoti])
        ->call('show', 'pages')
        ->assertSee('School ERP')
        ->assertSee('Inside Payroll')
        ->assertDontSee('Bottom bar (Attendance, Timetable, Notices)')
        ->call('showPagesFor', 'app')
        ->assertSee('Teachers’ and staff app')
        ->assertSee('Bottom bar (Attendance, Timetable, Notices)')
        ->assertSee('Home tiles and the More list')
        ->assertSee('Set homework');
});
