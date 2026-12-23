<?php

use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\StaffLoginService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Hash;

/*
| A login given the shared first password must choose its own before it can
| do anything else: the website holds it on "Choose a new password", the API
| answers 403 password_change_required.
*/

/** A teacher with an automatic login (first password, flag set). */
function staffLoginsFirstPasswordTeacher(): User
{
    $staff = Staff::factory()->create([
        'first_name' => 'Kavya', 'last_name' => 'Iyer', 'email' => 'kavya@school.test', 'user_id' => null,
        'role_id' => Role::query()->where('code', 'admin')->value('id'),
    ]);

    expect(app(StaffLoginService::class)->makeDefaultLogin($staff))->toBeNull();

    return $staff->fresh()->user;
}

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
});

it('holds a website sign-in on "Choose a new password" until a new one is saved', function () {
    $user = staffLoginsFirstPasswordTeacher();

    expect($user->must_change_password)->toBeTrue();

    $this->post(route('login.store'), ['email' => 'kavya@school.test', 'password' => 'Password@123'])->assertRedirect();
    $this->assertAuthenticatedAs($user);

    $this->get(route('dashboard'))->assertRedirect(route('password.change-first'));
    $this->get(route('staff.logins'))->assertRedirect(route('password.change-first'));
    $this->get(route('password.change-first'))->assertOk()->assertSee('Choose a new password');

    // Not the shared password again, and typed the same twice.
    $this->post(route('password.change-first.update'), ['password' => 'Password@123', 'password_confirmation' => 'Password@123'])
        ->assertSessionHasErrors('password');
    $this->post(route('password.change-first.update'), ['password' => 'Chalk2026', 'password_confirmation' => 'Chalk2027'])
        ->assertSessionHasErrors('password');

    expect($user->fresh()->must_change_password)->toBeTrue();

    $this->post(route('password.change-first.update'), ['password' => 'Chalk2026', 'password_confirmation' => 'Chalk2026'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard'));

    $user->refresh();
    expect($user->must_change_password)->toBeFalse()
        ->and(Hash::check('Chalk2026', $user->password))->toBeTrue();

    $this->get(route('staff.logins'))->assertOk();
    $this->get(route('password.change-first'))->assertRedirect(route('dashboard'));
});

it('lets a held login sign out', function () {
    $user = staffLoginsFirstPasswordTeacher();

    $this->actingAs($user)->post(route('logout'))->assertRedirect(route('login'));
    $this->assertGuest();
});

it('leaves a login with its own password alone', function () {
    $user = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    $this->actingAs($user)->get(route('staff.logins'))->assertOk();
});

it('tells the app to change the password, and refuses everything else with a clear code until it is', function () {
    staffLoginsFirstPasswordTeacher();

    $login = $this->postJson('/api/v1/auth/login', [
        'email' => 'kavya@school.test', 'password' => 'Password@123', 'device_name' => 'Pixel 8',
    ])->assertCreated()->assertJsonPath('data.user.must_change_password', true);

    $token = $login->json('data.token');
    app('auth')->forgetGuards();

    $this->withToken($token)->getJson('/api/v1/auth/profile')
        ->assertForbidden()
        ->assertJsonPath('code', 'password_change_required');
    app('auth')->forgetGuards();

    $this->withToken($token)->getJson('/api/v1/auth/me')
        ->assertOk()->assertJsonPath('data.must_change_password', true);
    app('auth')->forgetGuards();

    $this->withToken($token)->postJson('/api/v1/me/password', [
        'current_password' => 'Password@123', 'password' => 'Chalk2026', 'password_confirmation' => 'Chalk2026',
    ])->assertOk();
    app('auth')->forgetGuards();

    $this->withToken($token)->getJson('/api/v1/auth/profile')->assertOk();
    app('auth')->forgetGuards();

    $this->withToken($token)->getJson('/api/v1/auth/me')->assertJsonPath('data.must_change_password', false);
});

it('says must_change_password is false for a login with its own password', function () {
    User::factory()->create([
        'email' => 'own@school.test', 'password' => Hash::make('Chalk2026'),
        'role_id' => Role::where('code', 'admin')->value('id'),
    ]);

    $this->postJson('/api/v1/auth/login', ['email' => 'own@school.test', 'password' => 'Chalk2026', 'device_name' => 'Pixel 8'])
        ->assertCreated()
        ->assertJsonPath('data.user.must_change_password', false);
});
