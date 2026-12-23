<?php

use App\Livewire\Accounts\EntryForm;
use App\Models\AcademicSession;
use App\Models\Accounts\AccountSetting;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\FinancialYearService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| The entry drawers (M10-05) and the limits on them (M10-24).
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
});

it('posts an income as a receipt voucher: Dr cash, Cr the income head', function () {
    Livewire::test(EntryForm::class)
        ->call('open', 'income')
        ->assertSet('throughId', $this->ledger('cash')->id)
        ->set('ledgerId', $this->ledger('donation')->id)
        ->set('amount', '5000')
        ->set('party', 'Mr Sharma')
        ->set('reference', 'D-12')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('kind', null)
        ->assertDispatched('voucher-posted');

    $v = Voucher::query()->firstOrFail();
    expect($v->type)->toBe('RV')
        ->and($v->status)->toBe('posted')
        ->and($v->total_amount)->toBe('5000.00')
        ->and($v->narration)->toContain('Mr Sharma')->toContain('D-12')
        ->and($this->balances->balance($this->ledger('cash')->id))->toBe('5000.00')
        ->and($this->balances->balance($this->ledger('donation')->id))->toBe('-5000.00');
});

it('keeps RTE fee income out of the income drawer: it goes in through Receipt, with its session', function () {
    $rte = $this->ledger('rte_fee_income')->id;

    $screen = Livewire::test(EntryForm::class)->call('open', 'income');
    expect(array_keys($screen->viewData('options')['heads'] ?? []))->not->toContain($rte);

    $screen->set('ledgerId', $rte)->set('amount', '5000')->call('save')
        ->assertHasErrors('ledgerId');

    expect(Voucher::query()->count())->toBe(0);
});

it('posts an expense, a transfer and a balanced journal', function () {
    $this->posting->income($this->ledger('donation')->id, '20000', $this->ledger('cash')->id, '2026-10-01');

    Livewire::test(EntryForm::class)
        ->call('open', 'expense')
        ->set('ledgerId', $this->ledger('electricity')->id)
        ->set('amount', '840.50')
        ->set('party', 'PSPCL')
        ->call('save')->assertHasNoErrors();

    Livewire::test(EntryForm::class)
        ->call('open', 'transfer')
        ->set('fromId', $this->ledger('cash')->id)
        ->set('toId', $this->ledger('bank')->id)
        ->set('amount', '10000')
        ->call('save')->assertHasNoErrors();

    Livewire::test(EntryForm::class)
        ->call('open', 'journal')
        ->set('lines', [
            ['ledger_id' => $this->ledger('depreciation')->id, 'side' => 'Dr', 'amount' => '1200'],
            ['ledger_id' => $this->ledger('furniture')->id, 'side' => 'Cr', 'amount' => '1200'],
        ])
        ->call('save')->assertHasNoErrors();

    expect(Voucher::query()->pluck('type')->sort()->values()->all())->toBe(['CV', 'JV', 'PV', 'RV'])
        ->and($this->balances->balance($this->ledger('cash')->id))->toBe('9159.50')
        ->and($this->balances->balance($this->ledger('bank')->id))->toBe('10000.00')
        ->and($this->balances->balance($this->ledger('depreciation')->id))->toBe('1200.00');
});

it('refuses an unbalanced journal, a transfer to the same account and a bad amount', function () {
    Livewire::test(EntryForm::class)
        ->call('open', 'journal')
        ->set('lines', [
            ['ledger_id' => $this->ledger('depreciation')->id, 'side' => 'Dr', 'amount' => '1200'],
            ['ledger_id' => $this->ledger('furniture')->id, 'side' => 'Cr', 'amount' => '1100'],
        ])
        ->call('save')->assertHasErrors('lines');

    Livewire::test(EntryForm::class)
        ->call('open', 'transfer')
        ->set('fromId', $this->ledger('cash')->id)
        ->set('toId', $this->ledger('cash')->id)
        ->set('amount', '100')
        ->call('save')->assertHasErrors('toId');

    Livewire::test(EntryForm::class)
        ->call('open', 'expense')
        ->set('ledgerId', $this->ledger('electricity')->id)
        ->set('amount', '-5')
        ->call('save')->assertHasErrors('amount');

    // An income ledger smuggled into the expense form.
    Livewire::test(EntryForm::class)
        ->call('open', 'expense')
        ->set('ledgerId', $this->ledger('donation')->id)
        ->set('amount', '50')
        ->call('save')->assertHasErrors('ledgerId');

    expect(Voucher::query()->count())->toBe(0);
});

it('shows a locked month as an error on the date', function () {
    app(FinancialYearService::class)->lockMonth('2026-09-15');

    Livewire::test(EntryForm::class)
        ->call('open', 'expense')
        ->set('ledgerId', $this->ledger('electricity')->id)
        ->set('amount', '100')
        ->set('date', '2026-09-15')
        ->call('save')->assertHasErrors('date');

    expect(Voucher::query()->count())->toBe(0);
});

it('refuses a cashier above the cashier limit, and keeps them out of journals', function () {
    $this->actingAs($this->cashier());

    Livewire::test(EntryForm::class)
        ->call('open', 'expense')
        ->set('ledgerId', $this->ledger('stationery')->id)
        ->set('amount', '2500')
        ->call('save')
        ->assertHasErrors('amount');

    Livewire::test(EntryForm::class)
        ->call('open', 'expense')
        ->set('ledgerId', $this->ledger('stationery')->id)
        ->set('amount', '1500')
        ->call('save')
        ->assertHasNoErrors();

    Livewire::test(EntryForm::class)
        ->call('open', 'journal')
        ->assertSet('kind', null)
        ->assertDispatched('toast');

    expect(Voucher::query()->count())->toBe(1)
        ->and(Voucher::query()->first()->status)->toBe('posted');
});

it('posts a payment above the approval limit as pending for anyone without approve', function () {
    AccountSetting::current()->update(['cashier_limit_amount' => '50000.00']);
    $this->actingAs($this->cashier());

    Livewire::test(EntryForm::class)
        ->call('open', 'expense')
        ->set('ledgerId', $this->ledger('repairs')->id)
        ->set('amount', '12000')
        ->call('save')
        ->assertHasNoErrors();

    $v = Voucher::query()->firstOrFail();
    expect($v->status)->toBe('pending')
        ->and($this->balances->balance($this->ledger('repairs')->id))->toBe('0.00');
});

it('lets an accountant post above both limits directly', function () {
    $this->actingAs($this->userWithRole('accountant'));

    Livewire::test(EntryForm::class)
        ->call('open', 'expense')
        ->set('ledgerId', $this->ledger('repairs')->id)
        ->set('amount', '75000')
        ->call('save')
        ->assertHasNoErrors();

    expect(Voucher::query()->firstOrFail()->status)->toBe('posted');
});

it('posts nothing for somebody without accounts.entry, even when the form is forced open', function () {
    $this->actingAs($this->userWithRole('auditor'));

    Livewire::test(EntryForm::class)
        ->call('open', 'income')
        ->assertSet('kind', null)
        ->set('kind', 'income')
        ->set('ledgerId', $this->ledger('donation')->id)
        ->set('amount', '100')
        ->set('throughId', $this->ledger('cash')->id)
        ->set('date', '2026-10-02')
        ->call('save');

    expect(Voucher::query()->count())->toBe(0);
});

// ------------------------------------------- the top-bar session (2026-12-06)

function entryFormPickOldSession(): void
{
    $user = auth()->user();
    $old = AcademicSession::create([
        'school_id' => $user->school_id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $user->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();
}

it('starts the date on the session’s day and refuses a date outside the session, writing nothing', function () {
    $screen = Livewire::test(EntryForm::class)
        ->call('open', 'expense')
        ->assertSet('date', '2026-10-02')
        ->set('ledgerId', $this->ledger('electricity')->id)
        ->set('amount', '900')
        ->set('date', '2026-03-31')
        ->call('save')
        ->assertHasErrors(['date'])
        ->assertSet('kind', 'expense');

    expect($screen->errors()->first('date'))->toBe('This date is outside session 2026-27. Change the session in the top bar.')
        ->and(Voucher::query()->count())->toBe(0);
});

it('posts an entry dated in an old session once that session is picked', function () {
    entryFormPickOldSession();

    Livewire::test(EntryForm::class)
        ->call('open', 'expense')
        ->assertSet('date', '2026-03-31')
        ->set('ledgerId', $this->ledger('electricity')->id)
        ->set('amount', '900')
        ->set('date', '2026-02-10')
        ->call('save')
        ->assertHasNoErrors();

    expect(Voucher::query()->sole()->voucher_date->toDateString())->toBe('2026-02-10');
});
