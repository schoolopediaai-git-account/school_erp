<?php

namespace App\Models\Accounts;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One day's cash count for a cash or petty cash ledger (M10-21).
 *
 * What the books expected is frozen on the row; a difference is a journal
 * (`voucher`), so the ledger itself always agrees with the count once saved.
 *
 * @property int $id
 * @property int $ledger_id
 * @property Carbon $closing_date
 * @property string $expected_amount
 * @property string $counted_amount
 * @property string $difference_amount
 * @property array<string, int>|null $denominations
 * @property ?string $reason
 * @property ?int $voucher_id
 * @property ?int $created_by
 */
class CashClosing extends Model
{
    use BelongsToCompany, BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'closing_date' => 'date',
            'expected_amount' => 'decimal:2',
            'counted_amount' => 'decimal:2',
            'difference_amount' => 'decimal:2',
            'denominations' => 'array',
        ];
    }

    /** @return BelongsTo<Ledger, $this> */
    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class);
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
