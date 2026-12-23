<?php

use App\Livewire\Accounts\Ledgers;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\Ledger;
use App\Models\Lookup;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Accounts → Ledgers (M10-05 ledger browse): the chart with balances, and
| the rules for adding, editing, switching off and removing ledgers.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
});

it('lists the chart with balances as Dr and Cr', function () {
    $this->posting->income($this->ledger('donation')->id, '2500', $this->ledger('cash')->id, '2026-09-10');

    $this->get(route('accounts.ledgers'))->assertOk();

    Livewire::test(Ledgers::class)
        ->assertSee('Cash-in-Hand')
        ->assertSee('2,500.00 Dr')
        ->assertSee('2,500.00 Cr');
});

it('searches and filters by nature', function () {
    Livewire::test(Ledgers::class)
        ->set('search', 'Electric')
        ->assertSee('Electricity')
        ->assertDontSee('Late fine')
        ->set('search', '')
        ->set('nature', 'income')
        ->assertSee('Late fine')
        ->assertDontSee('Electricity');
});

it('jumps to one head with every group under it, and back to all', function () {
    $liabilities = $this->chart->group('current_liabilities');
    $vendors = $this->chart->group('vendors');           // Sundry Creditors, under Current Liabilities
    $assets = $this->chart->group('current_assets');
    Ledger::query()->create(['account_group_id' => $vendors->id, 'name' => 'Kota Paper Mart', 'kind' => 'party', 'is_active' => true]);

    $page = Livewire::test(Ledgers::class)
        ->assertSeeHtml('dusk="ledger-heads"')
        ->assertSee('Current Liabilities')
        ->call('$set', 'head', $liabilities->id)
        ->assertSet('head', $liabilities->id)
        ->assertSee('Sundry Creditors')
        ->assertSee('Kota Paper Mart')
        ->assertDontSee('Cash-in-Hand');

    // Each shortcut counts the ledgers anywhere under its head.
    $heads = collect($page->viewData('heads'))->keyBy('id');
    expect($heads[$liabilities->id]['count'])->toBe(Ledger::query()->whereIn('account_group_id',
        AccountGroup::query()->where('id', $liabilities->id)->orWhere('parent_id', $liabilities->id)
            ->orWhereIn('parent_id', AccountGroup::query()->where('parent_id', $liabilities->id)->select('id'))->select('id'))->count());

    $page->call('$set', 'head', $assets->id)
        ->assertSee('Cash-in-Hand')
        ->assertDontSee('Kota Paper Mart')
        ->call('$set', 'head', null)
        ->assertSee('Cash-in-Hand')
        ->assertSee('Kota Paper Mart');

    // A group that is not a head (or an old link) shows everything.
    Livewire::withQueryParams(['head' => $vendors->id])->test(Ledgers::class)
        ->assertSet('head', null)
        ->assertSee('Cash-in-Hand');
});

it('adds a bank ledger with its details, under an asset group only', function () {
    $banks = $this->chart->group('bank_accounts');
    $expenses = $this->chart->group('running_expenses');

    Livewire::test(Ledgers::class)
        ->call('startAdding', $expenses->id)
        ->set('form.name', 'HDFC Savings')
        ->set('form.kind', 'bank')
        ->call('save')
        ->assertHasErrors('form.account_group_id')
        ->set('form.account_group_id', (string) $banks->id)
        ->set('form.ifsc', 'BAD')
        ->call('save')
        ->assertHasErrors('form.ifsc')
        ->set('form.ifsc', 'hdfc0001234')
        ->set('form.account_no', '50100123456')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('editing', null);

    $ledger = Ledger::query()->where('name', 'HDFC Savings')->firstOrFail();
    expect($ledger->kind)->toBe('bank')
        ->and($ledger->getAttribute('ifsc'))->toBe('HDFC0001234')
        ->and($ledger->account_group_id)->toBe($banks->id);
});

it('refuses a duplicate name and drops bank details from a non-bank ledger', function () {
    $group = $this->chart->group('running_expenses');

    Livewire::test(Ledgers::class)
        ->call('startAdding', $group->id)
        ->set('form.name', 'Electricity')
        ->call('save')
        ->assertHasErrors(['form.name' => 'unique'])
        ->set('form.name', 'Generator diesel')
        ->set('form.bank_code', 'SBI')
        ->call('save')
        ->assertHasNoErrors();

    expect(Ledger::query()->where('name', 'Generator diesel')->value('bank_id'))->toBeNull();
});

it('keeps a system ledger’s kind and a used ledger’s nature', function () {
    $cash = $this->ledger('cash');
    $this->posting->expense($this->ledger('water')->id, '100', $cash->id, '2026-09-10');

    Livewire::test(Ledgers::class)
        ->call('edit', $cash->id)
        ->set('form.kind', 'general')
        ->call('save')
        ->assertHasErrors('form.kind');

    Livewire::test(Ledgers::class)
        ->call('edit', $this->ledger('water')->id)
        ->set('form.account_group_id', (string) $this->chart->group('fixed_assets')->id)
        ->call('save')
        ->assertHasErrors('form.account_group_id');

    // Within the same nature it moves, and a rename is fine.
    Livewire::test(Ledgers::class)
        ->call('edit', $this->ledger('water')->id)
        ->set('form.name', 'Water charges')
        ->set('form.account_group_id', (string) $this->chart->group('admin_expenses')->id)
        ->call('save')
        ->assertHasNoErrors();

    expect($this->ledger('water')->name)->toBe('Water charges');
});

it('removes an unused ledger as a soft delete, and refuses system or used ones', function () {
    $group = $this->chart->group('running_expenses');
    $spare = Ledger::query()->create(['account_group_id' => $group->id, 'name' => 'Spare', 'kind' => 'general', 'is_active' => true]);
    $used = Ledger::query()->create(['account_group_id' => $group->id, 'name' => 'Used', 'kind' => 'general', 'is_active' => true]);
    $this->posting->expense($used->id, '50', $this->ledger('cash')->id, '2026-09-10');

    Livewire::test(Ledgers::class)
        ->call('confirmRemove', $this->ledger('electricity')->id)
        ->call('remove')
        ->assertDispatched('toast', variant: 'error');
    expect(Ledger::query()->where('system_key', 'electricity')->exists())->toBeTrue();

    Livewire::test(Ledgers::class)
        ->call('confirmRemove', $used->id)
        ->call('remove')
        ->assertDispatched('toast', variant: 'error');
    expect(Ledger::query()->whereKey($used->id)->exists())->toBeTrue();

    Livewire::test(Ledgers::class)
        ->call('confirmRemove', $spare->id)
        ->call('remove')
        ->assertDispatched('toast', variant: 'success');
    expect(Ledger::query()->whereKey($spare->id)->exists())->toBeFalse()
        ->and(Ledger::withTrashed()->whereKey($spare->id)->exists())->toBeTrue();

    // The name is free again.
    Ledger::query()->create(['account_group_id' => $group->id, 'name' => 'Spare', 'kind' => 'general', 'is_active' => true]);
});

it('refuses removing a ledger a payment mode lands in', function () {
    $bank2 = Ledger::query()->create(['account_group_id' => $this->chart->group('bank_accounts')->id, 'name' => 'PNB', 'kind' => 'bank', 'is_active' => true]);
    $upi = Lookup::query()->where('type', 'payment_mode')->where('code', 'UPI')->firstOrFail();
    $this->chart->mapPaymentMode($upi, $bank2->id);

    Livewire::test(Ledgers::class)
        ->call('confirmRemove', $bank2->id)
        ->call('remove')
        ->assertDispatched('toast', variant: 'error');

    expect(Ledger::query()->whereKey($bank2->id)->exists())->toBeTrue();
});

it('switches a ledger off and on, but never Cash', function () {
    $loan = $this->ledger('vehicle_loan');

    Livewire::test(Ledgers::class)->call('toggleActive', $loan->id);
    expect($loan->fresh()->is_active)->toBeFalse();

    Livewire::test(Ledgers::class)->call('toggleActive', $loan->id);
    expect($loan->fresh()->is_active)->toBeTrue();

    Livewire::test(Ledgers::class)
        ->call('toggleActive', $this->ledger('cash')->id)
        ->assertDispatched('toast', variant: 'error');
    expect($this->ledger('cash')->is_active)->toBeTrue();
});

it('adds a group under another, taking its nature, and removes it while empty', function () {
    $parent = $this->chart->group('tally_indirect_expenses');

    Livewire::test(Ledgers::class)
        ->call('startAddingGroup')
        ->set('groupForm.name', 'Hostel expenses')
        ->call('saveGroup')
        ->assertHasErrors('groupForm.parent_id')
        ->set('groupForm.parent_id', (string) $parent->id)
        ->call('saveGroup')
        ->assertHasNoErrors();

    $group = AccountGroup::query()->where('name', 'Hostel expenses')->firstOrFail();
    expect($group->nature)->toBe('expense')->and($group->is_system)->toBeFalse();

    Livewire::test(Ledgers::class)
        ->set('confirmingGroupRemove', $this->chart->group('fee_income')->id)
        ->call('removeGroup')
        ->assertDispatched('toast', variant: 'error');

    Livewire::test(Ledgers::class)
        ->set('confirmingGroupRemove', $group->id)
        ->call('removeGroup')
        ->assertDispatched('toast', variant: 'success');
    expect(AccountGroup::query()->whereKey($group->id)->exists())->toBeFalse();
});

it('shows a ledger’s statement for the year', function () {
    $cash = $this->ledger('cash');
    $v = $this->posting->income($this->ledger('form_sale')->id, '300', $cash->id, '2026-08-05', 'Forms');

    Livewire::test(Ledgers::class)
        ->call('openStatement', $cash->id)
        ->assertSee($v->number)
        ->assertSee('05/08/2026')
        ->assertSee('300.00 Dr');
});

it('narrows a ledger’s statement to a date range, with quick dates', function () {
    $cash = $this->ledger('cash');
    $august = $this->posting->income($this->ledger('form_sale')->id, '300', $cash->id, '2026-08-05', 'Forms');
    $september = $this->posting->income($this->ledger('form_sale')->id, '500', $cash->id, '2026-09-12', 'Forms');

    Livewire::test(Ledgers::class)
        ->call('openStatement', $cash->id)
        ->assertSet('statementTo', '2026-10-02')
        ->assertSee($august->number)
        ->assertSee($september->number)
        ->set('statementFrom', '2026-09-01')
        ->set('statementTo', '2026-09-30')
        ->assertDontSee($august->number)
        ->assertSee($september->number)
        ->assertSee('300.00 Dr')            // opening: August brought forward
        ->assertSee('800.00 Dr')            // closing
        ->call('statementQuick', 'last-month')
        ->assertSet('statementFrom', '2026-09-01')
        ->assertSet('statementTo', '2026-09-30')
        ->call('statementQuick', 'session')
        ->assertSee($august->number);
});

it('pages a long statement from the database with running balances carried over', function () {
    $cash = $this->ledger('cash');
    $numbers = [];
    for ($i = 1; $i <= 105; $i++) {
        $numbers[$i] = $this->posting->income($this->ledger('form_sale')->id, '10', $cash->id, '2026-08-'.str_pad((string) (1 + intdiv($i, 4)), 2, '0', STR_PAD_LEFT), 'Form '.$i)->number;
    }

    $page = Livewire::test(Ledgers::class)
        ->call('openStatement', $cash->id)
        ->assertSee($numbers[100])
        ->assertDontSee($numbers[101]);

    $page->call('setPage', 2, 'statementPage')
        ->assertSee($numbers[101])
        ->assertSee($numbers[105])
        ->assertDontSee($numbers[100])
        ->assertSee('1,010.00 Dr')          // line 101's running balance
        ->assertSee('1,050.00 Dr');

    // A new range starts again on page one.
    $page->set('statementFrom', '2026-08-01')->assertSee($numbers[1]);
});

it('lets an auditor read but not change, and a clerk not in at all', function () {
    $auditor = $this->userWithRole('auditor');
    $this->actingAs($auditor)->get(route('accounts.ledgers'))->assertOk();

    Livewire::actingAs($auditor)->test(Ledgers::class)
        ->call('startAdding')
        ->assertSet('editing', null)
        ->assertDispatched('toast', variant: 'error');

    $loan = $this->ledger('vehicle_loan');
    Livewire::actingAs($auditor)->test(Ledgers::class)->call('toggleActive', $loan->id);
    expect($loan->fresh()->is_active)->toBeTrue();

    $clerk = $this->userWithRole('clerk');
    $this->actingAs($clerk)->get(route('accounts.ledgers'))->assertForbidden();
});

it('stores a bank ledger bank by id and shows and searches the name from the Banks list', function () {
    $banks = $this->chart->group('bank_accounts');

    Livewire::test(Ledgers::class)
        ->call('startAdding', $banks->id)
        ->set('form.name', 'Main collection A/c')
        ->set('form.kind', 'bank')
        ->set('form.bank_code', 'NOT-A-BANK')
        ->call('save')
        ->assertHasErrors('form.bank_code')
        ->set('form.bank_code', 'ICICI')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('ICICI Bank');

    $ledger = Ledger::query()->where('name', 'Main collection A/c')->firstOrFail();
    $icici = Lookup::query()->where('school_id', 0)->where('type', 'bank')->where('code', 'ICICI')->firstOrFail();
    expect($ledger->bank_id)->toBe($icici->id);

    $icici->update(['name' => 'ICICI Bank (renamed)']);
    app(LookupCatalogue::class)->forget();

    Livewire::test(Ledgers::class)
        ->assertSee('ICICI Bank (renamed)')
        ->set('search', 'renamed')
        ->assertSee('Main collection A/c')
        ->assertDontSee('Electricity')
        ->call('edit', $ledger->id)
        ->assertSet('form.bank_code', 'ICICI');
});
