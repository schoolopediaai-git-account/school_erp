<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A corrected attendance for one student in one exam: days attended out of
 * days counted. Without one the figure is the daily register's. Written only
 * through ExamAttendanceDaysService.
 */
class ExamAttendanceDay extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'attended' => 'float',
            'out_of' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
