<?php

namespace App\Models\Inventory;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A stock count of one store - "Ginti karo" (inventory-module.md §5.6,
 * M19-12). draft -> submitted -> approved (the differences posted as one
 * adjustment entry) or rejected. Written through StockCountService.
 *
 * @property int $id
 * @property int $school_id
 * @property int $store_id
 * @property Carbon $counted_on
 * @property string $status
 * @property string|null $notes
 * @property int|null $counted_by
 * @property Carbon|null $snapshot_at
 * @property Carbon|null $submitted_at
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property int|null $rejected_by
 * @property Carbon|null $rejected_at
 * @property string|null $rejected_reason
 * @property int|null $stock_entry_id
 * @property-read Store $store
 */
class StockCount extends Model
{
    use BelongsToSchool, RecordsActivity;

    public const DRAFT = 'draft';

    public const SUBMITTED = 'submitted';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'counted_on' => 'date',
            'snapshot_at' => 'datetime',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::DRAFT => __('Counting'),
            self::SUBMITTED => __('Waiting to be passed'),
            self::APPROVED => __('Passed'),
            self::REJECTED => __('Refused'),
            default => $this->status,
        };
    }

    /** @return HasMany<StockCountLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(StockCountLine::class)->orderBy('id');
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }

    /** @return BelongsTo<StockEntry, $this> the adjustment it posted */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(StockEntry::class, 'stock_entry_id');
    }

    /** @return BelongsTo<User, $this> */
    public function counter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counted_by');
    }

    public function activityLabel(): string
    {
        return __('Stock count :date', ['date' => $this->counted_on->format('d/m/Y')]);
    }
}
