<?php

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Who someone is in the school (ADR-004).
 *
 * Not a `lookups` row on purpose: code branches on a role - the nav, the
 * policies, the dashboard someone lands on - so a value added from Settings
 * that the code has never heard of would be an account that can do nothing,
 * silently.
 */
class Role extends Model
{
    use RecordsActivity, SoftDeletesKeepingKeys;

    /** Its unique code or name carries `alive`, so a removed row frees it. */
    protected bool $keepsKeysAlive = true;

    protected $guarded = [];

    /** Every population that signs in, not only the ones on the payroll. */
    public const SCOPES = ['system', 'staff', 'student', 'parent'];

    protected function casts(): array
    {
        return ['is_system' => 'boolean', 'abilities_configured_at' => 'datetime'];
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * What the school decided this role may use, when it has decided anything
     * (Settings -> Permissions). Read through Support\Access\RoleAbilities.
     *
     * @return HasMany<RoleAbility, $this>
     */
    public function abilities(): HasMany
    {
        return $this->hasMany(RoleAbility::class);
    }

    /** @return HasMany<Staff, $this> */
    public function staff(): HasMany
    {
        return $this->hasMany(Staff::class);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }

    /** The roles a staff member can hold: their own, plus the two admin ones. */
    public function scopeForStaff(Builder $query): Builder
    {
        return $query->whereIn('scope', ['system', 'staff']);
    }

    /** The parents' role - the one the parent app's own ticks belong to. */
    public function isForParents(): bool
    {
        return $this->scope === 'parent';
    }

    /**
     * The roles somebody signs in to this application with: staff, and the
     * parents. What Settings -> Permissions offers.
     */
    public function scopeSignsIn(Builder $query): Builder
    {
        return $query->whereIn('scope', ['system', 'staff', 'parent']);
    }

    /**
     * Runs the school. Kept as a question the code asks, not a string it
     * repeats in fifteen places.
     */
    public function isSuperAdmin(): bool
    {
        return $this->code === 'super_admin';
    }
}
