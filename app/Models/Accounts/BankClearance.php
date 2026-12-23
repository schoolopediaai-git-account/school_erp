<?php

namespace App\Models\Accounts;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The bank passed this bank-ledger line on `cleared_on` (M10-23). A
 * reconciliation mark beside the append-only voucher line, not money:
 * deleting it un-clears the line.
 *
 * @property int $id
 * @property int $voucher_line_id
 * @property Carbon $cleared_on
 * @property ?int $statement_line_id
 * @property ?int $created_by
 */
class BankClearance extends Model
{
    use BelongsToCompany, BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['cleared_on' => 'date'];
    }

    /** @return BelongsTo<VoucherLine, $this> */
    public function voucherLine(): BelongsTo
    {
        return $this->belongsTo(VoucherLine::class);
    }

    /** @return BelongsTo<BankStatementLine, $this> */
    public function statementLine(): BelongsTo
    {
        return $this->belongsTo(BankStatementLine::class, 'statement_line_id');
    }
}
