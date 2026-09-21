<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A room used on an exam day, laid out as rows and columns of seats. */
class ExamSeatPlanRoom extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['rows' => 'integer', 'columns' => 'integer'];
    }

    /** @return BelongsTo<Room, $this> */
    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function invigilator(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'invigilator_id');
    }

    /** @return HasMany<ExamSeat, $this> */
    public function seats(): HasMany
    {
        return $this->hasMany(ExamSeat::class);
    }

    public function capacity(): int
    {
        return $this->rows * $this->columns;
    }

    /** "B4": row B, seat 4. */
    public static function label(int $row, int $col): string
    {
        $letters = '';

        for ($n = $row; $n > 0; $n = intdiv($n - 1, 26)) {
            $letters = chr(65 + ($n - 1) % 26).$letters;
        }

        return $letters.$col;
    }
}
