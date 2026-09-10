<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A student's class and section for one session. First-class on purpose (6.2):
 * a student is a permanent identity, their class is not.
 */
class Enrollment extends Model
{
    use BelongsToSchool, BelongsToSession, HasFactory;

    protected $guarded = [];

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<AcademicSession, $this> */
    public function academicSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class);
    }

    /** @return BelongsTo<SchoolClass, $this> */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    /** @return BelongsTo<Section, $this> */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    /** What the register shows: "VI / A". */
    public function classLabel(): string
    {
        $class = $this->schoolClass?->code;

        if (! $class) {
            return '—';
        }

        $section = $this->section?->name;

        return $section ? "{$class} / {$section}" : $class;
    }
}
