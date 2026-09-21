<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One staff member, one day. Written only through AttendanceService.
 */
class StaffAttendance extends Model
{
    use BelongsToSchool, BelongsToSession;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /** "09:05", or null. The column comes back as "09:05:00". */
    public function checkIn(): ?string
    {
        return $this->check_in ? substr($this->check_in, 0, 5) : null;
    }

    public function checkOut(): ?string
    {
        return $this->check_out ? substr($this->check_out, 0, 5) : null;
    }
}
