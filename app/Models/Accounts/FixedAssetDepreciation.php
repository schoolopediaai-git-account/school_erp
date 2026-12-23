<?php

namespace App\Models\Accounts;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How much one asset depreciated in one financial year (M10-33) - its share
 * of that year's depreciation journal. Written with the journal, never
 * changed; it counts only while its voucher counts.
 *
 * @property int $id
 * @property int $fixed_asset_id
 * @property int $financial_year_id
 * @property int $voucher_id
 * @property string $opening_value
 * @property string $amount
 * @property int $days
 */
class FixedAssetDepreciation extends Model
{
    use BelongsToCompany, BelongsToSchool;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LedgerIsAppendOnly('A depreciation row is never changed; cancel its journal instead.'));
        static::deleting(fn () => throw new LedgerIsAppendOnly('A depreciation row is never deleted; cancel its journal instead.'));
    }

    protected function casts(): array
    {
        return ['opening_value' => 'decimal:2', 'amount' => 'decimal:2'];
    }

    /** @return BelongsTo<FixedAsset, $this> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(FixedAsset::class, 'fixed_asset_id');
    }

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }
}
