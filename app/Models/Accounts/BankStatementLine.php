<?php

namespace App\Models\Accounts;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A line of an uploaded bank statement (M10-23). The amounts are the bank's
 * side: `debit_amount` a withdrawal, `credit_amount` a deposit.
 *
 * @property int $id
 * @property int $ledger_id
 * @property Carbon $txn_date
 * @property ?string $description
 * @property ?string $reference
 * @property string $debit_amount
 * @property string $credit_amount
 * @property ?string $balance_amount
 * @property ?int $matched_voucher_line_id
 * @property ?int $imported_by
 * @property string $batch
 */
class BankStatementLine extends Model
{
    use BelongsToCompany, BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'txn_date' => 'date',
            'debit_amount' => 'decimal:2',
            'credit_amount' => 'decimal:2',
            'balance_amount' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Ledger, $this> */
    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class);
    }

    /** @return BelongsTo<VoucherLine, $this> */
    public function matchedLine(): BelongsTo
    {
        return $this->belongsTo(VoucherLine::class, 'matched_voucher_line_id');
    }

    public function isWithdrawal(): bool
    {
        return bccomp((string) $this->debit_amount, '0', 2) > 0;
    }

    /** The amount, whichever side it is on. */
    public function amount(): string
    {
        return $this->isWithdrawal() ? (string) $this->debit_amount : (string) $this->credit_amount;
    }
}
