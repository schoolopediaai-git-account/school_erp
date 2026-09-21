<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Where everybody sits on one day of an exam. Written only through
 * SeatPlanService.
 */
class ExamSeatPlan extends Model
{
    use BelongsToSchool;

    /** No two students of a class side by side or one behind the other. */
    public const MIX = 'MIX';

    /** A class, then the next, in roll order. */
    public const CLASS_WISE = 'CLASS';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['exam_on' => 'date', 'generated_at' => 'datetime'];
    }

    /** @return BelongsTo<Exam, $this> */
    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    /** @return HasMany<ExamSeatPlanRoom, $this> in the order they are filled */
    public function rooms(): HasMany
    {
        return $this->hasMany(ExamSeatPlanRoom::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<ExamSeat, $this> */
    public function seats(): HasMany
    {
        return $this->hasMany(ExamSeat::class);
    }

    /** @return BelongsTo<User, $this> */
    public function generatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }
}
