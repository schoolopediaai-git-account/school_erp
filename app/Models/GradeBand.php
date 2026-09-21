<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One grade of a scale version: A1 from 91%, grade point 10, "Outstanding". */
class GradeBand extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'min_percent' => 'decimal:2',
            'grade_point' => 'decimal:2',
            'is_fail' => 'boolean',
        ];
    }

    /** @return BelongsTo<GradeScaleVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(GradeScaleVersion::class, 'grade_scale_version_id');
    }

    /** "A1 · Outstanding" */
    public function label(): string
    {
        return $this->remark ? $this->grade.' · '.$this->remark : $this->grade;
    }
}
