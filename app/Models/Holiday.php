<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use Illuminate\Database\Eloquent\Model;

/**
 * A day the school is shut on top of Sundays. Nobody is marked on it and it
 * is not a working day in any percentage.
 */
class Holiday extends Model
{
    use BelongsToSchool, BelongsToSession;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }
}
