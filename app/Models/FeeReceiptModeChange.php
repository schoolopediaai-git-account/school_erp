<?php

namespace App\Models;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Accounts\Ledger;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A receipt's payment mode changed after it was issued (owner, 2026-11-20):
 * what it was, what it became, why, who and when. Written only by
 * FeeReceiptModeChangeService; never edited or deleted.
 *
 * @property int $id
 * @property int $school_id
 * @property int $fee_receipt_id
 * @property int|null $from_mode_id
 * @property int|null $from_deposit_ledger_id
 * @property string|null $from_instrument_no
 * @property Carbon|null $from_instrument_date
 * @property int|null $from_bank_id
 * @property int|null $to_mode_id
 * @property int|null $to_deposit_ledger_id
 * @property string|null $to_instrument_no
 * @property Carbon|null $to_instrument_date
 * @property int|null $to_bank_id
 * @property string $reason
 * @property int|null $voucher_id
 * @property int|null $changed_by
 * @property Carbon $created_at
 */
class FeeReceiptModeChange extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'from_instrument_date' => 'date',
            'to_instrument_date' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LedgerIsAppendOnly('A receipt mode change is kept as it was made.'));
        static::deleting(fn () => throw new LedgerIsAppendOnly('A receipt mode change is kept as it was made.'));
    }

    /** @return BelongsTo<FeeReceipt, $this> */
    public function receipt(): BelongsTo
    {
        return $this->belongsTo(FeeReceipt::class, 'fee_receipt_id')->withoutGlobalScope(FeeReceipt::NOT_REMOVED);
    }

    /** @return BelongsTo<Lookup, $this> */
    public function fromMode(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'from_mode_id');
    }

    /** @return BelongsTo<Lookup, $this> */
    public function toMode(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'to_mode_id');
    }

    /** @return BelongsTo<Ledger, $this> */
    public function fromAccount(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'from_deposit_ledger_id')->withTrashed();
    }

    /** @return BelongsTo<Ledger, $this> */
    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'to_deposit_ledger_id')->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
