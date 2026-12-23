<?php

use App\Livewire\Accounts\OpeningBalances;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\OpeningBalanceService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Accounts → Opening balances (M10-16 UI): typing, the running difference,
| posting through OpeningBalanceService, and cancel-and-re-enter.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
});

it('shows the running difference and posts with the difference ledger', function () {
    $cash = $this->ledger('cash')->id;
    $bank = $this->ledger('bank')->id;
    $loan = $this->ledger('vehicle_loan')->id;

    $this->get(route('accounts.opening-balances'))->assertOk();

    $c = Livewire::test(OpeningBalances::class)
        ->assertSet('goLiveOn', '2026-04-01')
        ->assertDontSee('Late fine') // income does not carry over
        ->set("amounts.$cash.dr", '12,000')
        ->set("amounts.$bank.dr", '250000.50')
        ->set("amounts.$loan.cr", '200000');

    expect($c->instance()->totals())->toBe(['dr' => '262000.50', 'cr' => '200000.00', 'difference' => '62000.50']);
    $c->assertSee('62,000.50 Dr')->assertDontSee('₹62,000.50 Dr');

    $c->call('post')->assertHasNoErrors()->assertDispatched('toast', variant: 'success');

    $v = Voucher::query()->where('source_type', OpeningBalanceService::SOURCE_TYPE)->firstOrFail();
    expect(Carbon::parse($v->voucher_date)->toDateString())->toBe('2026-03-31')
        ->and($this->balances->balance($bank))->toBe('250000.50')
        ->and($this->balances->balance($this->ledger('opening_difference')->id))->toBe('-62000.50');

    // Posted: read-only, with the cancel action.
    Livewire::test(OpeningBalances::class)->assertSee($v->number)->assertSee('Cancel and re-enter');
});

it('refuses a bad amount and a ledger with both sides', function () {
    $cash = $this->ledger('cash')->id;

    Livewire::test(OpeningBalances::class)
        ->set("amounts.$cash.dr", 'abc')
        ->call('post')
        ->assertHasErrors("amounts.$cash.dr")
        ->set("amounts.$cash.dr", '100')
        ->set("amounts.$cash.cr", '100')
        ->call('post')
        ->assertHasErrors("amounts.$cash.cr");

    Livewire::test(OpeningBalances::class)
        ->call('post')
        ->assertHasErrors('amounts');

    expect(Voucher::query()->count())->toBe(0);
});

it('cancels the opening journal and puts its figures back', function () {
    $cash = $this->ledger('cash')->id;
    app(OpeningBalanceService::class)->post('2026-04-01', [$cash => '5000', $this->ledger('capital_fund')->id => '-5000']);

    Livewire::test(OpeningBalances::class)
        ->call('confirmCancel')
        ->call('cancelJournal')
        ->assertHasErrors('cancelReason')
        ->set('cancelReason', 'Cash figure was wrong')
        ->call('cancelJournal')
        ->assertHasNoErrors()
        ->assertSet("amounts.$cash.dr", '5000.00')
        ->assertSet('goLiveOn', '2026-04-01')
        ->assertSee('Post Opening Balances');

    expect($this->balances->balance($cash))->toBe('0.00')
        ->and(Voucher::query()->where('source_type', OpeningBalanceService::SOURCE_TYPE)->value('status'))->toBe('cancelled');
});

it('refuses posting into a locked month', function () {
    app(FinancialYearService::class)->lockMonth('2026-03-01');
    $cash = $this->ledger('cash')->id;

    Livewire::test(OpeningBalances::class)
        ->set("amounts.$cash.dr", '100')
        ->call('post')
        ->assertHasErrors('goLiveOn')
        ->assertDispatched('toast', variant: 'error');

    expect(Voucher::query()->count())->toBe(0);
});

it('is for accounts.journal only', function () {
    $this->actingAs($this->userWithRole('auditor'))->get(route('accounts.opening-balances'))->assertForbidden();
    $this->actingAs($this->userWithRole('accountant'))->get(route('accounts.opening-balances'))->assertOk();
});

it('has a Find a ledger box over the rows, keyed by ledger and group names', function () {
    $cash = $this->ledger('cash');

    $html = Livewire::test(OpeningBalances::class)->html();

    // The box, and each row and section carrying its names for the browser to match.
    expect($html)->toContain('dusk="ob-find"')
        ->toContain('Find a ledger')
        ->toContain('data-find="cash-in-hand|'.mb_strtolower($cash->name).'"')
        ->toContain('x-show="has($el.dataset.find)"');
});
