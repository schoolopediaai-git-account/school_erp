<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One student, one day. Written only through AttendanceService, which owns
 * the rules about which days can be marked.
 */
class StudentAttendance extends Model
{
    use BelongsToSchool, BelongsToSession;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<User, $this> */
    public function marker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marked_by');
    }
}
