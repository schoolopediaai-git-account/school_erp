<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\RecurringExpenses;
use App\Models\Accounts\AccountSetting;
use App\Models\Accounts\RecurringExpense;
use App\Models\Accounts\Voucher;
use App\Notifications\RecurringExpenseDue;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\RecurringExpenseService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Monthly expenses: template, reminder, post now (M10-28).
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-05 08:00:00'));
    $this->setUpAccounts();
    $this->recurring = app(RecurringExpenseService::class);
});

function m10RecurringTemplate(array $over = []): RecurringExpense
{
    return app(RecurringExpenseService::class)->save(array_merge([
        'ledger_id' => app(ChartOfAccountsService::class)->ledgerId('rent_paid'), 'through_ledger_id' => app(ChartOfAccountsService::class)->ledgerId('bank'),
        'amount' => '15000', 'day_of_month' => 5, 'narration' => 'Building rent', 'party' => 'Mr. Verma',
    ], $over));
}

it('falls due on its day, on the last day of a short month, and posts once a month', function () {
    $rent = m10RecurringTemplate();
    $amc = m10RecurringTemplate(['day_of_month' => 31, 'narration' => 'Lift AMC', 'amount' => '1500']);

    expect($amc->dueOn(Carbon::parse('2027-02-10'))->toDateString())->toBe('2027-02-28')
        ->and($this->recurring->state($rent))->toBe('due')
        ->and($this->recurring->state($amc))->toBe('upcoming');

    $v = $this->recurring->postNow($rent, $this->admin);
    expect($v->type)->toBe('PV')
        ->and($v->status)->toBe('posted')
        ->and($v->voucher_date->toDateString())->toBe('2026-10-05')
        ->and($this->balances->balance($this->ledger('rent_paid')->id))->toBe('15000.00')
        ->and($this->recurring->state($rent->fresh()))->toBe('posted');

    expect(fn () => $this->recurring->postNow($rent->fresh(), $this->admin))->toThrow(DomainRefusal::class);

    $this->travelTo(Carbon::parse('2026-11-05 09:00:00'));
    expect($this->recurring->state($rent->fresh()))->toBe('due');
});

it('respects the limits: a cashier is refused above the cashier limit, and waits above the approval limit', function () {
    $clerk = $this->cashier();
    expect(fn () => $this->recurring->postNow(m10RecurringTemplate(['amount' => '5000']), $clerk))->toThrow(DomainRefusal::class);

    AccountSetting::current()->update(['cashier_limit_amount' => '100000']);
    $v = $this->recurring->postNow(m10RecurringTemplate(['amount' => '50000', 'narration' => 'Big rent']), $clerk);

    expect($v->status)->toBe(Voucher::PENDING);
});

it('rings the bell for staff who enter expenses, once a day', function () {
    Notification::fake();
    m10RecurringTemplate();
    m10RecurringTemplate(['day_of_month' => 20, 'narration' => 'Internet']);
    $accountant = $this->userWithRole('accountant');
    $auditor = $this->userWithRole('auditor');

    $this->artisan('accounts:recurring-due')->assertSuccessful();
    $this->artisan('accounts:recurring-due')->assertSuccessful();

    Notification::assertSentToTimes($accountant, RecurringExpenseDue::class, 1);
    Notification::assertNotSentTo($auditor, RecurringExpenseDue::class);
});

it('adds a template and posts it from the screen, and refuses an auditor', function () {
    Livewire::test(RecurringExpenses::class)
        ->assertSee('No monthly expenses yet')
        ->call('startAdding')
        ->set('form.narration', 'Internet')
        ->set('form.ledger_id', (string) $this->ledger('phone_internet')->id)
        ->set('form.amount', '1180')
        ->set('form.day_of_month', '5')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Internet')
        ->call('askPost', RecurringExpense::query()->value('id'))
        ->assertSee('Post ₹1,180.00')
        ->call('postNow')
        ->assertSee('Posted');

    $this->actingAs($this->userWithRole('auditor'))->get(route('accounts.recurring'))->assertForbidden();
});

it('searches monthly expenses by narration, paid to, ledger, account and amount', function () {
    $rent = m10RecurringTemplate();
    m10RecurringTemplate([
        'narration' => 'Lift AMC', 'party' => 'Otis', 'amount' => '1500', 'day_of_month' => 20,
        'ledger_id' => $this->ledger('electricity')->id, 'through_ledger_id' => $this->ledger('cash')->id,
    ]);

    Livewire::test(RecurringExpenses::class)
        ->assertSee('Building rent')->assertSee('Lift AMC')
        ->set('search', 'verma')
        ->assertSee('Building rent')->assertDontSee('Lift AMC')
        ->set('search', 'Rent paid')
        ->assertSee('Building rent')->assertDontSee('Lift AMC')
        ->set('search', '1,500')
        ->assertSee('Lift AMC')->assertDontSee('Building rent')
        ->set('search', 'Electricity')
        ->assertSee('Lift AMC')->assertDontSee('Building rent')
        ->set('search', 'nothing like this')
        ->assertSee('No monthly expense matches')
        // Post now on a row the search then hides still asks about that row.
        ->set('search', '')
        ->call('askPost', $rent->id)
        ->set('search', 'Lift')
        ->assertSee('Post Building rent?');

    expect(app(RecurringExpenseService::class)->listQuery('%')->count())->toBe(0)
        ->and(app(RecurringExpenseService::class)->listQuery('15000')->pluck('narration')->all())->toBe(['Building rent']);
});
