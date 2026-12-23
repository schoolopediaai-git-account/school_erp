<?php

namespace App\Models\Payroll;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A salary advance or loan (payroll design §8, M16-11).
 *
 * What was given - staff, day, amount, the account it came from, its voucher
 * - is fixed once written (ADR-009); a wrong advance is cancelled (its
 * voucher reversed), never edited. The schedule - instalment, note, status -
 * may change. The balance is the amount less its recoveries, worked out by
 * StaffAdvanceService, never stored.
 *
 * Written only through StaffAdvanceService.
 *
 * @property int $id
 * @property int $school_id
 * @property int $staff_id
 * @property Carbon $given_on
 * @property string $amount
 * @property string $instalment_amount
 * @property int $instalments
 * @property int $starts_year
 * @property int $starts_month
 * @property int $through_ledger_id
 * @property int|null $voucher_id
 * @property string $status
 * @property string|null $note
 * @property Carbon|null $closed_at
 * @property int|null $closed_by
 * @property Carbon|null $cancelled_at
 * @property int|null $cancelled_by
 * @property string|null $cancel_reason
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class StaffAdvance extends Model
{
    use BelongsToSchool;

    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [self::STATUS_OPEN, self::STATUS_CLOSED, self::STATUS_CANCELLED];

    /** What was given; never changes after the row is written. */
    private const FIXED = ['school_id', 'staff_id', 'given_on', 'amount', 'through_ledger_id', 'created_by'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'given_on' => 'date',
            'amount' => 'decimal:2',
            'instalment_amount' => 'decimal:2',
            'instalments' => 'integer',
            'starts_year' => 'integer',
            'starts_month' => 'integer',
            'closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (StaffAdvance $advance) {
            $fixed = array_intersect(array_keys($advance->getDirty()), self::FIXED);

            if ($fixed !== []) {
                throw new LedgerIsAppendOnly("What was given on an advance cannot be changed (advance #{$advance->id}: ".implode(', ', $fixed).'). Cancel it and give it again.');
            }

            if ($advance->isDirty('voucher_id') && $advance->getOriginal('voucher_id') !== null) {
                throw new LedgerIsAppendOnly("The voucher of advance #{$advance->id} is already recorded.");
            }

            if ($advance->getOriginal('status') === self::STATUS_CANCELLED) {
                throw new LedgerIsAppendOnly("A cancelled advance cannot change (advance #{$advance->id}).");
            }
        });

        static::deleting(function (StaffAdvance $advance) {
            throw new LedgerIsAppendOnly("An advance is never deleted (advance #{$advance->id}). Cancel it instead.");
        });
    }

    /** "202610" for October 2026: the first month an instalment is cut. */
    public function startsKey(): int
    {
        return $this->starts_year * 100 + $this->starts_month;
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    /** @param  Builder<StaffAdvance>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->where('status', self::STATUS_OPEN);
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /** @return HasMany<StaffAdvanceRecovery, $this> */
    public function recoveries(): HasMany
    {
        return $this->hasMany(StaffAdvanceRecovery::class, 'advance_id');
    }

    /** @return HasMany<StaffAdvanceSkip, $this> */
    public function skips(): HasMany
    {
        return $this->hasMany(StaffAdvanceSkip::class, 'advance_id');
    }

    /** @return BelongsTo<Ledger, $this> */
    public function throughLedger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'through_ledger_id');
    }

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
