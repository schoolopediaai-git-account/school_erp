<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One box on a marks list: a student's marks in one part of one subject -
 * or absent. Written only through MarkEntryService.
 */
class ExamMark extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'marks' => 'decimal:2',
            'is_absent' => 'boolean',
        ];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<ExamComponent, $this> */
    public function component(): BelongsTo
    {
        return $this->belongsTo(ExamComponent::class, 'exam_component_id');
    }
}
