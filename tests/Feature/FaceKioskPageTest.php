<?php

use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Models\UserAbility;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;

/*
| The phone browser kiosk is switched off (staff-face-desk-contract.md 5):
| the menu's Face attendance page says face attendance runs on Face Desk,
| and every other /face-kiosk address answers 410.
|
| The clock is pinned to Wednesday 9 September 2026.
*/

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(Carbon::parse('2026-09-09 08:00'));

    $this->school = School::create(['name' => 'Kiosk Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();

    $this->taker = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id'), 'name' => 'Tara Taker']);
    $this->other = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id'), 'name' => 'Nina Noperm']);
    UserAbility::create(['user_id' => $this->taker->id, 'ability' => 'attendance.staff.face', 'granted' => true]);
    app(RoleAbilities::class)->forget();
});

it('says face attendance now uses Face Desk, behind its tick', function () {
    $this->actingAs($this->other)->get('/face-kiosk')->assertForbidden();

    $this->actingAs($this->taker)->get('/face-kiosk')
        ->assertOk()
        ->assertSee('Face attendance now uses the Face Desk app on the office computer.')
        ->assertSee('Install Face Desk on the office computer.')
        ->assertDontSee('face-kiosk-config')
        ->assertDontSee('Open Face attendance desks');
});

it('takes a login with the desks tick straight to Face attendance desks', function () {
    UserAbility::create(['user_id' => $this->taker->id, 'ability' => 'attendance.face.qr', 'granted' => true]);
    app(RoleAbilities::class)->forget();

    $this->actingAs($this->taker)->get('/face-kiosk')
        ->assertOk()
        ->assertSee('Open Face attendance desks')
        ->assertSee(route('attendance.face-qr'), false);
});

it('answers 410 on every old kiosk address', function (string $method, string $url) {
    $response = $this->actingAs($this->taker)->json($method, $url, ['embedding' => [1, 2, 3]]);

    $response->assertStatus(410)
        ->assertJson(['ok' => false, 'reason' => 'Face attendance now uses the Face Desk app on the office computer.']);
})->with([
    ['POST', '/face-kiosk/link'],
    ['POST', '/face-kiosk/scan'],
    ['POST', '/face-kiosk/check'],
    ['GET', '/face-kiosk/today'],
    ['GET', '/face-kiosk/staff'],
    ['POST', '/face-kiosk/enrol'],
    ['DELETE', '/face-kiosk/enrol/5'],
    ['POST', '/face-kiosk/live'],
    ['POST', '/face-kiosk/exit'],
]);

it('shows the Face Desk page with 410 on the old QR link', function () {
    $this->actingAs($this->taker)->get('/face-kiosk/start/'.str_repeat('a', 48))
        ->assertStatus(410)
        ->assertSee('Face attendance now uses the Face Desk app on the office computer.');
});

it('sends a phone that is not logged in to the login page', function () {
    $this->get('/face-kiosk')->assertRedirect(route('login'));
});
