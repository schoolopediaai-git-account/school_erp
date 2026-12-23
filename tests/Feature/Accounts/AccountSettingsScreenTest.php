<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\AccountSettings;
use App\Models\Accounts\AccountSetting;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\PaymentModeLedger;
use App\Models\Lookup;
use App\Services\Accounts\FinancialYearService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Accounts → Accounts settings (M10-13, M10-15 UI): basis and limits, the
| payment mode → ledger mapping, and month locks.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
});

it('saves the basis and the limits', function () {
    $this->get(route('accounts.settings'))->assertOk();

    Livewire::test(AccountSettings::class)
        ->assertSet('form.approval_limit_amount', '10000.00')
        ->set('form.basis', 'accrual')
        ->assertSee('later release')
        ->set('form.approval_limit_amount', '25,000')
        ->set('form.cashier_limit_amount', 'lots')
        ->call('save')
        ->assertHasErrors('form.cashier_limit_amount')
        ->set('form.cashier_limit_amount', '3000.5')
        ->call('save')
        ->assertHasNoErrors();

    $s = AccountSetting::current();
    expect($s->basis)->toBe('accrual')
        ->and((string) $s->approval_limit_amount)->toBe('25000.00')
        ->and((string) $s->cashier_limit_amount)->toBe('3000.50');
});

it('maps a payment mode to a cash or bank ledger', function () {
    $upi = Lookup::query()->where('type', 'payment_mode')->where('code', 'UPI')->firstOrFail();
    $paytm = Ledger::query()->create(['account_group_id' => $this->chart->group('bank_accounts')->id, 'name' => 'Paytm wallet', 'kind' => 'bank', 'is_active' => true]);

    Livewire::test(AccountSettings::class)
        ->assertSet("modeLedgers.{$upi->id}", (string) $this->ledger('bank')->id)
        ->set("modeLedgers.{$upi->id}", (string) $paytm->id)
        ->assertDispatched('toast', variant: 'success');

    expect($this->chart->ledgerForPaymentMode('UPI')->id)->toBe($paytm->id);

    // A general ledger is refused and the choice goes back.
    Livewire::test(AccountSettings::class)
        ->set("modeLedgers.{$upi->id}", (string) $this->ledger('electricity')->id)
        ->assertDispatched('toast', variant: 'error')
        ->assertSet("modeLedgers.{$upi->id}", (string) $paytm->id);
});

it('locks and unlocks a month, and a locked month refuses a posting', function () {
    Livewire::test(AccountSettings::class)
        ->call('lock', '2026-09-01')
        ->assertSee('Locked by');

    expect(app(FinancialYearService::class)->isMonthLocked('2026-09-15'))->toBeTrue();
    expect(fn () => $this->posting->expense($this->ledger('water')->id, '100', $this->ledger('cash')->id, '2026-09-15'))
        ->toThrow(DomainRefusal::class);

    Livewire::test(AccountSettings::class)
        ->call('unlock', '2026-09-01')
        ->assertSee('Unlocked by');

    $this->posting->expense($this->ledger('water')->id, '100', $this->ledger('cash')->id, '2026-09-15');
    expect($this->balances->balance($this->ledger('water')->id))->toBe('100.00');
});

it('refuses a month outside the year shown', function () {
    Livewire::test(AccountSettings::class)->call('lock', '2028-01-01')->assertNotFound();
});

it('keeps locking to accounts.lock and the page to accounts.settings', function () {
    $accountant = $this->userWithRole('accountant');
    $this->actingAs($accountant)->get(route('accounts.settings'))->assertOk();

    Livewire::actingAs($accountant)->test(AccountSettings::class)
        ->assertDontSee('>Lock<', false)
        ->call('lock', '2026-09-01')
        ->assertDispatched('toast', variant: 'error');
    expect(app(FinancialYearService::class)->isMonthLocked('2026-09-01'))->toBeFalse();

    $this->actingAs($this->userWithRole('auditor'))->get(route('accounts.settings'))->assertForbidden();
    expect(PaymentModeLedger::query()->count())->toBe(0);
});
