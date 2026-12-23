<?php

namespace App\Support\Access;

use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollRun;
use App\Models\Staff;
use App\Models\User;
use App\Support\License\LicenseModules;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Insidedigit\ErpLicence\License;

/**
 * What a member of staff may see of their own records and nobody else's:
 * today, their payslips (M16-15, payroll design §9, §11).
 *
 * The audience is the staff member reading about themselves - not the office
 * (who read everybody's through payroll.view on the web) and not a parent
 * (ParentScope) or a teacher looking at a class (TeachingScope). It carries
 * no ability on purpose: being that staff member is the permission. And it
 * never widens for a bigger role - an admin's token sees the admin's own
 * payslips here and nobody else's; everybody else's are on the web, behind
 * payroll.view, where looking is logged.
 *
 * A payslip is shown once its sheet is **approved or paid**. A draft is still
 * being checked and may change; a **reversed** sheet was wrong and is left
 * out altogether - the month's corrected sheet, once approved, is the one
 * the staff member sees, so the phone never shows two different payslips
 * for one month.
 */
class StaffSelfScope
{
    /** The sheet statuses whose payslips the staff member sees. */
    public const PAYSLIP_STATUSES = [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_PAID];

    /** The staff record behind this login, or a 403 saying there is none. */
    public function staffOf(?User $user): Staff
    {
        $staff = $user?->staff;

        if ($staff === null) {
            throw new AuthorizationException(__('This account is not linked to a staff record.'));
        }

        return $staff;
    }

    /**
     * Payslips: only this person's own, only from approved or paid sheets.
     * Payroll belongs to the staff licence module; with it switched off
     * there are no payslips to read - a plain 403 `forbidden`, never
     * `module_disabled`, which tells the app the whole of it is shut.
     *
     * @param  Builder<PayrollLine>  $query
     * @return Builder<PayrollLine>
     */
    public function onPayslips(Builder $query, ?User $user): Builder
    {
        $staff = $this->staffOf($user);

        if (LicenseModules::isOff('payroll.view', app(License::class)->current()->disabledModules())) {
            throw new AuthorizationException(__('Payroll is not part of this school’s licence.'));
        }

        return $query
            ->where($query->getModel()->qualifyColumn('staff_id'), $staff->id)
            ->whereHas('run', fn (Builder $run) => $run->whereIn('status', self::PAYSLIP_STATUSES));
    }
}
