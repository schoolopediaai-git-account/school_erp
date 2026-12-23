<?php

namespace App\Http\Resources\Inventory;

use App\Models\Inventory\Item;
use App\Models\Inventory\StockLoan;
use App\Support\Staff\StaffPhotoUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Something given out that comes back, not all back yet (M19-14). Held by a
 * member of staff (`staff`) or a department (`department`, its lookup code
 * and name) - one of the two, the other null. Quantities are three-decimal
 * strings in the item's own unit; `still_out` is what has not come back.
 * `due_back_on` is null when no date was set; `late` is true once it has
 * passed. No money: what a loan cost is in the store reports.
 *
 * @mixin StockLoan
 */
class StillOutResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $variant = $this->variant;
        // A removed item still names what is out; its row may be gone from the scope.
        /** @var Item|null $item */
        $item = $variant->item;

        return [
            'id' => $this->id,
            'item' => ['id' => (int) $variant->item_id, 'name' => (string) $item?->name],
            'item_variant_id' => $this->item_variant_id,
            'size' => $variant->size === '' ? null : $variant->size,
            'unit' => (string) $item?->unit->code,
            'store' => ['id' => $this->store_id, 'name' => (string) $this->store?->name],
            'staff' => $this->staff === null ? null : [
                'id' => $this->staff->id,
                'name' => $this->staff->fullName(),
                'photo_url' => StaffPhotoUrl::for($this->staff, $request->user()),
            ],
            'department' => $this->department === null ? null : ['code' => (string) $this->department->code, 'name' => (string) $this->department->name],
            'given_on' => $this->issued_on->toDateString(),
            'due_back_on' => $this->due_back_date?->toDateString(),
            'late' => $this->isOverdue(),
            'qty_given' => (string) $this->qty_out,
            'qty_back' => (string) $this->qty_returned,
            'still_out' => $this->outstanding(),
            'entry' => $this->entry === null ? null : ['id' => $this->entry->id, 'number' => (string) $this->entry->number],
        ];
    }
}
