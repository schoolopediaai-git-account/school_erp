<?php

namespace App\Http\Resources\Inventory;

use App\Models\Inventory\StockRequest;
use App\Models\Inventory\StockRequestLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One request to the store (M19-14, M19-31). `status` is `waiting`,
 * `part_given`, `given`, `refused` or `cancelled`; `status_label` is the
 * screen's own words for it ("Waiting", "Part given" …). Quantities are
 * three-decimal strings in the item's own unit; `still_to_give` is what the
 * store has not given yet. `size` is null when the asker did not know it.
 * `department` is null when they asked for themselves. No stock and no
 * money: the asker sees only their own request.
 *
 * @mixin StockRequest
 */
class AskResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'status' => $this->status,
            'status_label' => $this->statusLabel(),
            'asked_on' => $this->created_at?->toDateString(),
            'needed_by' => $this->needed_by?->toDateString(),
            'department' => $this->department === null ? null : ['code' => (string) $this->department->code, 'name' => (string) $this->department->name],
            'note' => $this->note,
            'refused_reason' => $this->refused_reason,
            'can_cancel' => $this->status === StockRequest::WAITING,
            'lines' => $this->lines->map(fn (StockRequestLine $line) => [
                'id' => $line->id,
                'item' => ['id' => $line->item_id, 'name' => (string) $line->item->name],
                'item_variant_id' => $line->item_variant_id,
                'size' => $line->variant === null || $line->variant->size === '' ? null : $line->variant->size,
                'unit' => (string) $line->item->unit->code,
                'qty' => (string) $line->qty,
                'qty_given' => (string) $line->qty_given,
                'still_to_give' => $line->remaining(),
            ])->values()->all(),
        ];
    }
}
