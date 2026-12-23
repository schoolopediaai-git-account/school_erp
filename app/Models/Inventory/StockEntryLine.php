<?php

namespace App\Models\Inventory;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Lookup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One line of a stock entry: which size, how many in the unit typed, at what
 * rate. `base_qty` (= qty x factor) is what moved stock. Written once with
 * its entry, never changed - except a pending write-off's rate and amounts,
 * set once at approval.
 *
 * @property int $id
 * @property int $school_id
 * @property int $stock_entry_id
 * @property int $item_variant_id
 * @property int $unit_id
 * @property string $qty
 * @property string $factor
 * @property string $base_qty
 * @property string $rate
 * @property string $amount
 * @property string $cost_amount
 * @property Carbon|null $due_back_date
 * @property int|null $reason_id
 * @property int|null $return_of_line_id
 * @property int|null $stock_loan_id
 * @property int|null $stock_handover_due_id
 * @property string|null $notes
 * @property int $sort_order
 * @property-read ItemVariant $variant
 * @property-read Unit $unit
 */
class StockEntryLine extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'qty' => 'decimal:3',
            'factor' => 'decimal:3',
            'base_qty' => 'decimal:3',
            'rate' => 'decimal:2',
            'amount' => 'decimal:2',
            'cost_amount' => 'decimal:2',
            'due_back_date' => 'date',
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (StockEntryLine $line) {
            // A pending write-off's line takes its cost once, at approval.
            $changed = array_diff(array_keys($line->getDirty()), ['rate', 'amount', 'cost_amount', 'updated_at']);
            $pending = StockEntry::query()->whereKey($line->stock_entry_id)->value('status') === StockEntry::PENDING;

            if ($changed !== [] || ! $pending) {
                throw new LedgerIsAppendOnly('A stock entry line is never changed. Reverse the entry instead.');
            }
        });
        static::deleting(fn () => throw new LedgerIsAppendOnly('A stock entry line is never deleted. Reverse the entry instead.'));
    }

    /** @return BelongsTo<StockEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(StockEntry::class, 'stock_entry_id');
    }

    /** @return BelongsTo<ItemVariant, $this> */
    public function variant(): BelongsTo
    {
        // scope-exempt: a removed size still names the lines it was entered on.
        return $this->belongsTo(ItemVariant::class, 'item_variant_id')->withTrashed();
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class)->withTrashed();
    }

    /** @return BelongsTo<StockEntryLine, $this> a student's return: the line it was bought on */
    public function returnOf(): BelongsTo
    {
        return $this->belongsTo(StockEntryLine::class, 'return_of_line_id');
    }

    /** @return BelongsTo<StockLoan, $this> */
    public function loan(): BelongsTo
    {
        return $this->belongsTo(StockLoan::class, 'stock_loan_id');
    }

    /** @return BelongsTo<StockHandoverDue, $this> */
    public function handoverDue(): BelongsTo
    {
        return $this->belongsTo(StockHandoverDue::class, 'stock_handover_due_id');
    }

    /** @return BelongsTo<Lookup, $this> */
    public function reason(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'reason_id');
    }
}
