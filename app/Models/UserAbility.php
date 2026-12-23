<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One page or action where one person differs from their role: granted adds
 * it, not granted takes it away. Written only through LoginControlService;
 * read through Support\Access\RoleAbilities.
 */
class UserAbility extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['granted' => 'boolean'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
