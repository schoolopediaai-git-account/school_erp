<?php

namespace App\Services\Payroll;

use App\Exceptions\DomainRefusal;
use App\Models\Payroll\PayrollSetting;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The school's payroll settings on a day (payroll design §5.1, §6, §15).
 *
 * Effective-dated (ADR-011): a change is saved from a date, and a month is
 * always worked out with the row in force on it - so raising the PF ceiling
 * from April never touches March. With nothing saved, the §15 defaults
 * apply: calendar days, deductions from attendance on, lates cut nothing,
 * PF 12% + 12% on wages up to ₹15,000, ESI 0.75% + 3.25% up to ₹21,000 gross.
 *
 * These are defaults, not the accountant's sign-off (M16-01 is still open).
 */
class PayrollSettingsService
{
    /** @var array<string, mixed> */
    public const DEFAULTS = [
        'day_basis' => PayrollSetting::DAY_BASIS_CALENDAR,
        'attendance_deduction' => true,
        'lates_per_half_day' => null,
        'pf_employee_rate' => '12.000',
        'pf_employer_rate' => '12.000',
        'pf_wage_ceiling' => '15000.00',
        'esi_employee_rate' => '0.750',
        'esi_employer_rate' => '3.250',
        'esi_gross_limit' => '21000.00',
    ];

    /** The date an unsaved default setting reads as in force from. */
    public const DEFAULTS_FROM = '2000-01-01';

    /**
     * The settings in force on this day. Never null: with nothing saved on or
     * before it, an unsaved instance carrying DEFAULTS.
     */
    public function on(CarbonInterface $date): PayrollSetting
    {
        $saved = PayrollSetting::query()
            ->whereDate('effective_from', '<=', $date->toDateString())
            ->orderByDesc('effective_from')
            ->first();

        return $saved ?? new PayrollSetting([...self::DEFAULTS, 'effective_from' => self::DEFAULTS_FROM]);
    }

    /**
     * Save settings in force from $from. Keys left out keep the value in
     * force on that day. Saving the same date again replaces that row.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(array $data, CarbonInterface|string $from): PayrollSetting
    {
        $from = $from instanceof CarbonInterface ? $from->copy()->startOfDay() : Carbon::parse($from)->startOfDay();
        $current = $this->on($from);

        $values = [];

        foreach (array_keys(self::DEFAULTS) as $key) {
            $values[$key] = array_key_exists($key, $data) ? $data[$key] : $current->getAttribute($key);
        }

        $values = $this->validated($values);

        return DB::transaction(function () use ($values, $from) {
            $row = PayrollSetting::query()->whereDate('effective_from', $from->toDateString())->lockForUpdate()->first()
                ?? new PayrollSetting(['effective_from' => $from->toDateString()]);

            $row->fill([...$values, 'created_by' => $row->exists ? $row->created_by : auth()->id()]);
            $row->save();

            return $row->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function validated(array $values): array
    {
        if (! in_array($values['day_basis'], PayrollSetting::DAY_BASES, true)) {
            throw DomainRefusal::forField('day_basis', __('Choose how the days of a month are counted: calendar days, 30 days, or working days.'));
        }

        $values['attendance_deduction'] = (bool) $values['attendance_deduction'];

        $lates = $values['lates_per_half_day'];

        if ($lates === '' || $lates === null || (int) $lates === 0) {
            $values['lates_per_half_day'] = null;
        } elseif (! (is_int($lates) || (is_string($lates) && ctype_digit($lates))) || (int) $lates < 1 || (int) $lates > 31) {
            throw DomainRefusal::forField('lates_per_half_day', __('Lates for half a day must be a whole number from 1 to 31, or empty for never.'));
        } else {
            $values['lates_per_half_day'] = (int) $lates;
        }

        foreach (['pf_employee_rate', 'pf_employer_rate', 'esi_employee_rate', 'esi_employer_rate'] as $rate) {
            if (! is_numeric($values[$rate]) || (float) $values[$rate] < 0 || (float) $values[$rate] > 100) {
                throw DomainRefusal::forField($rate, __('A rate is a percent from 0 to 100.'));
            }

            $values[$rate] = (string) $values[$rate];
        }

        if ($values['pf_wage_ceiling'] === '' || $values['pf_wage_ceiling'] === null) {
            $values['pf_wage_ceiling'] = null;
        } elseif (! is_numeric($values['pf_wage_ceiling']) || (float) $values['pf_wage_ceiling'] <= 0) {
            throw DomainRefusal::forField('pf_wage_ceiling', __('The PF wage ceiling is an amount in rupees, or empty for no ceiling.'));
        }

        if (! is_numeric($values['esi_gross_limit']) || (float) $values['esi_gross_limit'] < 0) {
            throw DomainRefusal::forField('esi_gross_limit', __('The ESI gross limit is an amount in rupees.'));
        }

        return $values;
    }
}
