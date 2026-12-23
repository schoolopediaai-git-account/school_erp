<?php

namespace App\Services\Inventory;

use App\Models\Inventory\StockEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * Reading stock entries back (M19-22, M19-24) - the Entries list, the
 * "today" strip on Stock in, and later the API. Writes stay in StockService;
 * this only finds rows. Every kind that has a page of its own is a filter
 * (M19-03): sales and handovers under "Sold", returns, write-offs and count
 * corrections beside Stock in and Stock out.
 */
class StockEntryBrowser
{
    /** The kinds the Entries filter offers, in the order it lists them. */
    public const FILTER_TYPES = [
        StockEntry::RECEIVE, StockEntry::ISSUE, StockEntry::SALE, StockEntry::RETURN, StockEntry::WRITEOFF,
        StockEntry::ADJUSTMENT, StockEntry::TRANSFER, StockEntry::OPENING, StockEntry::REVERSAL,
    ];

    /**
     * Entries matching the filters, newest first.
     *
     * @param  array{type?: ?string, store?: ?int, from?: ?string, to?: ?string, q?: ?string}  $filters
     * @return Builder<StockEntry>
     */
    public function entries(array $filters): Builder
    {
        $type = $filters['type'] ?? null;
        $store = $filters['store'] ?? null;
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;
        $term = trim((string) ($filters['q'] ?? ''));

        return StockEntry::query()
            ->with(['store:id,name', 'toStore:id,name', 'vendor:id,name', 'department:id,name', 'staff', 'creator:id,name', 'reverses:id,number', 'paymentMode:id,code,name',
                // A student since removed still bought what they bought.
                'student' => fn ($s) => $s->withTrashed(),
            ])
            ->withCount('lines')
            ->when($type !== null && $type !== '', fn (Builder $q) => $q->where('type', $type))
            ->when($store !== null, fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('store_id', $store)->orWhere('to_store_id', $store)))
            ->when($from !== null && $from !== '', fn (Builder $q) => $q->whereDate('entry_date', '>=', $from))
            ->when($to !== null && $to !== '', fn (Builder $q) => $q->whereDate('entry_date', '<=', $to))
            ->when($term !== '', function (Builder $q) use ($term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn (Builder $w) => $w->where('number', 'like', $like)
                    ->orWhere('bill_no', 'like', $like)
                    ->orWhereHas('vendor', fn (Builder $v) => $v->where('name', 'like', $like))
                    ->orWhereHas('student', fn (Builder $s) => $s->where(fn (Builder $n) => $n->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like))));
            })
            ->orderByDesc('entry_date')->orderByDesc('id');
    }

    /**
     * The entries of one kind made since the start of today - what Stock in
     * shows under its button, so the store keeper sees the bills just saved.
     *
     * @return Collection<int, StockEntry>
     */
    public function madeToday(string $type, int $limit = 10)
    {
        return StockEntry::query()
            ->with(['store:id,name', 'vendor:id,name', 'creator:id,name'])
            ->withCount('lines')
            ->where('type', $type)
            ->where('created_at', '>=', Carbon::today())
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /** The full entry for the detail drawer, with both ends of a correction. */
    public function find(int $id): ?StockEntry
    {
        return StockEntry::query()
            ->with([
                'lines.variant.item', 'lines.unit', 'store:id,name', 'toStore:id,name', 'vendor:id,name',
                'department:id,name', 'staff', 'creator:id,name', 'reverses:id,number,entry_date,type',
                'reversedBy:id,number,entry_date,created_by,created_at', 'reversedBy.creator:id,name',
                'paymentMode:id,code,name', 'student' => fn ($s) => $s->withTrashed(), 'lines.reason:id,name',
            ])
            ->find($id);
    }
}
