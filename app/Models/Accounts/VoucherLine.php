<?php

namespace App\Models\Accounts;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One debit or one credit of a voucher (M10-03).
 *
 * **Never updated, never deleted** (ADR-009): the model refuses both, the
 * same guard as FeeLedgerEntry. A mistake is cancelled with a reversal
 * voucher (PostingService::cancel). The voucher's date and year are copied
 * here so a balance is one SUM.
 *
 * @property int $id
 * @property int $voucher_id
 * @property int $ledger_id
 * @property int|null $academic_session_id which session's RTE claim a receipt line pays
 * @property string $debit_amount
 * @property string $credit_amount
 */
class VoucherLine extends Model
{
    use BelongsToCompany, BelongsToSchool;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'voucher_date' => 'date',
            'debit_amount' => 'decimal:2',
            'credit_amount' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(Voucher::NOT_REMOVED, fn (Builder $query) => $query->whereNull($query->getModel()->qualifyColumn('removed_at')));

        static::updating(function (VoucherLine $line) {
            throw new LedgerIsAppendOnly(
                "A voucher line cannot be changed. Cancel voucher #{$line->voucher_id} instead.",
            );
        });

        static::deleting(function (VoucherLine $line) {
            throw new LedgerIsAppendOnly(
                "A voucher line cannot be deleted. Cancel voucher #{$line->voucher_id} instead.",
            );
        });
    }

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    /** @return BelongsTo<Ledger, $this> */
    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class);
    }
}
