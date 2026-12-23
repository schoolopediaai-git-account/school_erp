<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Inventory\OpeningImport;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemCategory;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockImport;
use App\Models\Inventory\Store;
use App\Models\School;
use App\Services\Inventory\StockImportService;
use App\Services\Inventory\StockService;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| Opening stock from Excel (M19-21): a template prefilled with the school's
| items, a preview of good / bad / blank lines, new items made, one opening
| entry per store through StockService, the bad lines downloadable, and a
| second opening for an item and store that already moved refused.
*/

uses(SetsUpInventory::class);

const OPENING_HEADINGS = ['Item', 'Size', 'Category', 'Unit', 'Store', 'Quantity', 'Rate'];

/** @param list<list<string|int|float|null>> $rows */
function openingSheet(array $rows, string $name = 'opening.xlsx'): UploadedFile
{
    $temp = tempnam(sys_get_temp_dir(), 'opn').'.xlsx';
    Sheet::write($temp, 'Starting stock', OPENING_HEADINGS, $rows);
    $file = UploadedFile::fake()->createWithContent($name, (string) file_get_contents($temp));
    @unlink($temp);

    return $file;
}

/** @param array<string, mixed> $values */
function openingRow(array $values): array
{
    return array_map(fn (string $h) => $values[$h] ?? null, OPENING_HEADINGS);
}

/** @return list<list<mixed>> */
function openingStockDownloadedRows($response): array
{
    ob_start();
    $response->sendContent();
    $bytes = (string) ob_get_clean();
    $file = tempnam(sys_get_temp_dir(), 'dl').'.xlsx';
    file_put_contents($file, $bytes);
    $rows = array_values(iterator_to_array(Sheet::rows($file)));
    @unlink($file);

    return $rows;
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    Storage::fake('local');
    $this->setUpInventory();
    $this->imports = app(StockImportService::class);
});

it('offers a template prefilled with the school’s items', function () {
    $this->item('Chalk', ['purchase_rate' => '20', 'category_id' => ItemCategory::query()->where('name', 'Stationery')->value('id')]);
    $this->item('School shirt', ['sizes' => ['28', '30']]);

    Livewire::test(OpeningImport::class)->call('sample')->assertFileDownloaded('opening-stock-template.xlsx');

    $rows = openingStockDownloadedRows($this->imports->sample());
    expect($rows[0])->toBe(['Item *', 'Size', 'Category', 'Unit', 'Store', 'Quantity *', 'Rate'])
        ->and(array_map(fn ($c) => $c === '' ? null : $c, $rows[1]))->toBe(['Chalk', null, 'Stationery', 'pcs', null, null, 20])
        ->and(array_slice($rows[2], 0, 2))->toBe(['School shirt', '28'])
        ->and(array_slice($rows[3], 0, 2))->toBe(['School shirt', '30']);
});

it('checks the sheet into a preview, then saves good lines as one entry per store', function () {
    $lab = Store::query()->create(['name' => 'Lab room', 'sort_order' => 20]);
    $chalk = $this->variant($this->item('Chalk'));
    $shirt = $this->item('School shirt', ['sizes' => ['28', '30']]);

    $import = $this->imports->start(openingSheet([
        openingRow(['Item' => 'Chalk', 'Unit' => 'pcs', 'Quantity' => 40, 'Rate' => '2.50']),
        openingRow(['Item' => 'School shirt', 'Size' => '28', 'Quantity' => 10, 'Rate' => 300]),
        openingRow(['Item' => 'School shirt', 'Size' => '30']),                                      // blank: skipped
        openingRow(['Item' => 'Beaker', 'Unit' => 'pcs', 'Category' => 'Lab', 'Store' => 'Lab room', 'Quantity' => 6, 'Rate' => 150]),
        openingRow(['Item' => 'Sports cone', 'Unit' => 'pcs', 'Category' => 'Toys', 'Quantity' => 3]),   // unknown category
        openingRow(['Item' => 'Glue', 'Unit' => 'tube', 'Quantity' => 5]),                         // unknown unit
        openingRow(['Item' => 'School shirt', 'Quantity' => 4]),                                    // size missing
        openingRow(['Item' => 'Chalk', 'Quantity' => 'lots']),                                      // not a number
        openingRow(['Item' => 'Chalk', 'Quantity' => 5]),                                           // duplicate of line 2
        openingRow(['Item' => 'Pencil', 'Unit' => 'pcs', 'Store' => 'Roof', 'Quantity' => 5]),     // unknown store
    ]), $this->admin, $this->store, '2026-10-01');

    $import->refresh();
    expect($import->status)->toBe(StockImport::PREVIEW)
        ->and($import->preview)->toMatchArray(['good' => 3, 'bad' => 6, 'skipped' => 1, 'new_items' => 1, 'entries' => 2])
        ->and(StockEntry::query()->count())->toBe(0)
        ->and(Item::query()->where('name', 'Beaker')->exists())->toBeFalse();

    $reasons = $import->rejects()->orderBy('row_number')->pluck('reason', 'row_number');
    expect($reasons[5])->toContain('Category “Toys” is not set up')
        ->and($reasons[6])->toContain('Unit “tube” is not set up')
        ->and($reasons[7])->toContain('comes in sizes')
        ->and($reasons[8])->toContain('Quantity “lots”')
        ->and($reasons[9])->toContain('line 2')
        ->and($reasons[10])->toContain('Store “Roof” is not set up');

    // The preview screen says so, and offers the lines in red.
    Livewire::test(OpeningImport::class)
        ->assertSee('Check before saving')
        ->assertSee('6 lines need fixing')
        ->call('badLines')->assertFileDownloaded('opening-not-imported-2026-10-08.xlsx');

    $bad = openingStockDownloadedRows($this->imports->badLines($import));
    expect($bad[0])->toBe([...OPENING_HEADINGS, 'Why not imported'])->and($bad)->toHaveCount(7);

    // Save: on the queue (sync here).
    Livewire::test(OpeningImport::class)->call('save');
    $import->refresh();

    expect($import->status)->toBe(StockImport::DONE)
        ->and($import->updated_count)->toBe(3)
        ->and($import->created_count)->toBe(1)
        ->and($import->rejected_count)->toBe(6)
        ->and($import->rejects_path)->not->toBeNull()
        ->and(StockEntry::query()->where('type', StockEntry::OPENING)->count())->toBe(2);

    $stock = app(StockService::class);
    $beaker = $this->variant(Item::query()->where('name', 'Beaker')->firstOrFail());
    expect($stock->inStock($chalk->id, $this->store->id))->toBe('40.000')
        ->and($stock->inStock($this->variant($shirt, '28')->id, $this->store->id))->toBe('10.000')
        ->and($stock->inStock($beaker->id, $lab->id))->toBe('6.000')
        ->and(Item::query()->where('name', 'Beaker')->first()->category?->name)->toBe('Lab')
        ->and(StockEntry::query()->find($import->stock_entry_id)->entry_date->toDateString())->toBe('2026-10-01');

    // The finished import: "3 lines added, 6 need fixing", and its rejects as a workbook.
    Livewire::test(OpeningImport::class)
        ->assertSee('3 lines added')
        ->assertSee('6 lines need fixing')
        ->call('notImported', $import->id)->assertFileDownloaded('opening-not-imported.xlsx');
});

it('refuses opening stock again for an item that already moved in that store', function () {
    $chalk = $this->variant($this->item('Chalk'));
    $duster = $this->variant($this->item('Duster'));
    $this->receive($chalk, '10', '20');

    $import = $this->imports->start(openingSheet([
        openingRow(['Item' => 'Chalk', 'Quantity' => 50]),
        openingRow(['Item' => 'Duster', 'Quantity' => 4]),
    ]), $this->admin, $this->store, '2026-10-08');
    $import->refresh();

    expect($import->preview['good'])->toBe(1)
        ->and($import->rejects()->value('reason'))->toContain('already has stock entries in Main store')
        ->and($import->rejects()->value('reason'))->toContain('Stock in');

    $this->imports->confirm($import, $this->admin);

    expect(app(StockService::class)->inStock($chalk->id, $this->store->id))->toBe('10.000')
        ->and(app(StockService::class)->inStock($duster->id, $this->store->id))->toBe('4.000');

    // The same sheet again: now Duster has moved too, so nothing goes in.
    $again = $this->imports->start(openingSheet([openingRow(['Item' => 'Duster', 'Quantity' => 4])]), $this->admin, $this->store, '2026-10-08');
    expect($again->refresh()->preview['good'])->toBe(0);
    expect(fn () => $this->imports->confirm($again, $this->admin))->toThrow(DomainRefusal::class);
    expect(app(StockService::class)->inStock($duster->id, $this->store->id))->toBe('4.000');
});

it('uploads through the screen and throws a preview away', function () {
    $this->item('Chalk');

    Livewire::test(OpeningImport::class)
        ->set('file', openingSheet([openingRow(['Item' => 'Chalk', 'Quantity' => 5])]))
        ->call('check')
        ->assertHasNoErrors()
        ->assertSee('Check before saving')
        ->call('discard')
        ->assertSee('Upload a sheet');

    expect(StockImport::query()->count())->toBe(0);
});

it('refuses a future opening date and a sheet without the columns', function () {
    Livewire::test(OpeningImport::class)
        ->set('openingDate', '2026-12-01')
        ->set('file', openingSheet([openingRow(['Item' => 'Chalk', 'Quantity' => 5])]))
        ->call('check')
        ->assertHasErrors('openingDate');

    $temp = tempnam(sys_get_temp_dir(), 'opn').'.xlsx';
    Sheet::write($temp, 'x', ['Name', 'Count'], [['Chalk', 5]]);
    $file = UploadedFile::fake()->createWithContent('wrong.xlsx', (string) file_get_contents($temp));

    Livewire::test(OpeningImport::class)->set('file', $file)->call('check')->assertHasErrors('file');
});

it('is closed to the store keeper', function () {
    $this->actingAs($this->inventoryUser('store_keeper'));

    $this->get(route('inventory.opening'))->assertForbidden();
});

it('shows no other school’s imports', function () {
    $import = $this->imports->start(openingSheet([openingRow(['Item' => 'Chalk', 'Unit' => 'pcs', 'Quantity' => 5])]), $this->admin, $this->store, '2026-10-08');
    $this->imports->confirm($import->refresh(), $this->admin);

    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    (fn () => $this->school = $other)->call(app(SchoolContext::class));
    app(LookupCatalogue::class)->forget();

    expect($this->imports->recentImports())->toHaveCount(0)
        ->and($this->imports->pending($this->admin))->toBeNull()
        ->and(StockImport::query()->find($import->id))->toBeNull();
});

it('covers the page while the stock sheet is checked and saved, but never over the preview', function () {
    $import = $this->imports->start(
        openingSheet([openingRow(['Item' => 'Chalk', 'Unit' => 'pcs', 'Quantity' => 5])], 'stock.xlsx'),
        $this->admin,
        $this->store,
        '2026-10-08',
    );

    $import->refresh();
    expect($import->status)->toBe('PREVIEW');
    Livewire::test(OpeningImport::class)->assertViewHas('background', null);

    $import->update(['status' => 'CHECKING', 'total_rows' => 1]);
    expect(Livewire::test(OpeningImport::class)->viewData('background'))->toMatchArray([
        'steps' => ['Saving the file', 'Checking the lines'], 'step' => 2, 'count' => '1 line', 'note' => 'stock.xlsx', 'percent' => null,
    ]);

    $import->update(['status' => 'RUNNING', 'processed_rows' => 0]);
    expect(Livewire::test(OpeningImport::class)->viewData('background'))->toMatchArray([
        'steps' => ['Checking the lines', 'Starting to save', 'Saving the lines'], 'step' => 3, 'count' => '0 of 1 lines', 'percent' => 20,
    ]);

    $import->update(['status' => 'DONE', 'processed_rows' => 1]);
    Livewire::test(OpeningImport::class)->assertViewHas('background', null);
});

it('gives back the lines that did not go in under the sheet\'s own columns, and takes that file back fixed (owner 2026-11-13)', function () {
    $chalk = $this->variant($this->item('Chalk'));
    $duster = $this->variant($this->item('Duster'));

    $import = $this->imports->start(openingSheet([
        openingRow(['Item' => 'Chalk', 'Quantity' => 40]),
        openingRow(['Item' => 'Duster', 'Unit' => 'tube', 'Quantity' => 5]),
    ]), $this->admin, $this->store, '2026-10-08');
    $this->imports->confirm($import->refresh(), $this->admin);
    $import->refresh();

    expect($import->status)->toBe(StockImport::DONE)->and($import->rejected_count)->toBe(1);

    $file = downloadedWorkbook($this->imports->notImported($import));
    $sheets = workbookSheets($file);

    expect(array_keys($sheets))->toBe(['Starting stock'])
        ->and($sheets['Starting stock'][0])->toBe([...OPENING_HEADINGS, 'Why not imported'])
        ->and(array_slice($sheets['Starting stock'][1], 0, 7))->toBe(['Duster', '', '', 'tube', '', 5, ''])
        ->and($sheets['Starting stock'][1][7])->toStartWith('Row 3: ')->toContain('Unit “tube” is not set up');

    // Unit fixed: the file goes back as it is, "Why not imported" and all.
    $fix = fn (array $rows) => [$rows[0], array_replace($rows[1], [3 => 'pcs'])];
    $again = $this->imports->start(fixedWorkbook($file, $fix), $this->admin, $this->store, '2026-10-08');
    $again->refresh();

    expect($again->preview['good'])->toBe(1)->and($again->preview['bad'])->toBe(0);
    $this->imports->confirm($again, $this->admin);

    $stock = app(StockService::class);
    expect($stock->inStock($duster->id, $this->store->id))->toBe('5.000')
        ->and($stock->inStock($chalk->id, $this->store->id))->toBe('40.000');

    // Once more: Duster has its starting stock now - left out, not added twice.
    $third = $this->imports->start(fixedWorkbook($file, $fix), $this->admin, $this->store, '2026-10-08');
    expect($third->refresh()->preview['good'])->toBe(0)
        ->and($stock->inStock($duster->id, $this->store->id))->toBe('5.000');
});
