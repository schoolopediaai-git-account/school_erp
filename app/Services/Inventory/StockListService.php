<?php

namespace App\Services\Inventory;

use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockCount;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockHandoverDue;
use App\Models\Inventory\StockLoan;
use App\Models\Inventory\StockMovement;
use App\Support\Fees\Money;
use App\Support\Imports\Sheet;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Stock screen's figures (inventory-module.md §6, §7 "Abhi ka stock" and
 * "Kam stock"; M19-04): what each store holds of each item size now, which
 * of it is running low, and the recent movements of one line. Read only -
 * every write is StockService's.
 *
 * One row per item size per store that has ever held it (stock_balances),
 * and one row with no store for a size that has never been stocked, so a
 * newly set-up item still shows - at zero. With a store chosen, every size
 * shows once, for that store.
 *
 * **Low stock** is a row whose quantity is at or below its item's reorder
 * level, where a level above zero is set. A row at zero with no level is
 * "out of stock", counted on its own tile.
 *
 * Values are the balance's value at average cost (§8). Who may see them is
 * the caller's question (`inventory.reports`): the export below leaves the
 * column out when told to.
 */
class StockListService
{
    /** Movements shown in a line's drawer. */
    public const MOVEMENTS_SHOWN = 20;

    /** A row holding nothing: the "Out of stock" tile counts these and its filter lists them. */
    private const ZERO_SQL = 'COALESCE(b.qty, 0) <= 0';

    /** A row holding something: the "Stock value" tile's rows, whose values add up to it. */
    private const IN_STOCK_SQL = 'COALESCE(b.qty, 0) > 0';

    /**
     * The rows for these filters, low stock first.
     *
     * @param  array{store?: int|null, category?: int|null, low?: bool, zero?: bool, instock?: bool, search?: string}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function page(array $filters, int $perPage = 25): LengthAwarePaginator
    {
        return $this->ordered($this->rows($filters))->paginate($perPage)
            ->through(fn ($row) => $this->shape($row));
    }

    /**
     * The four tiles for a store (every store when null): items set up, the
     * value held, the rows running low and the rows with nothing in.
     *
     * @return array{items: int, value: string, low: int, zero: int}
     */
    public function tiles(?int $storeId): array
    {
        $value = StockBalance::query()
            ->when($storeId !== null, fn ($q) => $q->where('store_id', $storeId))
            ->sum('value');

        $counts = $this->rows(['store' => $storeId])->toBase()
            ->reorder()
            // Both counts in one pass over the same rows the list shows.
            ->select(DB::raw('SUM(CASE WHEN '.$this->lowSql($storeId).' THEN 1 ELSE 0 END) AS low_rows, SUM(CASE WHEN '.self::ZERO_SQL.' THEN 1 ELSE 0 END) AS zero_rows'))
            ->first();

        return [
            'items' => Item::query()->where('is_active', true)->count(),
            'value' => number_format((float) $value, 2, '.', ''),
            'low' => (int) ($counts->low_rows ?? 0),
            'zero' => (int) ($counts->zero_rows ?? 0),
        ];
    }

    /**
     * The "needs doing" tiles on top of the Stock page (inventory-module.md
     * §6, M19-29), for every store: entries and counts waiting for approval,
     * loans past their due-back date, children still owed what they paid
     * for ("Dena baaki"), and entries made today. Counts only - each tile
     * opens the page that lists them.
     *
     * @return array{approvals: int, overdue: int, to_give: int, today: int}
     */
    public function alerts(): array
    {
        $today = Carbon::today();

        return [
            'approvals' => StockEntry::query()->where('status', StockEntry::PENDING)->count()
                + StockCount::query()->where('status', StockCount::SUBMITTED)->count(),
            'overdue' => StockLoan::query()->open()->whereNotNull('due_back_date')->whereDate('due_back_date', '<', $today)->count(),
            'to_give' => StockHandoverDue::query()->where('status', StockHandoverDue::OPEN)->distinct()->count('student_id'),
            'today' => StockEntry::query()->whereDate('entry_date', $today)->count(),
        ];
    }

    /**
     * The items running low, lowest first against their level - the
     * Principal's dashboard card (M19-29). Every store together.
     *
     * @return array{count: int, items: list<array{item: string, size: string, store: ?string, qty: string, reorder: ?string, unit: string}>}
     */
    public function lowStock(int $limit = 5): array
    {
        $count = (int) ($this->rows(['low' => true])->toBase()->reorder()->select(DB::raw('COUNT(*) AS n'))->first()?->n ?? 0);

        $items = $count === 0 ? [] : $this->rows(['low' => true])
            ->reorder()
            ->orderByRaw('COALESCE(b.qty, 0) / items.reorder_level')
            ->orderBy('items.name')
            ->limit($limit)
            ->toBase()->get()
            ->map(fn ($row) => $this->shape($row))
            ->map(fn (array $r) => ['item' => $r['item'], 'size' => $r['size'], 'store' => $r['store'], 'qty' => $r['qty'], 'reorder' => $r['reorder'], 'unit' => $r['unit']])
            ->all();

        return ['count' => $count, 'items' => array_values($items)];
    }

    /** Whether any item has been set up at all - the empty state's question. */
    public function hasItems(): bool
    {
        return Item::query()->exists();
    }

    /**
     * One line of the list, for its drawer: the item size, the store, what is
     * there now, and its latest movements with the balance after each.
     *
     * @return array{row: array<string, mixed>, movements: list<array{date: string, number: string, type: string, qty: string, balance: string, reversed: bool}>}|null
     */
    public function line(int $variantId, ?int $storeId): ?array
    {
        $row = $this->rows(['store' => $storeId])->where('item_variants.id', $variantId)
            ->when($storeId !== null, fn ($q) => $q->where('b.store_id', $storeId))
            ->toBase()->first();

        if ($row === null) {
            return null;
        }

        $movements = [];

        if ($storeId !== null) {
            $recent = StockMovement::query()
                ->with('entry:id,number,type,status')
                ->where('store_id', $storeId)->where('item_variant_id', $variantId)
                ->orderByDesc('moved_on')->orderByDesc('id')
                ->limit(self::MOVEMENTS_SHOWN)
                ->get();

            // Walk back from what is there now: the balance after each movement.
            $after = (string) (StockMovement::query()->where('store_id', $storeId)->where('item_variant_id', $variantId)->sum('qty'));
            $after = bcadd($after, '0', 3);

            foreach ($recent as $m) {
                $movements[] = [
                    'date' => $m->moved_on->format('d/m/Y'),
                    'number' => (string) ($m->entry?->number ?? '—'),
                    'type' => (string) ($m->entry?->typeLabel() ?? ''),
                    'qty' => (string) $m->qty,
                    'balance' => $after,
                    'reversed' => $m->entry?->isReversed() ?? false,
                ];
                $after = bcsub($after, (string) $m->qty, 3);
            }
        }

        return ['row' => $this->shape($row), 'movements' => $movements];
    }

    /**
     * The list as the filters leave it, as an Excel workbook. The value
     * column only for someone who may see what stock is worth.
     *
     * @param  array{store?: int|null, category?: int|null, low?: bool, zero?: bool, instock?: bool, search?: string}  $filters
     */
    public function export(array $filters, bool $withValue, string $fileName, ?string $sheetName = null): StreamedResponse
    {
        $headings = [__('Item'), __('Size'), __('Category'), __('Store'), __('In stock'), __('Unit'), __('Remind below')];
        if ($withValue) {
            $headings[] = __('Value');
        }
        $headings[] = __('Low stock');
        $headings[] = __('Last moved');

        $query = $this->ordered($this->rows($filters))->toBase();

        $rows = (function () use ($query, $withValue) {
            foreach ($query->cursor() as $raw) {
                $r = $this->shape($raw);
                $line = [$r['item'], $r['size'], $r['category'], $r['store'] ?? '', (float) $r['qty'], $r['unit'], $r['reorder'] === null ? null : (float) $r['reorder']];
                if ($withValue) {
                    $line[] = (float) $r['value'];
                }
                $line[] = $r['low'] ? __('Yes') : __('No');
                $line[] = $r['last_moved'];

                yield $line;
            }
        })();

        // A list narrowed by a tile names it: "Stock — Out of stock".
        return Sheet::download($fileName, mb_substr($sheetName ?? __('Stock'), 0, 31), $headings, $rows, letterhead: true);
    }

    /** "45", "1.5", "1,20,000" - a quantity without trailing zeros, lakh grouping. */
    public static function qty(string|float|int|null $qty): string
    {
        $n = bcadd((string) ($qty ?? '0'), '0', 3);
        $negative = str_starts_with($n, '-');
        [$whole, $fraction] = explode('.', ltrim($n, '-'));
        $fraction = rtrim($fraction, '0');
        $grouped = Money::group((float) $whole, false);

        return ($negative ? '−' : '').$grouped.($fraction !== '' ? '.'.$fraction : '');
    }

    // ------------------------------------------------------------ internals

    /**
     * Every item size with its balance rows, filtered. Joined rather than
     * eager-loaded: the list sorts and filters on the balance, the item and
     * the store together, server side, a page at a time.
     *
     * @param  array{store?: int|null, category?: int|null, low?: bool, zero?: bool, instock?: bool, search?: string}  $filters
     * @return Builder<ItemVariant>
     */
    private function rows(array $filters): Builder
    {
        $storeId = $filters['store'] ?? null;
        $search = trim((string) ($filters['search'] ?? ''));

        return ItemVariant::query()
            ->join('items', 'items.id', '=', 'item_variants.item_id')
            ->join('units as u', 'u.id', '=', 'items.unit_id')
            ->leftJoin('item_categories as c', 'c.id', '=', 'items.category_id')
            ->leftJoin('stock_balances as b', function (JoinClause $join) use ($storeId) {
                $join->on('b.item_variant_id', '=', 'item_variants.id');
                if ($storeId !== null) {
                    $join->where('b.store_id', '=', $storeId);
                }
            })
            ->leftJoin('stores as s', 's.id', '=', 'b.store_id')
            ->whereNull('items.deleted_at')
            ->where(fn ($q) => $q->whereNull('b.id')->orWhereNull('s.deleted_at'))
            // Set-up items, and anything still holding stock even if since switched off.
            ->where(fn ($q) => $q->where(fn ($a) => $a->where('items.is_active', true)->where('item_variants.is_active', true))->orWhere('b.qty', '>', 0))
            ->when(($filters['category'] ?? null) !== null, fn ($q) => $q->where('items.category_id', $filters['category']))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn ($w) => $w->where('items.name', 'like', $like)->orWhere('items.code', 'like', $like)->orWhere('item_variants.size', 'like', $like));
            })
            ->when((bool) ($filters['low'] ?? false), fn ($q) => $q->whereRaw($this->lowSql($storeId)))
            // The "Out of stock" tile's rows - the very condition its count uses.
            ->when((bool) ($filters['zero'] ?? false), fn ($q) => $q->whereRaw(self::ZERO_SQL))
            // The "Stock value" tile's rows - only what holds something.
            ->when((bool) ($filters['instock'] ?? false), fn ($q) => $q->whereRaw(self::IN_STOCK_SQL))
            ->select([
                'item_variants.id as variant_id', 'item_variants.size', 'item_variants.sort_order',
                'items.id as item_id', 'items.name as item_name', 'items.code as item_code', 'items.reorder_level',
                'c.name as category_name', 'u.code as unit_code',
                'b.store_id', 's.name as store_name', 'b.last_moved_on',
            ])
            // COALESCE: a size never stocked has no balance row - it holds nothing.
            ->selectRaw('COALESCE(b.qty, 0) AS qty, COALESCE(b.value, 0) AS value')
            ->selectRaw('CASE WHEN '.$this->lowSql($storeId).' THEN 1 ELSE 0 END AS is_low');
    }

    /**
     * @param  Builder<ItemVariant>  $query
     * @return Builder<ItemVariant>
     */
    private function ordered(Builder $query): Builder
    {
        return $query
            ->orderByDesc('is_low')
            ->orderBy('items.name')
            ->orderBy('item_variants.sort_order')
            ->orderBy('item_variants.id')
            ->orderBy('s.sort_order')
            ->orderBy('s.name');
    }

    /** At or below a reorder level that is set above zero. */
    private function lowSql(?int $storeId = null): string
    {
        // With a store chosen, a size that store has never held is not
        // "running low" there - the Lab is not short of chalk it never keeps.
        $held = $storeId !== null ? ' AND b.id IS NOT NULL' : '';

        return '(items.reorder_level IS NOT NULL AND items.reorder_level > 0 AND COALESCE(b.qty, 0) <= items.reorder_level'.$held.')';
    }

    /** @return array<string, mixed> one row for the screen and the workbook */
    private function shape(mixed $row): array
    {
        $row = (array) ($row instanceof ItemVariant ? $row->getAttributes() : $row);
        $lastMoved = $row['last_moved_on'] ?? null;

        return [
            'variant_id' => (int) $row['variant_id'],
            'item_id' => (int) $row['item_id'],
            'item' => (string) $row['item_name'],
            'code' => $row['item_code'] ?? null,
            'size' => (string) ($row['size'] ?? ''),
            'category' => (string) ($row['category_name'] ?? ''),
            'unit' => (string) $row['unit_code'],
            'store_id' => isset($row['store_id']) ? (int) $row['store_id'] : null,
            'store' => $row['store_name'] ?? null,
            'qty' => bcadd((string) $row['qty'], '0', 3),
            'value' => bcadd((string) $row['value'], '0', 2),
            'reorder' => $row['reorder_level'] !== null ? bcadd((string) $row['reorder_level'], '0', 3) : null,
            'low' => (int) $row['is_low'] === 1,
            'last_moved' => $lastMoved ? date('d/m/Y', (int) strtotime((string) $lastMoved)) : null,
        ];
    }
}
