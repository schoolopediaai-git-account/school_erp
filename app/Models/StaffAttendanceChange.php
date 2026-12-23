<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One manual change to a staff day: field, old and new value, who and when
 * (staff-location-attendance-plan.md §7.1 point 4). Written only through
 * AttendanceService.
 *
 * @property int $id
 * @property int $school_id
 * @property int $staff_attendance_id
 * @property string $field status / check_in / check_out / remark
 * @property string|null $old_value
 * @property string|null $new_value
 * @property int|null $changed_by
 * @property string|null $reason
 * @property Carbon $changed_at
 */
class StaffAttendanceChange extends Model
{
    use BelongsToSchool;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['changed_at' => 'datetime'];
    }

    /** @return BelongsTo<StaffAttendance, $this> */
    public function attendance(): BelongsTo
    {
        return $this->belongsTo(StaffAttendance::class, 'staff_attendance_id');
    }

    /** @return BelongsTo<User, $this> */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
