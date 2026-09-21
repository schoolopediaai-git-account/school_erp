<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One page or action one role may use. Written only through
 * PermissionService; read through Support\Access\RoleAbilities.
 */
class RoleAbility extends Model
{
    protected $guarded = [];

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }
}
