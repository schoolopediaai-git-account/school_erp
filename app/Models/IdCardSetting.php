<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/** The school's identity card design, one for students and one for staff. Written only through IdCardService. */
class IdCardSetting extends Model
{
    use BelongsToSchool;

    public const STUDENT = 'STUDENT';

    public const STAFF = 'STAFF';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['settings' => 'array'];
    }
}
