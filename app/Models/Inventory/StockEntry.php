<?php

namespace App\Models\Inventory;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Accounts\Ledger;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use App\Models\Lookup;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * The head of a stock entry (inventory-module.md §11.3): Stock in, Stock out,
 * a transfer, opening stock, a sale or handover, a return, a write-off, a
 * count adjustment, or the reversal of one of those.
 *
 * **Posted entries are never edited** (§9). Only the status columns below
 * may change - a reversal marks the original `reversed`, an approval marks a
 * pending entry `posted` (setting its totals once, at the cost of the day), a
 * rejection marks it `rejected` - and nothing may be deleted. Written only through
 * StockService.
 *
 * @property int $id
 * @property int $school_id
 * @property string $type
 * @property string $status
 * @property string $number
 * @property Carbon $entry_date
 * @property int $store_id
 * @property int|null $to_store_id
 * @property int|null $vendor_ledger_id
 * @property string|null $bill_no
 * @property Carbon|null $bill_date
 * @property int|null $department_id
 * @property int|null $staff_id
 * @property int|null $student_id
 * @property string|null $payment
 * @property int|null $payment_mode_id
 * @property string|null $payment_ref
 * @property int|null $fee_demand_id
 * @property int|null $linked_entry_id
 * @property string|null $return_from
 * @property string|null $attachment_disk
 * @property string|null $attachment_path
 * @property string|null $attachment_name
 * @property string|null $attachment_mime
 * @property int|null $attachment_bytes
 * @property string $total_amount
 * @property string $cost_amount
 * @property string|null $notes
 * @property int|null $reversal_of_id
 * @property int|null $reversed_by_id
 * @property string|null $reversal_reason
 * @property Carbon|null $reversed_at
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property int|null $rejected_by
 * @property Carbon|null $rejected_at
 * @property string|null $rejected_reason
 * @property int|null $created_by
 * @property-read Store $store
 * @property-read Store|null $toStore
 */
class StockEntry extends Model
{
    use BelongsToSchool, RecordsActivity;

    public const OPENING = 'opening';

    /** Stock in (Maal aaya): bought, from a vendor or for cash. */
    public const RECEIVE = 'receive';

    /** Stock out (Maal diya): to a department or a member of staff. */
    public const ISSUE = 'issue';

    /** From one store to another. */
    public const TRANSFER = 'transfer';

    /** Sold to a student (M19-11), or a kit paid through fees handed over (M19-34). */
    public const SALE = 'sale';

    /** Came back - from staff, a department, a student - or went back to a vendor (M19-27). */
    public const RETURN = 'return';

    /** Damaged or lost (M19-12). May wait for approval. */
    public const WRITEOFF = 'writeoff';

    /** A stock count's differences (M19-12). */
    public const ADJUSTMENT = 'adjustment';

    /**
     * Not a type of its own: a SALE paid through fees and handed over against
     * "Dena baaki". It numbers in its own series (HND/...).
     */
    public const HANDOVER = 'handover';

    // How a sale is paid (`payment`).
    public const PAY_NOW = 'now';

    public const PAY_FEE_DUES = 'fee_dues';

    public const PAY_FEES_PAID = 'fees_paid';

    public const PAY_EXCHANGE = 'exchange';

    public const PAY_REFUND = 'refund';

    // Where a return came from (`return_from`).
    public const FROM_STAFF = 'staff';

    public const FROM_DEPARTMENT = 'department';

    public const FROM_STUDENT = 'student';

    public const FROM_VENDOR = 'vendor';

    /** The opposite of another entry ("Correct a mistake"). */
    public const REVERSAL = 'reversal';

    public const PENDING = 'pending';

    public const POSTED = 'posted';

    public const REVERSED = 'reversed';

    public const REJECTED = 'rejected';

    /** The only columns a saved entry may change. */
    private const MUTABLE = ['status', 'reversed_by_id', 'reversal_reason', 'reversed_at', 'approved_by', 'approved_at', 'rejected_by', 'rejected_at', 'rejected_reason', 'updated_at'];

    /** And, while it is still pending approval, its totals - set again at approval. */
    private const MUTABLE_WHILE_PENDING = ['total_amount', 'cost_amount'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date',
            'bill_date' => 'date',
            'total_amount' => 'decimal:2',
            'cost_amount' => 'decimal:2',
            'reversed_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'attachment_bytes' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (StockEntry $entry) {
            $mutable = $entry->getOriginal('status') === self::PENDING ? [...self::MUTABLE, ...self::MUTABLE_WHILE_PENDING] : self::MUTABLE;
            // A sale to fee dues names its fee line once, in the posting
            // transaction, right after the line is raised.
            if ($entry->getOriginal('fee_demand_id') === null) {
                $mutable[] = 'fee_demand_id';
            }
            $changed = array_diff(array_keys($entry->getDirty()), $mutable);

            if ($changed !== []) {
                throw new LedgerIsAppendOnly(
                    "Stock entry {$entry->number} cannot be changed (".implode(', ', $changed).'). Reverse it and enter it again.',
                );
            }
        });

        static::deleting(function (StockEntry $entry) {
            throw new LedgerIsAppendOnly("Stock entry {$entry->number} cannot be deleted. Reverse it instead.");
        });
    }

    public function isReversed(): bool
    {
        return $this->status === self::REVERSED;
    }

    public function isReversal(): bool
    {
        return $this->type === self::REVERSAL;
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    /** A kit paid through fees, handed over (a sale with no money of its own). */
    public function isHandover(): bool
    {
        return $this->type === self::SALE && $this->payment === self::PAY_FEES_PAID;
    }

    /** What the screen calls this kind of entry - never "GRN" or "voucher" (§2.1). */
    public function typeLabel(): string
    {
        return match ($this->type) {
            self::OPENING => __('Starting stock'),
            self::RECEIVE => __('Stock in'),
            self::ISSUE => __('Stock out'),
            self::TRANSFER => __('Store to store'),
            self::SALE => match ($this->payment) {
                self::PAY_FEES_PAID => __('Handed over'),
                self::PAY_EXCHANGE => __('Size exchange'),
                default => __('Sold'),
            },
            self::RETURN => __('Returned'),
            self::WRITEOFF => __('Damaged or lost'),
            self::ADJUSTMENT => __('Count correction'),
            self::REVERSAL => __('Correction'),
            default => $this->type,
        };
    }

    /** @return HasMany<StockEntryLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(StockEntryLine::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<StockMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** @return BelongsTo<Store, $this> */
    public function toStore(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'to_store_id');
    }

    /** @return BelongsTo<Ledger, $this> */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'vendor_ledger_id');
    }

    /** @return BelongsTo<Lookup, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'department_id');
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<Lookup, $this> the payment_mode list row */
    public function paymentMode(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'payment_mode_id');
    }

    /** @return BelongsTo<StockEntry, $this> an exchange's sale -> its return */
    public function linkedEntry(): BelongsTo
    {
        return $this->belongsTo(StockEntry::class, 'linked_entry_id');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return BelongsTo<StockEntry, $this> the entry this one reverses */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(StockEntry::class, 'reversal_of_id');
    }

    /** @return BelongsTo<StockEntry, $this> the reversal that undid this one */
    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(StockEntry::class, 'reversed_by_id');
    }

    /** @return HasOne<StockEntry, $this> */
    public function reversal(): HasOne
    {
        return $this->hasOne(StockEntry::class, 'reversal_of_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function activityLabel(): string
    {
        return $this->number;
    }
}
