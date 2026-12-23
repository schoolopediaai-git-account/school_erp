<?php

namespace App\Models\Inventory;

use App\Models\Concerns\BelongsToSchool;
use App\Models\FeeHead;
use App\Models\FeeReceipt;
use App\Models\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * "Dena baaki" (inventory-module.md §5.9, M19-34): one item of a kit a
 * student has paid for through fees and not yet been fully given. Made by
 * the fee listener (RecordHandoverDues), given against by
 * StockService::handOver(), cancelled when the receipt is.
 *
 * `fee_head_id`, `fee_receipt_id` and `fee_receipt_no` come from the fee
 * event. The two ids carry foreign keys (SET NULL); inventory screens still
 * show fee_receipt_no and do not join the fee tables (ADR-008).
 *
 * @property int $id
 * @property int $school_id
 * @property int $academic_session_id
 * @property int $student_id
 * @property int $item_kit_id
 * @property int $item_id
 * @property int|null $item_variant_id
 * @property string $qty_due
 * @property string $qty_given
 * @property int|null $fee_head_id
 * @property int|null $fee_receipt_id
 * @property string|null $fee_receipt_no
 * @property string $status
 * @property Carbon|null $cancelled_at
 * @property string|null $cancelled_reason
 * @property string|null $flag
 * @property Carbon|null $flagged_at
 * @property string|null $flag_note
 * @property-read Item $item
 * @property-read ItemKit $kit
 */
class StockHandoverDue extends Model
{
    use BelongsToSchool;

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    public const CANCELLED = 'cancelled';

    /** The receipt that paid for it was cancelled after some was given. */
    public const FLAG_RECEIPT_CANCELLED = 'receipt_cancelled';

    /** The student was refunded money while this was still owed. */
    public const FLAG_REFUNDED = 'refunded';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'qty_due' => 'decimal:3',
            'qty_given' => 'decimal:3',
            'cancelled_at' => 'datetime',
            'flagged_at' => 'datetime',
        ];
    }

    /** Still to give, in the item's own unit ("2.000"). */
    public function outstanding(): string
    {
        return bcsub((string) $this->qty_due, (string) $this->qty_given, 3);
    }

    /** @param Builder<StockHandoverDue> $query */
    public function scopeOpen(Builder $query): void
    {
        $query->where('status', self::OPEN);
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<ItemKit, $this> */
    public function kit(): BelongsTo
    {
        // scope-exempt: a removed kit still names what is owed.
        return $this->belongsTo(ItemKit::class, 'item_kit_id')->withTrashed();
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        // scope-exempt: a removed item still names what is owed.
        return $this->belongsTo(Item::class)->withTrashed();
    }

    /** @return BelongsTo<FeeHead, $this> */
    public function feeHead(): BelongsTo
    {
        return $this->belongsTo(FeeHead::class);
    }

    /** @return BelongsTo<FeeReceipt, $this> */
    public function feeReceipt(): BelongsTo
    {
        return $this->belongsTo(FeeReceipt::class)->withoutGlobalScope(FeeReceipt::NOT_REMOVED);
    }

    /** @return BelongsTo<ItemVariant, $this> the size noted for the child, if any */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ItemVariant::class, 'item_variant_id')->withTrashed();
    }
}
