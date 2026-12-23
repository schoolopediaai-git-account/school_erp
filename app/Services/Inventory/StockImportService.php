<?php

namespace App\Services\Inventory;

use App\Exceptions\DomainRefusal;
use App\Jobs\ImportOpeningStock;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemCategory;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockImport;
use App\Models\Inventory\StockMovement;
use App\Models\Inventory\Store;
use App\Models\Inventory\Unit;
use App\Models\User;
use App\Services\Imports\SheetImporter;
use App\Support\Imports\NotImported;
use App\Support\Imports\Sheet;
use App\Support\Imports\SheetExport;
use App\Support\Queue\WebQueueRunner;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Opening stock from Excel (inventory-module.md §4 "Pehli baar ka stock";
 * M19-21) - what each store already holds on the day inventory starts.
 *
 *   template -> upload -> CHECKING -> PREVIEW -> (Save) -> QUEUED -> RUNNING -> DONE
 *
 * The same flow and screens as Library -> Import books (LibraryBookImportService):
 * the upload, the "Not imported" workbook and the queue are SheetImporter's;
 * every line is checked into a preview before anything is saved.
 *
 * - **The template is the school's own item list**, one line per item size,
 *   so the store keeper only types quantities. A line with no quantity (or
 *   0) is skipped, not an error - most of a prefilled sheet stays blank.
 * - **An item not set up yet is made** - with its unit and category, found by
 *   name. A unit or category that is not set up keeps the line out with the
 *   reason; nothing is ever guessed. A size missing from an item already set
 *   up keeps the line out too: sizes are added on Setup, not by a typo.
 * - **Store blank means the store chosen on upload.** A store's name puts
 *   the line there. The good lines are posted through
 *   StockService::openingStock(): **one `opening` entry per store** (split
 *   every 200 lines, the most one entry takes). The import keeps the first;
 *   every entry carries the sheet's name in its notes.
 * - **Opening stock is set once.** A line for an item size that already has
 *   any entry in that store is refused, saying to use Stock in or a stock
 *   count instead - a second opening would quietly double the stock.
 *
 * Saving: each entry is posted in one transaction together with the items
 * it makes, its lines set aside and the import's counts, so a run the host
 * stops part way leaves every entry wholly in or wholly out. `next_row`
 * here counts **entries** (1 = the first entry of the plan), not sheet rows.
 * Counts: created_count = items made, updated_count = lines saved.
 */
class StockImportService extends SheetImporter implements SheetExport
{
    /** The sheet's columns, in order, by English heading => what it is. */
    private const COLUMNS = [
        'Item' => 'item',
        'Size' => 'size',
        'Category' => 'category',
        'Unit' => 'unit',
        'Store' => 'store',
        'Quantity' => 'qty',
        'Rate' => 'rate',
    ];

    /** Lines in one opening entry - StockService's limit. */
    public const LINES_PER_ENTRY = 200;

    public function __construct(
        private readonly StockService $stock,
        private readonly InventoryMasterService $masters,
    ) {}

    // ============================================================ the sheet

    /** @return list<string> */
    public function labels(): array
    {
        return array_keys(self::COLUMNS);
    }

    /** @return list<string> */
    public function headings(): array
    {
        return array_map(fn (string $label) => __($label), $this->labels());
    }

    /** @return list<int> Item and Quantity */
    public function requiredPositions(): array
    {
        return [0, 5];
    }

    /**
     * The template: the headings, and a line for every item size already set
     * up - name, size, category, unit and purchase rate filled in, Store and
     * Quantity left for the store keeper.
     */
    public function sample(): StreamedResponse
    {
        $rows = (function () {
            $variants = ItemVariant::query()
                ->with(['item.unit', 'item.category'])
                ->whereHas('item', fn ($q) => $q->where('is_active', true))
                ->where('is_active', true)
                ->get()
                ->sortBy(fn (ItemVariant $v) => [mb_strtolower($v->item->name), $v->sort_order, $v->id]);

            foreach ($variants as $v) {
                yield [
                    $v->item->name,
                    $v->size !== '' ? $v->size : null,
                    $v->item->category?->name,
                    $v->item->unit->code,
                    null,
                    null,
                    $v->item->purchase_rate !== null ? (float) $v->item->purchase_rate : null,
                ];
            }
        })();

        return Sheet::download($this->templateName(), $this->sheetName(), $this->headings(), $rows, $this->requiredPositions());
    }

    // ============================================================ the steps

    /**
     * Take an uploaded sheet and queue its check. Any preview this person
     * left unsaved is thrown away first.
     */
    public function start(UploadedFile $file, User $user, Store $store, string $openingDate): StockImport
    {
        if (! $store->is_active) {
            throw DomainRefusal::forField('storeId', __('Choose the store from the list.'));
        }

        StockImport::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [StockImport::CHECKING, StockImport::PREVIEW])
            ->get()
            ->each(fn (StockImport $old) => $this->discard($old));

        $import = $this->begin($file, $user, [
            'store_id' => $store->id,
            'opening_date' => $openingDate,
            'status' => StockImport::CHECKING,
        ]);
        assert($import instanceof StockImport);

        return $import;
    }

    /**
     * Read the whole sheet and write the preview. Nothing is saved but the
     * bad lines (to show and download) and the plan of entries.
     */
    public function check(StockImport $import): void
    {
        $store = Store::query()->find($import->store_id);

        if ($store === null) {
            $this->failed($import, __('The store this sheet was for has been removed.'));

            return;
        }

        [$headings, $rows] = $this->readSheet($import);
        $index = $this->index();
        $result = $this->analyse($rows, $index, $store->id);

        $good = array_filter($result, fn ($r) => $r['status'] === 'good');
        $bad = array_filter($result, fn ($r) => $r['status'] === 'bad');

        // The plan: one entry per store, in the order of the store list, then the sheet.
        $byStore = [];
        foreach ($good as $number => $r) {
            $byStore[$r['store_id']][] = $number;
        }
        $storeNames = Store::query()->whereIn('id', array_keys($byStore) ?: [0])->ordered()->pluck('name', 'id');
        $plan = [];
        $stores = [];
        foreach ($storeNames as $id => $name) {
            foreach (array_chunk($byStore[$id], self::LINES_PER_ENTRY) as $chunk) {
                $plan[] = ['store_id' => (int) $id, 'rows' => $chunk];
            }
            $stores[] = ['name' => $name, 'lines' => count($byStore[$id])];
        }

        $newItems = collect($good)->filter(fn ($r) => $r['variant_id'] === null)->map(fn ($r) => Sheet::normal($r['new']['name']))->unique()->count();
        $width = max(count($headings), 1);

        DB::transaction(function () use ($import, $bad, $rows, $width, $good, $result, $newItems, $plan, $stores, $headings) {
            $import->rejects()->delete();

            foreach (array_chunk($bad, 500, true) as $chunk) {
                $now = now();
                $import->rejects()->insert(array_map(fn (int $number, array $r) => [
                    'stock_import_id' => $import->id,
                    'row_number' => $number,
                    'reason' => Str::limit($r['reason'], 495),
                    'cells' => json_encode($this->cells($rows[$number], $width)),
                    'created_at' => $now,
                    'updated_at' => $now,
                ], array_keys($chunk), $chunk));
            }

            $import->update([
                'status' => StockImport::PREVIEW,
                'total_rows' => count($good) + count($bad),
                'error' => null,
                'preview' => [
                    'good' => count($good),
                    'bad' => count($bad),
                    'skipped' => count(array_filter($result, fn ($r) => $r['status'] === 'skip')),
                    'new_items' => $newItems,
                    'stores' => $stores,
                    'entries' => count($plan),
                    'item_position' => ($p = array_search('Item', $this->columnsOf($headings), true)) === false ? null : $p,
                    'plan' => $plan,
                ],
            ]);
        });
    }

    /** Save the good lines: the import goes on the queue. */
    public function confirm(StockImport $import, User $user): void
    {
        if (! $user->can('inventory.entry')) {
            throw new DomainRefusal(__('Saving starting stock needs the “Stock in / Stock out” permission as well.'));
        }

        DB::transaction(function () use ($import) {
            $locked = StockImport::query()->whereKey($import->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== StockImport::PREVIEW) {
                throw new DomainRefusal(__('This sheet is no longer waiting to be saved.'));
            }

            if ((int) ($locked->preview['good'] ?? 0) === 0) {
                throw new DomainRefusal(__('No line of this sheet can go in yet. Correct the lines in red and upload it again.'));
            }

            if (StockImport::query()->whereIn('status', [StockImport::QUEUED, StockImport::RUNNING])->exists()) {
                throw new DomainRefusal(__('Another starting stock sheet is still saving. Wait for it to finish, then save this one.'));
            }

            // The preview's red lines stay: they are part of what is not imported.
            $bad = (int) ($locked->preview['bad'] ?? 0);
            $locked->update([
                'status' => StockImport::QUEUED,
                'next_row' => 1,
                'processed_rows' => $bad,
                'rejected_count' => $bad,
                'created_count' => 0,
                'updated_count' => 0,
            ]);
        });

        $import->refresh();
        $this->dispatchRun($import->id);
    }

    /** Throw a preview away: the row, its lines and the uploaded file. */
    public function discard(StockImport $import): void
    {
        if (! $import->isPreviewing()) {
            throw new DomainRefusal(__('Only a sheet that has not been saved can be thrown away.'));
        }

        Storage::disk($import->disk)->delete($import->path);
        $import->rejects()->delete();
        $import->delete();
    }

    /**
     * The preview's red lines as the "not imported" workbook (NotImported):
     * the sheet's own columns and a "Why not imported" column - to correct
     * and upload again.
     */
    public function badLines(StockImport $import): StreamedResponse
    {
        [$headings] = $this->readSheet($import, headingsOnly: true);

        return NotImported::stream($this->baseName($import), $this->sheetName(), $headings, $this->rejectedRows($import, count($headings)));
    }

    /** The "Not imported" workbook of a finished import. */
    public function notImported(StockImport $import): StreamedResponse
    {
        if (! $import->hasRejectsFile()) {
            throw new DomainRefusal(__('Every line of this sheet went in.'));
        }

        return Storage::disk($import->disk)->download((string) $import->rejects_path, $this->baseName($import).'-not-imported.xlsx');
    }

    /** The sheet this person is checking or previewing, if any. */
    public function pending(User $user): ?StockImport
    {
        return StockImport::query()
            ->with('store')
            ->where('user_id', $user->id)
            ->whereIn('status', [StockImport::CHECKING, StockImport::PREVIEW])
            ->latest('id')
            ->first();
    }

    /** @return Collection<int, StockImport> the latest saved (or saving) sheets */
    public function recentImports(int $limit = 10): Collection
    {
        return StockImport::query()
            ->with(['user', 'store', 'entry'])
            ->whereNotIn('status', [StockImport::CHECKING, StockImport::PREVIEW])
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Post the next entries of the plan, as many as fit in one run. True when
     * entries remain for another run.
     */
    public function runChunk(Model $import): bool
    {
        assert($import instanceof StockImport);

        if (! $import->isWaiting()) {
            return false;
        }

        if ($import->status === StockImport::QUEUED) {
            $import->update(['status' => StockImport::RUNNING, 'started_at' => now(), 'error' => null]);
        }

        $user = User::query()->find($import->user_id);

        if ($user === null) {
            $this->failed($import, __('The person who uploaded this sheet no longer has a login.'));

            return false;
        }

        $plan = array_values((array) ($import->preview['plan'] ?? []));
        [$headings, $rows] = $this->readSheet($import);
        $deadline = microtime(true) + self::CHUNK_SECONDS;

        while ($import->next_row - 1 < count($plan)) {
            if (microtime(true) >= $deadline) {
                return true;
            }

            $this->postEntry($import, $plan, $import->next_row - 1, $rows, count($headings), $user);
            $import->refresh();
        }

        $this->finishSave($import, $headings);

        return false;
    }

    // ===================================================== SheetImporter

    protected function export(): SheetExport
    {
        return $this;
    }

    protected function importModel(): string
    {
        return StockImport::class;
    }

    protected function dispatchRun(int $importId): void
    {
        ImportOpeningStock::dispatch($importId)->onQueue(self::QUEUE)->onConnection(WebQueueRunner::connection());
    }

    protected function folder(): string
    {
        return 'imports/opening-stock';
    }

    protected function sheetName(): string
    {
        return __('Starting stock');
    }

    protected function templateName(): string
    {
        return 'opening-stock-template.xlsx';
    }

    protected function noHeadingsMessage(string $headings): string
    {
        return __('The first row must name the columns — :headings. Start from the downloaded sheet.', ['headings' => $headings]);
    }

    protected function noRowsMessage(): string
    {
        return __('That sheet has headings but no items under them.');
    }

    protected function columnFor(string $label): ?string
    {
        return self::COLUMNS[$label] ?? null;
    }

    /** Not used: a store's lines are posted together, as one entry (runChunk()). */
    protected function saveRow(Model $import, array $headings, array $columns, array $cells): string
    {
        throw new LogicException('Opening stock is saved an entry at a time, not a row at a time.');
    }

    // ============================================================ saving

    /**
     * One entry of the plan: its lines checked again against the stock as it
     * is now, the items it needs made, the entry posted, the lines that
     * cannot go in set aside, and the import's counts moved - all in one
     * transaction. A line StockService still refuses is set aside and the
     * entry tried again without it.
     *
     * @param  list<array{store_id: int, rows: list<int>}>  $plan
     * @param  array<int, list<mixed>>  $rows
     */
    private function postEntry(StockImport $import, array $plan, int $at, array $rows, int $width, User $user): void
    {
        $step = $plan[$at];
        $numbers = array_values(array_filter($step['rows'], fn ($n) => isset($rows[$n])));
        $sizesByNewItem = $this->newItemSizes($plan, $rows);
        $refused = [];

        for ($attempt = 0; $attempt <= count($numbers); $attempt++) {
            $chunkRows = array_intersect_key($rows, array_flip(array_diff($numbers, array_keys($refused))));
            $result = $this->analyse($chunkRows, $this->index(), (int) $import->store_id, forStore: $step['store_id']);
            $result = $refused + $result;
            ksort($result);

            $lineRows = [];
            $current = null;

            try {
                DB::transaction(function () use ($import, $result, $rows, $width, $user, $step, $sizesByNewItem, &$lineRows, &$current) {
                    $good = array_filter($result, fn ($r) => $r['status'] === 'good');
                    $bad = array_filter($result, fn ($r) => $r['status'] === 'bad');
                    $made = 0;
                    $lines = [];

                    foreach ($good as $number => $r) {
                        $variantId = $r['variant_id'];

                        if ($variantId === null) {
                            $current = $number;
                            [$variantId, $isNew] = $this->makeItem($r['new'], $sizesByNewItem, $import->user_id);
                            $made += $isNew ? 1 : 0;
                            $current = null;
                        }

                        $lines[] = ['item_variant_id' => $variantId, 'unit_id' => $r['unit_id'], 'qty' => $r['qty'], 'rate' => $r['rate']];
                        $lineRows[] = $number;
                    }

                    $entryId = null;
                    if ($lines !== []) {
                        $entryId = $this->stock->openingStock([
                            'entry_date' => $import->opening_date?->toDateString() ?? now()->toDateString(),
                            'store_id' => $step['store_id'],
                            'notes' => Str::limit(__('Starting stock sheet: :name', ['name' => $import->original_name]), 480, ''),
                            'lines' => $lines,
                        ], $user)->id;
                    }

                    foreach ($bad as $number => $r) {
                        $import->rejects()->create([
                            'row_number' => $number,
                            'reason' => Str::limit($r['reason'], 495),
                            'cells' => $this->cells($rows[$number], $width),
                        ]);
                    }

                    // scope-exempt: the import's own row, by id - the queue has no school in context.
                    StockImport::query()->withoutGlobalScopes()->whereKey($import->id)->update([
                        'next_row' => DB::raw('next_row + 1'),
                        'processed_rows' => DB::raw('processed_rows + '.count($result)),
                        'updated_count' => DB::raw('updated_count + '.count($lines)),
                        'created_count' => DB::raw('created_count + '.$made),
                        'rejected_count' => DB::raw('rejected_count + '.count($bad)),
                        'stock_entry_id' => $import->stock_entry_id ?? $entryId,
                        'updated_at' => now(),
                    ]);
                });

                return;
            } catch (DomainRefusal|ValidationException $e) {
                // Everything above rolled back. Find the line it was about, set
                // it aside, and try the entry again without it.
                [$field, $message] = $e instanceof DomainRefusal
                    ? [(string) $e->field, $e->getMessage()]
                    : [(string) array_key_first($e->errors()), (string) (collect($e->errors())->flatten()->first() ?? $e->getMessage())];

                $number = $current;
                if ($number === null && preg_match('/^lines\.(\d+)\./', $field, $m)) {
                    $number = $lineRows[(int) $m[1]] ?? null;
                }

                if ($number === null) {
                    // Not about one line: the whole entry stays out, every line saying why.
                    foreach ($numbers as $n) {
                        $refused[$n] ??= ['status' => 'bad', 'reason' => $message];
                    }
                } else {
                    $refused[$number] = ['status' => 'bad', 'reason' => $message];
                }
            }
        }
    }

    /**
     * Make an item the sheet names that is not set up yet - with every size
     * the sheet gives it, so its lines in other stores find their size too.
     * Found instead when an earlier entry already made it.
     *
     * @param  array{name: string, unit_id: int, category_id: int|null, size: string}  $new
     * @param  array<string, list<string>>  $sizesByNewItem
     * @return array{0: int, 1: bool} the variant id, and whether the item was made now
     */
    private function makeItem(array $new, array $sizesByNewItem, ?int $userId): array
    {
        $key = Sheet::normal($new['name']);
        $item = Item::query()->get(['id', 'name'])->first(fn (Item $i) => Sheet::normal($i->name) === $key);
        $isNew = false;

        if ($item === null) {
            $item = $this->masters->saveItem(null, [
                'name' => $new['name'],
                'unit_id' => $new['unit_id'],
                'category_id' => $new['category_id'],
                'sizes' => $sizesByNewItem[$key] ?? [],
            ]);
            $item->forceFill(['created_by' => $item->created_by ?? $userId, 'updated_by' => $item->updated_by ?? $userId])->saveQuietly();
            $isNew = true;
        }

        $variant = ItemVariant::query()->where('item_id', $item->id)->get()
            ->first(fn (ItemVariant $v) => $new['size'] === '' ? $v->is_default : mb_strtolower($v->size) === mb_strtolower($new['size']));

        if ($variant === null) {
            throw new DomainRefusal(__('“:item” has no size “:size”. Add it on Setup first.', ['item' => $item->name, 'size' => $new['size']]));
        }

        return [$variant->id, $isNew];
    }

    /**
     * Every size the sheet gives each new item, across all its stores.
     *
     * @param  list<array{store_id: int, rows: list<int>}>  $plan
     * @param  array<int, list<mixed>>  $rows
     * @return array<string, list<string>>
     */
    private function newItemSizes(array $plan, array $rows): array
    {
        $sizes = [];

        foreach ($plan as $step) {
            foreach ($step['rows'] as $n) {
                $cells = $rows[$n] ?? null;

                if ($cells === null) {
                    continue;
                }

                $name = Sheet::text($cells['item'] ?? null);
                $size = Sheet::text($cells['size'] ?? null);

                if ($name !== null && $size !== null) {
                    $sizes[Sheet::normal($name)][mb_strtolower($size)] = $size;
                }
            }
        }

        return array_map(fn ($s) => array_values($s), $sizes);
    }

    /**
     * The "Not imported" workbook and the import marked done - as
     * SheetImporter does for a row-by-row import.
     *
     * @param  list<string>  $headings
     */
    private function finishSave(StockImport $import, array $headings): void
    {
        $rejectsPath = null;

        if ($import->rejects()->exists()) {
            $rejectsPath = $this->folder().'/not-imported-'.Str::ulid()->toString().'.xlsx';
            $temp = (string) tempnam(sys_get_temp_dir(), 'imp');
            NotImported::write($temp, $this->sheetName(), $headings, $this->rejectedRows($import, count($headings)));

            $stream = fopen($temp, 'rb');
            Storage::disk($import->disk)->put($rejectsPath, $stream);
            is_resource($stream) && fclose($stream);
            @unlink($temp);
        }

        $import->update(['status' => StockImport::DONE, 'rejects_path' => $rejectsPath, 'finished_at' => now()]);
    }

    // ============================================================ reading

    /**
     * The sheet's heading row, and its lines by number (the heading is 0) as
     * position-keyed cells plus the same cells by field name.
     *
     * @return array{0: list<string>, 1: array<int, array<int|string, mixed>>}
     */
    private function readSheet(StockImport $import, bool $headingsOnly = false): array
    {
        $disk = Storage::disk($import->disk);

        if (! $disk->exists($import->path)) {
            throw new DomainRefusal(__('The uploaded file is no longer on the server. Upload it again.'));
        }

        $headings = [];
        $columns = [];
        $rows = [];

        foreach (Sheet::rows($disk->path($import->path)) as $number => $cells) {
            if ($number === 0) {
                $headings = array_map(fn ($cell) => (string) Sheet::text($cell), $cells);
                $columns = $this->columnsOf($cells);

                if ($headingsOnly) {
                    break;
                }

                continue;
            }

            if (Sheet::isBlankRow($cells)) {
                continue;
            }

            $named = [];
            foreach ($columns as $position => $label) {
                $named[self::COLUMNS[$label]] = $cells[$position] ?? null;
            }

            $rows[$number] = [...$cells, ...$named];
        }

        return [$headings, $rows];
    }

    /**
     * What the school has set up, read once for a whole sheet: items (with
     * their sizes and unit), units, categories, stores, and every item size
     * that has already moved in each store.
     *
     * @return array{items: array<string, array{item: Item, variants: array<string, ItemVariant>, sized: bool}>, units: array<string, Unit>, categories: array<string, ItemCategory>, stores: array<string, Store>, moved: array<string, true>}
     */
    private function index(): array
    {
        $items = [];
        foreach (Item::query()->with(['unit', 'variants'])->get() as $item) {
            $variants = [];
            foreach ($item->variants as $v) {
                if ($v->is_active) {
                    $variants[mb_strtolower($v->size)] = $v;
                }
            }

            $entry = ['item' => $item, 'variants' => $variants, 'sized' => $item->variants->contains(fn (ItemVariant $v) => ! $v->is_default)];
            $items[Sheet::normal($item->name)] ??= $entry;
            if ($item->code !== null && $item->code !== '') {
                $items['code:'.Sheet::normal($item->code)] ??= $entry;
            }
        }

        $units = [];
        foreach (Unit::query()->where('is_active', true)->get() as $unit) {
            $units[Sheet::normal($unit->code)] ??= $unit;
            $units[Sheet::normal($unit->name)] ??= $unit;
        }

        $categories = ItemCategory::query()->where('is_active', true)->get()
            ->keyBy(fn (ItemCategory $c) => Sheet::normal($c->name))->all();
        $stores = Store::query()->where('is_active', true)->get()
            ->keyBy(fn (Store $s) => Sheet::normal($s->name))->all();

        $moved = [];
        StockMovement::query()->select(['store_id', 'item_variant_id'])->distinct()->get()
            ->each(function (StockMovement $m) use (&$moved) {
                $moved[$m->store_id.':'.$m->item_variant_id] = true;
            });

        return ['items' => $items, 'units' => $units, 'categories' => $categories, 'stores' => $stores, 'moved' => $moved];
    }

    /**
     * Every line read and checked: good (with what to post), bad (with the
     * reason in plain words) or skipped (no quantity).
     *
     * @param  array<int, array<int|string, mixed>>  $rows
     * @param  array<string, mixed>  $index  from index()
     * @param  int|null  $forStore  only lines for this store (saving one entry)
     * @return array<int, array<string, mixed>>
     */
    private function analyse(array $rows, array $index, int $defaultStoreId, ?int $forStore = null): array
    {
        $defaultStore = collect($index['stores'])->first(fn (Store $s) => $s->id === $defaultStoreId)
            ?? Store::query()->find($defaultStoreId);
        $seen = [];
        $newUnits = [];
        $result = [];

        foreach ($rows as $number => $cells) {
            $problems = [];
            $name = Sheet::text($cells['item'] ?? null);
            $size = (string) Sheet::text($cells['size'] ?? null);
            $qtyRaw = $cells['qty'] ?? null;
            $qtyText = Sheet::text($qtyRaw);

            // A prefilled line nobody typed a quantity on: skipped, not wrong.
            if ($qtyText === null || (is_numeric($qtyText) && (float) $qtyText === 0.0)) {
                $result[$number] = ['status' => 'skip'];

                continue;
            }

            if ($name === null) {
                $result[$number] = ['status' => 'bad', 'reason' => __('Item is empty.')];

                continue;
            }

            $qty = Sheet::number($qtyRaw, 0.001, 999999999, 3);
            if ($qty === null) {
                $problems[] = __('Quantity “:value” is not a number above zero (up to 3 digits after the point).', ['value' => $qtyText]);
            }

            $rate = null;
            $rateText = Sheet::text($cells['rate'] ?? null);
            if ($rateText !== null) {
                $rate = Sheet::money($cells['rate']);
                if ($rate === null) {
                    $problems[] = __('Rate “:value” is not an amount.', ['value' => $rateText]);
                }
            }

            // The store: blank is the one chosen on upload.
            $storeText = Sheet::text($cells['store'] ?? null);
            $store = $storeText === null ? $defaultStore : ($index['stores'][Sheet::normal($storeText)] ?? null);
            if ($store === null) {
                $problems[] = __('Store “:value” is not set up. Add it on Setup, or leave Store blank for :default.', ['value' => $storeText, 'default' => $defaultStore?->name ?? '—']);
            }

            if ($forStore !== null && $store !== null && $store->id !== $forStore) {
                continue;
            }

            $unitText = Sheet::text($cells['unit'] ?? null);
            $unit = $unitText === null ? null : ($index['units'][Sheet::normal($unitText)] ?? null);
            if ($unitText !== null && $unit === null) {
                $problems[] = __('Unit “:value” is not set up. Add it on Setup first.', ['value' => $unitText]);
            }

            $known = $index['items'][Sheet::normal($name)] ?? $index['items']['code:'.Sheet::normal($name)] ?? null;
            $variantId = null;
            $new = null;
            $countedIn = null;

            if ($known !== null) {
                /** @var Item $item */
                $item = $known['item'];
                $countedIn = $item->unit;

                if (! $item->is_active) {
                    $problems[] = __('“:item” is switched off on Setup. Switch it on first.', ['item' => $item->name]);
                } elseif ($known['sized'] && $size === '') {
                    $problems[] = __('“:item” comes in sizes (:sizes). Write the size.', ['item' => $item->name, 'sizes' => implode(', ', array_map(fn (ItemVariant $v) => $v->size, array_values($known['variants'])))]);
                } elseif (! $known['sized'] && $size !== '') {
                    $problems[] = __('“:item” has no sizes. Leave Size blank, or add the sizes on Setup first.', ['item' => $item->name]);
                } elseif (! isset($known['variants'][mb_strtolower($size)])) {
                    $problems[] = __('“:item” has no size “:size”. Add it on Setup first.', ['item' => $item->name, 'size' => $size]);
                } else {
                    $variantId = $known['variants'][mb_strtolower($size)]->id;
                }

                if ($unit !== null && $unit->id !== $item->unit_id && $unit->base_unit_id !== $item->unit_id) {
                    $problems[] = __('“:item” is counted in :unit. Write :unit, or a pack of it such as a box.', ['item' => $item->name, 'unit' => $item->unit->code]);
                }

                if ($store !== null && $variantId !== null && isset($index['moved'][$store->id.':'.$variantId])) {
                    $problems[] = __('“:item” already has stock entries in :store, so its starting stock cannot be set again. Use Stock in to add more, or a stock count to correct it.', ['item' => $known['item']->name.($size !== '' ? ' · '.$size : ''), 'store' => $store->name]);
                }
            } else {
                // Not set up yet: made on save, from what the sheet says.
                if (mb_strlen($name) > 150) {
                    $problems[] = __('Item is too long — 150 letters at most.');
                }
                if (mb_strlen($size) > 40) {
                    $problems[] = __('Size is too long — 40 letters at most.');
                }

                if ($unitText === null) {
                    $problems[] = __('“:item” is not set up yet: write the unit it is counted in (pcs, kg …) so it can be added.', ['item' => $name]);
                } elseif ($unit !== null && ! $unit->isBase()) {
                    $problems[] = __('A new item is counted in a plain unit such as pcs, not “:unit”.', ['unit' => $unitText]);
                } elseif ($unit !== null && isset($newUnits[Sheet::normal($name)]) && $newUnits[Sheet::normal($name)] !== $unit->id) {
                    $problems[] = __('“:item” has another unit on an earlier line. Use one unit for an item.', ['item' => $name]);
                }

                $categoryText = Sheet::text($cells['category'] ?? null);
                $category = $categoryText === null ? null : ($index['categories'][Sheet::normal($categoryText)] ?? null);
                if ($categoryText !== null && $category === null) {
                    $problems[] = __('Category “:value” is not set up. Add it on Setup, or leave Category blank.', ['value' => $categoryText]);
                }

                $countedIn = $unit;
                if ($unit !== null) {
                    $newUnits[Sheet::normal($name)] ??= $unit->id;
                }
                $new = ['name' => Str::squish($name), 'unit_id' => (int) $unit?->id, 'category_id' => $category?->id, 'size' => $size];
            }

            // Whole numbers for a unit that is counted whole.
            $lineUnit = $unit ?? $countedIn;
            if ($qty !== null && $lineUnit !== null && $countedIn !== null && ! $countedIn->allows_fraction) {
                $base = bcmul($qty, $lineUnit->id === $countedIn->id ? '1' : (string) $lineUnit->factor, 3);
                if (bccomp($base, bcadd($base, '0', 0), 3) !== 0) {
                    $problems[] = __(':unit are counted whole. Write a whole number.', ['unit' => $countedIn->code]);
                }
            }

            $key = ($store?->id ?? 0).'|'.Sheet::normal($name).'|'.mb_strtolower($size);
            if (isset($seen[$key])) {
                $problems[] = __('The same item, size and store are on line :line.', ['line' => $seen[$key] + 1]);
            }

            if ($problems !== []) {
                $result[$number] = ['status' => 'bad', 'reason' => implode(' ', $problems)];

                continue;
            }

            $seen[$key] = $number;
            $result[$number] = [
                'status' => 'good',
                'store_id' => (int) $store?->id,
                'variant_id' => $variantId,
                'new' => $new,
                'unit_id' => $unit?->id,
                'qty' => (string) $qty,
                'rate' => $rate,
            ];
        }

        return $result;
    }

    /**
     * A line's cells as text, as wide as the heading row.
     *
     * @param  array<int|string, mixed>  $cells
     * @return list<string|null>
     */
    private function cells(array $cells, int $width): array
    {
        $out = [];
        for ($i = 0; $i < $width; $i++) {
            $out[] = Sheet::text($cells[$i] ?? null);
        }

        return $out;
    }

    private function baseName(StockImport $import): string
    {
        return Str::slug(pathinfo($import->original_name, PATHINFO_FILENAME)) ?: 'opening-stock';
    }
}
