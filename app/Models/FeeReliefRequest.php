<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A waive off, typed concession or late fee waiver above the counter limit,
 * waiting for the principal (App\Services\FeeReliefApprovalService).
 *
 * @property int $id
 * @property int $student_id
 * @property string $kind
 * @property string $waive_amount
 * @property ?string $waive_reason
 * @property string $concession_amount
 * @property ?string $concession_reason
 * @property ?array<int, int> $demand_ids
 * @property Carbon $value_date
 * @property string $status
 * @property int $requested_by
 * @property ?int $decided_by
 * @property ?Carbon $decided_at
 * @property ?string $decision_note
 */
class FeeReliefRequest extends Model
{
    use BelongsToSchool, BelongsToSession;

    public const COLLECT = 'collect';

    public const FINE = 'fine';

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REFUSED = 'refused';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'waive_amount' => 'decimal:2',
            'concession_amount' => 'decimal:2',
            'demand_ids' => 'array',
            'value_date' => 'date',
            'decided_at' => 'datetime',
        ];
    }

    /** What is asked for, in rupees: waiver and concession together. */
    public function total(): float
    {
        return round((float) $this->waive_amount + (float) $this->concession_amount, 2);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::PENDING);
    }
}
