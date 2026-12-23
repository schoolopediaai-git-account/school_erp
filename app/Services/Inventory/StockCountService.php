<?php

namespace App\Services\Inventory;

use App\Exceptions\DomainRefusal;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockCount;
use App\Models\Inventory\StockCountLine;
use App\Models\Inventory\StockMovement;
use App\Models\Inventory\Store;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Stock counts - "Ginti karo" (inventory-module.md §5.6, M19-12).
 *
 *   startCount($storeId, $user, $countedOn?)  snapshot what the computer holds
 *   saveCountLines($count, $lines, $user)     type what was found (draft only)
 *   submit($count, $user)                     send for approval
 *   approve($count, $user)                    post the differences (inventory.approve)
 *   reject($count, $reason, $user)            nothing posts (inventory.approve)
 *   counts($filters)                          the list (a Builder)
 *   lines($count)                             a count's lines with their items
 *   movedSinceSnapshot($count)                sizes that moved after the snapshot
 *
 * The rules:
 *
 *   - startCount() takes a line for every active size of every active item
 *     plus anything the store holds, with `system_qty` = what the store held
 *     then. One count per store at a time (draft or submitted).
 *   - saveCountLines() lines: [{item_variant_id, counted_qty (blank = not
 *     counted), reason?}], in the item's own unit. A size not counted is left
 *     as it is - a count can cover part of a store.
 *   - `difference` = counted - system. Approval posts every non-zero
 *     difference as one `adjustment` entry through StockService::adjust()
 *     (found more: in at average cost; found less: out at average cost).
 *     **The difference is taken from the snapshot**, so count with the store
 *     shut: anything entered between the snapshot and the count makes the
 *     difference wrong. movedSinceSnapshot() names such sizes so the
 *     approver can see it; approval refuses only when the store no longer
 *     holds what a "found less" line would take.
 *   - Approving and rejecting need inventory.approve; entering needs
 *     inventory.entry.
 */
class StockCountService
{
    public function __construct(private readonly StockService $stock) {}

    /**
     * Start counting a store: one line per size with what the store holds now.
     *
     * @throws DomainRefusal
     */
    public function startCount(int $storeId, User $user, ?string $countedOn = null): StockCount
    {
        $this->mayEnter($user);
        $store = Store::query()->whereKey($storeId)->where('is_active', true)->first()
            ?? throw DomainRefusal::forField('store_id', __('Choose the store from the list.'));

        $on = $countedOn ?? Carbon::today()->toDateString();
        if (Carbon::parse($on)->isAfter(Carbon::today())) {
            throw DomainRefusal::forField('counted_on', __('The date cannot be in the future.'));
        }

        try {
            return DB::transaction(function () use ($store, $user, $on) {
                $count = StockCount::query()->create([
                    'store_id' => $store->id,
                    'counted_on' => $on,
                    'status' => StockCount::DRAFT,
                    'counted_by' => $user->id,
                    'snapshot_at' => now(),
                ]);

                $held = StockBalance::query()->where('store_id', $store->id)->pluck('qty', 'item_variant_id');
                $variantIds = ItemVariant::query()->where('is_active', true)
                    ->whereHas('item', fn (Builder $q) => $q->where('is_active', true))
                    ->pluck('id')
                    ->merge($held->filter(fn ($q) => bccomp((string) $q, '0', 3) !== 0)->keys())
                    ->map(fn ($id) => (int) $id)->unique()->sort()->values();

                $now = now();
                foreach ($variantIds->chunk(500) as $chunk) {
                    StockCountLine::query()->insert($chunk->map(fn (int $id) => [
                        'school_id' => $count->school_id,
                        'stock_count_id' => $count->id,
                        'item_variant_id' => $id,
                        'system_qty' => bcadd((string) ($held[$id] ?? '0'), '0', 3),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->values()->all());
                }

                return $count;
            });
        } catch (UniqueConstraintViolationException) {
            throw DomainRefusal::forField('store_id', __('A count of :store is already going on. Finish or refuse it first.', ['store' => $store->name]));
        }
    }

    /**
     * Type what was found. Only lines given change; a blank counted_qty
     * means "not counted".
     *
     * @param  list<array{item_variant_id: int|string, counted_qty: string|int|float|null, reason?: string|null}>  $lines
     *
     * @throws DomainRefusal
     */
    public function saveCountLines(StockCount $count, array $lines, User $user): StockCount
    {
        $this->mayEnter($user);

        $values = Validator::make(['lines' => $lines], [
            'lines' => ['present', 'array', 'max:5000'],
            'lines.*.item_variant_id' => ['required', 'integer'],
            'lines.*.counted_qty' => ['nullable', 'numeric', 'min:0', 'max:999999999', 'decimal:0,3'],
            'lines.*.reason' => ['nullable', 'string', 'max:200'],
        ], [
            'lines.*.counted_qty.min' => __('A count cannot be below zero.'),
            'lines.*.counted_qty.decimal' => __('Up to 3 digits after the point.'),
        ])->validate();

        return DB::transaction(function () use ($count, $values) {
            $locked = $this->locked($count, StockCount::DRAFT, __('This count has been sent to be passed and cannot be changed.'));
            $rows = StockCountLine::query()->where('stock_count_id', $locked->id)
                ->with(['variant' => fn ($q) => $q->with(['item' => fn ($i) => $i->withTrashed()->with('unit')])])
                ->get()->keyBy('item_variant_id');

            foreach (array_values($values['lines']) as $i => $typed) {
                $row = $rows[(int) $typed['item_variant_id']] ?? null;

                if ($row === null) {
                    throw DomainRefusal::forField("lines.{$i}.item_variant_id", __('This item is not in the count.'));
                }

                $counted = ($typed['counted_qty'] ?? null) === null || $typed['counted_qty'] === '' ? null : bcadd((string) $typed['counted_qty'], '0', 3);
                $unit = $row->variant->item->unit;
                if ($counted !== null && ! $unit->allows_fraction && bccomp($counted, bcadd($counted, '0', 0), 3) !== 0) {
                    throw DomainRefusal::forField("lines.{$i}.counted_qty", __(':unit are counted whole. Enter a whole number.', ['unit' => $unit->code]));
                }

                $reason = trim((string) ($typed['reason'] ?? ''));
                $row->update([
                    'counted_qty' => $counted,
                    'difference' => $counted === null ? null : bcsub($counted, (string) $row->system_qty, 3),
                    'reason' => $reason === '' ? null : $reason,
                ]);
            }

            return $locked->refresh();
        });
    }

    /**
     * Send for approval. Refused when nothing was counted, or a difference
     * has no reason.
     *
     * @throws DomainRefusal
     */
    public function submit(StockCount $count, User $user): StockCount
    {
        $this->mayEnter($user);

        $sent = DB::transaction(function () use ($count) {
            $locked = $this->locked($count, StockCount::DRAFT, __('This count has already been sent to be passed.'));

            if (! StockCountLine::query()->where('stock_count_id', $locked->id)->whereNotNull('counted_qty')->exists()) {
                throw new DomainRefusal(__('Nothing has been counted yet. Type what was found first.'));
            }

            $unexplained = StockCountLine::query()->where('stock_count_id', $locked->id)
                ->whereNotNull('difference')->where('difference', '!=', 0)->whereNull('reason')->count();
            if ($unexplained > 0) {
                throw new DomainRefusal(trans_choice('{1}One item counted differently has no reason. Write why it differs.|[2,*]:count items counted differently have no reason. Write why they differ.', $unexplained, ['count' => $unexplained]));
            }

            $locked->update(['status' => StockCount::SUBMITTED, 'submitted_at' => now()]);

            return $locked;
        });

        // Whoever may pass it hears at once (owner, 2026-12-13); never the
        // person who sent it.
        app(StoreWaitingService::class)->countWaiting($sent, $user);

        return $sent;
    }

    /**
     * Approve (needs inventory.approve): every difference is posted as one
     * adjustment entry, dated the count's day. A count with no differences
     * is approved with no entry.
     *
     * @throws DomainRefusal
     */
    public function approve(StockCount $count, User $user): StockCount
    {
        $this->mayApprove($user);

        return DB::transaction(function () use ($count, $user) {
            $locked = $this->locked($count, StockCount::SUBMITTED, __('This count is not waiting to be passed.'));

            $lines = StockCountLine::query()->where('stock_count_id', $locked->id)
                ->whereNotNull('difference')->where('difference', '!=', 0)->orderBy('id')->get()
                ->map(fn (StockCountLine $l) => [
                    'item_variant_id' => $l->item_variant_id,
                    'qty' => (string) $l->difference,
                    'notes' => $l->reason !== null ? mb_substr($l->reason, 0, 200) : null,
                ])->values()->all();

            $entryId = null;
            if ($lines !== []) {
                $entryId = $this->stock->adjust([
                    'entry_date' => $locked->counted_on->toDateString(),
                    'store_id' => $locked->store_id,
                    'notes' => __('Stock count of :date', ['date' => $locked->counted_on->format('d/m/Y')]),
                    'lines' => $lines,
                ], $user)->id;
            }

            $locked->update([
                'status' => StockCount::APPROVED,
                'approved_by' => $user->id,
                'approved_at' => now(),
                'stock_entry_id' => $entryId,
            ]);

            return $locked;
        });
    }

    /**
     * Reject (needs inventory.approve): nothing posts, and the store may be
     * counted again.
     *
     * @throws DomainRefusal
     */
    public function reject(StockCount $count, string $reason, User $user): StockCount
    {
        $this->mayApprove($user);
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 300) {
            throw DomainRefusal::forField('reason', __('Write, in under 300 letters, why it is refused.'));
        }

        return DB::transaction(function () use ($count, $reason, $user) {
            $locked = $this->locked($count, StockCount::SUBMITTED, __('This count is not waiting to be passed.'));
            $locked->update(['status' => StockCount::REJECTED, 'rejected_by' => $user->id, 'rejected_at' => now(), 'rejected_reason' => $reason]);

            return $locked;
        });
    }

    /**
     * The counts, newest first.
     *
     * @param  array{store_id?: int|null, status?: string|null}  $filters
     * @return Builder<StockCount>
     */
    public function counts(array $filters = []): Builder
    {
        return StockCount::query()
            ->with(['store:id,name', 'counter:id,name'])
            ->withCount(['lines as counted_count' => fn ($q) => $q->whereNotNull('counted_qty')])
            ->withCount(['lines as differences_count' => fn ($q) => $q->whereNotNull('difference')->where('difference', '!=', 0)])
            ->when(($filters['store_id'] ?? null) !== null, fn (Builder $q) => $q->where('store_id', (int) $filters['store_id']))
            ->when(($filters['status'] ?? null) ? true : false, fn (Builder $q) => $q->where('status', (string) $filters['status']))
            ->orderByDesc('counted_on')->orderByDesc('id');
    }

    /**
     * A count's lines with their items, by item name then size. With
     * $onlyDifferences, only those counted differently.
     *
     * @return Collection<int, StockCountLine>
     */
    public function lines(StockCount $count, bool $onlyDifferences = false)
    {
        return StockCountLine::query()
            ->where('stock_count_lines.stock_count_id', $count->id)
            ->when($onlyDifferences, fn ($q) => $q->whereNotNull('difference')->where('difference', '!=', 0))
            ->join('item_variants', 'item_variants.id', '=', 'stock_count_lines.item_variant_id')
            ->join('items', 'items.id', '=', 'item_variants.item_id')
            ->orderBy('items.name')->orderBy('item_variants.sort_order')->orderBy('item_variants.id')
            ->select('stock_count_lines.*')
            ->with(['variant' => fn ($q) => $q->with(['item' => fn ($i) => $i->withTrashed()->with(['unit', 'category'])])])
            ->get();
    }

    /**
     * The sizes that moved in this store after the count's snapshot - their
     * difference may be off by what moved.
     *
     * @return list<int> variant ids
     */
    public function movedSinceSnapshot(StockCount $count): array
    {
        if ($count->snapshot_at === null) {
            return [];
        }

        return StockMovement::query()->where('store_id', $count->store_id)
            ->where('created_at', '>', $count->snapshot_at)
            ->whereIn('item_variant_id', StockCountLine::query()->where('stock_count_id', $count->id)->select('item_variant_id'))
            ->distinct()->pluck('item_variant_id')->map(fn ($id) => (int) $id)->all();
    }

    private function locked(StockCount $count, string $status, string $refusal): StockCount
    {
        $locked = StockCount::query()->whereKey($count->id)->lockForUpdate()->firstOrFail();

        if ($locked->status !== $status) {
            throw new DomainRefusal($refusal);
        }

        return $locked;
    }

    private function mayEnter(User $user): void
    {
        if (! $user->can('inventory.entry')) {
            throw new DomainRefusal(__('Counting stock needs the “Stock in / Stock out” permission.'));
        }
    }

    private function mayApprove(User $user): void
    {
        if (! $user->can('inventory.approve')) {
            throw new DomainRefusal(__('This needs the “Pass or refuse store entries” permission.'));
        }
    }
}
