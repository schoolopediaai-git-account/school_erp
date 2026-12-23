<?php

namespace App\Http\Resources\Inventory;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One item size in one store with its latest movements (M19-14) - the Stock
 * screen's line drawer. StockListService::line()'s answer: the row (as
 * StockRowResource draws it) and up to StockListService::MOVEMENTS_SHOWN
 * movements, newest first, each with the balance after it.
 *
 * A movement's `qty` is signed: "10.000" in, "-3.000" out. `type` is the
 * screen's own word for the entry ("Stock in", "Stock out", "Sold" …), and
 * `corrected` is true when the entry was later undone with "Correct a
 * mistake" - the movement and its opposite both stay in the list.
 *
 * The resource is `['row' => array, 'movements' => list<array>]`.
 */
class StockLineResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var array{row: array<string, mixed>, movements: list<array{date: string, number: string, type: string, qty: string, balance: string, reversed: bool}>} $line */
        $line = $this->resource;

        return [
            ...(new StockRowResource($line['row']))->toArray($request),
            'movements' => array_map(fn (array $m) => [
                'date' => StockRowResource::isoDate($m['date']),
                'number' => $m['number'] === '—' ? null : $m['number'],
                'type' => $m['type'],
                'qty' => $m['qty'],
                'balance_after' => $m['balance'],
                'corrected' => $m['reversed'],
            ], $line['movements']),
        ];
    }
}
