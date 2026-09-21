<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A graded subject's grade for one student in one exam - the band itself, so
 * the scale version it came from is never in doubt. Written only through
 * MarkEntryService.
 */
class ExamGrade extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_absent' => 'boolean'];
    }

    /** @return BelongsTo<GradeBand, $this> */
    public function band(): BelongsTo
    {
        return $this->belongsTo(GradeBand::class, 'grade_band_id');
    }
}
