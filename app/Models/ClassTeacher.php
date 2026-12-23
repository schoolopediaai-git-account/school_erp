<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use App\Support\Access\TeachingScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A section's class teacher for one session: takes its first period and
 * answers for it. Next session's class has its own row.
 */
class ClassTeacher extends Model
{
    use BelongsToSchool, BelongsToSession;

    protected $guarded = [];

    /** Who teaches which class decides which students a teacher sees. */
    protected static function booted(): void
    {
        static::saved(fn () => app(TeachingScope::class)->forget());
        static::deleted(fn () => app(TeachingScope::class)->forget());
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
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
}
