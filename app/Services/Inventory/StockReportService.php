<?php

namespace App\Services\Inventory;

use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockEntryLine;
use App\Models\Inventory\StockLoan;
use App\Models\Inventory\StockMovement;
use App\Support\Content\Words;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use stdClass;

/**
 * Store reports (inventory-module.md §7, M19-13). Read only - every write is
 * StockService's. One method per report, each a few grouped queries (never a
 * query per row), all returning the same table shape so the screen, the PDF
 * and the Excel file draw exactly the same rows:
 *
 *   title, period    what the report is and which days it covers
 *   columns          [{label, align, type}] - type text | qty | money | num | date
 *   rows             [{kind, cells, drill, link, tone, money_only}] - kind
 *                    heading | row | subtotal | total; cells are raw strings
 *                    ("12.000", "450.00", "09/10/2026") formatted by whoever draws
 *   summary          [{label, value, type, unit?}] - the tiles on top
 *   empty            what to say when there are no rows
 *   note             one line under the period, or null
 *
 * **Money is for `inventory.reports` only** (§3, §8): with $withValue false
 * every money column, money tile and money-only row is left out here, so a
 * store keeper's screen, PDF and Excel never carry a rupee.
 *
 * Registers (Bought, Given out, Sold, Used, Damaged) count **posted** entries
 * only: an entry corrected later ("Correct a mistake") and its correction
 * cancel out, so both are left out. Stock now, One item's story and Not
 * moved read the movements themselves, corrections included - they are the
 * real record and always add up to the stock.
 *
 * A row's `drill` names the entries behind it; behind() lists them.
 */
class StockReportService
{
    /** The reports, in the order the picker shows them: [long label, short label for a phone]. */
    #[Words]
    public const REPORTS = [
        'stock' => ['Stock now', 'Stock'],
        'low' => ['Running low', 'Low'],
        'item' => ['One item\'s story', 'One item'],
        'bought' => ['Bought', 'Bought'],
        'given' => ['Given out', 'Given'],
        'sold' => ['Sold to students', 'Sold'],
        'used' => ['What each department used', 'Used'],
        'damaged' => ['Damaged or lost', 'Damaged'],
        'idle' => ['Not moved', 'Not moved'],
        'loans' => ['Still out with staff', 'Still out'],
    ];

    /** Read on one day (the To date): what the store held then. */
    public const AS_ON = ['stock', 'idle'];

    /** Read today only: the dates do not change them. */
    public const TODAY_ONLY = ['low', 'loans'];

    /** "Not moved in ..." choices, in days. */
    public const IDLE_DAYS = [90, 180, 365];

    /**
     * The tiles that narrow a report's table (owner, 2026-12-13): report =>
     * [tile key => the tile's label]. The report counts the tile's figure and
     * drops the other rows by the same test, so the two never drift.
     *
     * @return array<string, string>
     */
    public static function cards(string $report): array
    {
        return match ($report) {
            'low' => ['zero' => __('Nothing left')],
            'loans' => ['late' => __('Late')],
            default => [],
        };
    }

    /** Entries listed in the drawer behind a figure. */
    public const BEHIND_LIMIT = 100;

    /** Entry kinds a drill may name - "return:vendor" is a return from that source. */
    private const DRILL_TYPES = [
        StockEntry::RECEIVE, StockEntry::ISSUE, StockEntry::SALE, StockEntry::WRITEOFF,
        'return:'.StockEntry::FROM_VENDOR, 'return:'.StockEntry::FROM_STAFF,
        'return:'.StockEntry::FROM_DEPARTMENT, 'return:'.StockEntry::FROM_STUDENT,
    ];

    private const L = 'stock_entry_lines';

    private const M = 'stock_movements';

    /**
     * One report.
     *
     * @param  array{from: string, to: string, store?: ?int, category?: ?int, item?: ?int, variant?: ?int, days?: ?int}  $filters
     * @return array<string, mixed>
     */
    public function report(string $report, array $filters, bool $withValue): array
    {
        $f = $this->normalise($filters);

        $table = match ($report) {
            'low' => $this->low($f),
            'item' => $this->itemStory($f),
            'bought' => $this->bought($f),
            'given' => $this->given($f),
            'sold' => $this->sold($f),
            'used' => $this->used($f),
            'damaged' => $this->damaged($f),
            'idle' => $this->idle($f),
            'loans' => $this->loans($f),
            default => $this->stockNow($f),
        };

        $table['key'] = $report;
        $moneyNote = $table['money_note'] ?? null;
        unset($table['money_note']);

        if (! $withValue) {
            return $this->withoutMoney($table);
        }

        if ($moneyNote !== null) {
            $table['note'] = trim(($table['note'] ?? '').' '.$moneyNote);
        }

        return $table;
    }

    /** @return array<int, string> every item that is not removed, id => name, for the "One item's story" picker */
    public function itemOptions(): array
    {
        return Item::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<int, string> an item's sizes, id => size; empty for an item without sizes */
    public function sizeOptions(?int $itemId): array
    {
        if ($itemId === null) {
            return [];
        }

        return ItemVariant::query()->where('item_id', $itemId)->where('size', '!=', '')
            ->orderBy('sort_order')->orderBy('id')->pluck('size', 'id')->all();
    }

    // ================================================================ reports

    /** @param array<string, mixed> $f @return array<string, mixed> */
    private function stockNow(array $f): array
    {
        $rows = $this->movementBase($f)
            ->where(self::M.'.moved_on', '<=', $f['to'])
            ->groupBy('c.id', 'c.name', 'c.sort_order', 'v.id', 'v.size', 'v.sort_order', 'i.id', 'i.name', 'u.id', 'u.code', 's.id', 's.name', 's.sort_order')
            ->havingRaw('SUM('.self::M.'.qty) <> 0')
            ->select(['c.id as category_id', 'c.name as category_name', 'v.id as variant_id', 'v.size', 'i.name as item_name', 'u.code as unit', 's.id as store_id', 's.name as store_name'])
            ->selectRaw('SUM('.self::M.'.qty) AS qty, SUM('.self::M.'.value) AS value')
            ->orderByRaw('c.id IS NULL')->orderBy('c.sort_order')->orderBy('c.name')
            ->orderBy('i.name')->orderBy('v.sort_order')->orderBy('v.id')->orderBy('s.sort_order')->orderBy('s.name')
            ->toBase()->get();

        $out = [];
        $total = '0.00';
        $stores = [];
        foreach ($rows->groupBy(fn ($r) => (string) ($r->category_id ?? 0)) as $group) {
            $first = $group->first();
            $category = $first->category_name ?? __('No category');
            $out[] = $this->heading($category);
            $sub = '0.00';
            foreach ($group as $r) {
                $value = $this->money($r->value);
                $sub = bcadd($sub, $value, 2);
                $stores[(int) $r->store_id] = true;
                $out[] = $this->row([$this->label($r->item_name, $r->size), $r->store_name, $this->qty($r->qty), $r->unit, $value], [
                    'src' => 'moves', 'variant' => (int) $r->variant_id, 'store' => (int) $r->store_id, 'upto' => true,
                    'title' => __(':item in :store', ['item' => $this->label($r->item_name, $r->size), 'store' => $r->store_name]),
                ]);
            }
            $total = bcadd($total, $sub, 2);
            $out[] = $this->subtotal([__('Total for :name', ['name' => $category]), null, null, null, $sub]);
        }

        if ($out !== []) {
            $out[] = $this->total([__('Total'), null, null, null, $total]);
        }

        return [
            'title' => __('Stock now'),
            'period' => __('As on :date', ['date' => $this->dmy($f['to'])]),
            'columns' => [$this->col(__('Item')), $this->col(__('Store')), $this->col(__('In stock'), 'qty'), $this->col(__('Unit')), $this->col(__('Value'), 'money')],
            'rows' => $out,
            'summary' => [
                $this->tile(__('Item lines in stock'), (string) $rows->count(), 'num', note: __('Item sizes with some stock on this date.')),
                $this->tile(__('Stores'), (string) count($stores), 'num', note: __('Stores that hold any of these things.')),
                $this->tile(__('Stock value'), $total, 'money', note: __('What all this stock cost to buy.')),
            ],
            'empty' => __('Nothing was in stock on this date. Pick a later date, or clear the store and category.'),
            'note' => __('Click a line to see how it moved.'),
            'money_note' => __('Value is at average cost.'),
        ];
    }

    /** @param array<string, mixed> $f @return array<string, mixed> */
    private function low(array $f): array
    {
        $held = StockBalance::query()
            ->when($f['store'] !== null, fn ($q) => $q->where('store_id', $f['store']))
            ->groupBy('item_variant_id')
            ->select('item_variant_id')->selectRaw('SUM(qty) AS qty')
            ->toBase();

        $rows = ItemVariant::query()
            ->join('items as i', 'i.id', '=', 'item_variants.item_id')
            ->join('units as u', 'u.id', '=', 'i.unit_id')
            ->leftJoin('item_categories as c', 'c.id', '=', 'i.category_id')
            ->leftJoinSub($held, 'b', 'b.item_variant_id', '=', 'item_variants.id')
            ->whereNull('i.deleted_at')
            ->where('i.is_active', true)->where('item_variants.is_active', true)
            ->whereNotNull('i.reorder_level')->where('i.reorder_level', '>', 0)
            ->whereRaw('COALESCE(b.qty, 0) <= i.reorder_level')
            ->when($f['category'] !== null, fn ($q) => $q->where('i.category_id', $f['category']))
            ->select(['item_variants.id as variant_id', 'item_variants.size', 'i.name as item_name', 'i.reorder_level', 'i.purchase_rate', 'u.code as unit', 'c.name as category_name'])
            ->selectRaw('COALESCE(b.qty, 0) AS qty')
            ->orderByRaw('COALESCE(b.qty, 0) / i.reorder_level')->orderBy('i.name')->orderBy('item_variants.sort_order')
            ->toBase()->get();

        $out = [];
        $cost = '0.00';
        $shownCost = '0.00';
        $zero = 0;
        // "Nothing left" picked: only the lines its figure counts.
        $onlyZero = $f['card'] === 'zero';
        foreach ($rows as $r) {
            $qty = $this->qty($r->qty);
            $short = bcsub($this->qty($r->reorder_level), $qty, 3);
            $fill = $r->purchase_rate !== null ? $this->round2(bcmul($short, (string) $r->purchase_rate, 4)) : null;
            $cost = bcadd($cost, $fill ?? '0', 2);
            $isZero = bccomp($qty, '0', 3) <= 0;
            $zero += $isZero ? 1 : 0;
            if ($onlyZero && ! $isZero) {
                continue;
            }
            $shownCost = bcadd($shownCost, $fill ?? '0', 2);
            $out[] = $this->row(
                [$this->label($r->item_name, $r->size), $r->category_name ?? '—', $qty, $this->qty($r->reorder_level), $short, $r->unit, $fill],
                ['src' => 'moves', 'variant' => (int) $r->variant_id, 'store' => $f['store'], 'title' => __('How :item moved', ['item' => $this->label($r->item_name, $r->size)])],
                bccomp($qty, '0', 3) <= 0 ? 'danger' : 'warn',
            );
        }

        if ($out !== []) {
            $out[] = $this->total([__('Total'), null, null, null, null, null, $shownCost]);
        }

        return [
            'title' => $onlyZero ? __('Running low').' — '.__('Nothing left') : __('Running low'),
            'period' => __('Today, :date', ['date' => $this->dmy(Carbon::today()->toDateString())]),
            'columns' => [$this->col(__('Item')), $this->col(__('Category')), $this->col(__('In stock'), 'qty'), $this->col(__('Remind below'), 'qty'), $this->col(__('Short by'), 'qty'), $this->col(__('Unit')), $this->col(__('Cost to fill up'), 'money')],
            'rows' => $out,
            'summary' => [
                $this->tile(__('Running low'), (string) count($rows), 'num', note: __('Lines at or below their “Remind me below” number.')),
                $this->tile(__('Nothing left'), (string) $zero, 'num', note: __('Low lines with none left at all.'), card: 'zero'),
                $this->tile(__('Cost to fill up'), $cost, 'money', note: __('What it costs to buy back up to the reminder number.')),
            ],
            'empty' => $onlyZero
                ? __('Nothing under :card for these filters.', ['card' => __('Nothing left')])
                : __('Nothing is running low. Only items with a “Remind me below” number are checked.'),
            'note' => __('Adds up every store, or only the store you pick.'),
            'money_note' => __('Cost to fill up uses the buying price set on the item.'),
        ];
    }

    /** @param array<string, mixed> $f @return array<string, mixed> */
    private function itemStory(array $f): array
    {
        $columns = [$this->col(__('Date'), 'date'), $this->col(__('Entry')), $this->col(__('What happened')), $this->col(__('With whom')), $this->col(__('Store')), $this->col(__('Came in'), 'qty'), $this->col(__('Went out'), 'qty'), $this->col(__('Left'), 'qty'), $this->col(__('Value'), 'money')];
        $item = $f['item'] !== null ? Item::query()->withTrashed()->with('unit')->find($f['item']) : null;

        if ($item === null) {
            return [
                'title' => __('One item\'s story'), 'period' => $this->between($f), 'columns' => $columns, 'rows' => [], 'summary' => [],
                'empty' => __('Pick an item to see every time it came in or went out.'), 'note' => null,
            ];
        }

        $size = $f['variant'] !== null ? ItemVariant::query()->withTrashed()->where('item_id', $item->id)->find($f['variant']) : null;
        $scope = fn () => StockMovement::query()
            ->join('item_variants as v', 'v.id', '=', self::M.'.item_variant_id')
            ->where('v.item_id', $item->id)
            ->when($size !== null, fn ($q) => $q->where(self::M.'.item_variant_id', $size->id))
            ->when($f['store'] !== null, fn ($q) => $q->where(self::M.'.store_id', $f['store']));

        $opening = $scope()->where(self::M.'.moved_on', '<', $f['from'])
            ->selectRaw('COALESCE(SUM('.self::M.'.qty), 0) AS qty, COALESCE(SUM('.self::M.'.value), 0) AS value')->toBase()->first();

        $moves = $this->withParties($scope()->join('stock_entries as e', 'e.id', '=', self::M.'.stock_entry_id'))
            ->join('stores as s', 's.id', '=', self::M.'.store_id')
            ->whereBetween(self::M.'.moved_on', [$f['from'], $f['to']])
            ->addSelect([self::M.'.moved_on', self::M.'.qty', self::M.'.value', 'v.size', 's.name as store_name'])
            ->orderBy(self::M.'.moved_on')->orderBy(self::M.'.id')
            ->toBase()->get();

        $unit = $item->unit->code;
        $left = $this->qty($opening->qty ?? '0');
        $in = '0.000';
        $outQty = '0.000';
        $rows = [$this->row([$this->dmy($f['from']), null, __('Before these dates'), null, null, null, null, $left, $this->money($opening->value ?? '0')], null, null, 'opening')];

        foreach ($moves as $m) {
            $qty = $this->qty($m->qty);
            $isIn = bccomp($qty, '0', 3) >= 0;
            $left = bcadd($left, $qty, 3);
            if ($isIn) {
                $in = bcadd($in, $qty, 3);
            } else {
                $outQty = bcsub($outQty, $qty, 3);
            }
            $what = $this->kind($m).($size === null && (string) $m->size !== '' ? ' · '.$m->size : '');
            $rows[] = $this->row(
                [$this->dmy((string) $m->moved_on), (string) $m->number, $what, $this->party($m, $isIn), (string) $m->store_name,
                    $isIn ? $qty : null, $isIn ? null : ltrim($qty, '-'), $left, $this->money($m->value)],
                null, null, 'row', route('inventory.entries', ['open' => (int) $m->entry_id, 'period' => 'all']),
            );
        }

        $rows[] = $this->total([__('Total'), null, null, null, null, $in, $outQty, $left, null]);
        $label = $this->label($item->name, $size?->size ?? '');

        return [
            'title' => __('Story of :item', ['item' => $label]),
            'period' => $this->between($f),
            'columns' => $columns,
            'rows' => $rows,
            'summary' => [
                $this->tile(__('Before these dates'), $this->qty($opening->qty ?? '0'), 'qty', $unit, note: __('How many there were before the first date.')),
                $this->tile(__('Came in'), $in, 'qty', $unit, note: __('How many came in between the dates.')),
                $this->tile(__('Went out'), $outQty, 'qty', $unit, note: __('How many went out between the dates.')),
                $this->tile(__('Left at the end'), $left, 'qty', $unit, note: __('How many were left on the last date.')),
            ],
            'empty' => __('Nothing moved in these dates.'),
            'note' => $moves->isEmpty() ? __('Nothing moved in these dates. Pick a wider range.') : __('Click an entry number to open it on All entries.'),
        ];
    }

    /** @param array<string, mixed> $f @return array<string, mixed> */
    private function bought(array $f): array
    {
        $receive = StockEntry::RECEIVE;
        $return = StockEntry::RETURN;
        $base = fn () => $this->lineBase($f)
            ->leftJoin('ledgers as vl', 'vl.id', '=', 'e.vendor_ledger_id')
            ->where(fn ($w) => $w->where('e.type', $receive)->orWhere(fn ($r) => $r->where('e.type', $return)->where('e.return_from', StockEntry::FROM_VENDOR)));

        $rows = $base()
            ->groupBy('vl.id', 'vl.name', 'v.id', 'v.size', 'v.sort_order', 'i.id', 'i.name', 'u.id', 'u.code')
            ->select(['vl.id as vendor_id', 'vl.name as vendor_name', 'v.id as variant_id', 'v.size', 'i.name as item_name', 'u.code as unit'])
            ->selectRaw("SUM(CASE WHEN e.type = '{$receive}' THEN ".self::L.'.base_qty ELSE 0 END) AS bought_qty')
            ->selectRaw("SUM(CASE WHEN e.type = '{$return}' THEN ".self::L.'.base_qty ELSE 0 END) AS back_qty')
            ->selectRaw("SUM(CASE WHEN e.type = '{$receive}' THEN ".self::L.'.amount ELSE -'.self::L.'.amount END) AS spent')
            ->selectRaw("COUNT(DISTINCT CASE WHEN e.type = '{$receive}' THEN e.id END) AS bills")
            ->orderByRaw('vl.id IS NULL')->orderBy('vl.name')->orderBy('i.name')->orderBy('v.sort_order')
            ->toBase()->get();

        $bills = $base()->where('e.type', $receive)->groupBy('vl.id')
            ->select('vl.id as vendor_id')->selectRaw('COUNT(DISTINCT e.id) AS bills')
            ->toBase()->get()->mapWithKeys(fn ($r) => [(int) ($r->vendor_id ?? 0) => (int) $r->bills]);

        $out = [];
        $total = '0.00';
        foreach ($rows->groupBy(fn ($r) => (string) ($r->vendor_id ?? 0)) as $vendorKey => $group) {
            $shop = $group->first()->vendor_name ?? __('No shop (bought for cash)');
            $out[] = $this->heading($shop);
            $sub = '0.00';
            foreach ($group as $r) {
                $spent = $this->money($r->spent);
                $sub = bcadd($sub, $spent, 2);
                $out[] = $this->row([$this->label($r->item_name, $r->size), $r->unit, (string) (int) $r->bills, $this->qty($r->bought_qty), $this->qty($r->back_qty), $spent], [
                    'src' => 'lines', 'types' => [StockEntry::RECEIVE, 'return:'.StockEntry::FROM_VENDOR], 'vendor' => (int) $vendorKey, 'variant' => (int) $r->variant_id,
                    'title' => __(':item from :shop', ['item' => $this->label($r->item_name, $r->size), 'shop' => $shop]),
                ]);
            }
            $total = bcadd($total, $sub, 2);
            $out[] = $this->subtotal([__('Total for :name', ['name' => $shop]), null, (string) ($bills[(int) $vendorKey] ?? 0), null, null, $sub], [
                'src' => 'lines', 'types' => [StockEntry::RECEIVE, 'return:'.StockEntry::FROM_VENDOR], 'vendor' => (int) $vendorKey,
                'title' => __('Bought from :shop', ['shop' => $shop]),
            ]);
        }

        $billCount = (int) $bills->sum();
        if ($out !== []) {
            $out[] = $this->total([__('Total'), null, (string) $billCount, null, null, $total], ['src' => 'lines', 'types' => [StockEntry::RECEIVE, 'return:'.StockEntry::FROM_VENDOR], 'title' => __('Everything bought')]);
        }

        return [
            'title' => __('Bought'),
            'period' => $this->between($f),
            'columns' => [$this->col(__('Item')), $this->col(__('Unit')), $this->col(__('Bills'), 'num'), $this->col(__('Bought'), 'qty'), $this->col(__('Sent back'), 'qty'), $this->col(__('Spent'), 'money')],
            'rows' => $out,
            'summary' => [
                $this->tile(__('Bills'), (string) $billCount, 'num', note: __('Shop bills entered between the dates.')),
                $this->tile(__('Shops'), (string) $bills->keys()->count(), 'num', note: __('Different shops we bought from.')),
                $this->tile(__('Spent'), $total, 'money', note: __('Money spent on these bills.')),
            ],
            'empty' => __('Nothing was bought in these dates.'),
            'note' => null,
            'money_note' => __('Spent is what the bills came to, less anything sent back to the shop.'),
        ];
    }

    /** @param array<string, mixed> $f @return array<string, mixed> */
    private function given(array $f): array
    {
        $rows = $this->withPeople($this->lineBase($f))
            ->where('e.type', StockEntry::ISSUE)
            ->groupBy('d.id', 'd.name', 'st.id', 'st.first_name', 'st.middle_name', 'st.last_name', 'v.id', 'v.size', 'v.sort_order', 'i.id', 'i.name', 'u.id', 'u.code')
            ->select(['d.id as dept_id', 'd.name as dept_name', 'st.id as staff_id', 'v.id as variant_id', 'v.size', 'i.name as item_name', 'u.code as unit'])
            ->selectRaw($this->staffNameSql().' AS staff_name')
            ->selectRaw('COUNT(DISTINCT e.id) AS times, SUM('.self::L.'.base_qty) AS qty, SUM('.self::L.'.cost_amount) AS value')
            ->orderByRaw('d.id IS NULL')->orderBy('d.name')->orderBy('staff_name')->orderBy('i.name')->orderBy('v.sort_order')
            ->toBase()->get();

        $out = [];
        $total = '0.00';
        $groups = $rows->groupBy(fn ($r) => ($r->dept_id ?? 0).':'.($r->staff_id ?? 0));
        foreach ($groups as $group) {
            $first = $group->first();
            $who = $this->holder($first->dept_name, $first->staff_name);
            $out[] = $this->heading($who);
            $sub = '0.00';
            $key = ['dept' => (int) ($first->dept_id ?? 0), 'staff' => (int) ($first->staff_id ?? 0)];
            foreach ($group as $r) {
                $value = $this->money($r->value);
                $sub = bcadd($sub, $value, 2);
                $out[] = $this->row([$this->label($r->item_name, $r->size), $r->unit, (string) (int) $r->times, $this->qty($r->qty), $value], [
                    'src' => 'lines', 'types' => [StockEntry::ISSUE], ...$key, 'variant' => (int) $r->variant_id,
                    'title' => __(':item given to :who', ['item' => $this->label($r->item_name, $r->size), 'who' => $who]),
                ]);
            }
            $total = bcadd($total, $sub, 2);
            $out[] = $this->subtotal([__('Total for :name', ['name' => $who]), null, null, null, $sub], [
                'src' => 'lines', 'types' => [StockEntry::ISSUE], ...$key, 'title' => __('Given to :who', ['who' => $who]),
            ]);
        }

        $times = (int) $this->lineBase($f)->where('e.type', StockEntry::ISSUE)->toBase()->distinct()->count('e.id');
        if ($out !== []) {
            $out[] = $this->total([__('Total'), null, (string) $times, null, $total], ['src' => 'lines', 'types' => [StockEntry::ISSUE], 'title' => __('Everything given out')]);
        }

        return [
            'title' => __('Given out'),
            'period' => $this->between($f),
            'columns' => [$this->col(__('Item')), $this->col(__('Unit')), $this->col(__('Times'), 'num'), $this->col(__('Given'), 'qty'), $this->col(__('Value'), 'money')],
            'rows' => $out,
            'summary' => [
                $this->tile(__('Times given'), (string) $times, 'num', note: __('Times things were given out between the dates.')),
                $this->tile(__('Departments and staff'), (string) $groups->count(), 'num', note: __('Departments and staff who got things.')),
                $this->tile(__('Value given'), $total, 'money', note: __('What the things given out cost.')),
            ],
            'empty' => __('Nothing was given out in these dates.'),
            'note' => __('Things that came back later show on “What each department used”.'),
            'money_note' => __('Value is at average cost.'),
        ];
    }

    /** @param array<string, mixed> $f @return array<string, mixed> */
    private function sold(array $f): array
    {
        $rows = $this->lineBase($f)
            ->where(fn ($w) => $w->where('e.type', StockEntry::SALE)->orWhere(fn ($r) => $r->where('e.type', StockEntry::RETURN)->where('e.return_from', StockEntry::FROM_STUDENT)))
            ->groupBy('e.type', 'e.payment', 'v.id', 'v.size', 'v.sort_order', 'i.id', 'i.name', 'u.id', 'u.code')
            ->select(['e.type', 'e.payment', 'v.id as variant_id', 'v.size', 'i.name as item_name', 'u.code as unit'])
            ->selectRaw('COUNT(DISTINCT e.id) AS times, SUM('.self::L.'.base_qty) AS qty, SUM('.self::L.'.amount) AS amount, SUM('.self::L.'.cost_amount) AS cost')
            ->orderBy('i.name')->orderBy('v.sort_order')
            ->toBase()->get();

        $groups = [
            StockEntry::PAY_NOW => [__('Paid now'), [StockEntry::SALE], StockEntry::PAY_NOW],
            StockEntry::PAY_FEE_DUES => [__('Added to fees'), [StockEntry::SALE], StockEntry::PAY_FEE_DUES],
            StockEntry::PAY_FEES_PAID => [__('Given against fees already paid'), [StockEntry::SALE], StockEntry::PAY_FEES_PAID],
            StockEntry::PAY_EXCHANGE => [__('Size changed (no money)'), [StockEntry::SALE], StockEntry::PAY_EXCHANGE],
            'back' => [__('Brought back by students'), ['return:'.StockEntry::FROM_STUDENT], null],
        ];

        $sums = array_fill_keys(array_keys($groups), '0.00');
        $out = [];
        foreach ($groups as $key => [$label, $types, $payment]) {
            $group = $rows->filter(fn ($r) => $key === 'back' ? $r->type === StockEntry::RETURN : ($r->type === StockEntry::SALE && $r->payment === $key));
            if ($group->isEmpty()) {
                continue;
            }
            // A student's returns of every kind fold into one line per item.
            $group = $group->groupBy('variant_id')->map(function ($same) {
                $r = clone $same->first();
                $r->times = $same->sum('times');
                $r->qty = $same->reduce(fn ($c, $x) => bcadd($c, (string) $x->qty, 3), '0');
                $r->amount = $same->reduce(fn ($c, $x) => bcadd($c, (string) $x->amount, 2), '0');
                $r->cost = $same->reduce(fn ($c, $x) => bcadd($c, (string) $x->cost, 2), '0');

                return $r;
            });

            $out[] = $this->heading($label);
            $amount = '0.00';
            $cost = '0.00';
            $drill = ['src' => 'lines', 'types' => $types] + ($payment !== null ? ['pay' => $payment] : []);
            foreach ($group as $r) {
                $amount = bcadd($amount, $this->money($r->amount), 2);
                $cost = bcadd($cost, $this->money($r->cost), 2);
                $out[] = $this->row([$this->label($r->item_name, $r->size), $r->unit, (string) (int) $r->times, $this->qty($r->qty), $this->money($r->amount), $this->money($r->cost)],
                    $drill + ['variant' => (int) $r->variant_id, 'title' => $label.' · '.$this->label($r->item_name, $r->size)]);
            }
            $sums[$key] = $amount;
            $out[] = $this->subtotal([__('Total for :name', ['name' => $label]), null, null, null, $amount, $cost], $drill + ['title' => $label]);
        }

        $sales = (int) $this->lineBase($f)->where('e.type', StockEntry::SALE)->toBase()->distinct()->count('e.id');

        return [
            'title' => __('Sold to students'),
            'period' => $this->between($f),
            'columns' => [$this->col(__('Item')), $this->col(__('Unit')), $this->col(__('Times'), 'num'), $this->col(__('Quantity'), 'qty'), $this->col(__('Amount'), 'money'), $this->col(__('Our cost'), 'money')],
            'rows' => $out,
            'summary' => [
                $this->tile(__('Sales'), (string) $sales, 'num', note: __('Sale entries made between the dates.')),
                $this->tile(__('Paid now'), $sums[StockEntry::PAY_NOW], 'money', note: __('Money paid at the counter for sales.')),
                $this->tile(__('Added to fees'), $sums[StockEntry::PAY_FEE_DUES], 'money', note: __('Sale money put on the student\'s fee bill.')),
                $this->tile(__('Money given back'), $sums['back'], 'money', note: __('Money returned for things students brought back.')),
            ],
            'empty' => __('Nothing was sold to students in these dates.'),
            'note' => null,
            'money_note' => __('Amount is what the student paid or was charged. Our cost is what the store paid for it, at average cost.'),
        ];
    }

    /** @param array<string, mixed> $f @return array<string, mixed> */
    private function used(array $f): array
    {
        $issue = StockEntry::ISSUE;
        $rows = $this->withPeople($this->lineBase($f))
            ->where(fn ($w) => $w->where('e.type', $issue)->orWhere(fn ($r) => $r->where('e.type', StockEntry::RETURN)->whereIn('e.return_from', [StockEntry::FROM_STAFF, StockEntry::FROM_DEPARTMENT])))
            ->groupBy('d.id', 'd.name', 'c.id', 'c.name', 'c.sort_order', 'v.id', 'v.size', 'v.sort_order', 'i.id', 'i.name', 'u.id', 'u.code')
            ->select(['d.id as dept_id', 'd.name as dept_name', 'c.id as category_id', 'c.name as category_name', 'v.id as variant_id', 'v.size', 'i.name as item_name', 'u.code as unit'])
            ->selectRaw("SUM(CASE WHEN e.type = '{$issue}' THEN ".self::L.'.base_qty ELSE 0 END) AS given')
            ->selectRaw("SUM(CASE WHEN e.type = '{$issue}' THEN 0 ELSE ".self::L.'.base_qty END) AS back')
            ->selectRaw("SUM(CASE WHEN e.type = '{$issue}' THEN ".self::L.'.cost_amount ELSE -'.self::L.'.cost_amount END) AS value')
            ->orderByRaw('d.id IS NULL')->orderBy('d.name')->orderBy('c.sort_order')->orderBy('c.name')->orderBy('i.name')->orderBy('v.sort_order')
            ->toBase()->get();

        $types = [StockEntry::ISSUE, 'return:'.StockEntry::FROM_STAFF, 'return:'.StockEntry::FROM_DEPARTMENT];
        $out = [];
        $total = '0.00';
        $byCategory = [];
        $departments = $rows->groupBy(fn ($r) => (string) ($r->dept_id ?? 0));
        foreach ($departments as $deptKey => $group) {
            $dept = $group->first()->dept_name ?? __('No department (given to staff)');
            $out[] = $this->heading($dept);
            $sub = '0.00';
            foreach ($group as $r) {
                $value = $this->money($r->value);
                $sub = bcadd($sub, $value, 2);
                $category = $r->category_name ?? __('No category');
                $byCategory[$category] = bcadd($byCategory[$category] ?? '0', $value, 2);
                $out[] = $this->row([$this->label($r->item_name, $r->size), $category, $r->unit, $this->qty($r->given), $this->qty($r->back), bcsub($this->qty($r->given), $this->qty($r->back), 3), $value], [
                    'src' => 'lines', 'types' => $types, 'dept' => (int) $deptKey, 'variant' => (int) $r->variant_id,
                    'title' => __(':item used by :dept', ['item' => $this->label($r->item_name, $r->size), 'dept' => $dept]),
                ]);
            }
            $total = bcadd($total, $sub, 2);
            $out[] = $this->subtotal([__('Total for :name', ['name' => $dept]), null, null, null, null, null, $sub], [
                'src' => 'lines', 'types' => $types, 'dept' => (int) $deptKey, 'title' => __('Used by :dept', ['dept' => $dept]),
            ]);
        }

        if ($out !== []) {
            // Every department together, a category at a time (money only).
            $out[] = $this->heading(__('All departments, by category'), true);
            foreach ($byCategory as $category => $value) {
                $out[] = $this->row([$category, null, null, null, null, null, $value], null, null, 'row', null, true);
            }
            $out[] = $this->total([__('Total'), null, null, null, null, null, $total], ['src' => 'lines', 'types' => $types, 'title' => __('Everything used')]);
        }

        return [
            'title' => __('What each department used'),
            'period' => $this->between($f),
            'columns' => [$this->col(__('Item')), $this->col(__('Category')), $this->col(__('Unit')), $this->col(__('Given'), 'qty'), $this->col(__('Came back'), 'qty'), $this->col(__('Used'), 'qty'), $this->col(__('Value used'), 'money')],
            'rows' => $out,
            'summary' => [
                $this->tile(__('Departments'), (string) $departments->count(), 'num', note: __('Departments that used things between the dates.')),
                $this->tile(__('Value used'), $total, 'money', note: __('What the things used cost.')),
            ],
            'empty' => __('No department was given anything in these dates.'),
            'note' => __('Used is what was given, less what came back.'),
            'money_note' => __('Value is at average cost.'),
        ];
    }

    /** @param array<string, mixed> $f @return array<string, mixed> */
    private function damaged(array $f): array
    {
        $rows = $this->lineBase($f)
            ->leftJoin('lookups as r', 'r.id', '=', self::L.'.reason_id')
            ->where('e.type', StockEntry::WRITEOFF)
            ->groupBy('r.id', 'r.name', 'r.sort_order', 'v.id', 'v.size', 'v.sort_order', 'i.id', 'i.name', 'u.id', 'u.code')
            ->select(['r.id as reason_id', 'r.name as reason_name', 'v.id as variant_id', 'v.size', 'i.name as item_name', 'u.code as unit'])
            ->selectRaw('COUNT(DISTINCT e.id) AS times, SUM('.self::L.'.base_qty) AS qty, SUM('.self::L.'.cost_amount) AS value')
            ->orderByRaw('r.id IS NULL')->orderBy('r.sort_order')->orderBy('r.name')->orderBy('i.name')->orderBy('v.sort_order')
            ->toBase()->get();

        $lost = StockLoan::query()
            ->join('item_variants as v', 'v.id', '=', 'stock_loans.item_variant_id')
            ->join('items as i', 'i.id', '=', 'v.item_id')
            ->join('units as u', 'u.id', '=', 'i.unit_id')
            ->where('stock_loans.status', StockLoan::LOST)
            ->whereDate('stock_loans.closed_at', '>=', $f['from'])->whereDate('stock_loans.closed_at', '<=', $f['to'])
            ->when($f['store'] !== null, fn ($q) => $q->where('stock_loans.store_id', $f['store']))
            ->when($f['category'] !== null, fn ($q) => $q->where('i.category_id', $f['category']))
            ->groupBy('v.id', 'v.size', 'v.sort_order', 'i.id', 'i.name', 'u.id', 'u.code')
            ->select(['v.id as variant_id', 'v.size', 'i.name as item_name', 'u.code as unit'])
            ->selectRaw('COUNT(*) AS times, SUM(stock_loans.qty_out - stock_loans.qty_returned) AS qty, SUM(ROUND((stock_loans.qty_out - stock_loans.qty_returned) * stock_loans.unit_cost, 2)) AS value')
            ->orderBy('i.name')->orderBy('v.sort_order')
            ->toBase()->get();

        $out = [];
        $total = '0.00';
        foreach ($rows->groupBy(fn ($r) => (string) ($r->reason_id ?? 0)) as $reasonKey => $group) {
            $reason = $group->first()->reason_name ?? __('No reason given');
            $out[] = $this->heading($reason);
            $sub = '0.00';
            foreach ($group as $r) {
                $sub = bcadd($sub, $this->money($r->value), 2);
                $out[] = $this->row([$this->label($r->item_name, $r->size), $r->unit, (string) (int) $r->times, $this->qty($r->qty), $this->money($r->value)], [
                    'src' => 'lines', 'types' => [StockEntry::WRITEOFF], 'reason' => (int) $reasonKey, 'variant' => (int) $r->variant_id,
                    'title' => $reason.' · '.$this->label($r->item_name, $r->size),
                ]);
            }
            $total = bcadd($total, $sub, 2);
            $out[] = $this->subtotal([__('Total for :name', ['name' => $reason]), null, null, null, $sub], [
                'src' => 'lines', 'types' => [StockEntry::WRITEOFF], 'reason' => (int) $reasonKey, 'title' => $reason,
            ]);
        }

        if ($lost->isNotEmpty()) {
            $label = __('Lost while out with staff');
            $out[] = $this->heading($label);
            $sub = '0.00';
            foreach ($lost as $r) {
                $sub = bcadd($sub, $this->money($r->value), 2);
                $out[] = $this->row([$this->label($r->item_name, $r->size), $r->unit, (string) (int) $r->times, $this->qty($r->qty), $this->money($r->value)], [
                    'src' => 'lost', 'variant' => (int) $r->variant_id, 'title' => $label.' · '.$this->label($r->item_name, $r->size),
                ]);
            }
            $total = bcadd($total, $sub, 2);
            $out[] = $this->subtotal([__('Total for :name', ['name' => $label]), null, null, null, $sub], ['src' => 'lost', 'title' => $label]);
        }

        $times = (int) $this->lineBase($f)->where('e.type', StockEntry::WRITEOFF)->toBase()->distinct()->count('e.id');
        if ($out !== []) {
            $out[] = $this->total([__('Total'), null, null, null, $total]);
        }

        $waiting = StockEntry::query()->where('type', StockEntry::WRITEOFF)->where('status', StockEntry::PENDING)
            ->whereBetween('entry_date', [$f['from'], $f['to']])
            ->when($f['store'] !== null, fn ($q) => $q->where('store_id', $f['store']))
            ->count();

        return [
            'title' => __('Damaged or lost'),
            'period' => $this->between($f),
            'columns' => [$this->col(__('Item')), $this->col(__('Unit')), $this->col(__('Times'), 'num'), $this->col(__('Quantity'), 'qty'), $this->col(__('Value lost'), 'money')],
            'rows' => $out,
            'summary' => [
                $this->tile(__('Entries'), (string) $times, 'num', note: __('Damaged or lost entries between the dates.')),
                $this->tile(__('Value lost'), $total, 'money', note: __('What the damaged or lost things cost.')),
                $this->tile(__('Waiting to be passed'), (string) $waiting, 'num', note: __('Entries still waiting for a senior to pass. Not in the table.')),
            ],
            'empty' => __('Nothing was marked damaged or lost in these dates.'),
            'note' => $waiting > 0 ? __('Entries still waiting to be passed are not counted until they are passed.') : null,
            'money_note' => __('Value is at average cost.'),
        ];
    }

    /** @param array<string, mixed> $f @return array<string, mixed> */
    private function idle(array $f): array
    {
        $days = $f['days'];
        $cutoff = Carbon::parse($f['to'])->subDays($days)->toDateString();

        $rows = $this->movementBase($f)
            ->where(self::M.'.moved_on', '<=', $f['to'])
            ->groupBy('c.id', 'c.name', 'v.id', 'v.size', 'v.sort_order', 'i.id', 'i.name', 'u.id', 'u.code', 's.id', 's.name')
            ->havingRaw('SUM('.self::M.'.qty) > 0')
            ->havingRaw('MAX('.self::M.'.moved_on) <= ?', [$cutoff])
            ->select(['c.name as category_name', 'v.id as variant_id', 'v.size', 'i.name as item_name', 'u.code as unit', 's.id as store_id', 's.name as store_name'])
            ->selectRaw('SUM('.self::M.'.qty) AS qty, SUM('.self::M.'.value) AS value, MAX('.self::M.'.moved_on) AS last_moved')
            ->orderBy('last_moved')->orderBy('i.name')->orderBy('v.sort_order')
            ->toBase()->get();

        $out = [];
        $total = '0.00';
        $asOn = Carbon::parse($f['to']);
        foreach ($rows as $r) {
            $total = bcadd($total, $this->money($r->value), 2);
            $last = Carbon::parse((string) $r->last_moved);
            $out[] = $this->row([$this->label($r->item_name, $r->size), $r->category_name ?? '—', $r->store_name, $this->qty($r->qty), $r->unit, $last->format('d/m/Y'), (string) (int) $last->diffInDays($asOn), $this->money($r->value)], [
                'src' => 'moves', 'variant' => (int) $r->variant_id, 'store' => (int) $r->store_id, 'upto' => true,
                'title' => __(':item in :store', ['item' => $this->label($r->item_name, $r->size), 'store' => $r->store_name]),
            ]);
        }

        if ($out !== []) {
            $out[] = $this->total([__('Total'), null, null, null, null, null, null, $total]);
        }

        return [
            'title' => __('Not moved in :days days', ['days' => $days]),
            'period' => __('As on :date', ['date' => $this->dmy($f['to'])]),
            'columns' => [$this->col(__('Item')), $this->col(__('Category')), $this->col(__('Store')), $this->col(__('In stock'), 'qty'), $this->col(__('Unit')), $this->col(__('Last moved'), 'date'), $this->col(__('Days'), 'num'), $this->col(__('Value'), 'money')],
            'rows' => $out,
            'summary' => [
                $this->tile(__('Item lines not moved'), (string) $rows->count(), 'num', note: __('Item sizes in stock that nobody moved lately.')),
                $this->tile(__('Value sitting idle'), $total, 'money', note: __('What this unmoved stock cost.')),
            ],
            'empty' => __('Everything in stock has moved in the last :days days.', ['days' => $days]),
            'note' => __('Things still in stock that nobody has taken out or brought in for :days days or more.', ['days' => $days]),
        ];
    }

    /** @param array<string, mixed> $f @return array<string, mixed> */
    private function loans(array $f): array
    {
        $today = Carbon::today();
        $rows = StockLoan::query()
            ->where('stock_loans.status', StockLoan::OPEN)
            ->join('stock_entries as e', 'e.id', '=', 'stock_loans.stock_entry_id')
            ->join('item_variants as v', 'v.id', '=', 'stock_loans.item_variant_id')
            ->join('items as i', 'i.id', '=', 'v.item_id')
            ->join('units as u', 'u.id', '=', 'i.unit_id')
            ->leftJoin('lookups as d', 'd.id', '=', 'stock_loans.department_id')
            ->leftJoin('staff as st', 'st.id', '=', 'stock_loans.staff_id')
            ->when($f['store'] !== null, fn ($q) => $q->where('stock_loans.store_id', $f['store']))
            ->when($f['category'] !== null, fn ($q) => $q->where('i.category_id', $f['category']))
            ->select(['stock_loans.id', 'stock_loans.issued_on', 'stock_loans.due_back_date', 'stock_loans.qty_out', 'stock_loans.qty_returned', 'stock_loans.unit_cost',
                'e.number', 'd.id as dept_id', 'd.name as dept_name', 'st.id as staff_id', 'v.size', 'i.name as item_name', 'u.code as unit'])
            ->selectRaw($this->staffNameSql().' AS staff_name')
            ->orderByRaw('st.id IS NULL')->orderBy('staff_name')->orderBy('d.name')
            ->orderByRaw('stock_loans.due_back_date IS NULL')->orderBy('stock_loans.due_back_date')->orderBy('stock_loans.id')
            ->toBase()->get();

        $out = [];
        $total = '0.00';
        $shownTotal = '0.00';
        $late = 0;
        // "Late" picked: only the things its figure counts, totals over them alone.
        $onlyLate = $f['card'] === 'late';
        $groups = $rows->groupBy(fn ($r) => ($r->staff_id ?? 0).':'.($r->dept_id ?? 0));
        foreach ($groups as $group) {
            $first = $group->first();
            $who = $this->holder($first->dept_name, $first->staff_name);
            $lines = [];
            $sub = '0.00';
            foreach ($group as $r) {
                $still = bcsub((string) $r->qty_out, (string) $r->qty_returned, 3);
                $value = $this->round2(bcmul($still, (string) $r->unit_cost, 6));
                $total = bcadd($total, $value, 2);
                $due = $r->due_back_date !== null ? Carbon::parse((string) $r->due_back_date) : null;
                $daysLate = $due !== null && $due->lt($today) ? (int) $due->diffInDays($today) : null;
                $late += $daysLate !== null ? 1 : 0;
                if ($onlyLate && $daysLate === null) {
                    continue;
                }
                $sub = bcadd($sub, $value, 2);
                $lines[] = $this->row(
                    [$this->label($r->item_name, $r->size), $r->unit, $this->dmy((string) $r->issued_on), $due?->format('d/m/Y'), $still, $daysLate !== null ? (string) $daysLate : null, $value],
                    ['src' => 'loan', 'loan' => (int) $r->id, 'title' => __(':item with :who', ['item' => $this->label($r->item_name, $r->size), 'who' => $who])],
                    $daysLate !== null ? 'danger' : null,
                );
            }
            if ($lines === []) {
                continue;
            }
            $shownTotal = bcadd($shownTotal, $sub, 2);
            $out[] = $this->heading($who);
            array_push($out, ...$lines);
            $out[] = $this->subtotal([__('Total for :name', ['name' => $who]), null, null, null, null, null, $sub]);
        }

        if ($out !== []) {
            $out[] = $this->total([__('Total'), null, null, null, null, null, $shownTotal]);
        }

        return [
            'title' => $onlyLate ? __('Still out with staff').' — '.__('Late') : __('Still out with staff'),
            'period' => __('Today, :date', ['date' => $today->format('d/m/Y')]),
            'columns' => [$this->col(__('Item')), $this->col(__('Unit')), $this->col(__('Given on'), 'date'), $this->col(__('Due back'), 'date'), $this->col(__('Still out'), 'qty'), $this->col(__('Days late'), 'num'), $this->col(__('Value'), 'money')],
            'rows' => $out,
            'summary' => [
                $this->tile(__('Things still out'), (string) $rows->count(), 'num', note: __('Lent things not yet brought back.')),
                $this->tile(__('Late'), (string) $late, 'num', note: __('Still out after their due-back date.'), card: 'late'),
                $this->tile(__('Value still out'), $total, 'money', note: __('What the things still out cost.')),
            ],
            'empty' => $onlyLate
                ? __('Nothing under :card for these filters.', ['card' => __('Late')])
                : __('Nothing is out with staff. Everything that comes back has come back.'),
            'note' => __('Only things that come back (lab and sports things) are listed. Late ones are marked.'),
        ];
    }

    // ================================================================ what is behind a figure

    /**
     * The entries behind a row or a total, newest first, for the drawer -
     * at most BEHIND_LIMIT, with a link to All entries for the rest.
     *
     * @param  array<string, mixed>  $drill  a row's `drill`, as the browser sent it back
     * @param  array{from: string, to: string, store?: ?int, category?: ?int}  $filters
     * @return array{title: string, rows: list<array{entry_id: int, date: string, number: string, kind: string, who: string, item: string, qty: string, unit: string, amount: ?string}>, more: bool, link: string}
     */
    public function behind(array $drill, array $filters, bool $withValue): array
    {
        $f = $this->normalise($filters);
        $d = $this->cleanDrill($drill);

        $query = match ($d['src']) {
            'moves' => $this->movesBehind($d, $f),
            'loan' => $this->loanBehind($d),
            'lost' => $this->lostBehind($d, $f),
            default => $this->linesBehind($d, $f),
        };

        $found = $query->limit(self::BEHIND_LIMIT + 1)->toBase()->get();

        $rows = [];
        foreach ($found->take(self::BEHIND_LIMIT) as $r) {
            $qty = $this->qty($r->qty);
            $isIn = bccomp($qty, '0', 3) >= 0;
            $rows[] = [
                'entry_id' => (int) $r->entry_id,
                'date' => $this->dmy((string) $r->on_date),
                'number' => (string) $r->number,
                'kind' => $this->kind($r),
                'who' => $this->party($r, $isIn),
                'item' => $this->label((string) $r->item_name, (string) $r->size),
                'qty' => $qty,
                'unit' => (string) $r->unit,
                'amount' => $withValue ? $this->money($r->amount) : null,
            ];
        }

        // All entries filters by kind, store and dates (not by item or person).
        $types = array_values(array_unique(array_map(fn (string $t) => explode(':', $t)[0], $d['types'])));
        $link = in_array($d['src'], ['moves', 'loan', 'lost'], true)
            ? route('inventory.entries', array_filter(['period' => 'all', 'store' => $d['store'] ?? $f['store']]))
            : route('inventory.entries', array_filter([
                'period' => 'custom', 'from' => $f['from'], 'to' => $f['to'],
                'type' => count($types) === 1 ? $types[0] : null,
                'store' => $f['store'],
            ]));

        return ['title' => $d['title'], 'rows' => $rows, 'more' => $found->count() > self::BEHIND_LIMIT, 'link' => $link];
    }

    /**
     * @param  array<string, mixed>  $d
     * @param  array<string, mixed>  $f
     * @return Builder<StockEntryLine>
     */
    private function linesBehind(array $d, array $f): Builder
    {
        $q = $this->withParties($this->lineBase($f))
            ->where(function ($w) use ($d) {
                foreach ($d['types'] as $type) {
                    [$kind, $from] = array_pad(explode(':', $type), 2, null);
                    $w->orWhere(fn ($t) => $t->where('e.type', $kind)->when($from !== null, fn ($r) => $r->where('e.return_from', $from)));
                }
            })
            ->when($d['pay'] !== null, fn ($q) => $q->where('e.payment', $d['pay']))
            ->when($d['vendor'] !== null, fn ($q) => $d['vendor'] === 0 ? $q->whereNull('e.vendor_ledger_id') : $q->where('e.vendor_ledger_id', $d['vendor']))
            ->when($d['dept'] !== null, fn ($q) => $d['dept'] === 0 ? $q->whereNull('e.department_id') : $q->where('e.department_id', $d['dept']))
            ->when($d['staff'] !== null, fn ($q) => $d['staff'] === 0 ? $q->whereNull('e.staff_id') : $q->where('e.staff_id', $d['staff']))
            ->when($d['reason'] !== null, fn ($q) => $d['reason'] === 0 ? $q->whereNull(self::L.'.reason_id') : $q->where(self::L.'.reason_id', $d['reason']))
            ->when($d['variant'] !== null, fn ($q) => $q->where(self::L.'.item_variant_id', $d['variant']));

        return $q->addSelect(['e.entry_date as on_date', 'v.size', 'i.name as item_name', 'u.code as unit'])
            ->selectRaw('CASE WHEN e.type IN (?, ?) OR (e.type = ? AND e.return_from <> ?) THEN '.self::L.'.base_qty ELSE -'.self::L.'.base_qty END AS qty', [StockEntry::RECEIVE, StockEntry::OPENING, StockEntry::RETURN, StockEntry::FROM_VENDOR])
            ->selectRaw('CASE WHEN e.type IN (?, ?) THEN '.self::L.'.cost_amount ELSE '.self::L.'.amount END AS amount', [StockEntry::ISSUE, StockEntry::WRITEOFF])
            ->orderByDesc('e.entry_date')->orderByDesc('e.id')->orderBy(self::L.'.sort_order');
    }

    /**
     * @param  array<string, mixed>  $d
     * @param  array<string, mixed>  $f
     * @return Builder<StockMovement>
     */
    private function movesBehind(array $d, array $f): Builder
    {
        return $this->withParties(StockMovement::query()
            ->join('stock_entries as e', 'e.id', '=', self::M.'.stock_entry_id')
            ->join('item_variants as v', 'v.id', '=', self::M.'.item_variant_id')
            ->join('items as i', 'i.id', '=', 'v.item_id')
            ->join('units as u', 'u.id', '=', 'i.unit_id'))
            ->when($d['variant'] !== null, fn ($q) => $q->where(self::M.'.item_variant_id', $d['variant']))
            ->when(($d['store'] ?? null) !== null, fn ($q) => $q->where(self::M.'.store_id', $d['store']))
            ->when($d['upto'], fn ($q) => $q->where(self::M.'.moved_on', '<=', $f['to']))
            ->addSelect([self::M.'.moved_on as on_date', self::M.'.qty', self::M.'.value as amount', 'v.size', 'i.name as item_name', 'u.code as unit'])
            ->orderByDesc(self::M.'.moved_on')->orderByDesc(self::M.'.id');
    }

    /**
     * The Stock out that opened a loan, and every return against it.
     *
     * @param  array<string, mixed>  $d
     * @return Builder<StockEntryLine>
     */
    private function loanBehind(array $d): Builder
    {
        $loan = StockLoan::query()->find($d['loan']);

        return $this->withParties(StockEntryLine::query()
            ->join('stock_entries as e', 'e.id', '=', self::L.'.stock_entry_id')
            ->join('item_variants as v', 'v.id', '=', self::L.'.item_variant_id')
            ->join('items as i', 'i.id', '=', 'v.item_id')
            ->join('units as u', 'u.id', '=', 'i.unit_id'))
            ->where(fn ($w) => $w->where(self::L.'.id', $loan?->stock_entry_line_id ?? 0)->orWhere(self::L.'.stock_loan_id', $loan?->id ?? 0))
            ->addSelect(['e.entry_date as on_date', 'v.size', 'i.name as item_name', 'u.code as unit', self::L.'.cost_amount as amount'])
            ->selectRaw('CASE WHEN e.type = ? THEN -'.self::L.'.base_qty ELSE '.self::L.'.base_qty END AS qty', [StockEntry::ISSUE])
            ->orderByDesc('e.entry_date')->orderByDesc('e.id');
    }

    /**
     * The Stock outs whose loans were closed as lost in the dates.
     *
     * @param  array<string, mixed>  $d
     * @param  array<string, mixed>  $f
     * @return Builder<StockLoan>
     */
    private function lostBehind(array $d, array $f): Builder
    {
        return $this->withParties(StockLoan::query()
            ->join('stock_entries as e', 'e.id', '=', 'stock_loans.stock_entry_id')
            ->join('item_variants as v', 'v.id', '=', 'stock_loans.item_variant_id')
            ->join('items as i', 'i.id', '=', 'v.item_id')
            ->join('units as u', 'u.id', '=', 'i.unit_id'))
            ->where('stock_loans.status', StockLoan::LOST)
            ->whereDate('stock_loans.closed_at', '>=', $f['from'])->whereDate('stock_loans.closed_at', '<=', $f['to'])
            ->when($f['store'] !== null, fn ($q) => $q->where('stock_loans.store_id', $f['store']))
            ->when($f['category'] !== null, fn ($q) => $q->where('i.category_id', $f['category']))
            ->when($d['variant'] !== null, fn ($q) => $q->where('stock_loans.item_variant_id', $d['variant']))
            ->addSelect(['stock_loans.closed_at as on_date', 'v.size', 'i.name as item_name', 'u.code as unit'])
            ->selectRaw('-(stock_loans.qty_out - stock_loans.qty_returned) AS qty, ROUND((stock_loans.qty_out - stock_loans.qty_returned) * stock_loans.unit_cost, 2) AS amount')
            ->orderByDesc('stock_loans.closed_at');
    }

    // ================================================================ building blocks

    /**
     * Posted entry lines in the dates, with their item, unit and category.
     *
     * @param  array<string, mixed>  $f
     * @return Builder<StockEntryLine>
     */
    private function lineBase(array $f): Builder
    {
        return StockEntryLine::query()
            ->join('stock_entries as e', 'e.id', '=', self::L.'.stock_entry_id')
            ->join('item_variants as v', 'v.id', '=', self::L.'.item_variant_id')
            ->join('items as i', 'i.id', '=', 'v.item_id')
            ->join('units as u', 'u.id', '=', 'i.unit_id')
            ->leftJoin('item_categories as c', 'c.id', '=', 'i.category_id')
            ->where('e.status', StockEntry::POSTED)
            ->whereBetween('e.entry_date', [$f['from'], $f['to']])
            ->when($f['store'] !== null, fn ($q) => $q->where('e.store_id', $f['store']))
            ->when($f['category'] !== null, fn ($q) => $q->where('i.category_id', $f['category']));
    }

    /**
     * Movements with their item, unit, category and store - no date yet.
     *
     * @param  array<string, mixed>  $f
     * @return Builder<StockMovement>
     */
    private function movementBase(array $f): Builder
    {
        return StockMovement::query()
            ->join('item_variants as v', 'v.id', '=', self::M.'.item_variant_id')
            ->join('items as i', 'i.id', '=', 'v.item_id')
            ->join('units as u', 'u.id', '=', 'i.unit_id')
            ->leftJoin('item_categories as c', 'c.id', '=', 'i.category_id')
            ->join('stores as s', 's.id', '=', self::M.'.store_id')
            ->when($f['store'] !== null, fn ($q) => $q->where(self::M.'.store_id', $f['store']))
            ->when($f['category'] !== null, fn ($q) => $q->where('i.category_id', $f['category']));
    }

    /**
     * The department and member of staff on an entry (`e`).
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function withPeople(Builder $query): Builder
    {
        return $query
            ->leftJoin('lookups as d', 'd.id', '=', 'e.department_id')
            ->leftJoin('staff as st', 'st.id', '=', 'e.staff_id');
    }

    /**
     * Everything party() and kind() read about an entry (`e`): its kind,
     * number, shop, department, staff, student, stores and what it corrects.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function withParties(Builder $query): Builder
    {
        return $this->withPeople($query)
            ->leftJoin('ledgers as vl', 'vl.id', '=', 'e.vendor_ledger_id')
            ->leftJoin('students as sd', 'sd.id', '=', 'e.student_id')
            ->leftJoin('stores as fs', 'fs.id', '=', 'e.store_id')
            ->leftJoin('stores as ts', 'ts.id', '=', 'e.to_store_id')
            ->leftJoin('stock_entries as ro', 'ro.id', '=', 'e.reversal_of_id')
            ->addSelect(['e.id as entry_id', 'e.number', 'e.type', 'e.payment', 'e.return_from', 'vl.name as vendor_name', 'd.name as dept_name',
                'sd.admission_no', 'fs.name as from_store', 'ts.name as to_store', 'ro.number as corrects'])
            ->selectRaw($this->staffNameSql().' AS staff_name')
            ->selectRaw("CONCAT_WS(' ', sd.first_name, NULLIF(sd.middle_name, ''), sd.last_name) AS student_name");
    }

    private function staffNameSql(): string
    {
        return "CONCAT_WS(' ', st.first_name, NULLIF(st.middle_name, ''), st.last_name)";
    }

    /** What happened, in plain words - StockEntry::typeLabel() without loading the entry. */
    private function kind(stdClass $r): string
    {
        return (new StockEntry(['type' => (string) ($r->type ?? ''), 'payment' => $r->payment ?? null]))->typeLabel();
    }

    /** Who the entry was with - the same words as All entries. */
    private function party(stdClass $r, bool $isIn): string
    {
        $student = $r->student_name ?? null;
        if ($student !== null && ($r->admission_no ?? null) !== null) {
            $student .= ' ('.$r->admission_no.')';
        }
        $staff = $r->staff_name !== null && trim((string) $r->staff_name) !== '' ? (string) $r->staff_name : null;

        return match ($r->type ?? null) {
            StockEntry::RECEIVE => $r->vendor_name ?? __('No shop (cash)'),
            StockEntry::ISSUE => $this->holder($r->dept_name, $staff),
            StockEntry::TRANSFER => $isIn ? __('From :store', ['store' => $r->from_store]) : __('To :store', ['store' => $r->to_store]),
            StockEntry::OPENING => __('Already in the store'),
            StockEntry::SALE => $student ?? '—',
            StockEntry::RETURN => match ($r->return_from) {
                StockEntry::FROM_VENDOR => __('Back to :vendor', ['vendor' => $r->vendor_name ?? __('the shop')]),
                StockEntry::FROM_STUDENT => __('From :name', ['name' => $student ?? __('a student')]),
                default => __('From :name', ['name' => $this->holder($r->dept_name, $staff)]),
            },
            StockEntry::WRITEOFF => __('Damaged or lost'),
            StockEntry::ADJUSTMENT => __('Stock count'),
            StockEntry::REVERSAL => __('Corrects :number', ['number' => $r->corrects ?? '—']),
            default => '—',
        };
    }

    /** "Science lab · Asha Rao", or whichever of the two is there. */
    private function holder(?string $department, ?string $staff): string
    {
        $staff = $staff !== null && trim($staff) !== '' ? trim($staff) : null;

        return match (true) {
            $department !== null && $staff !== null => $department.' · '.$staff,
            $department !== null => $department,
            $staff !== null => $staff,
            default => __('Not named'),
        };
    }

    /**
     * The filters, made safe: dates in order, ids or null.
     *
     * @param  array<string, mixed>  $filters
     * @return array{from: string, to: string, store: ?int, category: ?int, item: ?int, variant: ?int, days: int}
     */
    private function normalise(array $filters): array
    {
        $date = function (mixed $v, string $fallback): string {
            return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && strtotime($v) !== false ? $v : $fallback;
        };
        $id = fn (mixed $v): ?int => is_int($v) || (is_string($v) && ctype_digit($v)) ? (int) $v : null;

        $from = $date($filters['from'] ?? null, Carbon::today()->startOfMonth()->toDateString());
        $to = $date($filters['to'] ?? null, Carbon::today()->toDateString());
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $days = (int) ($filters['days'] ?? self::IDLE_DAYS[0]);

        return [
            'from' => $from,
            'to' => $to,
            'store' => $id($filters['store'] ?? null),
            'category' => $id($filters['category'] ?? null),
            'item' => $id($filters['item'] ?? null),
            'variant' => $id($filters['variant'] ?? null),
            'days' => in_array($days, self::IDLE_DAYS, true) ? $days : self::IDLE_DAYS[0],
            // A tile picked above the table (owner, 2026-12-13; CARDS).
            'card' => is_string($filters['card'] ?? null) ? $filters['card'] : '',
        ];
    }

    /**
     * A drill as the browser sent it back: only the keys we know, ids as
     * ints, kinds from the list. Nothing in it is trusted.
     *
     * @param  array<string, mixed>  $drill
     * @return array{src: string, types: list<string>, pay: ?string, vendor: ?int, dept: ?int, staff: ?int, reason: ?int, variant: ?int, store: ?int, loan: ?int, upto: bool, title: string}
     */
    private function cleanDrill(array $drill): array
    {
        $int = fn (string $k): ?int => isset($drill[$k]) && is_numeric($drill[$k]) ? max(0, (int) $drill[$k]) : null;
        $types = array_values(array_intersect(array_map('strval', (array) ($drill['types'] ?? [])), self::DRILL_TYPES));
        $pays = [StockEntry::PAY_NOW, StockEntry::PAY_FEE_DUES, StockEntry::PAY_FEES_PAID, StockEntry::PAY_EXCHANGE];
        $src = in_array($drill['src'] ?? null, ['lines', 'moves', 'loan', 'lost'], true) ? (string) $drill['src'] : 'lines';

        return [
            'src' => $src,
            // A lines drill always names its kinds; with none, it shows nothing rather than everything.
            'types' => $types === [] ? ['none'] : $types,
            'pay' => in_array($drill['pay'] ?? null, $pays, true) ? (string) $drill['pay'] : null,
            'vendor' => $int('vendor'),
            'dept' => $int('dept'),
            'staff' => $int('staff'),
            'reason' => $int('reason'),
            'variant' => $int('variant'),
            'store' => $int('store'),
            'loan' => $int('loan'),
            'upto' => (bool) ($drill['upto'] ?? false),
            'title' => mb_substr(trim((string) ($drill['title'] ?? '')), 0, 150) ?: __('Entries'),
        ];
    }

    /**
     * Money columns, money tiles and money-only rows taken out - for someone
     * without inventory.reports. A subtotal or total left with nothing but
     * its label goes too.
     *
     * @param  array<string, mixed>  $table
     * @return array<string, mixed>
     */
    private function withoutMoney(array $table): array
    {
        $keep = array_keys(array_filter($table['columns'], fn (array $c) => $c['type'] !== 'money'));

        $rows = [];
        foreach ($table['rows'] as $row) {
            if ($row['money_only']) {
                continue;
            }
            $cells = array_values(array_map(fn (int $i) => $row['cells'][$i] ?? null, $keep));
            if (in_array($row['kind'], ['subtotal', 'total'], true) && array_filter(array_slice($cells, 1), fn ($c) => $c !== null && $c !== '') === []) {
                continue;
            }
            $row['cells'] = $cells;
            $rows[] = $row;
        }

        $table['columns'] = array_values(array_map(fn (int $i) => $table['columns'][$i], $keep));
        $table['rows'] = $rows;
        $table['summary'] = array_values(array_filter($table['summary'], fn (array $t) => $t['type'] !== 'money'));

        return $table;
    }

    /** @return array{label: string, align: string, type: string} */
    private function col(string $label, string $type = 'text'): array
    {
        return ['label' => $label, 'align' => in_array($type, ['qty', 'money', 'num'], true) ? 'right' : 'left', 'type' => $type];
    }

    /**
     * @param  list<?string>  $cells
     * @param  array<string, mixed>|null  $drill
     * @return array{kind: string, cells: list<?string>, drill: ?array<string, mixed>, tone: ?string, link: ?string, money_only: bool}
     */
    private function row(array $cells, ?array $drill = null, ?string $tone = null, string $kind = 'row', ?string $link = null, bool $moneyOnly = false): array
    {
        return ['kind' => $kind, 'cells' => $cells, 'drill' => $drill, 'tone' => $tone, 'link' => $link, 'money_only' => $moneyOnly];
    }

    /** @return array<string, mixed> */
    private function heading(string $label, bool $moneyOnly = false): array
    {
        return $this->row([$label], null, null, 'heading', null, $moneyOnly);
    }

    /**
     * @param  list<?string>  $cells
     * @param  array<string, mixed>|null  $drill
     * @return array<string, mixed>
     */
    private function subtotal(array $cells, ?array $drill = null): array
    {
        return $this->row($cells, $drill, null, 'subtotal');
    }

    /**
     * @param  list<?string>  $cells
     * @param  array<string, mixed>|null  $drill
     * @return array<string, mixed>
     */
    private function total(array $cells, ?array $drill = null): array
    {
        return $this->row($cells, $drill, null, 'total');
    }

    /**
     * One figure tile. $note says in plain words what it counts (owner,
     * 2026-12-13); $card is its key in CARDS when a click narrows the table.
     *
     * @return array{label: string, value: string, type: string, unit: ?string, note: ?string, card: ?string}
     */
    private function tile(string $label, string $value, string $type, ?string $unit = null, ?string $note = null, ?string $card = null): array
    {
        return ['label' => $label, 'value' => $value, 'type' => $type, 'unit' => $unit, 'note' => $note, 'card' => $card];
    }

    private function label(?string $item, ?string $size): string
    {
        return (string) $item.($size !== null && $size !== '' ? ' · '.$size : '');
    }

    private function qty(mixed $v): string
    {
        return bcadd((string) ($v ?? '0'), '0', 3);
    }

    private function money(mixed $v): string
    {
        return bcadd((string) ($v ?? '0'), '0', 2);
    }

    /** Half up to paise, for a positive figure worked out here (a quantity times a rate). */
    private function round2(string $v): string
    {
        return bcadd($v, bccomp($v, '0', 6) < 0 ? '-0.005' : '0.005', 2);
    }

    private function dmy(string $date): string
    {
        return Carbon::parse($date)->format('d/m/Y');
    }

    /** @param array<string, mixed> $f */
    private function between(array $f): string
    {
        return $f['from'] === $f['to']
            ? __('On :date', ['date' => $this->dmy($f['from'])])
            : __(':from to :to', ['from' => $this->dmy($f['from']), 'to' => $this->dmy($f['to'])]);
    }
}
