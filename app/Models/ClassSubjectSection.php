<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Services\AcademicStructureService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One section a class-subject is limited to (docs/design/subject-sections-plan.md).
 *
 * Per academic session (plan section 11): a row limits the class-subject in
 * its academic_session_id only. A class-subject with no rows in a session is
 * taught in every section of the class that session.
 * Never read these rows directly to decide what a section is taught - ask
 * AcademicStructureService::subjectsFor() / teaches(), which know that "no rows"
 * means "all".
 */
class ClassSubjectSection extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected static function booted(): void
    {
        // The per-request map of limits must never outlive a change to it.
        static::saved(fn () => AcademicStructureService::forgetSubjectSections());
        static::deleted(fn () => AcademicStructureService::forgetSubjectSections());
    }

    /** @return BelongsTo<Section, $this> */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }
}
