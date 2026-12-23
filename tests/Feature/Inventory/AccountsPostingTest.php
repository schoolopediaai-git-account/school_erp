<?php

use App\Events\StockIssued;
use App\Events\StockReceived;
use App\Events\StockSold;
use App\Listeners\Accounts\PostStockToAccounts;
use App\Listeners\Accounts\StockPoster;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\OpenItem;
use App\Models\Accounts\Voucher;
use App\Models\Inventory\ItemCategory;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLoan;
use App\Models\Staff;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\PostingService;
use App\Services\Accounts\VendorService;
use App\Services\FeeCollectionService;
use App\Services\Inventory\StockCountService;
use App\Services\Inventory\StockService;
use App\Support\License\LicenseModules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;
use Tests\Concerns\SetsUpInventory;

/*
| Inventory -> Accounts (M19-03): every stock entry that moves money or value
| posts one balanced voucher, keyed by the entry, once however often it is
| heard; a correction cancels it; a locked month is reported and back-filled
| later; a school without Accounts posts nothing.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();
    $this->stock = app(StockService::class);
    $this->chart = app(ChartOfAccountsService::class);
    $this->chart->forget();
    $this->posting = app(PostingService::class);

    $this->vendor = app(VendorService::class)->createVendor(['name' => 'Sharma Stationers']);
    $this->chalk = $this->variant($this->item('Chalk'));
    $this->shirt = $this->item('School shirt', ['sizes' => ['28', '30'], 'sale_rate' => '350']);
    $this->s28 = $this->variant($this->shirt, '28');
    $this->riya = $this->inventoryStudent('V', 'Riya');
});

/** The entry's voucher, or null. */
function inventoryAccountsVoucher(StockEntry $entry): ?Voucher
{
    return app(PostingService::class)->bySourceKey(StockPoster::key($entry->id));
}

/**
 * A voucher's lines as "ledger system key or name" => signed amount, debit
 * positive - the shape every assertion below reads.
 *
 * @return array<string, string>
 */
function inventoryAccountsLines(Voucher $voucher): array
{
    $out = [];
    foreach ($voucher->lines()->with('ledger')->get() as $line) {
        $key = $line->ledger->system_key ?? $line->ledger->name;
        $out[$key] = bcadd($out[$key] ?? '0.00', bcsub((string) $line->debit_amount, (string) $line->credit_amount, 2), 2);
    }
    ksort($out);

    return $out;
}

function inventoryAccountsBalanced(Voucher $voucher): bool
{
    return bccomp(
        (string) $voucher->lines()->sum('debit_amount'),
        (string) $voucher->lines()->sum('credit_amount'),
        2,
    ) === 0;
}

function inventoryAccountsVendorBill($test, string $qty = '10', string $rate = '5', ?string $billNo = 'SS-0457'): StockEntry
{
    return app(StockService::class)->receive([
        'entry_date' => '2026-10-08', 'bill_date' => '2026-10-06', 'store_id' => $test->store->id,
        'vendor_ledger_id' => $test->vendor->id, 'bill_no' => $billNo,
        'lines' => [['item_variant_id' => $test->chalk->id, 'qty' => $qty, 'rate' => $rate]],
    ], $test->admin);
}

function inventoryAccountsSale($test, string $payment, string $qty = '2', ?string $mode = 'UPI'): StockEntry
{
    $student = $test->riya;

    return app(StockService::class)->sell([
        'entry_date' => now()->toDateString(), 'store_id' => $test->store->id, 'student_id' => $student->id,
        'payment' => $payment, 'payment_mode_code' => $payment === StockEntry::PAY_NOW ? $mode : null,
        'lines' => [['item_variant_id' => $test->s28->id, 'qty' => $qty]],
    ], $test->admin);
}

// ------------------------------------------------------------ stock in / out

it('books a vendor’s Stock in as a purchase voucher and a bill aged from the bill date, once', function () {
    $entry = inventoryAccountsVendorBill($this);
    $voucher = inventoryAccountsVoucher($entry);

    expect($voucher)->not->toBeNull()
        ->and($voucher->type)->toBe(Voucher::PURCHASE)
        ->and($voucher->number)->toBe('PU/2026-27/0001')
        ->and($voucher->voucher_date->toDateString())->toBe('2026-10-08')
        ->and($voucher->party_ledger_id)->toBe($this->vendor->id)
        ->and($voucher->narration)->toContain($entry->number)->toContain('SS-0457')
        ->and(inventoryAccountsLines($voucher))->toBe(['Sharma Stationers' => '-50.00', 'stock' => '50.00']);

    $bill = OpenItem::query()->where('voucher_id', $voucher->id)->sole();
    expect($bill->kind)->toBe(OpenItem::BILL)
        ->and($bill->reference)->toBe('SS-0457')
        ->and($bill->item_date->toDateString())->toBe('2026-10-06')
        ->and($bill->amount)->toBe('50.00')
        ->and(app(VendorService::class)->balance($this->vendor->id))->toBe('-50.00');

    // Heard again (a retried listener): nothing written twice.
    $listener = app(PostStockToAccounts::class);
    $listener->handleStockReceived(StockReceived::fromEntry($entry));
    $listener->handleStockReceived(StockReceived::fromEntry($entry));

    expect(Voucher::query()->where('source_key', StockPoster::key($entry->id))->count())->toBe(1)
        ->and(OpenItem::query()->count())->toBe(1);
});

it('books a cash bill with no vendor against Cash, and Stock out at cost against Stores consumed', function () {
    $in = $this->receive($this->chalk, '10', '20');
    $out = $this->issue($this->chalk, '3');

    $purchase = inventoryAccountsVoucher($in);
    $use = inventoryAccountsVoucher($out);

    expect($purchase->type)->toBe(Voucher::PURCHASE)
        ->and(inventoryAccountsLines($purchase))->toBe(['cash' => '-200.00', 'stock' => '200.00'])
        ->and(OpenItem::query()->count())->toBe(0)
        ->and($use->type)->toBe(Voucher::JOURNAL)
        ->and(inventoryAccountsLines($use))->toBe(['stock' => '-60.00', 'stores_consumed' => '60.00'])
        ->and(inventoryAccountsBalanced($use))->toBeTrue();
});

it('follows the category’s own ledger: an asset holds the stock, an expense takes the use', function () {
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
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $copy->id, 'qty' => '10', 'rate' => '20'], ['item_variant_id' => $beaker->id, 'qty' => '2', 'rate' => '150']],
    ], $this->admin);
    $out = $this->stock->issue([
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id, 'department_code' => 'ADMIN',
        'lines' => [['item_variant_id' => $copy->id, 'qty' => '4'], ['item_variant_id' => $beaker->id, 'qty' => '1']],
    ], $this->admin);

    // Stationery points at an expense: its stock is the chart's Stock, its use Printing and stationery.
    expect(inventoryAccountsLines(inventoryAccountsVoucher($in)))->toBe(['Lab stock' => '300.00', 'cash' => '-500.00', 'stock' => '200.00'])
        ->and(inventoryAccountsLines(inventoryAccountsVoucher($out)))->toBe(['Lab stock' => '-150.00', 'stationery' => '80.00', 'stock' => '-80.00', 'stores_consumed' => '150.00']);
});

it('posts nothing for opening stock, a store-to-store move, or an entry worth nothing', function () {
    $opening = $this->stock->openingStock([
        'entry_date' => '2026-10-08', 'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '10', 'rate' => '5']],
    ], $this->admin);
    $free = $this->receive($this->s28, '5', '0');

    expect(inventoryAccountsVoucher($opening))->toBeNull()
        ->and(inventoryAccountsVoucher($free))->toBeNull()
        ->and(Voucher::query()->count())->toBe(0);
});

// --------------------------------------------------------------------- sales

it('books a sale paid now as a sales voucher: money in, store income, and the cost of the goods', function () {
    $this->receive($this->s28, '10', '200');
    $sale = inventoryAccountsSale($this, StockEntry::PAY_NOW, '2', 'UPI');
    $voucher = inventoryAccountsVoucher($sale);

    expect($voucher->type)->toBe(Voucher::SALES)
        ->and($voucher->number)->toBe('SV/2026-27/0001')
        ->and(inventoryAccountsLines($voucher))->toBe([
            'bank' => '700.00', 'cost_of_store_sales' => '400.00', 'stock' => '-400.00', 'uniform_book_sale' => '-700.00',
        ])
        ->and(inventoryAccountsBalanced($voucher))->toBeTrue();

    // Heard twice: still one.
    app(PostStockToAccounts::class)->handleStockSold(StockSold::fromEntry($sale));
    expect(Voucher::query()->where('source_key', StockPoster::key($sale->id))->count())->toBe(1);
});

it('books only the cost of a sale added to the fees, and the fee receipt brings the income to store sales', function () {
    $this->receive($this->s28, '10', '200');
    $sale = inventoryAccountsSale($this, StockEntry::PAY_FEE_DUES, '1');

    $cost = inventoryAccountsVoucher($sale);
    expect($cost->type)->toBe(Voucher::JOURNAL)
        ->and(inventoryAccountsLines($cost))->toBe(['cost_of_store_sales' => '200.00', 'stock' => '-200.00']);

    $receipt = app(FeeCollectionService::class)->collect($this->riya, 350.0, ['mode_code' => 'CASH']);
    $rv = $this->posting->bySourceKey("fee_receipt:{$receipt->id}:paid");

    // The "Store sale" fee head posts to the same income as a counter sale - no ledger of its own.
    expect(inventoryAccountsLines($rv))->toBe(['cash' => '350.00', 'uniform_book_sale' => '-350.00'])
        ->and(Ledger::query()->where('system_key', 'like', 'fee_head:%')->count())->toBe(0);
});

it('books a size exchange and a student’s return with money back', function () {
    $this->receive($this->s28, '10', '200');
    $this->receive($this->variant($this->shirt, '30'), '10', '200');
    $sale = inventoryAccountsSale($this, StockEntry::PAY_NOW, '2', 'CASH');

    $return = $this->stock->receiveReturn([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id,
        'return_from' => StockEntry::FROM_STUDENT, 'student_id' => $this->riya->id, 'refund_mode_code' => 'CASH',
        'lines' => [['return_of_line_id' => $sale->lines->first()->id, 'qty' => '1']],
    ], $this->admin);
    $voucher = inventoryAccountsVoucher($return);

    expect($voucher->type)->toBe(Voucher::PAYMENT)
        ->and(inventoryAccountsLines($voucher))->toBe([
            'cash' => '-350.00', 'cost_of_store_sales' => '-200.00', 'stock' => '200.00', 'uniform_book_sale' => '350.00',
        ]);

    // The other one comes back for a 30: stock in and out at cost, no money.
    $exchange = $this->stock->receiveReturn([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id,
        'return_from' => StockEntry::FROM_STUDENT, 'student_id' => $this->riya->id,
        'lines' => [['return_of_line_id' => $sale->lines->first()->id, 'qty' => '1', 'exchange_variant_id' => $this->variant($this->shirt, '30')->id]],
    ], $this->admin);
    $newSize = StockEntry::query()->where('linked_entry_id', $exchange->id)->firstOrFail();

    expect(inventoryAccountsLines(inventoryAccountsVoucher($exchange)))->toBe(['cost_of_store_sales' => '-200.00', 'stock' => '200.00'])
        ->and(inventoryAccountsLines(inventoryAccountsVoucher($newSize)))->toBe(['cost_of_store_sales' => '200.00', 'stock' => '-200.00']);
});

// ------------------------------------------------- returns, losses, counts

it('books stock back from staff against Stores consumed, and back to a vendor as a debit to the vendor', function () {
    inventoryAccountsVendorBill($this, '10', '5');
    $beaker = $this->variant($this->item('Beaker', ['is_returnable' => true]));
    $this->receive($beaker, '5', '40');
    $teacher = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Asha', 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);

    $lent = $this->stock->issue([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id, 'staff_id' => $teacher->id,
        'lines' => [['item_variant_id' => $beaker->id, 'qty' => '2', 'due_back_date' => '2026-10-15']],
    ], $this->admin);
    expect(inventoryAccountsLines(inventoryAccountsVoucher($lent)))->toBe(['stock' => '-80.00', 'stores_consumed' => '80.00']);

    $back = $this->stock->receiveReturn([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id, 'return_from' => StockEntry::FROM_STAFF,
        'lines' => [['stock_loan_id' => StockLoan::query()->sole()->id, 'qty' => '1']],
    ], $this->admin);
    expect(inventoryAccountsLines(inventoryAccountsVoucher($back)))->toBe(['stock' => '40.00', 'stores_consumed' => '-40.00']);

    $toVendor = $this->stock->receiveReturn([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id, 'return_from' => StockEntry::FROM_VENDOR,
        'vendor_ledger_id' => $this->vendor->id, 'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '2']],
    ], $this->admin);
    $voucher = inventoryAccountsVoucher($toVendor);

    expect($voucher->party_ledger_id)->toBe($this->vendor->id)
        ->and(inventoryAccountsLines($voucher))->toBe(['Sharma Stationers' => '10.00', 'stock' => '-10.00'])
        ->and(OpenItem::query()->where('voucher_id', $voucher->id)->value('kind'))->toBe(OpenItem::ADVANCE)
        ->and(app(VendorService::class)->balance($this->vendor->id))->toBe('-40.00');
});

it('books a write-off as a loss, and a count correction against the count difference', function () {
    $beaker = $this->variant($this->item('Beaker'));
    $this->receive($this->chalk, '20', '10');
    $this->receive($beaker, '10', '100');

    $lost = $this->stock->writeOff([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '5', 'reason_code' => 'BROKEN']],
    ], $this->admin);
    expect(inventoryAccountsLines(inventoryAccountsVoucher($lost)))->toBe(['stock' => '-50.00', 'stock_written_off' => '50.00']);

    $counts = app(StockCountService::class);
    $count = $counts->startCount($this->store->id, $this->admin);
    $counts->saveCountLines($count, [
        ['item_variant_id' => $this->chalk->id, 'counted_qty' => '12', 'reason' => 'Used, not entered'],   // 15 -> 12: -₹30
        ['item_variant_id' => $beaker->id, 'counted_qty' => '12', 'reason' => 'Found in the lab'],        // 10 -> 12: +₹200
    ], $this->admin);
    $counts->submit($count, $this->admin);
    $adjustment = StockEntry::query()->findOrFail($counts->approve($count, $this->admin)->stock_entry_id);
    $voucher = inventoryAccountsVoucher($adjustment);

    // Netted: Stock up ₹170 against the difference.
    expect($voucher->type)->toBe(Voucher::JOURNAL)
        ->and(inventoryAccountsLines($voucher))->toBe(['stock' => '170.00', 'stock_count_difference' => '-170.00']);
});

// ------------------------------------------------------------- corrections

it('cancels the voucher when the entry is corrected, and the vendor’s bill with it', function () {
    $entry = inventoryAccountsVendorBill($this);
    $voucher = inventoryAccountsVoucher($entry);

    $this->stock->reverse($entry, 'Wrong bill', $this->admin);

    expect($voucher->fresh()->status)->toBe(Voucher::CANCELLED)
        ->and($voucher->fresh()->reversal)->not->toBeNull()
        ->and(inventoryAccountsLines($voucher->fresh()->reversal))->toBe(['Sharma Stationers' => '50.00', 'stock' => '-50.00'])
        ->and(OpenItem::query()->sole()->status)->toBe(OpenItem::CANCELLED)
        ->and(app(VendorService::class)->balance($this->vendor->id))->toBe('0.00');

    // A sale paid now, corrected: its SV nets to zero.
    $this->receive($this->s28, '10', '200');
    $sale = inventoryAccountsSale($this, StockEntry::PAY_NOW);
    $this->stock->reverse($sale, 'Rang wrong', $this->admin);
    expect(inventoryAccountsVoucher($sale)->status)->toBe(Voucher::CANCELLED);
});

it('refuses to cancel a vendor’s bill already paid, and says so in the log', function () {
    $entry = inventoryAccountsVendorBill($this);
    $bill = OpenItem::query()->sole();
    app(VendorService::class)->payVendor($this->vendor->id, [
        'date' => '2026-10-08', 'through_ledger_id' => $this->chart->ledgerId('cash'), 'amount' => '50', 'allocations' => [$bill->id => '50'],
    ]);
    Log::spy();

    $this->stock->reverse($entry, 'Wrong bill', $this->admin);

    expect(inventoryAccountsVoucher($entry)->status)->toBe(Voucher::POSTED);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m) => str_contains($m, $entry->number) && str_contains($m, 'payments against it'))->once();
});

// ------------------------------------------- locked month, accounts off

it('never undoes the stock when the month is locked: reports it, and the back-fill posts it later, once', function () {
    app(FinancialYearService::class)->lockMonth('2026-10-08');
    Log::spy();

    $entry = inventoryAccountsVendorBill($this);

    expect($entry->status)->toBe(StockEntry::POSTED)
        ->and($this->stock->inStock($this->chalk->id, $this->store->id))->toBe('10.000')
        ->and(inventoryAccountsVoucher($entry))->toBeNull();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m) => str_contains($m, "Stock in {$entry->number}") && str_contains($m, 'accounts:post-inventory'))->once();

    // Still locked: the back-fill fails it and says why.
    $this->artisan('accounts:post-inventory')->assertFailed();

    app(FinancialYearService::class)->unlockMonth('2026-10-08');
    $this->artisan('accounts:post-inventory', ['--dry-run' => true])->assertSuccessful();
    expect(inventoryAccountsVoucher($entry))->toBeNull();

    $this->artisan('accounts:post-inventory')->assertSuccessful();
    $this->artisan('accounts:post-inventory')->assertSuccessful();

    expect(Voucher::query()->where('source_key', StockPoster::key($entry->id))->count())->toBe(1)
        ->and(OpenItem::query()->count())->toBe(1);
});

it('back-fills the cancellation of an entry corrected while it was not in the books', function () {
    $entry = $this->receive($this->chalk, '10', '20');
    $voucher = inventoryAccountsVoucher($entry);
    app(FinancialYearService::class)->lockMonth('2026-10-08');
    Log::spy();

    $this->stock->reverse($entry, 'Wrong item', $this->admin);
    expect($voucher->fresh()->status)->toBe(Voucher::POSTED);

    app(FinancialYearService::class)->unlockMonth('2026-10-08');
    $this->artisan('accounts:post-inventory')->assertSuccessful();

    expect($voucher->fresh()->status)->toBe(Voucher::CANCELLED);
});

it('posts nothing at all when the school has no Accounts in its licence', function () {
    License::fake(new LicenseState(reason: null, modules: array_values(array_diff(LicenseModules::CODES, ['fees']))));

    $entry = inventoryAccountsVendorBill($this);
    $this->stock->reverse($entry->fresh(), 'Oops', $this->admin);
    $this->receive($this->chalk, '10', '20');
    $this->issue($this->chalk, '2');

    expect(Voucher::query()->count())->toBe(0)
        ->and(OpenItem::query()->count())->toBe(0);
    $this->artisan('accounts:post-inventory')->expectsOutputToContain('switched off')->assertSuccessful();
});

it('adds the store ledgers to a chart laid down before them, on first use', function () {
    $this->chart->install();
    Ledger::query()->where('system_key', 'stores_consumed')->forceDelete();
    $this->chart->forget();

    $this->receive($this->chalk, '10', '20');
    $out = $this->issue($this->chalk, '1');

    expect(inventoryAccountsLines(inventoryAccountsVoucher($out)))->toBe(['stock' => '-20.00', 'stores_consumed' => '20.00']);
});

it('keeps an issue’s split by category in the event, with no inventory read on the accounts side', function () {
    $this->receive($this->chalk, '10', '20');
    $event = StockIssued::fromEntry($this->issue($this->chalk, '2'));

    expect($event->byLedger)->toBe([0 => '40.00']);
});
