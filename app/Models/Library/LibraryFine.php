<?php

namespace App\Models\Library;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Concerns\BelongsToSchool;
use App\Models\FeeDemand;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A fine charged on a lending (L-20, LIBRARY_PLAN.md §9). Written only
 * through LibraryFineService.
 *
 * **No money lives here** (ADR-009). A student's fine is a bill line on the
 * "Library fine" fee head (`fee_demand_id`): the parent pays it with the
 * fees, and what is paid, waived and still owed is read from the fee ledger.
 * `amount` is what was charged - written once, the same figure as the bill
 * line's gross amount.
 *
 * Staff have no fee account, so a staff member's fine has no bill line and
 * is collected in cash; `collected_at` or `waived_at` records how it was
 * settled. Those two stamps (and who / why) are the only change a row ever
 * takes, and only from empty; anything else - and every delete - throws.
 *
 * @property int $id
 * @property int $school_id
 * @property int $library_id
 * @property int $library_issue_id
 * @property int $library_member_id
 * @property string $kind
 * @property int|null $days_late
 * @property string $amount
 * @property int|null $fee_demand_id
 * @property Carbon|null $waived_at
 * @property int|null $waived_by
 * @property string|null $waive_reason
 * @property Carbon|null $collected_at
 * @property int|null $collected_by
 * @property int|null $created_by
 * @property Carbon $created_at
 */
class LibraryFine extends Model
{
    use BelongsToSchool;

    public const KIND_LATE = 'late';

    public const KIND_LOST = 'lost';

    public const KIND_DAMAGED = 'damaged';

    public const KINDS = [self::KIND_LATE, self::KIND_LOST, self::KIND_DAMAGED];

    /** The columns that may be filled once, after the row is written. */
    private const SETTLING = ['waived_at', 'waived_by', 'waive_reason', 'collected_at', 'collected_by'];

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'days_late' => 'integer',
            'waived_at' => 'datetime',
            'collected_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (LibraryFine $fine) {
            foreach (array_keys($fine->getDirty()) as $column) {
                if (! in_array($column, self::SETTLING, true) || $fine->getOriginal($column) !== null) {
                    throw new LedgerIsAppendOnly("A library fine cannot be changed (#{$fine->id}, {$column}). Waive it instead.");
                }
            }
        });

        static::deleting(function (LibraryFine $fine) {
            throw new LedgerIsAppendOnly("A library fine cannot be deleted (#{$fine->id}). Waive it instead.");
        });
    }

    public static function kindLabel(string $kind): string
    {
        return match ($kind) {
            self::KIND_LOST => __('Book lost'),
            self::KIND_DAMAGED => __('Book damaged'),
            default => __('Late return'),
        };
    }

    /** On the student's fees, or collected at the library. */
    public function inFees(): bool
    {
        return $this->fee_demand_id !== null;
    }

    /** @return BelongsTo<Library, $this> */
    public function library(): BelongsTo
    {
        return $this->belongsTo(Library::class);
    }

    /** @return BelongsTo<LibraryIssue, $this> */
    public function issue(): BelongsTo
    {
        return $this->belongsTo(LibraryIssue::class, 'library_issue_id');
    }

    /** @return BelongsTo<LibraryMember, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(LibraryMember::class, 'library_member_id');
    }

    /** @return BelongsTo<FeeDemand, $this> */
    public function demand(): BelongsTo
    {
        return $this->belongsTo(FeeDemand::class, 'fee_demand_id');
    }

    /** @return BelongsTo<User, $this> */
    public function waiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'waived_by');
    }
}
