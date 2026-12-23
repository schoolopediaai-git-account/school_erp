<?php

namespace App\Models\Inventory;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Lookup;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A returnable thing given out and not all back yet (M19-27) - one per Stock
 * out line of a returnable item. Quantities in the item's own unit. Written
 * only by StockService (issue opens it, a return or "mark lost" closes it, a
 * correction of the issue cancels it).
 *
 * @property int $id
 * @property int $school_id
 * @property int $stock_entry_id
 * @property int $stock_entry_line_id
 * @property int $store_id
 * @property int $item_variant_id
 * @property int|null $staff_id
 * @property int|null $department_id
 * @property Carbon $issued_on
 * @property Carbon|null $due_back_date
 * @property string $qty_out
 * @property string $qty_returned
 * @property string $unit_cost
 * @property string $status
 * @property Carbon|null $closed_at
 * @property string|null $closed_note
 * @property-read ItemVariant $variant
 */
class StockLoan extends Model
{
    use BelongsToSchool;

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    public const LOST = 'lost';

    public const CANCELLED = 'cancelled';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'issued_on' => 'date',
            'due_back_date' => 'date',
            'qty_out' => 'decimal:3',
            'qty_returned' => 'decimal:3',
            'unit_cost' => 'decimal:4',
            'closed_at' => 'datetime',
        ];
    }

    /** What is still out, in the item's own unit ("3.000"). */
    public function outstanding(): string
    {
        return bcsub((string) $this->qty_out, (string) $this->qty_returned, 3);
    }

    public function isOverdue(?Carbon $on = null): bool
    {
        return $this->status === self::OPEN && $this->due_back_date !== null
            && $this->due_back_date->lt(($on ?? Carbon::today())->copy()->startOfDay());
    }

    /** @param Builder<StockLoan> $query */
    public function scopeOpen(Builder $query): void
    {
        $query->where('status', self::OPEN);
    }

    /** @return BelongsTo<ItemVariant, $this> */
    public function variant(): BelongsTo
    {
        // scope-exempt: a removed size still names what is out.
        return $this->belongsTo(ItemVariant::class, 'item_variant_id')->withTrashed();
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }

    /** @return BelongsTo<StockEntry, $this> the Stock out that opened it */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(StockEntry::class, 'stock_entry_id');
    }

    /** @return BelongsTo<StockEntryLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(StockEntryLine::class, 'stock_entry_line_id');
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /** @return BelongsTo<Lookup, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'department_id');
    }
}
