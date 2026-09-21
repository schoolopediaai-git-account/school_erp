<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A row of the exam read model (M12-08): one result's figures for a class, a
 * section or a subject. Read-only everywhere; ExamReportService writes it.
 */
class RptExamResult extends Model
{
    use BelongsToSchool;

    protected $table = 'rpt_exam_results';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'average_percent' => 'decimal:2',
            'highest_percent' => 'decimal:2',
            'lowest_percent' => 'decimal:2',
            'grades' => 'array',
            'refreshed_at' => 'datetime',
        ];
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

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    /** The whole result, not one subject. */
    public function scopeOverall(Builder $query): Builder
    {
        return $query->whereNull('subject_id');
    }

    /** The whole class, not one section. */
    public function scopeWholeClass(Builder $query): Builder
    {
        return $query->whereNull('section_id');
    }

    /**
     * Passed out of those whose result is decided, as a percentage. A subject
     * with no pass mark decides nobody, so it has none.
     */
    public function passPercent(): ?float
    {
        $decided = $this->subject_id
            ? $this->passed + $this->failed
            : $this->appeared - $this->incomplete;

        return $decided > 0 ? round($this->passed / $decided * 100, 2) : null;
    }
}
