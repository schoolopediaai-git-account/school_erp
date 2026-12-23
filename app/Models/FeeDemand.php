<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use App\Support\Fees\FeeRules;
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

    /**
     * A quarter now paid month by month (owner, 2026-10-13). What was still
     * owed on it was moved onto its monthly lines (`split_from_id` points
     * here), so its balance is zero and it is never billed, fined or counted
     * as billed again - the monthly lines are.
     */
    public const SPLIT = 'SPLIT';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'gross_amount' => 'decimal:2',
            'split_part' => 'integer',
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

    /** @return BelongsTo<FeeDemand, $this> the quarter a monthly line came from */
    public function splitFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'split_from_id');
    }

    /** @return HasMany<FeeDemand, $this> the monthly lines a quarter was split into */
    public function splitParts(): HasMany
    {
        return $this->hasMany(self::class, 'split_from_id')->orderBy('split_part');
    }

    /** @return BelongsTo<FeeInstalmentSplit, $this> */
    public function split(): BelongsTo
    {
        return $this->belongsTo(FeeInstalmentSplit::class, 'fee_instalment_split_id');
    }

    public function isSplit(): bool
    {
        return $this->status === self::SPLIT;
    }

    /** One month of a quarter paid month by month. */
    public function isSplitPart(): bool
    {
        return (int) $this->split_part > 0;
    }

    /**
     * What a quarter now paid month by month moved onto its monthly lines:
     * the split adjustments still standing on it. Zero on any other line.
     */
    public function movedToMonths(): float
    {
        if (! $this->isSplit()) {
            return 0.0;
        }

        return round(abs((float) $this->entries()
            ->where('type', FeeLedgerEntry::ADJUSTMENT)
            ->where('reference_type', FeeInstalmentSplit::LEDGER_REF)
            ->whereDoesntHave('reversedBy')
            ->sum('amount')), 2);
    }

    /**
     * What the price list billed on this line before any of it was moved to
     * monthly lines - the figure a concession rule is worked out on.
     */
    public function fullGross(): float
    {
        return round((float) $this->gross_amount + $this->movedToMonths(), 2);
    }

    /**
     * "Jul-Sep": the months the quarter a monthly line came from was spread
     * over. Empty on an ordinary line.
     */
    public function splitRange(): string
    {
        if (! $this->isSplitPart()) {
            return '';
        }

        if ($this->splitRangeLabel === null) {
            $dates = self::query()
                ->where('split_from_id', $this->split_from_id)
                ->where('fee_instalment_split_id', $this->fee_instalment_split_id)
                ->selectRaw('MIN(due_date) AS first_due, MAX(due_date) AS last_due')
                ->toBase()
                ->first();

            $first = Carbon::parse($dates->first_due ?? $this->due_date);
            $last = Carbon::parse($dates->last_due ?? $this->due_date);

            $this->splitRangeLabel = $first->isSameMonth($last)
                ? $first->translatedFormat('M')
                : $first->translatedFormat('M').'-'.$last->translatedFormat('M');
        }

        return $this->splitRangeLabel;
    }

    /** The split range once read, on this instance only. */
    private ?string $splitRangeLabel = null;

    /**
     * How the line is named next to its head: "Instalment 2", or for a
     * monthly line "August (from Jul-Sep)".
     */
    public function instalmentLabel(): string
    {
        // Named by its plan's "When it falls due" (owner, 2026-11-18): "One time".
        if ($this->isOneTimeFee()) {
            return self::oneTimeInstalmentIds()[(int) $this->fee_plan_instalment_id] ?: __('One-time');
        }

        if ($this->isSplitPart() && $this->due_date !== null) {
            return __(':month (from :range)', ['month' => $this->due_date->translatedFormat('F'), 'range' => $this->splitRange()]);
        }

        return __('Instalment :n', ['n' => $this->instalment_seq]);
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

    /**
     * Raised by the system on its own - a library fine (L-20) - rather than
     * from a fee assignment's price list. No concession and no late fee
     * reaches it, and nothing that re-bills an assignment touches it.
     */
    public function isOneOff(): bool
    {
        return $this->fee_assignment_id === null;
    }

    /**
     * A fee charged once - a line of a one-time plan: registration, admission,
     * CBSE registration (owner, 2026-11-18: "yea koi installment nehi hai, so
     * ismain late fee vi nehi lage ga, yea registration fees hai" - decided by
     * the head's "When it falls due"). It is named by its plan ("One time"),
     * not "Instalment 1", and is never late: no days late,
     * no "Overdue", no late fee - unless the school's late fee rule says
     * fine_on_one_time (owner, 2026-11-24) (FeeCalculationService::dueFine goes by
     * daysOverdue(); a fine posted on it before is taken back by the next
     * refresh).
     */
    public function isOneTimeFee(): bool
    {
        return $this->fee_plan_instalment_id !== null
            && isset(self::oneTimeInstalmentIds()[(int) $this->fee_plan_instalment_id]);
    }

    /**
     * Every instalment of a one-time plan, with its plan's name - read once a
     * request (a fee list asks for hundreds of lines).
     *
     * @return array<int, string>
     */
    private static function oneTimeInstalmentIds(): array
    {
        return once(fn () => FeePlanInstalment::query()
            ->join('fee_plans', 'fee_plans.id', '=', 'fee_plan_instalments.fee_plan_id')
            ->where('fee_plans.cycle', FeePlan::ONE_TIME)
            ->pluck('fee_plans.name', 'fee_plan_instalments.id')
            ->mapWithKeys(fn ($name, $id) => [(int) $id => trim((string) $name)])
            ->all());
    }

    /**
     * The day a fine may start - the due date plus the grace. The school's
     * late fee on Fee setup says how many days, for every bill; until it is
     * saved, the grace this line was billed with.
     */
    public function fineStartsOn(): Carbon
    {
        return $this->due_date->copy()->addDays(FeeFineRule::current()->grace_days ?? $this->grace_days);
    }

    /** Days past the grace on a given day; zero while it is not late. */
    public function daysOverdue(Carbon|string|null $on = null): int
    {
        // A fee charged once is never late, so it never attracts a late fee -
        // unless the school ticks "Add the late fee to one-time fees too" on
        // Fee setup → Late fee (owner, 2026-11-24).
        if ($this->isOneTimeFee() && ! FeeFineRule::current()->fine_on_one_time) {
            return 0;
        }

        $on = Carbon::parse($on ?? now())->startOfDay();

        return max(0, (int) $this->fineStartsOn()->diffInDays($on, false));
    }

    /**
     * Whether the rule's "From date" leaves this line out: an instalment due
     * before it never takes a late fee (old fees, brought in from the school's
     * sheet); one due on or after it takes the rule in full, counted from its
     * own due date (owner, 2026-11-25). No date - every line takes it.
     */
    public function beforeFineStart(): bool
    {
        $from = FeeFineRule::current()->applies_from;

        return $from !== null && $this->due_date !== null
            && $this->due_date->copy()->startOfDay()->lt($from->copy()->startOfDay());
    }

    /**
     * The days late the late fee is worked out on: daysOverdue(), or none for
     * a line due before the rule's "From date". The days shown as overdue
     * stay daysOverdue().
     */
    public function fineDaysLate(Carbon|string|null $on = null): int
    {
        return $this->beforeFineStart() ? 0 : $this->daysOverdue($on);
    }

    /**
     * Calendar months late the late fee is worked out on (a part month is
     * one), from the day after the grace - each month's own length and a
     * 366-day year count as they fall (owner, 2026-11-25). None for a line
     * due before the rule's "From date".
     */
    public function fineMonthsLate(Carbon|string|null $on = null): int
    {
        return $this->beforeFineStart() ? 0 : $this->monthsOverdue($on);
    }

    /** Calendar months past the grace on a given day - "2 months late" on Collect fees. */
    public function monthsOverdue(Carbon|string|null $on = null): int
    {
        return $this->daysOverdue($on) <= 0
            ? 0
            : FeeRules::calendarMonthsLate($this->fineStartsOn()->copy()->startOfDay()->addDay(), Carbon::parse($on ?? now()));
    }

    /** @param Builder<FeeDemand> $query */
    public function scopeOpen(Builder $query): void
    {
        $query->where('status', self::OPEN);
    }
}
