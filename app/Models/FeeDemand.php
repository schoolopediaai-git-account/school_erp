<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One head, one instalment, one due date, one student (M08-03).
 *
 * A demand holds no money. Its balance is the sum of the ledger entries
 * pointing at it, and `status` records only what the ledger cannot say -
 * that it was cancelled, carried forward, or written off. **Whether it is paid
 * is never stored**, because a stored flag that disagrees with the ledger is
 * how a fee module starts lying.
 */
class FeeDemand extends Model
{
    use BelongsToSchool, BelongsToSession;

    public const OPEN = 'OPEN';

    public const CANCELLED = 'CANCELLED';

    /** Moved into the next session at rollover. */
    public const CARRIED = 'CARRIED';

    public const WRITTEN_OFF = 'WRITTEN_OFF';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'gross_amount' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<FeeAssignment, $this> */
    public function assignment(): BelongsTo
    {
        return $this->belongsTo(FeeAssignment::class, 'fee_assignment_id');
    }

    /** @return BelongsTo<FeeHead, $this> */
    public function head(): BelongsTo
    {
        return $this->belongsTo(FeeHead::class, 'fee_head_id');
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return HasMany<FeeLedgerEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(FeeLedgerEntry::class);
    }

    /** What is still owed on it. Derived, never stored. */
    public function balance(): float
    {
        return round((float) $this->entries()->sum('amount'), 2);
    }

    public function isSettled(): bool
    {
        return abs($this->balance()) < 0.005;
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    /** The day a fine may start - the due date plus the grace given. */
    public function fineStartsOn(): Carbon
    {
        return $this->due_date->copy()->addDays($this->grace_days);
    }

    /** Days past the grace on a given day; zero while it is not late. */
    public function daysOverdue(Carbon|string|null $on = null): int
    {
        $on = Carbon::parse($on ?? now())->startOfDay();

        return max(0, (int) $this->fineStartsOn()->diffInDays($on, false));
    }

    /** @param Builder<FeeDemand> $query */
    public function scopeOpen(Builder $query): void
    {
        $query->where('status', self::OPEN);
    }
}
