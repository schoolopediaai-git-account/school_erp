<?php

namespace App\Models;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use App\Models\Concerns\HasLookups;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A numbered receipt (M08-09). A financial document, not a view of the ledger.
 *
 * Stored as issued and never regenerated: a reprint months later has to read
 * the same, whatever the price list says by then (M08-18). Its lines carry the
 * head name and the due date frozen at the time for exactly that reason.
 *
 * Deleting one is refused outright. Cancelling keeps the number, records who
 * and why, and points at the receipt that replaced it - a gap in a receipt
 * series is the first thing an auditor asks about.
 *
 * Written only through FeeCollectionService.
 */
class FeeReceipt extends Model
{
    use BelongsToSchool, BelongsToSession, HasLookups;

    public const ISSUED = 'ISSUED';

    public const CANCELLED = 'CANCELLED';

    protected $guarded = [];

    /** @return array<string, array{0: string, 1: string}> */
    public static function lookupAttributes(): array
    {
        return ['mode_code' => ['payment_mode', 'mode_id']];
    }

    protected function casts(): array
    {
        return [
            'receipt_date' => 'date',
            'instrument_date' => 'date',
            'total_amount' => 'decimal:2',
            'fine_amount' => 'decimal:2',
            'advance_amount' => 'decimal:2',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (FeeReceipt $receipt) {
            throw new LedgerIsAppendOnly(
                "Receipt {$receipt->receipt_no} cannot be deleted. Cancel it and issue a replacement instead.",
            );
        });
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return HasMany<FeeReceiptLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(FeeReceiptLine::class);
    }

    /** @return BelongsTo<Lookup, $this> */
    public function mode(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'mode_id');
    }

    /** @return BelongsTo<AcademicSession, $this> */
    public function academicSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class);
    }

    /** @return BelongsTo<School, $this> */
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    /** @return BelongsTo<User, $this> who took the money */
    public function collectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collected_by');
    }

    /** @return BelongsTo<FeeReceipt, $this> */
    public function replacedBy(): BelongsTo
    {
        return $this->belongsTo(FeeReceipt::class, 'replaced_by_receipt_id');
    }

    public function isCancelled(): bool
    {
        return $this->status === self::CANCELLED;
    }

    /** What the receipt cleared of the fee itself, fine excluded. */
    public function principalAmount(): float
    {
        return round((float) $this->total_amount - (float) $this->fine_amount, 2);
    }

    public function activityLabel(): string
    {
        return $this->receipt_no;
    }

    /** @param  Builder<FeeReceipt>  $query */
    public function scopeIssued(Builder $query): void
    {
        $query->where('status', self::ISSUED);
    }
}
