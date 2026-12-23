<?php

namespace App\Services\Inventory;

use App\Exceptions\DomainRefusal;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\PurchaseOrderLine;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockEntryLine;
use App\Models\Inventory\Store;
use App\Models\Inventory\Unit;
use App\Models\User;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\VendorService;
use App\Services\DocumentNumberService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Orders to shops (inventory-module.md §6, §11.4; M19-09). On screen and on
 * the printed order these are "Orders to a shop", the vendor is the "Shop",
 * and goods arriving is "Got the goods" - never PO, purchase order, vendor
 * or GRN (§2.1). The Orders screen, the order PDF and Stock in call these
 * methods; nothing else writes purchase_orders or purchase_order_lines.
 *
 * Writing an order:
 *
 *   save($order|null, $data, $user)  make a draft, or change a draft or a
 *                              refused order (a refused one is a draft again)
 *   submit($order, $user)      "Place the order": worth more than the order
 *                              limit in inventory settings and the user may
 *                              not pass orders -> `waiting`; otherwise
 *                              straight to `passed` (approved_* set only when
 *                              it was above the limit - someone passed it)
 *   takeBack($order, $user)    waiting -> draft, to change it
 *   pass($order, $user)        waiting -> passed      (inventory.approve)
 *   refuse($order, $why, $user)  waiting -> refused   (inventory.approve)
 *   markSent($order, $user)    passed -> sent (handed or sent to the shop)
 *   cancel($order, $why, $user)  any open state -> cancelled. After some
 *                              goods came, it means "no more is coming"
 *
 * Goods coming in:
 *
 *   receive($order, $data, $user)  Stock in against the order: locks the
 *                              order, posts StockService::receive() with the
 *                              order's shop and id, then syncReceived() - all
 *                              in one transaction
 *   syncReceived($order)       qty_received of every line, worked out again
 *                              from the posted Stock in entries naming the
 *                              order, and the status from it (passed / sent
 *                              -> part_received -> received, and back when a
 *                              Stock in is corrected - see the listener
 *                              UpdateOrderAfterCorrection)
 *   outstanding($order)        the lines with something still to come
 *
 * Reading: list($filters), waitingCount(), suggest($from, $storeId) (the
 * lines "Order these" fills a new order with - from the low stock list or
 * from What to order).
 *
 * Rules:
 *
 *   - Money decimal(12,2), quantities decimal(12,3), all bcmath.
 *   - A line is a size, a unit (the item's own or a pack of it - its factor
 *     kept as it was that day), how many and a rate per that unit. A line's
 *     amount is qty x rate; the order's total is their sum.
 *   - Goods that came are matched to the order's lines by size, in base
 *     units, in line order (two lines of one size fill the first, then the
 *     second; the last takes anything extra). A size the order does not
 *     have is still taken into stock - it just counts against no line.
 *     More than ordered is allowed (the shop sent extra): qty_received goes
 *     above qty and the line counts as fully come.
 *   - The shop of a Stock in against an order is always the order's shop.
 *   - Numbers: ORD/2026-27/0001, from DocumentNumberService inside the
 *     saving transaction, one series per financial year of the order date,
 *     given when the order is first saved - a draft has its number. Orders
 *     are never deleted, so the series has no gaps.
 */
class PurchaseOrderService
{
    /** Most lines one order takes. */
    private const MAX_LINES = 200;

    /** The document series of orders. */
    private const SERIES = 'INV-ORDER';

    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly StockService $stock,
        private readonly VendorService $vendors,
        private readonly StockListService $stockList,
        private readonly HandoverDueService $dues,
        private readonly InventoryMasterService $masters,
    ) {}

    // ------------------------------------------------------------ rules

    /**
     * The fields of an order - for the Livewire form and an API
     * FormRequest to share.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'order_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'expected_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:order_date'],
            'store_id' => ['required', 'integer'],
            'vendor_ledger_id' => ['required', 'integer'],
            // Multi-company: the school whose accounts the goods go in (StoreCompanies); empty = the default.
            'account_company_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINES],
            'lines.*.item_variant_id' => ['required', 'integer'],
            'lines.*.unit_id' => ['nullable', 'integer'],
            'lines.*.qty' => ['required', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,3'],
            'lines.*.rate' => ['nullable', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
            'lines.*.notes' => ['nullable', 'string', 'max:200'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'vendor_ledger_id.required' => __('Choose the shop you are ordering from.'),
            'order_date.before_or_equal' => __('The order date cannot be in the future.'),
            'expected_on.after_or_equal' => __('The date it should come cannot be before the order date.'),
            'lines.required' => __('Add at least one item.'),
            'lines.min' => __('Add at least one item.'),
            'lines.*.item_variant_id.required' => __('Choose the item.'),
            'lines.*.qty.required' => __('Enter how many.'),
            'lines.*.qty.gt' => __('Enter how many - more than zero.'),
            'lines.*.qty.decimal' => __('Up to 3 digits after the point.'),
            'lines.*.rate.decimal' => __('Rupees and up to two digits of paise.'),
        ];
    }

    // ------------------------------------------------------------ writing

    /**
     * Make a draft order, or change a draft or refused one (which is then a
     * draft again). The lines are replaced as a whole.
     *
     * @param  array<string, mixed>  $data  fields of rules()
     *
     * @throws DomainRefusal
     */
    public function save(?PurchaseOrder $order, array $data, User $user): PurchaseOrder
    {
        $this->mayEnter($user);
        $values = $this->validate($data);

        $store = Store::query()->whereKey((int) $values['store_id'])->where('is_active', true)->first()
            ?? throw DomainRefusal::forField('store_id', __('Choose the store from the list.'));
        $companies = app(StoreCompanies::class);
        $companyId = $companies->stored($values['account_company_id'] ?? null);
        // The shop must be one of that company's vendors.
        $vendorId = $companies->within($companyId, fn () => $this->vendors->vendors()->where('is_active', true)->whereKey((int) $values['vendor_ledger_id'])->value('id'))
            ?? throw DomainRefusal::forField('vendor_ledger_id', __('Choose the shop from the list.'));

        $lines = $this->resolveLines($values['lines']);
        $total = array_reduce($lines, fn (string $sum, array $l) => bcadd($sum, $l['amount'], 2), '0.00');

        return DB::transaction(function () use ($order, $values, $store, $vendorId, $lines, $total, $user, $companyId) {
            $head = [
                'store_id' => $store->id,
                'vendor_ledger_id' => (int) $vendorId,
                'account_company_id' => $companyId,
                'order_date' => $values['order_date'],
                'expected_on' => $values['expected_on'] ?? null,
                'notes' => $this->blank($values['notes'] ?? null),
                'total_amount' => $total,
            ];

            if ($order === null) {
                $order = PurchaseOrder::query()->create([
                    ...$head,
                    'number' => $this->nextNumber((string) $values['order_date']),
                    'status' => PurchaseOrder::DRAFT,
                    'created_by' => $user->id,
                ]);
            } else {
                $order = $this->locked($order);
                if (! $order->isEditable()) {
                    throw new DomainRefusal(__(':number cannot be changed now - it is :status.', ['number' => $order->number, 'status' => mb_strtolower($order->statusLabel())]));
                }

                $order->fill([...$head, 'status' => PurchaseOrder::DRAFT])->save();
                $order->lines()->delete();
            }

            foreach ($lines as $i => $line) {
                PurchaseOrderLine::query()->create([
                    'purchase_order_id' => $order->id,
                    'item_variant_id' => $line['variant']->id,
                    'unit_id' => $line['unit']->id,
                    'qty' => $line['qty'],
                    'factor' => $line['factor'],
                    'base_qty' => $line['base_qty'],
                    'rate' => $line['rate'],
                    'amount' => $line['amount'],
                    'qty_received' => '0.000',
                    'notes' => $line['notes'],
                    'sort_order' => $i,
                ]);
            }

            return $order->refresh();
        });
    }

    /**
     * "Place the order". Above the order limit, from someone who may not
     * pass orders, it waits to be passed; otherwise it is passed now.
     *
     * @throws DomainRefusal
     */
    public function submit(PurchaseOrder $order, User $user): PurchaseOrder
    {
        $this->mayEnter($user);

        $placed = DB::transaction(function () use ($order, $user) {
            $order = $this->locked($order);
            if (! in_array($order->status, [PurchaseOrder::DRAFT, PurchaseOrder::REFUSED], true)) {
                throw new DomainRefusal(__(':number is already placed.', ['number' => $order->number]));
            }
            if (! $order->lines()->exists()) {
                throw new DomainRefusal(__('Add at least one item.'));
            }

            $overLimit = $this->overLimit($order);
            $canPass = $user->can('inventory.approve');

            $order->fill([
                'submitted_by' => $user->id,
                'submitted_at' => now(),
                'refused_by' => null,
                'refused_at' => null,
                'refused_reason' => null,
            ]);

            if ($overLimit && ! $canPass) {
                $order->fill(['status' => PurchaseOrder::WAITING, 'approved_by' => null, 'approved_at' => null]);
            } else {
                $order->fill([
                    'status' => PurchaseOrder::PASSED,
                    // Someone passed it only when it needed passing.
                    'approved_by' => $overLimit ? $user->id : null,
                    'approved_at' => now(),
                ]);
            }
            $order->save();

            return $order;
        });

        // Whoever may pass it hears at once - the bell and the phone
        // (owner, 2026-12-13); never the person who placed it.
        if ($placed->status === PurchaseOrder::WAITING) {
            app(StoreWaitingService::class)->orderWaiting($placed);
        }

        return $placed;
    }

    /** Waiting -> draft, so the writer can change it. */
    public function takeBack(PurchaseOrder $order, User $user): PurchaseOrder
    {
        $this->mayEnter($user);

        return $this->move($order, [PurchaseOrder::WAITING], fn (PurchaseOrder $o) => $o->fill(['status' => PurchaseOrder::DRAFT, 'submitted_by' => null, 'submitted_at' => null]));
    }

    /** Pass an order waiting to be passed. Needs inventory.approve. */
    public function pass(PurchaseOrder $order, User $user): PurchaseOrder
    {
        $this->mayApprove($user);

        return $this->move($order, [PurchaseOrder::WAITING], fn (PurchaseOrder $o) => $o->fill([
            'status' => PurchaseOrder::PASSED, 'approved_by' => $user->id, 'approved_at' => now(),
        ]));
    }

    /** Refuse an order waiting to be passed, saying why. Needs inventory.approve. */
    public function refuse(PurchaseOrder $order, string $reason, User $user): PurchaseOrder
    {
        $this->mayApprove($user);
        $reason = $this->reason($reason, 'reason', __('Say why it is refused.'));

        return $this->move($order, [PurchaseOrder::WAITING], fn (PurchaseOrder $o) => $o->fill([
            'status' => PurchaseOrder::REFUSED, 'refused_by' => $user->id, 'refused_at' => now(), 'refused_reason' => $reason,
        ]));
    }

    /** A passed order went to the shop. */
    public function markSent(PurchaseOrder $order, User $user): PurchaseOrder
    {
        $this->mayEnter($user);

        return $this->move($order, [PurchaseOrder::PASSED], fn (PurchaseOrder $o) => $o->fill([
            'status' => PurchaseOrder::SENT, 'sent_by' => $user->id, 'sent_at' => now(),
        ]));
    }

    /**
     * Cancel an open order, saying why. After some goods came it means no
     * more is coming; what came stays in stock and on the order.
     */
    public function cancel(PurchaseOrder $order, string $reason, User $user): PurchaseOrder
    {
        $this->mayEnter($user);
        $reason = $this->reason($reason, 'reason', __('Say why the order is cancelled.'));

        return $this->move($order, PurchaseOrder::CANCELLABLE, fn (PurchaseOrder $o) => $o->fill([
            'status' => PurchaseOrder::CANCELLED, 'cancelled_by' => $user->id, 'cancelled_at' => now(), 'cancel_reason' => $reason,
        ]));
    }

    // ------------------------------------------------------------ goods in

    /**
     * Stock in against an order ("Got the goods"): the Stock in is posted
     * with the order's shop and id, and the order's lines and status follow
     * - in one transaction, with the order locked, so two people entering
     * goods for one order queue.
     *
     * @param  array<string, mixed>  $data  fields of StockService::rules('receive') (its shop is ignored)
     *
     * @throws DomainRefusal
     */
    public function receive(PurchaseOrder $order, array $data, User $user): StockEntry
    {
        $this->mayEnter($user);

        return DB::transaction(function () use ($order, $data, $user) {
            $order = $this->locked($order);

            if (! $order->isReceivable()) {
                throw new DomainRefusal(match ($order->status) {
                    PurchaseOrder::RECEIVED => __('All goods of :number have already come.', ['number' => $order->number]),
                    PurchaseOrder::CANCELLED => __(':number is cancelled.', ['number' => $order->number]),
                    default => __(':number is not passed yet. Goods can come in once it is passed.', ['number' => $order->number]),
                });
            }

            // The goods post in the order's company, with the order's shop.
            $entry = $this->stock->receive([...$data, 'vendor_ledger_id' => $order->vendor_ledger_id, 'account_company_id' => $order->account_company_id], $user, $order->id);
            $this->syncReceived($order);

            return $entry;
        });
    }

    /**
     * Work out again how much of each line came, from the posted Stock in
     * entries naming the order, and the status from it. Safe to run any
     * number of times; a cancelled order keeps its status.
     */
    public function syncReceived(PurchaseOrder $order): PurchaseOrder
    {
        return DB::transaction(function () use ($order) {
            $order = $this->locked($order);

            /** @var array<int, string> $came variant id => base qty */
            $came = StockEntryLine::query()
                ->join('stock_entries', 'stock_entries.id', '=', 'stock_entry_lines.stock_entry_id')
                ->where('stock_entries.purchase_order_id', $order->id)
                ->where('stock_entries.type', StockEntry::RECEIVE)
                ->where('stock_entries.status', StockEntry::POSTED)
                ->groupBy('stock_entry_lines.item_variant_id')
                ->selectRaw('stock_entry_lines.item_variant_id AS variant_id, SUM(stock_entry_lines.base_qty) AS qty')
                ->toBase()->get()
                ->mapWithKeys(fn ($r) => [(int) $r->variant_id => bcadd((string) $r->qty, '0', 3)])
                ->all();

            $lines = $order->lines()->get();
            $lastOf = $lines->groupBy('item_variant_id')->map(fn ($group) => $group->last()?->id)->all();

            foreach ($lines as $line) {
                $left = $came[$line->item_variant_id] ?? '0.000';
                $take = ($lastOf[$line->item_variant_id] ?? null) === $line->id
                    ? $left
                    : (bccomp($left, (string) $line->base_qty, 3) > 0 ? (string) $line->base_qty : $left);
                $came[$line->item_variant_id] = bcsub($left, $take, 3);

                $line->qty_received = $this->round(bcdiv($take, (string) $line->factor, 6), 3);
                if ($line->isDirty('qty_received')) {
                    $line->save();
                }
            }

            if (in_array($order->status, [...PurchaseOrder::RECEIVABLE, PurchaseOrder::RECEIVED], true)) {
                $all = $lines->every(fn (PurchaseOrderLine $l) => bccomp((string) $l->qty_received, (string) $l->qty, 3) >= 0);
                $some = $lines->contains(fn (PurchaseOrderLine $l) => bccomp((string) $l->qty_received, '0', 3) > 0);

                $order->status = match (true) {
                    $all => PurchaseOrder::RECEIVED,
                    $some => PurchaseOrder::PART_RECEIVED,
                    $order->sent_at !== null => PurchaseOrder::SENT,
                    default => PurchaseOrder::PASSED,
                };
                $order->received_at = $all ? ($order->received_at ?? now()) : null;
                if ($order->isDirty()) {
                    $order->save();
                }
            }

            return $order;
        });
    }

    /**
     * The lines with something still to come, in the unit ordered - what
     * "Got the goods" fills Stock in with. Nothing when goods cannot come
     * in against the order.
     *
     * @return list<array{line: PurchaseOrderLine, due: string}>
     */
    public function outstanding(PurchaseOrder $order): array
    {
        if (! $order->isReceivable()) {
            return [];
        }

        return $order->lines()->with(['variant.item.unit', 'unit'])->get()
            ->map(fn (PurchaseOrderLine $l) => ['line' => $l, 'due' => $l->stillDue()])
            ->filter(fn (array $r) => bccomp($r['due'], '0', 3) > 0)
            ->values()->all();
    }

    // ------------------------------------------------------------ reading

    /**
     * The orders, newest first, filtered.
     *
     * @param  array{status?: string, vendor?: int|null, search?: string}  $filters
     * @return Builder<PurchaseOrder>
     */
    public function list(array $filters = []): Builder
    {
        $status = (string) ($filters['status'] ?? '');
        $search = trim((string) ($filters['search'] ?? ''));

        return PurchaseOrder::query()
            ->with(['vendor:id,name', 'store:id,name', 'creator:id,name'])
            ->withCount('lines')
            ->when(in_array($status, PurchaseOrder::STATUSES, true), fn ($q) => $q->where('status', $status))
            // "Still to come": passed, sent or some came.
            ->when($status === 'open', fn ($q) => $q->whereIn('status', PurchaseOrder::RECEIVABLE))
            ->when(($filters['vendor'] ?? null) !== null, fn ($q) => $q->where('vendor_ledger_id', $filters['vendor']))
            ->when($search !== '', fn ($q) => $q->where('number', 'like', '%'.addcslashes($search, '%_\\').'%'))
            ->orderByDesc('order_date')->orderByDesc('id');
    }

    /** How many orders wait to be passed. */
    public function waitingCount(): int
    {
        return PurchaseOrder::query()->where('status', PurchaseOrder::WAITING)->count();
    }

    /** The order limit from inventory settings ("10000.00"). */
    public function limit(): string
    {
        return bcadd((string) (InventorySetting::current()->getAttribute('order_approval_limit') ?? '10000'), '0', 2);
    }

    /** Whether an order worth this would wait to be passed (by someone who may not pass it). */
    public function needsPassing(string $total): bool
    {
        return bccomp($total, $this->limit(), 2) > 0;
    }

    /**
     * What "Order these" fills a new order with:
     *
     *   low        the sizes running low in the store (at or below "Remind
     *              me below"): enough to bring each to twice that number
     *   shortfall  What to order: what is still to give against paid kits,
     *              less what is in stock. A "size not noted" row is taken
     *              only when its item has one size; others are counted in
     *              `skipped` (the store keeper adds them by hand)
     *
     * Always against one store - the one given, else the default store. A
     * whole-number unit is rounded up.
     *
     * @return array{store_id: int|null, lines: list<array{item_id: int, item_variant_id: int, qty: string}>, skipped: int}
     */
    public function suggest(string $from, ?int $storeId = null): array
    {
        $storeId ??= $this->defaultStoreId();
        $lines = [];
        $skipped = 0;

        if ($from === 'low' && $storeId !== null) {
            $rows = $this->stockList->page(['low' => true, 'store' => $storeId], self::MAX_LINES)->items();
            foreach ($rows as $r) {
                $reorder = (string) ($r['reorder'] ?? '0');
                $want = bcsub(bcmul($reorder, '2', 3), (string) $r['qty'], 3);
                if (bccomp($want, '0', 3) <= 0) {
                    $want = $reorder;
                }
                $lines[] = ['item_id' => (int) $r['item_id'], 'item_variant_id' => (int) $r['variant_id'], 'qty' => $want];
            }
        }

        if ($from === 'shortfall') {
            foreach ($this->dues->duesShortfall($storeId) as $r) {
                if (bccomp($r['to_order'], '0', 3) <= 0) {
                    continue;
                }

                $variantId = $r['item_variant_id'];
                if ($variantId === null) {
                    $ids = ItemVariant::query()->where('item_id', $r['item_id'])->where('is_active', true)->pluck('id');
                    if ($ids->count() !== 1) {
                        $skipped++;

                        continue;
                    }
                    $variantId = (int) $ids->first();
                }
                $lines[] = ['item_id' => (int) $r['item_id'], 'item_variant_id' => (int) $variantId, 'qty' => $r['to_order']];
            }
        }

        // Whole units are ordered whole.
        $variants = ItemVariant::query()->with('item.unit')->whereIn('id', array_column($lines, 'item_variant_id'))->get()->keyBy('id');
        foreach ($lines as $i => $line) {
            $unit = $variants[$line['item_variant_id']]->item->unit ?? null;
            if ($unit !== null && ! $unit->allows_fraction) {
                $lines[$i]['qty'] = (string) (int) ceil((float) $line['qty']);
            }
            $lines[$i]['qty'] = $this->trimQty($lines[$i]['qty']);
        }

        return ['store_id' => $storeId, 'lines' => array_slice($lines, 0, self::MAX_LINES), 'skipped' => $skipped];
    }

    // ------------------------------------------------------------ internals

    /**
     * @param  list<string>  $from
     * @param  callable(PurchaseOrder): mixed  $change
     */
    private function move(PurchaseOrder $order, array $from, callable $change): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $from, $change) {
            $order = $this->locked($order);

            if (! in_array($order->status, $from, true)) {
                throw new DomainRefusal(__(':number cannot do that now - it is :status.', ['number' => $order->number, 'status' => mb_strtolower($order->statusLabel())]));
            }

            $change($order);
            $order->save();

            return $order;
        });
    }

    /** The order again, taken FOR UPDATE (inside the caller's transaction). */
    private function locked(PurchaseOrder $order): PurchaseOrder
    {
        return PurchaseOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
    }

    private function overLimit(PurchaseOrder $order): bool
    {
        return $this->needsPassing((string) $order->total_amount);
    }

    private function nextNumber(string $date): string
    {
        [, , $yearName] = FinancialYearService::bounds($date);
        $startYear = (int) substr($yearName, 0, 4);
        $n = $this->numbers->next(self::SERIES, $startYear);
        $prefix = (string) (InventorySetting::current()->getAttribute('order_prefix') ?: 'ORD');

        return sprintf('%s/%s/%04d', $prefix, $yearName, $n);
    }

    private function defaultStoreId(): ?int
    {
        $stores = $this->masters->storeOptions();
        $default = $this->masters->ensureStarter()->default_store_id;

        return $default !== null && isset($stores[$default]) ? (int) $default : (array_key_first($stores) !== null ? (int) array_key_first($stores) : null);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function validate(array $data): array
    {
        return Validator::make($data, self::rules(), self::messages(), [
            'store_id' => __('store'),
            'vendor_ledger_id' => __('shop'),
            'order_date' => __('order date'),
            'expected_on' => __('date it should come'),
            'lines.*.qty' => __('quantity'),
            'lines.*.rate' => __('rate'),
        ])->validate();
    }

    /**
     * Each line's size, unit, quantity in the item's own unit, and amount.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{variant: ItemVariant, unit: Unit, qty: string, factor: string, base_qty: string, rate: string, amount: string, notes: ?string}>
     */
    private function resolveLines(array $lines): array
    {
        $variants = ItemVariant::query()->with('item.unit')->whereIn('id', array_map(fn ($l) => (int) $l['item_variant_id'], $lines))
            ->get()->keyBy('id');
        $units = Unit::query()->whereIn('id', array_filter(array_map(fn ($l) => (int) ($l['unit_id'] ?? 0), $lines)))->get()->keyBy('id');

        $resolved = [];
        foreach (array_values($lines) as $i => $line) {
            $variant = $variants[(int) $line['item_variant_id']] ?? null;

            if ($variant === null || ! $variant->is_active || $variant->item === null || ! $variant->item->is_active) {
                throw DomainRefusal::forField("lines.{$i}.item_variant_id", __('Choose the item from the list.'));
            }

            $itemUnit = $variant->item->unit;
            $unit = ($line['unit_id'] ?? null) ? ($units[(int) $line['unit_id']] ?? null) : $itemUnit;

            if ($unit === null || ($unit->id !== $itemUnit->id && $unit->base_unit_id !== $itemUnit->id)) {
                throw DomainRefusal::forField("lines.{$i}.unit_id", __('“:item” is counted in :unit. Choose that, or a pack of it.', ['item' => $variant->label(), 'unit' => $itemUnit->code]));
            }

            $qty = $this->round((string) $line['qty'], 3);
            $factor = $unit->id === $itemUnit->id ? '1.000' : (string) $unit->factor;
            $baseQty = $this->round(bcmul($qty, $factor, 6), 3);

            if (! $itemUnit->allows_fraction && bccomp($baseQty, $this->round($baseQty, 0), 3) !== 0) {
                throw DomainRefusal::forField("lines.{$i}.qty", __(':unit are counted whole. Enter a whole number.', ['unit' => $itemUnit->code]));
            }

            $rate = $this->round((string) (($line['rate'] ?? '') === '' || ($line['rate'] ?? null) === null ? '0' : $line['rate']), 2);

            $resolved[] = [
                'variant' => $variant,
                'unit' => $unit,
                'qty' => $qty,
                'factor' => $factor,
                'base_qty' => $baseQty,
                'rate' => $rate,
                'amount' => $this->round(bcmul($qty, $rate, 6), 2),
                'notes' => $this->blank($line['notes'] ?? null),
            ];
        }

        return $resolved;
    }

    private function reason(string $reason, string $field, string $message): string
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw DomainRefusal::forField($field, $message);
        }

        return mb_substr($reason, 0, 300);
    }

    private function mayEnter(User $user): void
    {
        if (! $user->can('inventory.entry')) {
            throw new DomainRefusal(__('Orders to shops need the “Stock in / Stock out” permission.'));
        }
    }

    private function mayApprove(User $user): void
    {
        if (! $user->can('inventory.approve')) {
            throw new DomainRefusal(__('This needs the “Pass or refuse store entries” permission.'));
        }
    }

    /** Half up, to $scale places. */
    private function round(string $n, int $scale): string
    {
        $half = '0.'.str_repeat('0', $scale).'5';

        return bccomp($n, '0', 8) >= 0 ? bcadd($n, $half, $scale) : bcsub($n, $half, $scale);
    }

    private function trimQty(string $qty): string
    {
        return str_contains($qty, '.') ? rtrim(rtrim($qty, '0'), '.') : $qty;
    }

    private function blank(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : $value;

        return $value === null || $value === '' ? null : (string) $value;
    }
}
