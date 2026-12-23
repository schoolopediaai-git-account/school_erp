<?php

namespace App\Models\Inventory;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of an order to a shop (M19-09): which size, how many in the unit
 * ordered, at what rate per that unit, and how many of it came so far
 * (qty_received, same unit - kept by PurchaseOrderService::syncReceived from
 * the Stock in entries made against the order).
 *
 * @property int $id
 * @property int $school_id
 * @property int $purchase_order_id
 * @property int $item_variant_id
 * @property int $unit_id
 * @property string $qty
 * @property string $factor
 * @property string $base_qty
 * @property string $rate
 * @property string $amount
 * @property string $qty_received
 * @property string|null $notes
 * @property int $sort_order
 * @property-read PurchaseOrder $order
 * @property-read ItemVariant $variant
 * @property-read Unit $unit
 */
class PurchaseOrderLine extends Model
{
    use BelongsToSchool, RecordsActivity;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'qty' => 'decimal:3',
            'factor' => 'decimal:3',
            'base_qty' => 'decimal:3',
            'rate' => 'decimal:2',
            'amount' => 'decimal:2',
            'qty_received' => 'decimal:3',
            'sort_order' => 'integer',
        ];
    }

    /** What is still to come, in the unit ordered - never below zero ("0.000"). */
    public function stillDue(): string
    {
        $due = bcsub((string) $this->qty, (string) $this->qty_received, 3);

        return bccomp($due, '0', 3) > 0 ? $due : '0.000';
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    /** @return BelongsTo<ItemVariant, $this> */
    public function variant(): BelongsTo
    {
        // scope-exempt: a removed size still names the orders it was on.
        return $this->belongsTo(ItemVariant::class, 'item_variant_id')->withTrashed();
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class)->withTrashed();
    }

    public function activityLabel(): string
    {
        return __('Order line');
    }
}
