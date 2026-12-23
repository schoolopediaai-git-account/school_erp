<?php

use App\Livewire\Accounts\Dashboard;
use App\Models\AcademicSession;
use App\Services\Accounts\DayBookService;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| The accounts dashboard (M10-35).
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
});

it('adds up cash and bank today and the month’s income and expense', function () {
    $this->posting->income($this->ledger('donation')->id, '5000', $this->ledger('cash')->id, '2026-10-01');
    $this->posting->income($this->ledger('donation')->id, '700', $this->ledger('cash')->id, '2026-09-30'); // last month
    $this->posting->expense($this->ledger('electricity')->id, '1200.50', $this->ledger('cash')->id, '2026-10-02');
    $this->posting->expense($this->ledger('repairs')->id, '20000', $this->ledger('cash')->id, '2026-10-02', null, ['status' => 'pending']);

    $s = app(DayBookService::class)->summary(CarbonImmutable::parse('2026-10-02'));
    $cash = collect($s['money'])->first(fn ($r) => $r['ledger']->system_key === 'cash');

    expect($cash['balance'])->toBe('4499.50')
        ->and($s['income'])->toBe('5000.00')
        ->and($s['expense'])->toBe('1200.50')
        ->and($s['pending'])->toBe(1)
        ->and($s['recent'])->toHaveCount(4);
});

it('renders for the accountant with the four voucher buttons', function () {
    $this->actingAs($this->userWithRole('accountant'));

    $this->get(route('accounts.dashboard'))
        ->assertOk()
        ->assertSee('Receipt')
        ->assertSee('Contra')
        ->assertSee('Journal')
        ->assertSee(route('accounts.voucher', ['type' => 'RV']), false)
        ->assertSee('No vouchers yet');
});

it('is 403 without accounts.view, and the auditor sees no entry buttons', function () {
    $this->actingAs($this->userWithRole('clerk'));
    $this->get(route('accounts.dashboard'))->assertForbidden();
    Livewire::test(Dashboard::class)->assertForbidden();

    $this->actingAs($this->userWithRole('auditor'));
    $this->get(route('accounts.dashboard'))->assertOk()->assertDontSee('dusk="add-income"', false);
});

// The entry desk and the sidebar's Accounts tree moved to GatewayMenuTest
// (Tally plan Phase T2, M10-63).

it('reads the figures as on the last day of an old session picked in the top bar', function () {
    $this->posting->income($this->ledger('donation')->id, '5000', $this->ledger('cash')->id, '2026-10-01');
    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);

    Livewire::test(Dashboard::class)->assertViewHas('summary', fn (array $s) => $s['income'] === '5000.00');

    $this->admin->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    Livewire::test(Dashboard::class)->assertViewHas('summary', fn (array $s) => $s['income'] === '0.00' && collect($s['money'])->first(fn ($r) => $r['ledger']->system_key === 'cash')['balance'] === '0.00');
});
