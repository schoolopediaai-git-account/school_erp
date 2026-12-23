<?php

namespace App\Http\Resources\Inventory;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * One row of the stock list (M19-14): an item size in a store, with what
 * the store holds now. StockListService::page()'s row, handed over as is.
 *
 * `store` is null for a size that has never been stocked anywhere - it holds
 * nothing yet. `low` is true at or below the item's "Remind me below"
 * level (`remind_below`, null when not set). Quantities are three-decimal
 * strings in the item's own unit ("8.000"). `value` (two decimals, average
 * cost) comes **only** for a token with `inventory.reports`; otherwise the
 * key is not there at all.
 *
 * The resource is StockListService's row array.
 */
class StockRowResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var array<string, mixed> $row */
        $row = $this->resource;

        return [
            'item_variant_id' => $row['variant_id'],
            'item' => ['id' => $row['item_id'], 'name' => $row['item'], 'code' => $row['code']],
            'size' => $row['size'] === '' ? null : $row['size'],
            'category' => $row['category'] === '' ? null : $row['category'],
            'unit' => $row['unit'],
            'store' => $row['store_id'] === null ? null : ['id' => $row['store_id'], 'name' => $row['store']],
            'qty' => $row['qty'],
            'remind_below' => $row['reorder'],
            'low' => $row['low'],
            'last_moved_on' => self::isoDate($row['last_moved']),
            ...(self::seesMoney($request) ? ['value' => $row['value']] : []),
        ];
    }

    /** Whether this token may see what stock is worth (inventory-module.md §3). */
    public static function seesMoney(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && $user->tokenCan('inventory.reports');
    }

    /** The service's dd/mm/yyyy, as this API's yyyy-mm-dd. */
    public static function isoDate(mixed $date): ?string
    {
        return is_string($date) && $date !== '' ? Carbon::createFromFormat('d/m/Y', $date)?->toDateString() : null;
    }
}
