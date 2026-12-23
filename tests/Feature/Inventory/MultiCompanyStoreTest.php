<?php

use App\Exceptions\DomainRefusal;
use App\Listeners\Accounts\StockPoster;
use App\Livewire\Inventory\PurchaseOrders;
use App\Livewire\Inventory\StockIn;
use App\Models\Accounts\AccountCompany;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherLine;
use App\Models\Inventory\ItemCategory;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\StockEntry;
use App\Services\Accounts\AccountCompanyService;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\VendorService;
use App\Services\Inventory\PurchaseOrderService;
use App\Services\Inventory\StockService;
use App\Support\Accounts\CompanyLedgerMap;
use App\Support\Context\AccountsContext;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| The store in accounts companies (multi-company plan §5.5): Stock in, Stock
| out and orders name the company whose books they go in; the vendor is that
| company's; the entry posts there; a correction undoes it there; an item
| category's ledger picked in one company is found in the other by
| system_key, or copied as `mapped:<id>` under the same system group.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();
    $this->stock = app(StockService::class);
    $this->chart = app(ChartOfAccountsService::class);
    $this->chart->forget();
    $this->ctx = app(AccountsContext::class);

    $this->companyA = $this->ctx->defaultCompanyId();
    $this->companyB = app(AccountCompanyService::class)->create(['name' => 'City School', 'short_name' => 'CS'])->id;
    $this->ctx->forget();
    $this->chart->forget();

    $this->vendorA = app(VendorService::class)->createVendor(['name' => 'Sharma Stationers']);
    $this->vendorB = $this->ctx->forCompany($this->companyB, fn () => app(VendorService::class)->createVendor(['name' => 'Gupta Traders']));

    $this->chalk = $this->variant($this->item('Chalk'));
});

/** The entry's voucher, in whichever company. */
function mcsVoucher(StockEntry $entry): ?Voucher
{
    // scope-exempt: across the school's companies.
    return Voucher::query()->withoutGlobalScope('company')->where('source_key', StockPoster::key($entry->id))->first();
}

/** @return array<string, string> ledger system key or name => signed amount, debit positive */
function mcsLines(Voucher $voucher): array
{
    $out = [];
    // scope-exempt: the voucher's lines in its own company.
    foreach (VoucherLine::query()->withoutGlobalScope('company')->where('voucher_id', $voucher->id)->get() as $line) {
        // scope-exempt: the line's ledger.
        $ledger = Ledger::query()->withoutGlobalScope('company')->findOrFail($line->ledger_id);
        $key = $ledger->system_key ?? $ledger->name;
        $out[$key] = bcadd($out[$key] ?? '0.00', bcsub((string) $line->debit_amount, (string) $line->credit_amount, 2), 2);
    }
    ksort($out);

    return $out;
}

it('posts a Stock in for company B in company B, against B’s vendor', function () {
    $entry = $this->stock->receive([
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id, 'account_company_id' => $this->companyB,
        'vendor_ledger_id' => $this->vendorB->id, 'bill_no' => 'GT-1',
        'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '10', 'rate' => '5']],
    ], $this->admin);

    expect((int) $entry->account_company_id)->toBe($this->companyB);

    $voucher = mcsVoucher($entry);
    expect((int) $voucher->company_id)->toBe($this->companyB)
        ->and(mcsLines($voucher))->toBe(['Gupta Traders' => '-50.00', 'stock' => '50.00']);

    // Stock in for A, with B's vendor: refused - the vendor is not A's.
    expect(fn () => $this->stock->receive([
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id,
        'vendor_ledger_id' => $this->vendorB->id,
        'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '1', 'rate' => '5']],
    ], $this->admin))->toThrow(DomainRefusal::class, 'Choose the shop');

    // A correction undoes it in B.
    $this->stock->reverse($entry->fresh(), 'Wrong bill', $this->admin);
    expect($voucher->fresh()->status)->toBe(Voucher::CANCELLED)
        // scope-exempt: the reversal's company.
        ->and((int) Voucher::query()->withoutGlobalScope('company')->where('reversal_of_id', $voucher->id)->value('company_id'))->toBe($this->companyB);
});

it('leaves an entry with no company in the default company, stored as null', function () {
    $entry = $this->receive($this->chalk, '10', '5');

    expect($entry->account_company_id)->toBeNull()
        ->and((int) mcsVoucher($entry)->company_id)->toBe($this->companyA);

    // Picking the default company stores null too.
    $picked = $this->stock->receive([
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id, 'account_company_id' => $this->companyA,
        'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '1', 'rate' => '5']],
    ], $this->admin);
    expect($picked->account_company_id)->toBeNull();

    expect(fn () => $this->stock->receive([
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id, 'account_company_id' => 999999,
        'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '1', 'rate' => '5']],
    ], $this->admin))->toThrow(DomainRefusal::class);
});

it('maps a category ledger into the other company: by system key, else a mapped copy under the same group', function () {
    // A's own hand-made asset ledger, and a chart ledger with a system key.
    $labStock = Ledger::query()->create([
        'account_group_id' => $this->chart->group('current_assets')->id, 'name' => 'Lab stock', 'kind' => Ledger::GENERAL, 'is_active' => true,
    ]);
    $stationery = ItemCategory::query()->where('name', 'Stationery')->firstOrFail();
    $lab = ItemCategory::query()->where('name', 'Lab')->firstOrFail();
    $stationery->update(['ledger_id' => $this->chart->ledgerId('stationery')]);
    $lab->update(['ledger_id' => $labStock->id]);

    $copy = $this->variant($this->item('Copy', ['category_id' => $stationery->id]));
    $beaker = $this->variant($this->item('Beaker', ['category_id' => $lab->id]));

    $in = $this->stock->receive([
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id, 'account_company_id' => $this->companyB,
        'lines' => [['item_variant_id' => $copy->id, 'qty' => '10', 'rate' => '20'], ['item_variant_id' => $beaker->id, 'qty' => '2', 'rate' => '150']],
    ], $this->admin);
    $out = $this->stock->issue([
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id, 'department_code' => 'ADMIN', 'account_company_id' => $this->companyB,
        'lines' => [['item_variant_id' => $copy->id, 'qty' => '4'], ['item_variant_id' => $beaker->id, 'qty' => '1']],
    ], $this->admin);

    $inVoucher = mcsVoucher($in);
    $outVoucher = mcsVoucher($out);
    expect((int) $inVoucher->company_id)->toBe($this->companyB)->and((int) $outVoucher->company_id)->toBe($this->companyB);

    // B got its own "Lab stock", keyed to A's ledger, under B's current assets.
    $bLab = $this->ctx->forCompany($this->companyB, fn () => Ledger::query()->where('system_key', CompanyLedgerMap::MAPPED.$labStock->id)->first());
    expect($bLab)->not->toBeNull()
        ->and($bLab->name)->toBe('Lab stock')
        ->and((int) $bLab->account_group_id)->toBe($this->ctx->forCompany($this->companyB, fn () => $this->chart->group('current_assets')->id));

    // The same names as the one-company test, now in B's books.
    expect(mcsLines($inVoucher))->toBe(['cash' => '-500.00', 'mapped:'.$labStock->id => '300.00', 'stock' => '200.00'])
        ->and(mcsLines($outVoucher))->toBe(['mapped:'.$labStock->id => '-150.00', 'stationery' => '80.00', 'stock' => '-80.00', 'stores_consumed' => '150.00']);

    // Every line of B's vouchers is a B ledger.
    // scope-exempt: checking the companies of the lines' ledgers.
    $companies = Ledger::query()->withoutGlobalScope('company')
        ->whereIn('id', VoucherLine::query()->withoutGlobalScope('company')->whereIn('voucher_id', [$inVoucher->id, $outVoucher->id])->pluck('ledger_id'))
        ->pluck('company_id')->unique()->values()->all();
    expect(array_map('intval', $companies))->toBe([$this->companyB]);

    // Mapped once: the map finds the same copy again, and maps it back to A's own.
    $map = app(CompanyLedgerMap::class);
    expect($map->inCompany($labStock->id, $this->companyB))->toBe($bLab->id)
        ->and(app(CompanyLedgerMap::class)->inCompany($bLab->id, $this->companyA))->toBe($labStock->id);
});

it('places an order for company B with B’s vendor, and its goods post in B', function () {
    $orders = app(PurchaseOrderService::class);

    expect(fn () => $orders->save(null, [
        'order_date' => '2026-10-08', 'store_id' => $this->store->id, 'vendor_ledger_id' => $this->vendorA->id, 'account_company_id' => $this->companyB,
        'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '10', 'rate' => '5']],
    ], $this->admin))->toThrow(DomainRefusal::class, 'Choose the shop');

    $order = $orders->save(null, [
        'order_date' => '2026-10-08', 'store_id' => $this->store->id, 'vendor_ledger_id' => $this->vendorB->id, 'account_company_id' => $this->companyB,
        'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '10', 'rate' => '5']],
    ], $this->admin);
    expect((int) $order->account_company_id)->toBe($this->companyB);

    $order = $orders->submit($order, $this->admin);
    expect($order->status)->toBe(PurchaseOrder::PASSED);

    $entry = $orders->receive($order, [
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '10', 'rate' => '5']],
    ], $this->admin);

    expect((int) $entry->account_company_id)->toBe($this->companyB)
        ->and((int) mcsVoucher($entry)->company_id)->toBe($this->companyB);
});

it('shows the company pick on Stock in only with more than one company, with that company’s shops', function () {
    $screen = Livewire::test(StockIn::class)->call('start')
        ->assertSee('School accounts')
        ->assertSee('Sharma Stationers')
        ->assertDontSee('Gupta Traders');

    $screen->set('form.account_company_id', (string) $this->companyB)
        ->assertSee('Gupta Traders')
        ->assertDontSee('Sharma Stationers');

    AccountCompany::query()->whereKey($this->companyB)->update(['is_active' => false]);

    Livewire::test(StockIn::class)->call('start')->assertDontSee('School accounts');
});

it('saves an order from the screen in company B', function () {
    Livewire::test(PurchaseOrders::class)
        ->call('start')
        ->assertSee('School accounts')
        ->set('form.account_company_id', (string) $this->companyB)
        ->set('form.vendor_ledger_id', (string) $this->vendorB->id)
        ->call('pickItem', $this->chalk->id)
        ->set('lines.0.qty', '10')
        ->set('lines.0.rate', '5')
        ->call('saveDraft')
        ->assertHasNoErrors();

    expect((int) PurchaseOrder::query()->latest('id')->first()->account_company_id)->toBe($this->companyB);
});
