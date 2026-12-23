<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Bank;
use App\Models\AcademicSession;
use App\Models\Accounts\AccountSetting;
use App\Models\Accounts\CashClosing;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\CashClosingService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Daily cash closing and the petty cash float (M10-21).
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 18:00:00'));
    $this->setUpAccounts();
    $this->closings = app(CashClosingService::class);

    // 12,000 came into cash today, 1,500 went out.
    $this->posting->income($this->chart->ledgerId('misc_income'), '12000', $this->ledger('cash')->id, '2026-10-02');
    $this->posting->expense($this->chart->ledgerId('stationery'), '1500', $this->ledger('cash')->id, '2026-10-02');
});

it('closes a day that matches with no entry', function () {
    $closing = $this->closings->close($this->ledger('cash')->id, '2026-10-02', '10500');

    expect($closing->expected_amount)->toBe('10500.00')
        ->and($closing->difference_amount)->toBe('0.00')
        ->and($closing->voucher_id)->toBeNull();
});

it('posts a shortage to Cash shortage and the cash then agrees with the count', function () {
    $closing = $this->closings->close($this->ledger('cash')->id, '2026-10-02', '10300', null, 'Change given short');

    expect($closing->difference_amount)->toBe('-200.00')
        ->and($closing->voucher->type)->toBe(Voucher::JOURNAL)
        ->and($this->balances->balance($this->ledger('cash')->id, '2026-10-02'))->toBe('10300.00')
        ->and($this->balances->balance($this->ledger('cash_shortage')->id))->toBe('200.00');
});

it('posts an excess and counts notes and coins', function () {
    $closing = $this->closings->close($this->ledger('cash')->id, '2026-10-02', null, ['500' => 21, '20' => 3], 'Found extra');

    expect($closing->counted_amount)->toBe('10560.00')
        ->and($closing->difference_amount)->toBe('60.00')
        ->and($closing->denominations)->toBe(['500' => 21, '20' => 3])
        ->and($this->balances->balance($this->ledger('cash')->id))->toBe('10560.00')
        ->and($this->balances->balance($this->ledger('cash_excess')->id))->toBe('-60.00');
});

it('wants a reason for a difference, and closes a drawer only once a day', function () {
    expect(fn () => $this->closings->close($this->ledger('cash')->id, '2026-10-02', '10000'))
        ->toThrow(DomainRefusal::class, 'Say why');

    $this->closings->close($this->ledger('cash')->id, '2026-10-02', '10500');

    expect(fn () => $this->closings->close($this->ledger('cash')->id, '2026-10-02', '10500'))
        ->toThrow(DomainRefusal::class, 'already closed')
        ->and(CashClosing::query()->count())->toBe(1);
});

it('refuses a future day, a bank ledger and a bad note count', function () {
    expect(fn () => $this->closings->close($this->ledger('cash')->id, '2026-10-03', '0'))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->closings->close($this->ledger('bank')->id, '2026-10-02', '0'))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->closings->close($this->ledger('cash')->id, '2026-10-02', null, ['500' => '2.5']))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->closings->close($this->ledger('cash')->id, '2026-10-02', null, ['300' => 1]))->toThrow(DomainRefusal::class);
});

it('tops petty cash up to the float, once', function () {
    AccountSetting::current()->update(['petty_cash_float_amount' => '5000.00']);
    $this->posting->transfer($this->ledger('cash')->id, $this->ledger('petty_cash')->id, '5000', '2026-10-01');
    $this->posting->expense($this->chart->ledgerId('housekeeping'), '1800', $this->ledger('petty_cash')->id, '2026-10-02');

    expect($this->closings->pettyCash()['top_up'])->toBe('1800.00');

    $voucher = $this->closings->topUp($this->ledger('bank')->id, '2026-10-02');

    expect($voucher->type)->toBe(Voucher::CONTRA)
        ->and($voucher->total_amount)->toBe('1800.00')
        ->and($this->balances->balance($this->ledger('petty_cash')->id))->toBe('5000.00')
        ->and(fn () => $this->closings->topUp($this->ledger('bank')->id, '2026-10-02'))->toThrow(DomainRefusal::class, 'already holds the float')
        ->and(fn () => $this->closings->topUp($this->ledger('petty_cash')->id, '2026-10-02'))->toThrow(DomainRefusal::class);
});

it('closes the day from the screen', function () {
    Livewire::test(Bank::class)
        ->call('startClosing', $this->ledger('cash')->id)
        ->set('closeForm.counted_amount', '10400')
        ->call('saveClosing')
        ->assertHasErrors('closeForm.reason')
        ->set('closeForm.reason', 'Short by a hundred')
        ->call('saveClosing')
        ->assertHasNoErrors()
        ->assertSet('drawer', null)
        ->assertSee('Short by a hundred');

    expect(CashClosing::query()->sole()->difference_amount)->toBe('-100.00');
});

it('shows the petty cash tab and tops up from it', function () {
    AccountSetting::current()->update(['petty_cash_float_amount' => '3000.00']);

    Livewire::test(Bank::class, ['tab' => 'petty'])
        ->set('tab', 'petty')
        ->assertSee('Top up')
        ->set('topUpForm.from_ledger_id', (string) $this->ledger('cash')->id)
        ->call('topUp')
        ->assertHasNoErrors();

    expect($this->balances->balance($this->ledger('petty_cash')->id))->toBe('3000.00');
});

it('is closed to somebody without accounts.bank', function () {
    $this->actingAs($this->userWithRole('clerk'));

    $this->get('/accounts/bank')->assertForbidden();
    Livewire::test(Bank::class)->assertForbidden();
});

it('searches the closings by account, reason, voucher number and amount', function () {
    $quiet = $this->closings->close($this->ledger('cash')->id, '2026-10-01', '0');
    $short = $this->closings->close($this->ledger('cash')->id, '2026-10-02', '10300', null, 'Change given short');

    $key = fn ($closing) => 'wire:key="closing-'.$closing->id.'"';

    Livewire::test(Bank::class)
        ->assertSeeHtml($key($quiet))->assertSeeHtml($key($short))
        ->set('search', 'change GIVEN')
        ->assertSeeHtml($key($short))->assertDontSeeHtml($key($quiet))
        ->set('search', $short->voucher->number)
        ->assertSeeHtml($key($short))->assertDontSeeHtml($key($quiet))
        // The shortage of 200 and the 10,300 counted are both figures on the row.
        ->set('search', '200')
        ->assertSeeHtml($key($short))->assertDontSeeHtml($key($quiet))
        ->set('search', '10,300')
        ->assertSeeHtml($key($short))->assertDontSeeHtml($key($quiet))
        ->set('search', $this->ledger('cash')->name)
        ->assertSeeHtml($key($short))->assertSeeHtml($key($quiet))
        ->set('search', 'nothing like this')
        ->assertSee('No cash closing in these dates matches');
});

it('searches the petty cash lines by narration, ledger and amount', function () {
    AccountSetting::current()->update(['petty_cash_float_amount' => '3000.00']);
    $this->closings->topUp($this->ledger('cash')->id, '2026-10-02');
    $this->posting->expense($this->chart->ledgerId('stationery'), '250', $this->ledger('petty_cash')->id, '2026-10-02', 'Chalk boxes');
    $this->posting->expense($this->chart->ledgerId('electricity'), '400', $this->ledger('petty_cash')->id, '2026-10-02', 'Fuse wire');

    Livewire::test(Bank::class, ['tab' => 'petty'])
        ->set('tab', 'petty')
        ->assertSee('Chalk boxes')->assertSee('Fuse wire')
        ->set('search', 'chalk')
        ->assertSee('Chalk boxes')->assertDontSee('Fuse wire')
        ->set('search', '400')
        ->assertSee('Fuse wire')->assertDontSee('Chalk boxes')
        ->set('search', $this->ledger('electricity')->name)
        ->assertSee('Fuse wire')->assertDontSee('Chalk boxes')
        ->set('search', 'nothing like this')
        ->assertSee('No petty cash entry in these dates matches');

    // The service keeps the running balances of the whole statement.
    $all = $this->closings->pettyStatement('2026-10-01', '2026-10-02');
    $one = $this->closings->pettyStatement('2026-10-01', '2026-10-02', '400');
    expect($one['rows'])->toHaveCount(1)
        ->and($one['rows'][0]['balance'])->toBe(end($all['rows'])['balance'])
        ->and($one['closing'])->toBe($all['closing']);
});

// ------------------------------------------------- the top-bar session (2026-12-06)

it('opens on the month of an old session picked in the top bar', function () {
    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $this->admin->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    Livewire::test(Bank::class)
        ->assertSet('from', '2026-03-01')->assertSet('to', '2026-03-31')->assertSet('asOf', '2026-03-31')
        ->assertSet('topUpForm.date', '2026-03-31')
        ->call('startClosing', $this->ledger('cash')->id)->assertSet('closeForm.closing_date', '2026-03-31')
        ->call('startCheque')->assertSet('chequeForm.instrument_date', '2026-03-31');
});

it('does not open before a session that started this month', function () {
    $fresh = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => 'Short',
        'starts_on' => '2026-10-02', 'ends_on' => '2027-03-31', 'is_current' => false,
    ]);
    $this->admin->forceFill(['academic_session_id' => $fresh->id])->save();
    app(SchoolContext::class)->forget();

    Livewire::test(Bank::class)->assertSet('from', '2026-10-02')->assertSet('to', '2026-10-02');
});

it('refuses a cash closing or a top-up dated outside the session', function () {
    Livewire::test(Bank::class)
        ->call('startClosing', $this->ledger('cash')->id)
        ->set('closeForm.closing_date', '2026-03-31')
        ->set('closeForm.counted_amount', '0')
        ->call('saveClosing')
        ->assertHasErrors(['closeForm.closing_date' => 'This date is outside session 2026-27. Change the session in the top bar.']);

    expect(CashClosing::query()->count())->toBe(0);

    Livewire::test(Bank::class, ['tab' => 'petty'])
        ->set('topUpForm.from_ledger_id', (string) $this->ledger('cash')->id)
        ->set('topUpForm.date', '2026-03-31')
        ->call('topUp')
        ->assertHasErrors('topUpForm.date');
});
