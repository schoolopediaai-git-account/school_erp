<?php

namespace App\Models\Payroll;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A month whose instalment of an advance is not cut (payroll design §8,
 * M16-11). Not money - a schedule note - so taking it back deletes it, but
 * only for a month whose sheet is not yet approved (StaffAdvanceService).
 *
 * @property int $id
 * @property int $school_id
 * @property int $advance_id
 * @property int $year
 * @property int $month
 * @property string|null $note
 * @property int|null $created_by
 */
class StaffAdvanceSkip extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['year' => 'integer', 'month' => 'integer'];
    }

    public function key(): int
    {
        return $this->year * 100 + $this->month;
    }

    /** @return BelongsTo<StaffAdvance, $this> */
    public function advance(): BelongsTo
    {
        return $this->belongsTo(StaffAdvance::class, 'advance_id');
    }
}
