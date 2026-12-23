<?php

namespace App\Services\Payroll;

use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollLineComponent;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\SalaryComponent;
use App\Models\School;
use App\Models\Staff;
use App\Support\Payroll\Rupees;
use App\Support\Printing\Letterhead;
use App\Support\Text\Words;
use Illuminate\Database\Eloquent\Collection;

/**
 * What a printed payslip says (M16-05, payroll design §9, §16).
 *
 * Read from the sheet's own snapshots only - the line's name, code, days and
 * totals, and each component's frozen name and amounts. Nothing is worked out
 * again from the salary structure: a payslip reprinted a year later must read
 * exactly as the one handed over that month, whatever the structure says by
 * then.
 *
 * Only an approved, paid or reversed sheet prints a numbered payslip. A draft
 * prints without a number and says "DRAFT - not final" across it; a reversed
 * sheet keeps its number and says "REVERSED".
 *
 * The staff member's department, statutory numbers and bank come from the
 * sheet's copy, made when the line was built, so the slip names the account
 * that month's salary went to. Lines built before those copies existed fall
 * back to the staff record.
 */
final class PayslipService
{
    public function __construct(private readonly StaffAdvanceService $advances) {}

    /**
     * Everything one payslip view needs.
     *
     * @return array<string, mixed>
     */
    public function slip(PayrollLine $line, ?PayrollRun $run = null): array
    {
        $run ??= $line->run;
        $line->loadMissing('components');

        /** @var Staff|null $staff */
        $staff = Staff::withTrashed()->find($line->staff_id);

        $components = $line->components->sortBy([['sort_order', 'asc'], ['id', 'asc']])->values();
        $earnings = $components->filter(fn (PayrollLineComponent $c) => $c->kind === SalaryComponent::KIND_EARNING)->values();
        $deductions = $components->filter(fn (PayrollLineComponent $c) => $c->kind === SalaryComponent::KIND_DEDUCTION)->values();

        $numbered = $run->status !== PayrollRun::STATUS_DRAFT;

        return [
            'run' => $run,
            'line' => $line,
            'numbered' => $numbered,
            'payslip_no' => $numbered ? $line->payslip_no : null,
            'watermark' => $this->watermark($run),
            'month' => $run->label(),
            'staff' => [
                'name' => $line->staff_name,
                'employee_code' => $line->employee_code,
                'designation' => $line->designation,
                'department' => $line->department ?? $staff?->lookupLabel('department_code'),
                'pf_uan' => $line->pf_uan ?? $staff?->pf_uan,
                'esi_number' => $line->esi_number ?? $staff?->esi_number,
                'bank_name' => $line->bankLabel($staff),
                'bank_account' => self::maskAccount($line->bank_account_no ?? $staff?->bank_account_no),
                'bank_ifsc' => $line->bank_ifsc ?? $staff?->bank_ifsc,
            ],
            'days' => [
                'in_month' => self::days($line->days_in_month),
                'eligible' => self::days($line->eligible_days),
                'lop' => self::days($line->lop_days),
                'payable' => self::days($line->payable_days),
            ],
            'earnings' => $earnings->map(fn (PayrollLineComponent $c) => [
                'name' => $c->name,
                'full' => self::group($c->full_amount),
                'amount' => self::group($c->amount),
            ])->all(),
            'deductions' => $deductions->map(fn (PayrollLineComponent $c) => [
                'name' => $c->name,
                'amount' => self::group($c->amount),
            ])->all(),
            'gross_full' => self::group($line->gross_full),
            'gross_earned' => self::group($line->gross_earned),
            'total_deductions' => self::group($line->total_deductions),
            'net' => self::group($line->net),
            'net_words' => self::words($line->net),
            'employer_pf' => Rupees::isZero($line->employer_pf) ? null : self::group($line->employer_pf),
            'employer_esi' => Rupees::isZero($line->employer_esi) ? null : self::group($line->employer_esi),
            'advance_balance' => $this->advanceBalance($line, $run, $deductions),
            'held' => $line->held ? [
                'reason' => $line->hold_reason,
                'paid_now' => self::group($line->pay_now ?? '0'),
                'held' => self::group(Rupees::sub($line->net, $line->pay_now ?? '0')),
                'released_on' => $line->release_paid_on?->format('d/m/Y'),
            ] : null,
        ];
    }

    /**
     * Advance still owed after this month's instalment, or null when the
     * person has no advance. On a draft the month's cut is not recorded yet,
     * so it is taken off here.
     *
     * @param  \Illuminate\Support\Collection<int, PayrollLineComponent>  $deductions
     */
    private function advanceBalance(PayrollLine $line, PayrollRun $run, \Illuminate\Support\Collection $deductions): ?string
    {
        $balance = $this->advances->balanceAfter($line->staff_id, $run->year, $run->month);
        $cut = $deductions->first(fn (PayrollLineComponent $c) => $c->system_code === SalaryComponent::ADVANCE);

        if ($run->status === PayrollRun::STATUS_DRAFT && $cut !== null) {
            $balance = Rupees::sub($balance, $cut->amount);
        }

        if (Rupees::cmp($balance, '0') <= 0 && ($cut === null || Rupees::isZero($cut->amount))) {
            return null;
        }

        return self::group(Rupees::max('0', $balance));
    }

    /**
     * Every payslip of a sheet, by name, one per page.
     *
     * @return list<array<string, mixed>>
     */
    public function slips(PayrollRun $run): array
    {
        /** @var Collection<int, PayrollLine> $lines */
        $lines = $run->lines()->with('components')->orderBy('staff_name')->orderBy('id')->get();

        return $lines->map(fn (PayrollLine $line) => $this->slip($line, $run))->values()->all();
    }

    /** @return array{image: ?string, logo: ?string, name: string, lines: list<string>} */
    public function letterhead(PayrollRun $run): array
    {
        return Letterhead::for(School::query()->find($run->school_id));
    }

    /** What is said across the page, if anything. */
    public function watermark(PayrollRun $run): ?string
    {
        return match ($run->status) {
            PayrollRun::STATUS_DRAFT => __('DRAFT – not final'),
            PayrollRun::STATUS_REVERSED => __('REVERSED'),
            default => null,
        };
    }

    /** "31.0" -> "31", "1.5" stays: half days are real, a trailing .0 is noise. */
    public static function days(mixed $days): string
    {
        $value = Rupees::of($days);

        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    /** "XXXXXX4321": only the last four digits are printed. */
    public static function maskAccount(?string $account): ?string
    {
        $account = preg_replace('/\s+/', '', (string) $account);

        if ($account === '' || $account === null) {
            return null;
        }

        $visible = mb_substr($account, -4);

        return str_repeat('X', max(0, mb_strlen($account) - 4)).$visible;
    }

    /** "1234567.50" -> "12,34,567.50": lakhs and crores, from the string, never a float. */
    public static function group(mixed $amount): string
    {
        $fixed = Rupees::money($amount);
        $negative = str_starts_with($fixed, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($fixed, '-')), 2, '00');

        $last3 = substr($whole, -3);
        $rest = substr($whole, 0, -3);

        if ($rest !== '') {
            $last3 = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest).','.$last3;
        }

        return ($negative ? '-' : '').$last3.'.'.$fraction;
    }

    /** "Rupees Twenty Four Thousand Five Hundred only", Indian numbering, from the string. */
    public static function words(mixed $amount): string
    {
        [$whole, $paise] = array_pad(explode('.', ltrim(Rupees::money($amount), '-')), 2, '00');

        $said = 'Rupees '.Words::cardinal((int) $whole);

        if ((int) $paise > 0) {
            $said .= ' and '.Words::cardinal((int) $paise).' Paise';
        }

        return $said.' only';
    }
}
