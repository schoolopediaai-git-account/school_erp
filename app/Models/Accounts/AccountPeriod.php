<?php

namespace App\Models\Accounts;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One month of the books and whether it is locked (M10-13). No row, or a null
 * `locked_at`, means open. Written only through FinancialYearService.
 */
class AccountPeriod extends Model
{
    use BelongsToCompany, BelongsToSchool, RecordsActivity;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'month_start' => 'date',
            'locked_at' => 'datetime',
            'unlocked_at' => 'datetime',
        ];
    }

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }

    /** @return BelongsTo<FinancialYear, $this> */
    public function financialYear(): BelongsTo
    {
        return $this->belongsTo(FinancialYear::class);
    }
}
