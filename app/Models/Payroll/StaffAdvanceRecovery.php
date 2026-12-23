<?php

namespace App\Models\Payroll;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One amount that came back of a staff advance (payroll design §8, M16-11).
 * Append-only (ADR-009): never changed, never deleted. A recovery on a sheet
 * that is later reversed gets a mirror row (negative, `reversal_of_id`).
 *
 * @property int $id
 * @property int $school_id
 * @property int $advance_id
 * @property string $kind
 * @property int|null $payroll_line_id
 * @property int $year
 * @property int $month
 * @property Carbon $recovered_on
 * @property string $amount
 * @property int|null $through_ledger_id
 * @property int|null $voucher_id
 * @property int|null $reversal_of_id
 * @property string|null $note
 * @property int|null $created_by
 */
class StaffAdvanceRecovery extends Model
{
    use BelongsToSchool;

    /** Cut on a salary sheet, written when the sheet is approved. */
    public const KIND_PAYROLL = 'payroll';

    /** Repaid in cash or to the bank, closing the advance early. */
    public const KIND_CASH = 'cash';

    /** The mirror of a payroll row whose sheet was reversed. */
    public const KIND_REVERSAL = 'reversal';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'month' => 'integer',
            'recovered_on' => 'date',
            'amount' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (StaffAdvanceRecovery $row) {
            throw new LedgerIsAppendOnly("An advance recovery cannot be changed (recovery #{$row->id}). Post a reversal instead.");
        });

        static::deleting(function (StaffAdvanceRecovery $row) {
            throw new LedgerIsAppendOnly("An advance recovery cannot be deleted (recovery #{$row->id}). Post a reversal instead.");
        });
    }

    /** @return BelongsTo<StaffAdvance, $this> */
    public function advance(): BelongsTo
    {
        return $this->belongsTo(StaffAdvance::class, 'advance_id');
    }

    /** @return BelongsTo<PayrollLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(PayrollLine::class, 'payroll_line_id');
    }
}
