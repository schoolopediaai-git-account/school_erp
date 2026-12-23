<?php

use App\Livewire\Accounts\BankAccounts;
use App\Livewire\Accounts\EntryForm;
use App\Models\AcademicSession;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Bank accounts (owner, 2026-10-11): add the school's bank accounts, see what
| is in each, and pick one when an income or expense goes through the bank.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
});

function addBankAccount(string $bank, string $number, string $name = ''): Ledger
{
    Livewire::test(BankAccounts::class)
        ->call('add')
        ->set('form.bank_code', $bank)
        ->set('form.account_no', $number)
        ->set('form.ifsc', 'HDFC0001234')
        ->set('form.name', $name)
        ->call('save')
        ->assertHasNoErrors();

    return Ledger::query()->where('account_no', $number)->firstOrFail();
}

it('adds a bank account as a bank ledger named after its bank', function () {
    $account = addBankAccount('HDFC', '50100012345678');

    expect($account->kind)->toBe(Ledger::BANK)
        ->and($account->bank_code)->toBe('HDFC')
        ->and($account->name)->toBe('HDFC Bank A/c 5678')
        ->and($account->ifsc)->toBe('HDFC0001234')
        ->and($account->group()->value('system_key'))->toBe('bank_accounts');
});

it('checks the form in plain words and refuses the same account twice', function () {
    Livewire::test(BankAccounts::class)
        ->call('add')
        ->call('save')
        ->assertHasErrors(['form.bank_code', 'form.account_no'])
        ->set('form.bank_code', 'SBI')
        ->set('form.account_no', '12 34')
        ->set('form.ifsc', 'WRONG')
        ->call('save')
        ->assertHasErrors(['form.account_no', 'form.ifsc']);

    addBankAccount('SBI', '30001234567');

    Livewire::test(BankAccounts::class)
        ->call('add')
        ->set('form.bank_code', 'SBI')
        ->set('form.account_no', '30001234567')
        ->call('save')
        ->assertHasErrors(['form.account_no'])
        ->assertSee('This account is already added.');
});

it('shows each account’s balance, the cash in hand and the total, as on a day', function () {
    $hdfc = addBankAccount('HDFC', '50100012345678');
    $sbi = addBankAccount('SBI', '30001234567', 'SBI Fee A/c');

    $this->posting->income($this->ledger('donation')->id, '12000', $hdfc->id, '2026-09-20');
    $this->posting->income($this->ledger('donation')->id, '3000', $sbi->id, '2026-10-01');
    $this->posting->income($this->ledger('donation')->id, '500', $this->ledger('cash')->id, '2026-10-01');

    Livewire::test(BankAccounts::class)
        ->assertSeeInOrder(['HDFC Bank A/c 5678', '12,000.00 Dr'])
        ->assertSeeInOrder(['SBI Fee A/c', '3,000.00 Dr'])
        ->assertSee('15,000.00 Dr')   // in banks
        ->assertSee('15,500.00 Dr')   // with cash
        ->set('asOn', '2026-09-30')
        ->assertSee('Closing Balance as on 30/09/2026')
        ->assertDontSee('15,000.00 Dr');
});

it('lets the auditor look but only the accountant add', function () {
    $this->actingAs($this->userWithRole('auditor'));
    $this->get(route('accounts.bank-accounts'))->assertOk()->assertDontSee('wire:click="add"', false);
    Livewire::test(BankAccounts::class)->call('add')->assertForbidden();

    $this->actingAs($this->userWithRole('clerk'));
    $this->get(route('accounts.bank-accounts'))->assertForbidden();
});

it('asks Cash or Bank on an income, then which bank account', function () {
    $hdfc = addBankAccount('HDFC', '50100012345678');
    $sbi = addBankAccount('SBI', '30001234567');

    $form = Livewire::test(EntryForm::class)
        ->call('open', 'income')
        ->assertSet('mode', 'cash')
        ->assertSet('throughId', $this->ledger('cash')->id)
        ->set('mode', 'bank')
        ->assertSee('Bank account')
        ->assertSee('HDFC Bank A/c 5678')
        ->assertSee('State Bank of India A/c 4567');

    // The chart's own "Bank account" is a third one, so nothing is guessed.
    $form->assertSet('throughId', null)
        ->set('ledgerId', $this->ledger('donation')->id)
        ->set('amount', '2500')
        ->call('save')
        ->assertHasErrors(['throughId'])
        ->set('throughId', $hdfc->id)
        ->call('save')
        ->assertHasNoErrors();

    expect($this->balances->balance($hdfc->id))->toBe('2500.00')
        ->and($this->balances->balance($sbi->id))->toBe('0.00')
        ->and(Voucher::query()->count())->toBe(1);
});

it('pays an expense from a bank account, and back to Cash picks cash again', function () {
    $hdfc = addBankAccount('HDFC', '50100012345678');
    $this->posting->income($this->ledger('donation')->id, '9000', $hdfc->id, '2026-10-01');

    Livewire::test(EntryForm::class)
        ->call('open', 'expense')
        ->set('mode', 'bank')
        ->set('mode', 'cash')
        ->assertSet('throughId', $this->ledger('cash')->id)
        ->set('mode', 'bank')
        ->set('throughId', $hdfc->id)
        ->set('ledgerId', $this->ledger('electricity')->id)
        ->set('amount', '1200')
        ->call('save')
        ->assertHasNoErrors();

    expect($this->balances->balance($hdfc->id))->toBe('7800.00');
});

it('says when there is no bank account yet, with the way to add one', function () {
    Ledger::query()->ofKind(Ledger::BANK)->update(['is_active' => false]);

    Livewire::test(EntryForm::class)
        ->call('open', 'income')
        ->set('mode', 'bank')
        ->assertSee('No bank account is added yet.')
        ->assertSee(route('accounts.bank-accounts', ['panel' => 'add']), false);

    Livewire::withQueryParams(['panel' => 'add'])->test(BankAccounts::class)->assertSet('panel', 'add');
});

it('reads the balances as on the last day of an old session picked in the top bar', function () {
    $this->posting->income($this->ledger('donation')->id, '5000', $this->ledger('cash')->id, '2026-10-01');
    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);

    Livewire::test(BankAccounts::class)->assertViewHas('on', '2026-10-02')->assertViewHas('inCash', '5000.00');

    $this->admin->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    Livewire::test(BankAccounts::class)->assertViewHas('on', '2026-03-31')->assertViewHas('inCash', '0.00')
        ->set('asOn', '2026-10-02')->assertViewHas('on', '2026-10-02')->assertViewHas('inCash', '5000.00');
});
