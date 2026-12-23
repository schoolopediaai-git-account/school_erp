<?php

namespace App\Models\Accounts;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An expense paid every month (M10-28): rent, internet, an AMC. A template
 * that reminds; the voucher is made only when somebody posts it.
 *
 * @property int $id
 * @property int $ledger_id
 * @property int $through_ledger_id
 * @property string $amount
 * @property int $day_of_month
 * @property string $narration
 * @property ?string $party
 * @property bool $is_active
 * @property ?Carbon $last_posted_on
 * @property ?Carbon $last_notified_on
 */
class RecurringExpense extends Model
{
    use BelongsToCompany, BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'day_of_month' => 'integer',
            'is_active' => 'boolean',
            'last_posted_on' => 'date',
            'last_notified_on' => 'date',
        ];
    }

    /** @return BelongsTo<Ledger, $this> */
    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class);
    }

    /** @return BelongsTo<Ledger, $this> */
    public function throughLedger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'through_ledger_id');
    }

    /** The day it falls due in the month of $date - the last day when the month is shorter. */
    public function dueOn(Carbon $date): Carbon
    {
        $month = $date->copy()->startOfMonth();

        return $month->day(min($this->day_of_month, $month->daysInMonth));
    }

    /** Whether this month's payment has been posted already. */
    public function postedIn(Carbon $date): bool
    {
        return $this->last_posted_on !== null && $this->last_posted_on->isSameMonth($date);
    }
}
