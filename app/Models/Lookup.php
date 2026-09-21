<?php

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One table for every controlled vocabulary in the system (ADR-017): religion,
 * category, mother tongue, blood group, nationality, gender, relationship.
 *
 * Two tiers, decided by `school_id`. 0 is the national catalogue every
 * school gets - the 22 scheduled languages, the reservation categories, the
 * eight blood groups. Set means this school added its own value.
 *
 * Deliberately not `BelongsToSchool`: that global scope would hide the national
 * rows, which is most of the table.
 */
class Lookup extends Model
{
    use RecordsActivity, SoftDeletesKeepingKeys;

    /** Its unique code or name carries `alive`, so a removed row frees it. */
    protected bool $keepsKeysAlive = true;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /**
     * National rows plus this school's own, national first. A national row
     * with a board is only for schools of that board - ICSE's groups are not
     * offered to a CBSE school.
     */
    public function scopeVisibleTo(Builder $query, ?int $schoolId): Builder
    {
        return $query
            ->where(fn (Builder $q) => $q->where('school_id', 0)->orWhere('school_id', $schoolId))
            ->where(fn (Builder $q) => $q->whereNull('board_code')
                ->orWhereIn('board_code', School::query()->withoutGlobalScopes()->select('board_code')->whereKey($schoolId ?? 0)))
            ->orderBy('type')
            ->orderBy('sort_order')
            ->orderBy('name');
    }

    /**
     * 0 is the national tier, not "no school". It is a plain column with no
     * foreign key, because the generated column that used to make NULL unique
     * could not carry one on older MariaDB - see the migration.
     */
    public function isNational(): bool
    {
        return (int) $this->school_id === 0;
    }
}
