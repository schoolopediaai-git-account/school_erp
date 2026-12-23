<?php

namespace App\Models;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Dues closed when a student took a TC without paying (owner, 2026-11-19).
 * Written only by FeeTcAdjustmentService.
 *
 * Keeps what the student was assigned at the start and what it came to after
 * the TC. Never edited or deleted: Undo marks it undone and the row stays.
 *
 * @property int $id
 * @property int $school_id
 * @property int $student_id
 * @property int|null $academic_session_id
 * @property int|null $transfer_certificate_id
 * @property Carbon $adjusted_on
 * @property string $reason
 * @property string $assigned_amount
 * @property string $concession_amount
 * @property string $paid_amount
 * @property string $adjusted_fee
 * @property string $adjusted_fine
 * @property string $after_tc_amount
 * @property int|null $adjusted_by
 * @property Carbon|null $undone_at
 * @property int|null $undone_by
 * @property string|null $undo_reason
 */
class FeeTcAdjustment extends Model
{
    use BelongsToSchool;

    /** `reference_type` of the fee ledger waivers that closed the dues. */
    public const LEDGER_REF = 'tc_adjustment';

    /** What may change once written: being undone. */
    private const MUTABLE = ['undone_at', 'undone_by', 'undo_reason', 'updated_at'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'adjusted_on' => 'date',
            'assigned_amount' => 'decimal:2',
            'concession_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'adjusted_fee' => 'decimal:2',
            'adjusted_fine' => 'decimal:2',
            'after_tc_amount' => 'decimal:2',
            'undone_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (FeeTcAdjustment $row) {
            $changed = array_diff(array_keys($row->getDirty()), self::MUTABLE);

            if ($changed !== []) {
                throw new LedgerIsAppendOnly('A TC fee adjustment cannot change ('.implode(', ', $changed).'). Undo it and do it again.');
            }

            if ($row->getOriginal('undone_at') !== null) {
                throw new LedgerIsAppendOnly('An undone TC fee adjustment stays undone.');
            }
        });

        static::deleting(fn () => throw new LedgerIsAppendOnly('A TC fee adjustment is never deleted; undo it instead.'));
    }

    public function isUndone(): bool
    {
        return $this->undone_at !== null;
    }

    /** The adjustments that stand (not undone). */
    public function scopeStanding(Builder $query): void
    {
        $query->whereNull('undone_at');
    }

    /** The fee and the late fee closed together. */
    public function adjustedTotal(): float
    {
        return round((float) $this->adjusted_fee + (float) $this->adjusted_fine, 2);
    }

    /** @return HasMany<FeeTcAdjustmentLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(FeeTcAdjustmentLine::class);
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<TransferCertificate, $this> */
    public function transferCertificate(): BelongsTo
    {
        return $this->belongsTo(TransferCertificate::class);
    }

    /** @return BelongsTo<User, $this> */
    public function adjustedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'adjusted_by');
    }

    /** @return BelongsTo<User, $this> */
    public function undoneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'undone_by');
    }
}
