<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One table for every controlled vocabulary in the system (ADR-017): religion,
 * category, mother tongue, blood group, nationality, gender, relationship.
 *
 * Two tiers, decided by `school_id`. NULL is the national catalogue every
 * school gets - the 22 scheduled languages, the reservation categories, the
 * eight blood groups. Set means this school added its own value.
 *
 * Deliberately not `BelongsToSchool`: that global scope would hide the national
 * rows, which is most of the table.
 */
class Lookup extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** National rows plus this school's own, national first. */
    public function scopeVisibleTo(Builder $query, ?int $schoolId): Builder
    {
        return $query
            ->where(fn (Builder $q) => $q->whereNull('school_id')->orWhere('school_id', $schoolId))
            ->orderBy('type')
            ->orderBy('sort_order')
            ->orderBy('name');
    }

    public function isNational(): bool
    {
        return $this->school_id === null;
    }
}
