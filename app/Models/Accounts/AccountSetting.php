<?php

namespace App\Models\Accounts;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Model;

/**
 * How this school keeps its books (M10-13): cash or accrual basis, and the
 * limits that decide approvals. One row per school, made on first read.
 *
 * @property string $basis
 * @property string $approval_limit_amount
 * @property string $cashier_limit_amount
 * @property string $petty_cash_float_amount
 */
class AccountSetting extends Model
{
    use BelongsToCompany, BelongsToSchool, RecordsActivity;

    public const CASH = 'cash';

    public const ACCRUAL = 'accrual';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'approval_limit_amount' => 'decimal:2',
            'cashier_limit_amount' => 'decimal:2',
            'petty_cash_float_amount' => 'decimal:2',
            'go_live_on' => 'date',
        ];
    }

    /**
     * The current accounts company's settings (AccountsContext; every
     * company keeps its own), made with the defaults the first time.
     * `$schoolId` still pins the school.
     */
    public static function current(?int $schoolId = null): self
    {
        $schoolId ??= app(SchoolContext::class)->schoolId();

        $settings = self::query()->firstOrCreate(['school_id' => $schoolId]);

        // A new row carries the table's defaults only once it is read back.
        return $settings->wasRecentlyCreated ? $settings->refresh() : $settings;
    }

    public function isAccrual(): bool
    {
        return $this->basis === self::ACCRUAL;
    }
}
