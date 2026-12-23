<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Budgets;
use App\Models\Accounts\Budget;
use App\Models\Accounts\Ledger;
use App\Services\Accounts\BudgetService;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\YearEndService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Budget and budget vs actual (M10-32).
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
    $this->budgets = app(BudgetService::class);
    $this->year = app(FinancialYearService::class)->forDate('2026-10-02');
});

it('saves a budget, clears a blank line and refuses a non-budget ledger', function () {
    $this->budgets->save($this->year, [
        $this->ledger('electricity')->id => '60000',
        $this->ledger('donation')->id => '100000.50',
    ]);
    expect($this->budgets->amounts($this->year))->toBe([
        $this->ledger('electricity')->id => '60000.00',
        $this->ledger('donation')->id => '100000.50',
    ]);

    $this->budgets->save($this->year, [$this->ledger('electricity')->id => '']);
    expect(Budget::query()->count())->toBe(1);

    expect(fn () => $this->budgets->save($this->year, [$this->ledger('cash')->id => '100']))->toThrow(DomainRefusal::class);
    expect(fn () => $this->budgets->save($this->year, [$this->ledger('electricity')->id => '-5']))->toThrow(DomainRefusal::class);
});

it('reads actuals from the vouchers and flags an expense over budget and income short of it', function () {
    $this->budgets->save($this->year, [
        $this->ledger('electricity')->id => '10000',
        $this->ledger('donation')->id => '50000',
    ]);
    $this->posting->expense($this->ledger('electricity')->id, '12500', $this->ledger('cash')->id, '2026-09-10');
    $this->posting->income($this->ledger('donation')->id, '20000', $this->ledger('bank')->id, '2026-08-01');
    // After the "up to" date: not counted there.
    $this->posting->expense($this->ledger('electricity')->id, '1000', $this->ledger('cash')->id, '2026-10-01');

    $report = $this->budgets->report($this->year, '2026-09-30');
    $rows = collect($report['rows'])->keyBy('ledger_id');

    $elec = $rows[$this->ledger('electricity')->id];
    expect($elec['actual'])->toBe('12500.00')
        ->and($elec['variance'])->toBe('2500.00')
        ->and($elec['percent'])->toBe(125.0)
        ->and($elec['flag'])->toBe('over');

    $don = $rows[$this->ledger('donation')->id];
    expect($don['actual'])->toBe('20000.00')
        ->and($don['flag'])->toBe('short')
        ->and($report['totals']['expense']['actual'])->toBe('12500.00');

    expect(collect($this->budgets->report($this->year)['rows'])->firstWhere('ledger_id', $this->ledger('electricity')->id)['actual'])->toBe('13500.00');
});

it('copies last year’s actuals and budget into the boxes, then saves', function () {
    $last = app(FinancialYearService::class)->forDate('2025-10-01');
    $this->posting->expense($this->ledger('water')->id, '4800.40', $this->ledger('cash')->id, '2025-11-05');
    $this->budgets->save($last, [$this->ledger('stationery')->id => '9000']);

    Livewire::test(Budgets::class)
        ->call('showTab', 'set')
        ->call('copyLastYearActuals')
        ->assertSet('amounts.'.$this->ledger('water')->id, '4801')
        ->call('copyLastYearBudget')
        ->assertSet('amounts.'.$this->ledger('stationery')->id, '9000')
        ->assertSet('dirty', true)
        ->call('save')
        ->assertSet('dirty', false);

    expect($this->budgets->amounts($this->year))->toHaveKey($this->ledger('water')->id, '4801.00');
});

it('shows the report screen to an auditor but not the setting tab, and refuses a clerk', function () {
    $this->actingAs($this->userWithRole('auditor'))->get(route('accounts.budgets'))->assertOk()->assertSee('Budget');
    Livewire::test(Budgets::class)->call('showTab', 'set')->assertSet('tab', 'actual')->call('save')->assertForbidden();

    $this->actingAs($this->userWithRole('clerk'))->get(route('accounts.budgets'))->assertForbidden();
});

it('draws the against-actual table with an over-budget row', function () {
    $this->budgets->save($this->year, [$this->ledger('electricity')->id => '1000']);
    $this->posting->expense($this->ledger('electricity')->id, '1500', $this->ledger('cash')->id, '2026-09-10');

    Livewire::test(Budgets::class)
        ->assertSee('Electricity')
        ->assertSee('Over budget')
        ->assertSee('150%');
});

it('reads a closed year\'s actuals from before its closing journal', function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->posting->expense($this->ledger('electricity')->id, '3000', $this->ledger('cash')->id, '2025-11-10');
    $year = app(FinancialYearService::class)->forDate('2025-11-10');
    app(YearEndService::class)->close($year, $this->admin->id);

    $id = $this->ledger('electricity')->id;
    $ledgers = Ledger::query()->whereKey($id)->with('group')->get();
    $actuals = (fn () => $this->actuals($ledgers, '2025-04-01', '2026-03-31'))
        ->call(app(BudgetService::class));

    expect($actuals[$id])->toBe('3000.00');
});

it('has a Find a ledger box on both screens, keyed by ledger and group names', function () {
    $electricity = $this->ledger('electricity');

    $set = Livewire::test(Budgets::class)->call('showTab', 'set')->html();
    expect($set)->toContain('dusk="budget-find"')
        ->toContain(mb_strtolower($electricity->name).'"')
        ->toContain('x-show="has($el.dataset.find)"');

    expect(Livewire::test(Budgets::class)->html())->toContain('dusk="budget-find"');
});
