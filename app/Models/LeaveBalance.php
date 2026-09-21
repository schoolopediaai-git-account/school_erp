<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What one person was given of one kind of leave, this session. */
class LeaveBalance extends Model
{
    use BelongsToSchool, BelongsToSession;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['allotted' => 'decimal:1', 'carried_in' => 'decimal:1'];
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /** @return BelongsTo<LeaveType, $this> */
    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    /** Everything they may take before the balance runs out. */
    public function total(): float
    {
        return (float) $this->allotted + (float) $this->carried_in;
    }
}
