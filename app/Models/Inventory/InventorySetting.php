<?php

namespace App\Models\Inventory;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A school's inventory settings, one row (M19-20). Read with current(), which
 * makes the row with the defaults the first time.
 *
 * @property int $id
 * @property int $school_id
 * @property string $writeoff_approval_limit
 * @property string $order_approval_limit an order to a shop worth more than this waits to be passed (M19-09)
 * @property bool $sells_to_students
 * @property bool $allow_sale_to_fee_dues
 * @property bool $sells_uniforms
 * @property bool $multiple_stores
 * @property bool $staff_requests
 * @property bool $handover_needs_full_payment
 * @property int|null $default_store_id
 * @property string $receive_prefix
 * @property string $issue_prefix
 * @property string $transfer_prefix
 * @property string $opening_prefix
 * @property string $reversal_prefix
 * @property string $sale_prefix
 * @property string $return_prefix
 * @property string $writeoff_prefix
 * @property string $adjustment_prefix
 * @property string $handover_prefix
 * @property string $request_prefix "Ask for items" numbers, ASK/2026-27/0001 (M19-31)
 * @property string $order_prefix orders to a shop, ORD/2026-27/0001 (M19-09)
 */
class InventorySetting extends Model
{
    use BelongsToSchool, RecordsActivity;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'writeoff_approval_limit' => 'decimal:2',
            'order_approval_limit' => 'decimal:2',
            'sells_to_students' => 'boolean',
            'allow_sale_to_fee_dues' => 'boolean',
            'sells_uniforms' => 'boolean',
            'multiple_stores' => 'boolean',
            'staff_requests' => 'boolean',
            'handover_needs_full_payment' => 'boolean',
        ];
    }

    /** This school's row, made with the defaults when there is none yet. */
    public static function current(): self
    {
        $schoolId = app(SchoolContext::class)->schoolId();

        return self::query()->firstOrCreate(['school_id' => $schoolId]);
    }

    /**
     * Every prefix column, in the order Settings shows them - the entry kinds,
     * then orders to a shop (ORD) and "Ask for items" requests (ASK), which
     * are numbered in the same style and so must not share letters either.
     */
    public const PREFIX_COLUMNS = [
        'receive_prefix', 'issue_prefix', 'transfer_prefix', 'opening_prefix', 'reversal_prefix',
        'sale_prefix', 'return_prefix', 'writeoff_prefix', 'adjustment_prefix', 'handover_prefix',
        'order_prefix', 'request_prefix',
    ];

    /** The number prefix for an entry type: IN, OUT, TRF, OPN, REV, SALE, RET, WO, ADJ, HND. */
    public function prefixFor(string $type): string
    {
        return match ($type) {
            StockEntry::RECEIVE => $this->receive_prefix,
            StockEntry::ISSUE => $this->issue_prefix,
            StockEntry::TRANSFER => $this->transfer_prefix,
            StockEntry::OPENING => $this->opening_prefix,
            StockEntry::REVERSAL => $this->reversal_prefix,
            StockEntry::SALE => $this->sale_prefix,
            StockEntry::RETURN => $this->return_prefix,
            StockEntry::WRITEOFF => $this->writeoff_prefix,
            StockEntry::ADJUSTMENT => $this->adjustment_prefix,
            StockEntry::HANDOVER => $this->handover_prefix,
            default => strtoupper(substr($type, 0, 3)),
        };
    }

    /** @return BelongsTo<Store, $this> */
    public function defaultStore(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'default_store_id');
    }

    public function activityLabel(): string
    {
        return __('Store settings');
    }
}
