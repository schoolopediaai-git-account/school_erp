<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use App\Models\Concerns\RecordsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One due date on a plan's calendar, for one session (M08-02).
 *
 * The calendar belongs to the session, not to the plan: "Quarterly" is the
 * same plan every year, but 2026-27's first quarter falls on a different day
 * than 2027-28's. Generated from a first due date, then editable day by day -
 * a school that shifts the third quarter for the board exams should not have
 * to rebuild its plan.
 */
class FeePlanInstalment extends Model
{
    use BelongsToSchool, BelongsToSession, RecordsActivity;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['due_date' => 'date'];
    }

    /** @return BelongsTo<FeePlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(FeePlan::class, 'fee_plan_id');
    }

    /** @return BelongsTo<AcademicSession, $this> */
    public function academicSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class);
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
}
