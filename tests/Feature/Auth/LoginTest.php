<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

/*
| Session auth for screens (ADR-003). Sanctum tokens are the API's surface and
| are covered separately.
*/

it('shows the sign-in screen to a guest', function () {
    $this->get('/login')
        ->assertOk()
        ->assertSee('Sign in');
});

it('puts an eye beside the password box to show what was typed', function () {
    $this->get('/login')
        ->assertOk()
        ->assertSeeHtml('data-password-toggle')
        ->assertSeeHtml('aria-controls="password"')
        ->assertSeeHtml('aria-label="Show password"')
        // The email box is not a password box: no eye.
        ->assertDontSeeHtml('aria-controls="email"');
});

it('signs a user in with correct credentials', function () {
    $user = User::factory()->create([
        'email' => 'admin@school.test',
        'password' => Hash::make('password'),
    ]);

    $this->post('/login', [
        'email' => 'admin@school.test',
        'password' => 'password',
    ])->assertRedirect('/dashboard');

    $this->assertAuthenticatedAs($user);
});

it('rejects a wrong password without saying which field was wrong', function () {
    User::factory()->create([
        'email' => 'admin@school.test',
        'password' => Hash::make('password'),
    ]);

    $this->from('/login')->post('/login', [
        'email' => 'admin@school.test',
        'password' => 'not-the-password',
    ])->assertRedirect('/login')
        ->assertSessionHasErrors('email');

    $this->assertGuest();
});

it('requires an email and a password', function () {
    $this->from('/login')->post('/login', [])
        ->assertSessionHasErrors(['email', 'password']);

    $this->assertGuest();
});

it('signs a user out', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/logout')
        ->assertRedirect('/login');

    $this->assertGuest();
});

it('sends a signed-in user from the root to the dashboard', function () {
    $this->actingAs(User::factory()->create())
        ->get('/')
        ->assertRedirect('/dashboard');
});

it('builds the root redirect through the URL generator, not as a bare path', function () {
    // The application is served from a subfolder in production
    // (insidedigit.com/school-erp). Route::redirect('/', '/dashboard') hands
    // the destination straight to a RedirectResponse - Laravel builds that one
    // with absolute: false - so it emits `Location: /dashboard` with no base
    // path, and the school lands on the domain root's 404 the moment they open
    // the app's own address. It did exactly that on the live server.
    $location = $this->actingAs(User::factory()->create())
        ->get('/')
        ->headers->get('Location');

    expect($location)->toStartWith('http://')
        ->and($location)->toBe(route('dashboard'));
});

it('keeps a guest out of the dashboard', function () {
    $this->get('/dashboard')->assertRedirect('/login');
});

it('keeps a signed-in user away from the sign-in screen', function () {
    $this->actingAs(User::factory()->create())
        ->get('/login')
        ->assertRedirect('/dashboard');
});
