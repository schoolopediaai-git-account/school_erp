<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A student in a seat on an exam day, and the paper they sit there. */
class ExamSeat extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['row' => 'integer', 'col' => 'integer'];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<ExamSeatPlanRoom, $this> */
    public function planRoom(): BelongsTo
    {
        return $this->belongsTo(ExamSeatPlanRoom::class, 'exam_seat_plan_room_id');
    }

    /** @return BelongsTo<ExamSubject, $this> */
    public function paper(): BelongsTo
    {
        return $this->belongsTo(ExamSubject::class, 'exam_subject_id');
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

    public function label(): string
    {
        return ExamSeatPlanRoom::label($this->row, $this->col);
    }
}
