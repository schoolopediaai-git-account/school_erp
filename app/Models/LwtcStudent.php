<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A student who left without a TC (owner, 2026-10-24). Written only by
 * LwtcService.
 *
 * One row per student per school, ever: marking a student who was made
 * active again reopens this row. Open while reactivated_at is null.
 *
 * Due is typed by hand; what was received is the sum of the receipts not
 * cancelled; the balance is the difference. Neither is stored (ADR-009).
 *
 * For a list, load the sum once with withReceived() - received() then reads
 * it instead of asking the database row by row.
 *
 * Not session-scoped: a student left once, and the list runs across years.
 *
 * @property int $id
 * @property int $school_id
 * @property int $student_id
 * @property Carbon $marked_on
 * @property int|null $marked_by
 * @property int|null $previous_status_id
 * @property int|null $enrollment_id
 * @property string|null $previous_enrollment_status
 * @property string $due_amount
 * @property string|null $note
 * @property Carbon|null $reactivated_at
 * @property int|null $reactivated_by
 */
class LwtcStudent extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'marked_on' => 'date',
            'due_amount' => 'decimal:2',
            'reactivated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        // A removed student still owes what they owe.
        return $this->belongsTo(Student::class)->withTrashed();
    }

    /** @return HasMany<LwtcReceipt, $this> */
    public function receipts(): HasMany
    {
        return $this->hasMany(LwtcReceipt::class);
    }

    /** @return HasMany<LwtcReceipt, $this> the receipts that still count */
    public function activeReceipts(): HasMany
    {
        return $this->hasMany(LwtcReceipt::class)->whereNull('cancelled_at');
    }

    /** @return BelongsTo<User, $this> */
    public function markedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marked_by');
    }

    /** @return BelongsTo<User, $this> */
    public function reactivatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reactivated_by');
    }

    /** @return BelongsTo<Lookup, $this> */
    public function previousStatus(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'previous_status_id');
    }

    /**
     * Adds `received_sum` (receipts not cancelled), so a page of rows asks
     * the database once.
     *
     * @param  Builder<LwtcStudent>  $query
     * @return Builder<LwtcStudent>
     */
    public function scopeWithReceived(Builder $query): Builder
    {
        return $query->withSum('activeReceipts as received_sum', 'amount');
    }

    /** @param  Builder<LwtcStudent>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('reactivated_at');
    }

    public function isOpen(): bool
    {
        return $this->reactivated_at === null;
    }

    /** What was received, receipts cancelled left out: "1500.00". */
    public function received(): string
    {
        if (array_key_exists('received_sum', $this->attributes)) {
            $sum = $this->attributes['received_sum'];
        } elseif ($this->relationLoaded('activeReceipts')) {
            $sum = $this->activeReceipts->reduce(fn (string $carry, LwtcReceipt $r) => bcadd($carry, (string) $r->amount, 2), '0');
        } else {
            $sum = $this->activeReceipts()->sum('amount');
        }

        return bcadd((string) ($sum ?? '0'), '0', 2);
    }

    /** Due less received: "3500.00". */
    public function balance(): string
    {
        return bcsub(bcadd((string) $this->due_amount, '0', 2), $this->received(), 2);
    }
}
