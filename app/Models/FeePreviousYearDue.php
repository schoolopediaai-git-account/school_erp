<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A "Previous year pending fees" line on a student's fees this session
 * (owner, 2026-10-24). Written only by PreviousYearDuesService.
 *
 * The money is on the fee demand (fee_demand_id) and its ledger entries;
 * this row says which year it is for, what was carried forward from the
 * previous session (the carry_forward entries name this row), who added it,
 * and - once taken off - who removed it and why.
 *
 * @property int $id
 * @property int $school_id
 * @property int $academic_session_id
 * @property int $student_id
 * @property int|null $fee_demand_id
 * @property string $for_year
 * @property int|null $from_session_id
 * @property string $amount
 * @property string $carried_amount
 * @property string|null $note
 * @property int|null $created_by
 * @property Carbon|null $removed_at
 * @property int|null $removed_by
 * @property string|null $removed_reason
 * @property Carbon|null $created_at
 */
class FeePreviousYearDue extends Model
{
    use BelongsToSchool, BelongsToSession;

    /** `reference_type` on the line's charge and on every carry_forward entry it made. */
    public const LEDGER_REF = 'previous_year_due';

    /** The system fee head the line is billed on. */
    public const HEAD_KEY = 'previous_year_dues';

    public const HEAD_CODE = 'PREV_DUES';

    public const HEAD_NAME = 'Previous year pending fees';

    protected $table = 'fee_previous_year_dues';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'carried_amount' => 'decimal:2',
            'removed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<FeeDemand, $this> */
    public function demand(): BelongsTo
    {
        return $this->belongsTo(FeeDemand::class, 'fee_demand_id');
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isRemoved(): bool
    {
        return $this->removed_at !== null;
    }
}
