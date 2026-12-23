<?php

namespace App\Models\Inventory;

use App\Models\Accounts\Ledger;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An order to a shop (inventory-module.md §6, §11.4; M19-09). On screen it is
 * an "Order to a shop" - never a "PO" or "purchase order" (§2.1).
 *
 * draft -> (waiting -> passed | refused) | passed -> sent -> part_received
 * -> received; cancelled from any open state. Written only through
 * PurchaseOrderService. Never deleted - a wrong order is cancelled, and its
 * number stays on the record.
 *
 * @property int $id
 * @property int $school_id
 * @property string $number
 * @property int $store_id
 * @property int $vendor_ledger_id
 * @property Carbon $order_date
 * @property Carbon|null $expected_on
 * @property string $status
 * @property string $total_amount
 * @property string|null $notes
 * @property int|null $submitted_by
 * @property Carbon|null $submitted_at
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property int|null $refused_by
 * @property Carbon|null $refused_at
 * @property string|null $refused_reason
 * @property int|null $sent_by
 * @property Carbon|null $sent_at
 * @property Carbon|null $received_at
 * @property int|null $cancelled_by
 * @property Carbon|null $cancelled_at
 * @property string|null $cancel_reason
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property-read Store $store
 * @property-read Ledger $vendor
 * @property-read Collection<int, PurchaseOrderLine> $lines
 */
class PurchaseOrder extends Model
{
    use BelongsToSchool, RecordsActivity;

    /** Being written; may still change. */
    public const DRAFT = 'draft';

    /** Above the order limit: waiting to be passed. */
    public const WAITING = 'waiting';

    /** Not passed; may be changed and sent again. */
    public const REFUSED = 'refused';

    /** May go to the shop. */
    public const PASSED = 'passed';

    /** Handed or sent to the shop. */
    public const SENT = 'sent';

    /** Some of it came. */
    public const PART_RECEIVED = 'part_received';

    /** All of it came. */
    public const RECEIVED = 'received';

    /** Will not be bought, or no more is coming. */
    public const CANCELLED = 'cancelled';

    /** Every status, in the order the filter lists them. */
    public const STATUSES = [self::DRAFT, self::WAITING, self::REFUSED, self::PASSED, self::SENT, self::PART_RECEIVED, self::RECEIVED, self::CANCELLED];

    /** The states whose lines may still be changed. */
    public const EDITABLE = [self::DRAFT, self::REFUSED];

    /** The states goods may come in against. */
    public const RECEIVABLE = [self::PASSED, self::SENT, self::PART_RECEIVED];

    /** The states an order may be cancelled from. */
    public const CANCELLABLE = [self::DRAFT, self::WAITING, self::REFUSED, self::PASSED, self::SENT, self::PART_RECEIVED];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'order_date' => 'date',
            'expected_on' => 'date',
            'total_amount' => 'decimal:2',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'refused_at' => 'datetime',
            'sent_at' => 'datetime',
            'received_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** What the screen calls a status - in easy words (§2.1). */
    public static function statusText(string $status): string
    {
        return match ($status) {
            self::DRAFT => __('Draft'),
            self::WAITING => __('Waiting to be passed'),
            self::REFUSED => __('Refused'),
            self::PASSED => __('Passed - not sent yet'),
            self::SENT => __('Sent to the shop'),
            self::PART_RECEIVED => __('Some goods came'),
            self::RECEIVED => __('All goods came'),
            self::CANCELLED => __('Cancelled'),
            default => $status,
        };
    }

    public function statusLabel(): string
    {
        return self::statusText($this->status);
    }

    public function isEditable(): bool
    {
        return in_array($this->status, self::EDITABLE, true);
    }

    public function isReceivable(): bool
    {
        return in_array($this->status, self::RECEIVABLE, true);
    }

    public function isCancellable(): bool
    {
        return in_array($this->status, self::CANCELLABLE, true);
    }

    /** @return HasMany<PurchaseOrderLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<StockEntry, $this> the Stock in entries made against it */
    public function entries(): HasMany
    {
        return $this->hasMany(StockEntry::class)->orderBy('entry_date')->orderBy('id');
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }

    /** @return BelongsTo<Ledger, $this> the shop */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'vendor_ledger_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return BelongsTo<User, $this> */
    public function refuser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refused_by');
    }

    /** @return BelongsTo<User, $this> */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function activityLabel(): string
    {
        return __('Order :number', ['number' => $this->number]);
    }
}
