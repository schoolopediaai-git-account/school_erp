<?php

namespace App\Models;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Money received from a student who left without a TC. Written only by
 * LwtcService.
 *
 * Append-only (ADR-009): a wrong receipt is cancelled with a reason - it
 * keeps its number and its row - never edited or deleted. The only fields
 * that move after it is written are the cancellation and the voucher it
 * posted.
 *
 * `received_at` is the school's wall-clock date and time (IST) as it was
 * typed; the voucher is dated its date.
 *
 * @property int $id
 * @property int $school_id
 * @property int $lwtc_student_id
 * @property int $student_id
 * @property int|null $academic_session_id
 * @property string $receipt_no
 * @property Carbon $received_at
 * @property string $amount
 * @property string $mode_code
 * @property int|null $deposit_ledger_id
 * @property string|null $reference
 * @property string|null $note
 * @property int|null $received_by
 * @property Carbon|null $cancelled_at
 * @property int|null $cancelled_by
 * @property string|null $cancel_reason
 * @property int|null $voucher_id
 */
class LwtcReceipt extends Model
{
    use BelongsToSchool;

    /** What may change once written: being cancelled, and the voucher it posted. */
    private const MUTABLE = ['cancelled_at', 'cancelled_by', 'cancel_reason', 'voucher_id', 'updated_at'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'received_at' => 'datetime',
            'amount' => 'decimal:2',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (LwtcReceipt $receipt) {
            $changed = array_diff(array_keys($receipt->getDirty()), self::MUTABLE);

            if ($changed !== []) {
                throw new LedgerIsAppendOnly('An LWTC receipt cannot change ('.implode(', ', $changed).'). Cancel it and record the right one.');
            }

            if ($receipt->getOriginal('cancelled_at') !== null && $receipt->isDirty(['cancelled_at', 'cancelled_by', 'cancel_reason'])) {
                throw new LedgerIsAppendOnly('A cancelled LWTC receipt stays cancelled.');
            }
        });

        static::deleting(fn () => throw new LedgerIsAppendOnly('An LWTC receipt is never deleted; cancel it instead.'));
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class)->withTrashed();
    }

    /** @return BelongsTo<LwtcStudent, $this> */
    public function lwtcStudent(): BelongsTo
    {
        return $this->belongsTo(LwtcStudent::class);
    }

    /** @return BelongsTo<User, $this> */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** @return BelongsTo<User, $this> */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** @return BelongsTo<Ledger, $this> the school's bank account it went into, when one was picked */
    public function depositAccount(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'deposit_ledger_id');
    }

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    /** @return BelongsTo<AcademicSession, $this> */
    public function academicSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class);
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }
}
