<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Model;

/**
 * A day the school is shut on top of Sundays. Nobody is marked on it and it
 * is not a working day in any percentage.
 */
class Holiday extends Model
{
    use BelongsToSchool, BelongsToSession, SoftDeletesKeepingKeys;

    /** Its unique code or name carries `alive`, so a removed row frees it. */
    protected bool $keepsKeysAlive = true;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }
}
