<?php

namespace App\Models;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One movement of money against a student (M08-03, ADR-009).
 *
 * **Positive means the student owes more.** charge, fine and refund are
 * positive; payment, concession, waiver and rte_transfer are negative;
 * carry_forward is negative on the line it closes (FeeLedgerService::
 * carryOut - the new session's line is an ordinary charge);
 * adjustment is either. A balance is a SUM of these, never a subtraction
 * chain - which is the only reason the collect screen, the day-book, the
 * defaulter list and the parent portal can be made to agree.
 *
 * **Nothing here is ever updated or deleted.** The model refuses both, and in
 * production the database user holds no UPDATE or DELETE grant on this table
 * either (M08-04). A mistake is corrected by posting its negation with
 * `reversal_of_id` set, which leaves both the error and the correction on the
 * record - that is what an auditor is asking for when they ask for a ledger.
 *
 * Written only through FeeLedgerService.
 */
class FeeLedgerEntry extends Model
{
    use BelongsToSchool, BelongsToSession;

    /** What the price list says is owed. */
    public const CHARGE = 'charge';

    /** Given up before it fell due, from a rule. */
    public const CONCESSION = 'concession';

    /** Late fee, computed from a rule. */
    public const FINE = 'fine';

    public const PAYMENT = 'payment';

    /** Given up after it fell due, case by case, with a reason. */
    public const WAIVER = 'waiver';

    /** A correction that is neither a concession nor a waiver. */
    public const ADJUSTMENT = 'adjustment';

    /** Money handed back; the student owes it again. */
    public const REFUND = 'refund';

    /**
     * Closes a balance here, negative, so it is owed in a later session
     * instead - on a Previous year pending fees line (PreviousYearDuesService).
     * `reference_type` previous_year_due names that line's row.
     */
    public const CARRY_FORWARD = 'carry_forward';

    /** The negation of another entry. */
    public const REVERSAL = 'reversal';

    /**
     * An RTE student's covered fee, moved off the parent's dues onto the
     * government's RTE claim (design §5.10). Reduces what the parent owes,
     * like a concession - but nothing was given up: the government owes it.
     * Posted only by FeeLedgerService::rteTransfer().
     */
    public const RTE_TRANSFER = 'rte_transfer';

    /**
     * `reference_type` of the concession posted when the government's
     * per-child rate is below an RTE student's covered fee: the school's loss,
     * never the parent's (design §5.10). Told apart from a concession given by
     * a rule, so the rule's refresh never unwinds it.
     */
    public const REF_RTE_SHORTFALL = 'rte_shortfall';

    /** `reference_type` of an rte_transfer entry. */
    public const REF_RTE = 'rte';

    /**
     * `reference_type` of a concession typed at the counter for one student -
     * a rupee figure or a percentage, with a reason (FeeCounterConcessionService).
     * Not a rule's, so a concession rule's refresh never unwinds it; it
     * reduces what is owed like any concession.
     */
    public const REF_COUNTER_CONCESSION = 'counter_concession';

    /** Types that may only ever be positive - they increase what is owed. */
    public const OWES_MORE = [self::CHARGE, self::FINE, self::REFUND];

    /** Types that may only ever be negative. */
    public const OWES_LESS = [self::CONCESSION, self::PAYMENT, self::WAIVER, self::RTE_TRANSFER];

    public const TYPES = [
        self::CHARGE, self::CONCESSION, self::FINE, self::PAYMENT, self::WAIVER,
        self::ADJUSTMENT, self::REFUND, self::CARRY_FORWARD, self::REVERSAL,
        self::RTE_TRANSFER,
    ];

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'posted_at' => 'datetime',
            'value_date' => 'date',
        ];
    }

    /** A deleted entry and its reversal are on no statement (FeeEntryRemovalService). */
    public const NOT_REMOVED = 'not_removed';

    protected static function booted(): void
    {
        static::addGlobalScope(self::NOT_REMOVED, fn (Builder $query) => $query->whereNull($query->getModel()->qualifyColumn('removed_at')));

        static::updating(function (FeeLedgerEntry $entry) {
            throw new LedgerIsAppendOnly(
                "A fee ledger entry cannot be changed. Post a reversal of entry #{$entry->id} instead.",
            );
        });

        static::deleting(function (FeeLedgerEntry $entry) {
            throw new LedgerIsAppendOnly(
                "A fee ledger entry cannot be deleted. Post a reversal of entry #{$entry->id} instead.",
            );
        });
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

    /** @return BelongsTo<FeeLedgerEntry, $this> */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(FeeLedgerEntry::class, 'reversal_of_id');
    }

    /** @return HasMany<FeeLedgerEntry, $this> the reversal that undid this, if any */
    public function reversedBy(): HasMany
    {
        return $this->hasMany(FeeLedgerEntry::class, 'reversal_of_id');
    }

    public function isReversal(): bool
    {
        return $this->reversal_of_id !== null;
    }

    /** @param Builder<FeeLedgerEntry> $query */
    public function scopeOfType(Builder $query, string ...$types): void
    {
        $query->whereIn('type', $types);
    }
}
