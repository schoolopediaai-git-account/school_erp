<?php

namespace App\Models;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Instalments handed back to a student (owner, 2026-11-19). Written only by
 * FeeRefundService.
 *
 * Append-only (ADR-009): a wrong refund is cancelled with a reason - it keeps
 * its number and row - never edited or deleted. The only fields that move
 * after it is written are the cancellation and the voucher it posted.
 *
 * @property int $id
 * @property int $school_id
 * @property int $student_id
 * @property int|null $academic_session_id
 * @property string $refund_no
 * @property Carbon $refunded_on
 * @property string $mode_code
 * @property int|null $deposit_ledger_id
 * @property string|null $reference
 * @property string $reason
 * @property string $deduction_type
 * @property string $deduction_value
 * @property string $gross_amount
 * @property string $deduction_amount
 * @property string $net_amount
 * @property int|null $refunded_by
 * @property Carbon|null $cancelled_at
 * @property int|null $cancelled_by
 * @property string|null $cancel_reason
 * @property int|null $voucher_id
 */
class FeeRefund extends Model
{
    use BelongsToSchool;

    public const DEDUCT_NONE = 'none';

    public const DEDUCT_PERCENT = 'percent';

    public const DEDUCT_AMOUNT = 'amount';

    public const DEDUCTION_TYPES = [self::DEDUCT_NONE, self::DEDUCT_PERCENT, self::DEDUCT_AMOUNT];

    /** What may change once written: being cancelled, and the voucher it posted. */
    private const MUTABLE = ['cancelled_at', 'cancelled_by', 'cancel_reason', 'voucher_id', 'updated_at'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'refunded_on' => 'date',
            'deduction_value' => 'decimal:2',
            'gross_amount' => 'decimal:2',
            'deduction_amount' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (FeeRefund $refund) {
            $changed = array_diff(array_keys($refund->getDirty()), self::MUTABLE);

            if ($changed !== []) {
                throw new LedgerIsAppendOnly('A fee refund cannot change ('.implode(', ', $changed).'). Cancel it and record the right one.');
            }

            if ($refund->getOriginal('cancelled_at') !== null && $refund->isDirty(['cancelled_at', 'cancelled_by', 'cancel_reason'])) {
                throw new LedgerIsAppendOnly('A cancelled fee refund stays cancelled.');
            }
        });

        static::deleting(fn () => throw new LedgerIsAppendOnly('A fee refund is never deleted; cancel it instead.'));
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    /** @return HasMany<FeeRefundLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(FeeRefundLine::class);
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<Ledger, $this> the school's bank account the money went out of; null on cash */
    public function depositAccount(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'deposit_ledger_id')->withTrashed();
    }

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    /** @return BelongsTo<User, $this> */
    public function refundedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refunded_by');
    }
}
