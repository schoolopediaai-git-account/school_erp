<?php

namespace App\Models\Accounts;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The accounts year, 1 April to 31 March (ADR-022, M10-13).
 *
 * Never chosen by a user: a voucher's year follows from its date, and the
 * row is made the first time a date falls inside it
 * (Services\Accounts\FinancialYearService::forDate).
 *
 * @property int $id
 * @property int $school_id
 * @property string $name
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property string $status
 */
class FinancialYear extends Model
{
    use BelongsToCompany, BelongsToSchool;

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'closed_at' => 'datetime',
        ];
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    /** @return HasMany<Voucher, $this> */
    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class);
    }

    /** @return HasMany<AccountPeriod, $this> */
    public function periods(): HasMany
    {
        return $this->hasMany(AccountPeriod::class);
    }
}
