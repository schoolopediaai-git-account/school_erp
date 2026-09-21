<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One student's result, stored whole when it is made: `subjects` holds every
 * subject's marks and grade as they stood, so it reads the same next year.
 */
class Result extends Model
{
    use BelongsToSchool;

    public const PASS = 'PASS';

    public const COMPARTMENT = 'COMPARTMENT';

    public const FAIL = 'FAIL';

    /** A mark is missing somewhere - not a result yet. */
    public const INCOMPLETE = 'INCOMPLETE';

    /** Attendance below the result's rule. */
    public const NOT_ELIGIBLE = 'NOT_ELIGIBLE';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'obtained' => 'decimal:2',
            'max' => 'decimal:2',
            'percent' => 'decimal:2',
            'attendance_percent' => 'decimal:2',
            'subjects' => 'array',
            'rank' => 'integer',
            'section_rank' => 'integer',
            'failed_subjects' => 'integer',
        ];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<ResultSetup, $this> */
    public function setup(): BelongsTo
    {
        return $this->belongsTo(ResultSetup::class, 'result_setup_id');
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

    /** @return array<string, string> */
    public static function statusLabels(): array
    {
        return [
            self::PASS => __('Passed'),
            self::COMPARTMENT => __('Compartment'),
            self::FAIL => __('Not passed'),
            self::INCOMPLETE => __('Marks missing'),
            self::NOT_ELIGIBLE => __('Not eligible — attendance'),
        ];
    }

    public function statusLabel(): string
    {
        return self::statusLabels()[$this->status] ?? $this->status;
    }
}
