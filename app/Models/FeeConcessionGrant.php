<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use App\Models\Concerns\RecordsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * This student has this concession, from this date (M08-25).
 *
 * A grant that needs approval starts PENDING and reduces nobody's bill until
 * somebody with the ability approves it - which is the difference between a
 * concession register and a box on a screen.
 */
class FeeConcessionGrant extends Model
{
    use BelongsToSchool, BelongsToSession, RecordsActivity;

    /** Granted, waiting for somebody to approve it. Charges nothing yet. */
    public const PENDING = 'PENDING';

    public const ACTIVE = 'ACTIVE';

    /** Taken away. The entries it already posted are reversed, not deleted. */
    public const REVOKED = 'REVOKED';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'valid_from' => 'date',
            'valid_to' => 'date',
            'approved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<FeeConcession, $this> */
    public function concession(): BelongsTo
    {
        return $this->belongsTo(FeeConcession::class, 'fee_concession_id');
    }

    /** @return BelongsTo<User, $this> who approved it, when it needed approving */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** Is it in force on this day - approved, started, and not yet expired? */
    public function appliesOn(Carbon|string|null $day = null): bool
    {
        if ($this->status !== self::ACTIVE) {
            return false;
        }

        $day = Carbon::parse($day ?? now())->startOfDay();

        return $this->valid_from->lte($day)
            && ($this->valid_to === null || $this->valid_to->gte($day));
    }

    public function activityLabel(): string
    {
        return trim(($this->student?->fullName() ?? 'student').' · '.($this->concession?->name ?? ''));
    }

    /** @param  Builder<FeeConcessionGrant>  $query */
    public function scopeLive(Builder $query): void
    {
        $query->where('status', self::ACTIVE);
    }
}
