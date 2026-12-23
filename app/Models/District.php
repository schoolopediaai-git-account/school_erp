<?php

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A district, filed under the state it is in (a `lookups` row of type state).
 *
 * Two tiers by `school_id`, as in Lookup: 0 is the built-in list of India's
 * districts that every school gets; a school id is one that school added
 * because its pupils come from somewhere the list does not name yet.
 *
 * Deliberately not `BelongsToSchool`: that scope would hide the built-in rows,
 * which are nearly all of the table. Use visibleTo() instead.
 *
 * @property int $id
 * @property int $school_id
 * @property int $state_id
 * @property string $name
 * @property bool $is_active
 */
class District extends Model
{
    use RecordsActivity, SoftDeletesKeepingKeys;

    /** Its unique (school, state, name) carries `alive`, so a removed row frees the name. */
    protected bool $keepsKeysAlive = true;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'school_id' => 'integer', 'state_id' => 'integer'];
    }

    /** @return BelongsTo<Lookup, $this> */
    public function state(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'state_id');
    }

    /** The built-in rows plus this school's own. Active or not - callers decide. */
    public function scopeVisibleTo(Builder $query, ?int $schoolId): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('school_id', 0)->orWhere('school_id', $schoolId ?? 0));
    }

    public function isBuiltIn(): bool
    {
        return $this->school_id === 0;
    }

    public function activityLabel(): string
    {
        return $this->name;
    }
}
