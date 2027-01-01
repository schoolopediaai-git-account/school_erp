<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One normal subject a student does not take, for one session. No row = they
 * take it. Never read directly to decide who takes what - ask
 * StudentSubjectService::dropped() or subjectsFor().
 */
class StudentDroppedSubject extends Model
{
    use BelongsToSchool, BelongsToSession;

    protected $guarded = [];

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }
}
