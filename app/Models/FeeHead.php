<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What the school charges for (M08-02): Tuition, Admission, Transport.
 *
 * A head is the unit every later question is asked about - what was collected
 * under it, what is owed on it, which account it posts to. The legacy ERP had
 * no such unit, which is why it could never answer "how much of this year's
 * collection was transport".
 *
 * Written only through FeeStructureService.
 */
class FeeHead extends Model
{
    use BelongsToSchool, HasLookups, RecordsActivity, SoftDeletesKeepingKeys;

    /** Its unique code or name carries `alive`, so a removed row frees it. */
    protected bool $keepsKeysAlive = true;

    protected $guarded = [];

    /** @return array<string, array{0: string, 1: string}> */
    public static function lookupAttributes(): array
    {
        return [
            'kind_code' => ['fee_head_kind', 'kind_id'],
            'applies_to_code' => ['fee_applies_to', 'applies_to_id'],
        ];
    }

    /**
     * Who the head is charged to, as a behaviour billing can branch on - the
     * school's own label for it lives on the lookup (ADR-017).
     *
     * @return array<string, string>
     */
    public static function lookupBehaviourColumns(): array
    {
        return ['applies_to_code' => 'applies_to'];
    }

    /** @return array<string, string> */
    public static function lookupBehaviourDefaults(): array
    {
        return ['applies_to_code' => self::FOR_EVERYONE];
    }

    /** Charged to every student on the price list. */
    public const FOR_EVERYONE = 'ALL';

    /** Charged only to a student admitted in the session being billed. */
    public const FOR_NEW_ADMISSIONS = 'NEW';

    /** Charged only to a student who was already on the roll before it. */
    public const FOR_CONTINUING = 'CONTINUING';

    /** Does this head fall on a student who is, or is not, new this session? */
    public function appliesTo(bool $isNewAdmission): bool
    {
        return match ($this->applies_to ?? self::FOR_EVERYONE) {
            self::FOR_NEW_ADMISSIONS => $isNewAdmission,
            self::FOR_CONTINUING => ! $isNewAdmission,
            default => true,
        };
    }

    protected function casts(): array
    {
        return [
            'is_refundable' => 'boolean',
            'charge_once' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Lookup, $this> */
    public function kind(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'kind_id');
    }

    /** @return HasMany<FeeStructureLine, $this> every price list naming it */
    public function lines(): HasMany
    {
        return $this->hasMany(FeeStructureLine::class);
    }
}
