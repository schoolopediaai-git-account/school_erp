<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
use App\Models\Concerns\RecordsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A named reduction the school gives (M08-25): "Staff ward - Rs 10,000 off tuition".
 *
 * A flat rupee amount, never a percentage (FeeRules::CONCESSION_IS_FLAT). What
 * makes it a concession rather than a number typed on a receipt is everything
 * around the amount: a reason, an approval, a validity window, and a record of
 * who it was granted to.
 *
 * Written only through FeeConcessionService.
 */
class FeeConcession extends Model
{
    use BelongsToSchool, HasLookups, RecordsActivity;

    protected $guarded = [];

    /** @return array<string, array{0: string, 1: string}> */
    public static function lookupAttributes(): array
    {
        return ['reason_code' => ['concession_reason', 'reason_id']];
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'cap_amount' => 'decimal:2',
            'requires_approval' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Lookup, $this> */
    public function reason(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'reason_id');
    }

    /** @return BelongsToMany<FeeHead, $this> empty means every head */
    public function heads(): BelongsToMany
    {
        return $this->belongsToMany(FeeHead::class, 'fee_concession_heads');
    }

    /** @return HasMany<FeeConcessionGrant, $this> */
    public function grants(): HasMany
    {
        return $this->hasMany(FeeConcessionGrant::class);
    }

    /** Does this concession come off that head? No heads named means all of them. */
    public function covers(FeeHead $head): bool
    {
        $named = $this->relationLoaded('heads') ? $this->heads : $this->heads()->get();

        return $named->isEmpty() || $named->contains('id', $head->id);
    }
}
