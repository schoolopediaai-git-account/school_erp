<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The class teacher's remark on a student's result. */
class ResultRemark extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    /** @return BelongsTo<User, $this> */
    public function writtenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'written_by');
    }
}
