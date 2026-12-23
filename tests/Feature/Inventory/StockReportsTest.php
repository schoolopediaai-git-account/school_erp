<?php

use App\Livewire\Inventory\Reports;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLoan;
use App\Models\Inventory\Store;
use App\Models\Staff;
use App\Services\Accounts\VendorService;
use App\Services\Inventory\StockReportExport;
use App\Services\Inventory\StockReportService;
use App\Services\Inventory\StockService;
use App\Support\Imports\Sheet;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| Store reports (M19-13): every report's figures from posted entries and
| movements, corrected entries left out of the registers, the dates (quick
| picks, any month, From-To), the drawer behind a figure, Excel and PDF -
| and money only for someone with inventory.reports.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();
    $this->chalk = $this->variant($this->item('Chalk', ['reorder_level' => '10', 'purchase_rate' => '20']));
    $this->beaker = $this->variant($this->item('Beaker', ['is_returnable' => true]));
    $this->teacher = Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Asha', 'middle_name' => null, 'last_name' => 'Rao',
        'status' => 'ACTIVE', 'joined_on' => '2020-06-01',
    ]);
});

/** @param array<string, mixed> $filters @return array<string, mixed> */
function inventoryReportsTable(string $report, array $filters = [], bool $withValue = true): array
{
    return app(StockReportService::class)->report($report, ['from' => '2026-10-01', 'to' => '2026-10-08', ...$filters], $withValue);
}

/** The first body row whose first cell reads $first. @return array<string, mixed>|null */
function inventoryReportsRow(array $table, string $first, string $kind = 'row'): ?array
{
    foreach ($table['rows'] as $row) {
        if ($row['kind'] === $kind && ($row['cells'][0] ?? null) === $first) {
            return $row;
        }
    }

    return null;
}

/** @return list<string> the group headings, in order */
function inventoryReportsHeadings(array $table): array
{
    return array_values(array_map(fn (array $r) => $r['cells'][0], array_filter($table['rows'], fn (array $r) => $r['kind'] === 'heading')));
}

/** The workbook a StreamedResponse would send, read back. @return list<list<mixed>> */
function inventoryReportsSheet($response): array
{
    ob_start();
    $response->sendContent();
    $bytes = (string) ob_get_clean();
    $file = tempnam(sys_get_temp_dir(), 'irp').'.xlsx';
    file_put_contents($file, $bytes);
    $rows = iterator_to_array(Sheet::rows($file));
    @unlink($file);

    return array_values($rows);
}

/** A returnable thing lent to the teacher. */
function inventoryReportsLend($test, string $qty, ?string $dueBack = '2026-10-15'): StockEntry
{
    return app(StockService::class)->issue([
        'entry_date' => now()->toDateString(), 'store_id' => $test->store->id, 'staff_id' => $test->teacher->id,
        'lines' => [['item_variant_id' => $test->beaker->id, 'qty' => $qty, 'due_back_date' => $dueBack]],
    ], $test->admin);
}

it('keeps out anyone who may not see the store', function () {
    $this->actingAs($this->inventoryUser('teacher'));

    $this->get(route('inventory.reports'))->assertForbidden();
    Livewire::test(Reports::class)->assertForbidden();
});

it('opens on Stock now, and every report draws without an error', function () {
    $this->receive($this->chalk, '10', '20');

    $this->get(route('inventory.reports'))->assertOk()->assertSee('Store reports')->assertSee('Stock now');

    $c = Livewire::test(Reports::class)->assertSet('report', 'stock')->assertSet('from', '2026-10-01')->assertSet('to', '2026-10-08');
    foreach (array_keys(StockReportService::REPORTS) as $key) {
        $c->call('show', $key)->assertSet('report', $key)->assertHasNoErrors();
        expect($c->viewData('table')['key'])->toBe($key);
    }

    // An unknown report is ignored, and one in the URL falls back to Stock now.
    $c->call('show', 'drop-table')->assertSet('report', 'loans');
    Livewire::withQueryParams(['report' => 'nope'])->test(Reports::class)->assertSet('report', 'stock');
});

it('shows stock now as on a day, by category, with its value', function () {
    $this->receive($this->chalk, '10', '20');   // ₹200
    $this->issue($this->chalk, '3');            // out at ₹20 each

    $table = inventoryReportsTable('stock');
    $row = inventoryReportsRow($table, 'Chalk');

    expect(inventoryReportsHeadings($table))->toBe(['No category'])
        ->and($row['cells'])->toBe(['Chalk', 'Main store', '7.000', 'pcs', '140.00'])
        ->and($row['drill'])->toMatchArray(['src' => 'moves', 'variant' => $this->chalk->id, 'store' => $this->store->id])
        ->and(end($table['rows'])['cells'][4])->toBe('140.00')
        ->and($table['period'])->toBe('As on 08/10/2026');

    // Before anything came in, nothing was there.
    expect(inventoryReportsTable('stock', ['to' => '2026-09-30'])['rows'])->toBe([]);
});

it('leaves money out for a store keeper: screen, drawer, Excel and PDF', function () {
    $this->receive($this->chalk, '10', '123.45');
    $this->actingAs($this->inventoryUser('store_keeper'));

    $c = Livewire::test(Reports::class)
        ->assertSee('Chalk')
        ->assertDontSee('₹1,234.50')
        ->assertDontSee('Stock value')
        ->assertViewHas('canSeeValue', false);

    $table = $c->viewData('table');
    expect(array_column($table['columns'], 'label'))->not->toContain('Value')
        ->and(array_column($table['summary'], 'type'))->not->toContain('money');

    $c->call('openDrill', inventoryReportsRow($table, 'Chalk')['drill'])->assertDontSee('₹1,234.50');
    expect($c->viewData('behind')['rows'][0]['amount'])->toBeNull();

    $c->call('downloadExcel')->assertFileDownloaded('stock-now-as-on-2026-10-08.xlsx');
    $c->call('downloadPdf')->assertRedirectContains('/print/');

    $sheet = inventoryReportsSheet(app(StockReportExport::class)->excel(inventoryReportsTable('stock', [], false), 'x.xlsx'));
    expect($sheet[0])->toBe(['Item', 'Store', 'In stock', 'Unit']);

    // The same report with the reports permission carries the money.
    $sheet = inventoryReportsSheet(app(StockReportExport::class)->excel(inventoryReportsTable('stock'), 'x.xlsx'));
    expect($sheet[0])->toContain('Value')
        ->and((float) $sheet[2][4])->toBe(1234.5);
});

it('lists what was bought, by shop, less what went back, and leaves a corrected bill out', function () {
    $stock = app(StockService::class);
    $vendor = app(VendorService::class)->createVendor(['name' => 'Sharma Traders']);

    $stock->receive([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id, 'vendor_ledger_id' => $vendor->id, 'bill_no' => 'B-1',
        'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '10', 'rate' => '20']],
    ], $this->admin);
    $twice = $this->receive($this->chalk, '5', '20');
    $stock->reverse($twice, 'Entered twice', $this->admin);
    $stock->receiveReturn([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id, 'return_from' => StockEntry::FROM_VENDOR,
        'vendor_ledger_id' => $vendor->id, 'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '2']],
    ], $this->admin);

    $table = inventoryReportsTable('bought');

    expect(inventoryReportsHeadings($table))->toBe(['Sharma Traders'])
        ->and(inventoryReportsRow($table, 'Chalk')['cells'])->toBe(['Chalk', 'pcs', '1', '10.000', '2.000', '160.00'])
        ->and(inventoryReportsRow($table, 'Total for Sharma Traders', 'subtotal')['cells'][5])->toBe('160.00')
        ->and(collect($table['summary'])->firstWhere('label', 'Spent')['value'])->toBe('160.00')
        ->and(collect($table['summary'])->firstWhere('label', 'Bills')['value'])->toBe('1');

    $sheet = inventoryReportsSheet(app(StockReportExport::class)->excel($table, 'x.xlsx'));
    expect($sheet[0])->toBe(['Item', 'Unit', 'Bills', 'Bought', 'Sent back', 'Spent'])
        ->and($sheet[1][0])->toBe('Sharma Traders')
        ->and((float) $sheet[2][5])->toBe(160.0);
});

it('shows what was given out, and what each department used less what came back', function () {
    $this->receive($this->chalk, '10', '20');
    $this->receive($this->beaker, '10', '40');
    $this->issue($this->chalk, '3');                         // to Administration
    inventoryReportsLend($this, '3');                       // beakers to Asha Rao
    app(StockService::class)->receiveReturn([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id, 'return_from' => StockEntry::FROM_STAFF,
        'lines' => [['stock_loan_id' => StockLoan::query()->sole()->id, 'qty' => '1']],
    ], $this->admin);

    $given = inventoryReportsTable('given');
    expect(inventoryReportsHeadings($given))->toBe(['Administration', 'Asha Rao'])
        ->and(inventoryReportsRow($given, 'Chalk')['cells'])->toBe(['Chalk', 'pcs', '1', '3.000', '60.00'])
        ->and(inventoryReportsRow($given, 'Beaker')['cells'])->toBe(['Beaker', 'pcs', '1', '3.000', '120.00']);

    $used = inventoryReportsTable('used');
    expect(inventoryReportsHeadings($used))->toBe(['Administration', 'No department (given to staff)', 'All departments, by category'])
        ->and(inventoryReportsRow($used, 'Beaker')['cells'])->toBe(['Beaker', 'No category', 'pcs', '3.000', '1.000', '2.000', '80.00'])
        ->and(end($used['rows'])['cells'][6])->toBe('140.00');

    // Without money, the by-category part (money only) goes away.
    expect(inventoryReportsHeadings(inventoryReportsTable('used', [], false)))->toBe(['Administration', 'No department (given to staff)']);
});

it('splits sales to students into paid now and added to fees', function () {
    $shirt = $this->item('School shirt', ['sizes' => ['28'], 'sale_rate' => '350']);
    $s28 = $this->variant($shirt, '28');
    $this->receive($s28, '10', '200');
    $riya = $this->inventoryStudent('V', 'Riya');

    $sell = fn (string $payment, string $qty) => app(StockService::class)->sell([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id, 'student_id' => $riya->id,
        'payment' => $payment, 'payment_mode_code' => $payment === StockEntry::PAY_NOW ? 'CASH' : null,
        'lines' => [['item_variant_id' => $s28->id, 'qty' => $qty]],
    ], $this->admin);
    $sell(StockEntry::PAY_NOW, '2');
    $sell(StockEntry::PAY_FEE_DUES, '1');

    $table = inventoryReportsTable('sold');
    $summary = collect($table['summary'])->pluck('value', 'label');

    expect(inventoryReportsHeadings($table))->toBe(['Paid now', 'Added to fees'])
        ->and($table['rows'][1]['cells'])->toBe(['School shirt · 28', 'pcs', '1', '2.000', '700.00', '400.00'])
        ->and($summary['Paid now'])->toBe('700.00')
        ->and($summary['Added to fees'])->toBe('350.00')
        ->and($summary['Sales'])->toBe('2');
});

it('shows damaged or lost by reason, and what was lost while out with staff', function () {
    $this->receive($this->chalk, '10', '20');
    $this->receive($this->beaker, '10', '40');
    app(StockService::class)->writeOff([
        'entry_date' => now()->toDateString(), 'store_id' => $this->store->id,
        'lines' => [['item_variant_id' => $this->chalk->id, 'qty' => '2', 'reason_code' => 'BROKEN']],
    ], $this->admin);
    inventoryReportsLend($this, '2');
    app(StockService::class)->closeLoan(StockLoan::query()->sole(), 'Broke in the lab', $this->admin);

    $table = inventoryReportsTable('damaged');

    expect(inventoryReportsHeadings($table))->toBe(['Broken', 'Lost while out with staff'])
        ->and(inventoryReportsRow($table, 'Chalk')['cells'])->toBe(['Chalk', 'pcs', '1', '2.000', '40.00'])
        ->and(inventoryReportsRow($table, 'Beaker')['cells'])->toBe(['Beaker', 'pcs', '1', '2.000', '80.00'])
        ->and(end($table['rows'])['cells'][4])->toBe('120.00');

    $behind = app(StockReportService::class)->behind(inventoryReportsRow($table, 'Beaker')['drill'], ['from' => '2026-10-01', 'to' => '2026-10-08'], true);
    expect($behind['rows'])->toHaveCount(1)
        ->and($behind['rows'][0]['who'])->toBe('Asha Rao');
});

it('finds what has not moved in 90 days, but not yet 180', function () {
    $this->receive($this->chalk, '10', '20');
    $this->travelTo(Carbon::parse('2027-01-20 10:00:00'));

    $ninety = inventoryReportsTable('idle', ['from' => '2027-01-01', 'to' => '2027-01-20', 'days' => 90]);
    expect(inventoryReportsRow($ninety, 'Chalk')['cells'])->toBe(['Chalk', '—', 'Main store', '10.000', 'pcs', '08/10/2026', '104', '200.00']);

    expect(inventoryReportsTable('idle', ['from' => '2027-01-01', 'to' => '2027-01-20', 'days' => 180])['rows'])->toBe([])
        // As on a day before 90 days had passed, it had moved recently enough.
        ->and(inventoryReportsTable('idle', ['from' => '2026-12-01', 'to' => '2026-12-31', 'days' => 90])['rows'])->toBe([]);
});

it('lists what is still out with staff, and marks the late ones', function () {
    $this->receive($this->beaker, '10', '40');
    inventoryReportsLend($this, '3');
    $this->travelTo(Carbon::parse('2026-10-20 10:00:00'));

    $table = inventoryReportsTable('loans');
    $row = inventoryReportsRow($table, 'Beaker');

    expect(inventoryReportsHeadings($table))->toBe(['Asha Rao'])
        ->and($row['cells'])->toBe(['Beaker', 'pcs', '08/10/2026', '15/10/2026', '3.000', '5', '120.00'])
        ->and($row['tone'])->toBe('danger')
        ->and(collect($table['summary'])->firstWhere('label', 'Late')['value'])->toBe('1');

    $behind = app(StockReportService::class)->behind($row['drill'], ['from' => '2026-10-01', 'to' => '2026-10-20'], false);
    expect($behind['rows'])->toHaveCount(1)
        ->and($behind['rows'][0]['qty'])->toBe('-3.000')
        ->and($behind['rows'][0]['amount'])->toBeNull();

    Livewire::test(Reports::class)->call('show', 'loans')->assertSee('Late')->assertSee('This report shows today');
});

it('tells one item\'s story with the balance after every movement', function () {
    $this->travelTo(Carbon::parse('2026-09-20 10:00:00'));
    $this->receive($this->chalk, '10', '20');
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $out = $this->issue($this->chalk, '3');
    $this->receive($this->chalk, '5', '20');

    $table = inventoryReportsTable('item', ['item' => $this->chalk->item_id]);
    $rows = $table['rows'];

    expect($rows[0]['kind'])->toBe('opening')
        ->and($rows[0]['cells'][7])->toBe('10.000')
        ->and($rows[1]['cells'][1])->toBe($out->number)
        ->and($rows[1]['cells'][3])->toBe('Administration')
        ->and($rows[1]['cells'][6])->toBe('3.000')
        ->and($rows[1]['cells'][7])->toBe('7.000')
        ->and($rows[1]['link'])->toContain('open='.$out->id)
        ->and($rows[2]['cells'][7])->toBe('12.000')
        ->and(end($rows)['cells'])->toBe(['Total', null, null, null, null, '5.000', '3.000', '12.000', null]);

    // No item chosen yet: an empty table that says what to do.
    expect(inventoryReportsTable('item')['rows'])->toBe([])
        ->and(inventoryReportsTable('item')['empty'])->toContain('Pick an item');

    Livewire::test(Reports::class)->call('show', 'item')->set('item', (string) $this->chalk->item_id)
        ->assertSee($out->number)->assertViewHas('items', fn (array $items) => in_array('Chalk', $items, true));
});

it('lists what is running low, with what it costs to fill up', function () {
    $this->receive($this->chalk, '12', '20');
    $this->issue($this->chalk, '4');                                     // 8 left, below 10
    $full = $this->variant($this->item('Duster', ['reorder_level' => '2']));
    $this->receive($full, '5', '30');

    $table = inventoryReportsTable('low');

    expect(collect($table['rows'])->where('kind', 'row')->pluck('cells.0')->all())->toBe(['Chalk'])
        ->and(inventoryReportsRow($table, 'Chalk')['cells'])->toBe(['Chalk', '—', '8.000', '10.000', '2.000', 'pcs', '40.00'])
        ->and(inventoryReportsRow($table, 'Chalk')['tone'])->toBe('warn');
});

it('opens the entries behind a figure, links to All entries, and ignores a tampered drill', function () {
    $entry = $this->receive($this->chalk, '10', '20');

    $c = Livewire::test(Reports::class)->call('show', 'bought');
    $total = collect($c->viewData('table')['rows'])->firstWhere('kind', 'total');

    $c->call('openDrill', $total['drill'])
        ->assertSee($entry->number)
        ->assertSee('See on All entries');
    $behind = $c->viewData('behind');
    expect($behind['rows'][0]['number'])->toBe($entry->number)
        ->and($behind['rows'][0]['qty'])->toBe('10.000')
        ->and($behind['link'])->toContain('period=custom')
        ->and($behind['link'])->toContain('from=2026-10-01');

    $c->call('closeDrill')->assertSet('drill', null);

    $c->call('openDrill', ['src' => 'lines', 'types' => ['1 OR 1=1'], 'vendor' => 'x', 'title' => str_repeat('a', 400)]);
    expect($c->viewData('behind')['rows'])->toBe([])
        ->and(mb_strlen($c->viewData('behind')['title']))->toBe(150);
});

it('picks the dates: quick picks, any month, and From-To the right way round', function () {
    $c = Livewire::test(Reports::class)->call('show', 'bought');

    $c->call('quick', 'today')->assertSet('from', '2026-10-08')->assertSet('to', '2026-10-08');
    $c->call('quick', 'last-month')->assertSet('from', '2026-09-01')->assertSet('to', '2026-09-30');
    $c->call('quick', 'year')->assertSet('from', '2026-04-01')->assertSet('to', '2026-10-08');
    $c->set('month', '2026-08')->assertSet('from', '2026-08-01')->assertSet('to', '2026-08-31');
    $c->set('to', '2026-10-01')->assertSet('month', '')->assertSet('from', '2026-08-01');
    // Typed the wrong way round: still the days between them.
    $c->set('from', '2026-10-08')->assertSet('from', '2026-10-01')->assertSet('to', '2026-10-08');

    expect($c->viewData('table')['period'])->toBe('01/10/2026 to 08/10/2026');
});

it('downloads every report as Excel and as PDF', function () {
    $this->receive($this->chalk, '10', '20');
    $c = Livewire::test(Reports::class);

    foreach (array_keys(StockReportService::REPORTS) as $key) {
        $c->call('show', $key)->call('downloadExcel')->assertFileDownloaded();
        $c->call('downloadPdf')->assertRedirectContains('/print/');
    }

    expect(StockReportExport::baseName('bought', '2026-10-01', '2026-10-08'))->toBe('bought-2026-10-01-to-2026-10-08')
        ->and(StockReportExport::baseName('item', '2026-10-01', '2026-10-08'))->toBe('one-items-story-2026-10-01-to-2026-10-08')
        ->and(StockReportExport::baseName('loans', '2026-10-01', '2026-10-08'))->toBe('still-out-with-staff-2026-10-08');
});

it('filters by store and category', function () {
    $lab = Store::query()->create(['name' => 'Lab room', 'sort_order' => 20]);
    $this->receive($this->chalk, '10', '20');
    $this->receive($this->beaker, '4', '40', [], $lab);

    expect(collect(inventoryReportsTable('stock', ['store' => $lab->id])['rows'])->where('kind', 'row')->pluck('cells.0')->all())->toBe(['Beaker'])
        ->and(inventoryReportsTable('bought', ['store' => $lab->id, 'category' => 999999])['rows'])->toBe([]);

    Livewire::test(Reports::class)->set('store', (string) $lab->id)->assertViewHas('hasFilters', true)
        ->call('clearFilters')->assertSet('store', '')->assertSet('category', '');
});
