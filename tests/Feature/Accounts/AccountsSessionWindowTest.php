<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\User;
use App\Services\Accounts\AccountsSessionWindow;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpAccounts;

/*
| Accounts follow the top-bar academic session (owner, 2026-12-06): screens
| open on the session, typed vouchers stay inside it.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();

    $this->old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
});

function pickSession(User $user, AcademicSession $session): void
{
    $user->forceFill(['academic_session_id' => $session->id])->save();
    app(SchoolContext::class)->forget();
}

it('opens on the current session up to today', function () {
    $window = app(AccountsSessionWindow::class);

    expect($window->defaultRange())->toBe(['2026-04-01', '2026-10-02'])
        ->and($window->defaultDate())->toBe('2026-10-02')
        ->and($window->bounds()[2])->toBe('2026-27')
        ->and($window->previousBounds()[2])->toBe('2025-26');
});

it('opens on the whole of an old session picked in the top bar', function () {
    pickSession($this->admin, $this->old);
    $window = app(AccountsSessionWindow::class);

    expect($window->defaultRange())->toBe(['2025-04-01', '2026-03-31'])
        ->and($window->defaultDate())->toBe('2026-03-31')
        ->and($window->contains('2025-12-01'))->toBeTrue()
        ->and($window->contains('2026-04-01'))->toBeFalse();
});

it('refuses a date outside the session and names it', function () {
    $window = app(AccountsSessionWindow::class);

    $window->assertContains('2026-04-01');
    expect(fn () => $window->assertContains('2026-03-31', 'voucher_date'))
        ->toThrow(DomainRefusal::class, 'This date is outside session 2026-27. Change the session in the top bar.');
});
