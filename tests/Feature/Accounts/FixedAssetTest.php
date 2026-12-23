<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\FixedAssets;
use App\Models\Accounts\FixedAsset;
use App\Models\Accounts\FixedAssetDepreciation;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\FixedAssetService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Fixed asset register and depreciation (M10-33).
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2027-03-31 10:00:00'));
    $this->setUpAccounts();
    $this->assets = app(FixedAssetService::class);
    $this->year = app(FinancialYearService::class)->forDate('2026-10-02');
});

function m10FixedAsset(array $over = []): FixedAsset
{
    return app(FixedAssetService::class)->save(array_merge([
        'asset_tag' => 'FUR-1', 'name' => 'Staff room table', 'ledger_id' => app(ChartOfAccountsService::class)->ledgerId('furniture'),
        'purchased_on' => '2025-04-01', 'cost_amount' => '10000', 'method' => 'wdv', 'rate_percent' => '10',
    ], $over), auth()->user());
}

it('works out WDV, SLM and pro-rata in the year of purchase', function () {
    expect(FixedAssetService::charge('wdv', '10000.00', '9000.00', '10.00', 365, 365))->toBe('900.00')
        ->and(FixedAssetService::charge('slm', '10000.00', '9000.00', '10.00', 365, 365))->toBe('1000.00')
        // 1 Oct to 31 Mar = 182 days of 365.
        ->and(FixedAssetService::charge('wdv', '50000.00', '50000.00', '40.00', 182, 365))->toBe('9972.60')
        // Never below zero.
        ->and(FixedAssetService::charge('slm', '10000.00', '300.00', '10.00', 365, 365))->toBe('300.00');
});

it('posts one journal dated 31 March, credits each asset ledger, and is idempotent', function () {
    $table = m10FixedAsset();
    $pc = m10FixedAsset(['asset_tag' => 'IT-1', 'name' => 'Office PC', 'ledger_id' => $this->ledger('computers')->id, 'purchased_on' => '2026-10-01', 'cost_amount' => '50000', 'rate_percent' => '40']);
    // Last year's run, charged by hand for the table: 1,000.
    $last = app(FinancialYearService::class)->forDate('2025-10-01');
    $this->travelTo(Carbon::parse('2026-03-31 10:00:00'));
    $first = $this->assets->run($last, $this->admin);
    expect($first->total_amount)->toBe('1000.00');
    $this->travelTo(Carbon::parse('2027-03-31 10:00:00'));

    $preview = collect($this->assets->preview($this->year))->keyBy(fn ($r) => $r['asset']->asset_tag);
    expect($preview['FUR-1']['opening'])->toBe('9000.00')
        ->and($preview['FUR-1']['amount'])->toBe('900.00')
        ->and($preview['IT-1']['days'])->toBe(182)
        ->and($preview['IT-1']['amount'])->toBe('9972.60');

    $voucher = $this->assets->run($this->year, $this->admin);
    expect($voucher->type)->toBe('JV')
        ->and($voucher->voucher_date->toDateString())->toBe('2027-03-31')
        ->and($voucher->total_amount)->toBe('10872.60')
        ->and($voucher->source_key)->toBe('depreciation:'.$this->year->id);

    $lines = $voucher->lines->keyBy('ledger_id');
    expect($lines[$this->ledger('depreciation')->id]->debit_amount)->toBe('10872.60')
        ->and($lines[$this->ledger('furniture')->id]->credit_amount)->toBe('900.00')
        ->and($lines[$this->ledger('computers')->id]->credit_amount)->toBe('9972.60');

    // A second click returns the same journal and writes nothing.
    expect($this->assets->run($this->year, $this->admin)->id)->toBe($voucher->id)
        ->and(Voucher::query()->where('source_type', 'depreciation')->count())->toBe(2)
        ->and(FixedAssetDepreciation::query()->count())->toBe(3);

    $register = $this->assets->register($this->year);
    $row = collect($register['rows'])->first(fn ($r) => $r['asset']->id === $table->id);
    expect($row['accumulated'])->toBe('1900.00')->and($row['wdv'])->toBe('8100.00')
        ->and($register['total']['wdv'])->toBe(bcsub('60000.00', '11872.60', 2));

    // The figures it was worked from are now fixed.
    expect(fn () => $this->assets->save(['asset_tag' => 'FUR-1', 'name' => 'Table', 'ledger_id' => $this->ledger('furniture')->id, 'purchased_on' => '2025-04-01', 'cost_amount' => '12000', 'method' => 'wdv', 'rate_percent' => '10'], $this->admin, $table))
        ->toThrow(DomainRefusal::class);
});

it('runs again after the journal is cancelled, and stops depreciating after disposal', function () {
    $a = m10FixedAsset(['purchased_on' => '2026-04-01', 'disposed_on' => '2026-09-30', 'disposal_amount' => '5000']);
    $v = $this->assets->run($this->year, $this->admin);
    // 1 Apr to 30 Sep = 183 days: 10000 x 10% x 183/365 = 501.37.
    expect($v->total_amount)->toBe('501.37');

    $this->posting->cancel($v, 'Wrong rate');
    expect($this->assets->journalFor($this->year))->toBeNull();

    $again = $this->assets->run($this->year, $this->admin);
    expect($again->id)->not->toBe($v->id)
        ->and($again->source_key)->toBe('depreciation:'.$this->year->id.':2')
        ->and($this->assets->accumulated($a))->toBe('501.37');
});

it('refuses a run before March, a duplicate tag, a non-asset ledger, and removal with history', function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    m10FixedAsset();
    expect(fn () => $this->assets->run($this->year, $this->admin))->toThrow(DomainRefusal::class);
    expect(fn () => m10FixedAsset(['name' => 'Other']))->toThrow(DomainRefusal::class);
    expect(fn () => m10FixedAsset(['asset_tag' => 'X-1', 'ledger_id' => $this->ledger('electricity')->id]))->toThrow(DomainRefusal::class);
});

it('books the purchase from the register when asked', function () {
    $a = m10FixedAsset(['post_purchase' => true, 'through_ledger_id' => $this->ledger('bank')->id, 'purchased_on' => '2026-06-10']);
    expect($a->voucher_id)->not->toBeNull()
        ->and($this->balances->balance($this->ledger('furniture')->id))->toBe('10000.00')
        ->and($this->balances->balance($this->ledger('bank')->id))->toBe('-10000.00');
    expect(fn () => $this->assets->remove($a))->toThrow(DomainRefusal::class);
});

it('adds an asset from the drawer with the ledger’s default rate, and guards the screen', function () {
    Livewire::test(FixedAssets::class)
        ->assertSee('No assets in the register yet')
        ->call('startAdding')
        ->set('form.asset_tag', 'IT-9')
        ->set('form.name', 'Projector')
        ->set('form.ledger_id', (string) $this->ledger('computers')->id)
        ->assertSet('form.rate_percent', '40')
        ->set('form.cost_amount', '30000')
        ->set('form.purchased_on', '2026-07-01')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('drawer', null)
        ->assertSee('Projector');

    $this->actingAs($this->userWithRole('auditor'))->get(route('accounts.assets'))->assertOk();
    Livewire::test(FixedAssets::class)->call('startAdding')->assertForbidden();
    $this->actingAs($this->userWithRole('clerk'))->get(route('accounts.assets'))->assertForbidden();
});

it('previews and posts depreciation from the run drawer', function () {
    m10FixedAsset();

    Livewire::test(FixedAssets::class)
        ->call('startRun')
        ->assertSee('Depreciation for 2026-27')
        ->assertSee('1,000.00')
        ->call('askRun')
        ->assertSee('Post depreciation of ₹1,000.00?')
        ->call('runDepreciation')
        ->assertSet('drawer', null)
        ->assertSee('Journal JV/2026-27/0001');
});

it('searches the register by tag, notes, ledger, amount and the purchase voucher', function () {
    $table = m10FixedAsset(['post_purchase' => true, 'through_ledger_id' => $this->ledger('bank')->id, 'purchased_on' => '2026-06-10', 'notes' => 'From Gupta Furnishers']);
    m10FixedAsset(['asset_tag' => 'IT-1', 'name' => 'Office PC', 'ledger_id' => $this->ledger('computers')->id, 'purchased_on' => '2026-10-01', 'cost_amount' => '50000', 'rate_percent' => '40']);

    Livewire::test(FixedAssets::class)
        ->assertSee('Staff room table')->assertSee('Office PC')
        ->set('search', 'it-1')
        ->assertSee('Office PC')->assertDontSee('Staff room table')
        ->set('search', Voucher::query()->findOrFail($table->voucher_id)->number)
        ->assertSee('Staff room table')->assertDontSee('Office PC')
        ->set('search', 'gupta')
        ->assertSee('Staff room table')->assertDontSee('Office PC')
        ->set('search', '50,000')
        ->assertSee('Office PC')->assertDontSee('Staff room table')
        ->set('search', 'Computers')
        ->assertSee('Office PC')->assertDontSee('Staff room table')
        ->set('search', 'nothing like this')
        ->assertSee('No asset, ledger, purchase voucher or amount matches');
});

it('refuses to book a purchase dated outside the session, but registers an old asset without a voucher', function () {
    $screen = Livewire::test(FixedAssets::class)
        ->call('startAdding')
        ->assertSet('form.purchased_on', '2027-03-31')
        ->set('form.asset_tag', 'IT-10')
        ->set('form.name', 'Printer')
        ->set('form.ledger_id', (string) $this->ledger('computers')->id)
        ->set('form.cost_amount', '12000')
        ->set('form.purchased_on', '2026-03-01')
        ->set('form.post_purchase', true)
        ->call('save')
        ->assertHasErrors(['form.purchased_on'])
        ->assertSet('drawer', 'form');

    expect($screen->errors()->first('form.purchased_on'))->toBe('This date is outside session 2026-27. Change the session in the top bar.')
        ->and(FixedAsset::query()->count())->toBe(0)
        ->and(Voucher::query()->count())->toBe(0);

    // Register only: an asset bought years ago is fine.
    $screen->set('form.post_purchase', false)->call('save')->assertHasNoErrors();

    expect(FixedAsset::query()->sole()->voucher_id)->toBeNull();
});
