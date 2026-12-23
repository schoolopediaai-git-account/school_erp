<?php

namespace App\Models\Accounts;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * One thing in the fixed asset register (M10-33). Its money is on its
 * ledger; its depreciation, year by year, is in FixedAssetDepreciation.
 *
 * @property int $id
 * @property string $asset_tag
 * @property string $name
 * @property int $ledger_id
 * @property ?string $location
 * @property Carbon $purchased_on
 * @property string $cost_amount
 * @property string $method
 * @property string $rate_percent
 * @property string $opening_depreciation
 * @property ?Carbon $disposed_on
 * @property ?string $disposal_amount
 * @property ?string $notes
 * @property ?int $voucher_id
 */
class FixedAsset extends Model
{
    use BelongsToCompany, BelongsToSchool, SoftDeletes;

    public const WDV = 'wdv';

    public const SLM = 'slm';

    public const METHODS = [self::WDV, self::SLM];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'purchased_on' => 'date',
            'disposed_on' => 'date',
            'cost_amount' => 'decimal:2',
            'rate_percent' => 'decimal:2',
            'opening_depreciation' => 'decimal:2',
            'disposal_amount' => 'decimal:2',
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

    /** @return HasMany<FixedAssetDepreciation, $this> */
    public function depreciations(): HasMany
    {
        return $this->hasMany(FixedAssetDepreciation::class);
    }

    public function isDisposed(): bool
    {
        return $this->disposed_on !== null;
    }
}
