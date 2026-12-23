<?php

namespace App\Services\Payroll;

use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollLineComponent;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\SalaryComponent;
use App\Models\Payroll\StatutoryPayment;
use App\Models\Staff;
use App\Support\Imports\Sheet;
use App\Support\Payroll\Rupees;
use Illuminate\Support\Collection;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The PF, ESI, PT and TDS returns of one salary month (payroll design §10,
 * M16-12). Pure reads of the month's sheet - approved or paid, never a draft
 * or a reversed one - from the line and component snapshots, so the report of
 * a month never changes when a salary, a UAN or a rate changes later.
 *
 * pf() also splits the employer's PF into pension (EPS) and provident fund
 * (EPF) the way the EPFO return wants it; ecr() writes that as EPFO's ECR
 * text upload. Every amount is a whole rupee as a bcmath string.
 */
class StatutoryReportService
{
    /**
     * The employer PF split for the ECR (Employees' Pension Scheme, 1995):
     * 8.33% of wages up to ₹15,000 goes to EPS - so at most ₹1,250 - and the
     * rest of the employer share to EPF. EDLI wages carry the same ceiling.
     *
     * NOT SIGNED OFF: M16-01 (the CA / accountant sign-off of PF, ESI, PT and
     * TDS rules) must confirm these figures before a school files with them.
     * Also not modelled yet: a member over 58, or one who joined after
     * 01/09/2014 above the ceiling, gets no EPS (all employer PF to EPF).
     */
    public const EPS = [
        'rate' => '8.33',
        'wage_ceiling' => '15000',
        'max' => '1250',
    ];

    /** Row keys that hold rupees. */
    public const MONEY_KEYS = ['gross', 'epf_wages', 'eps_wages', 'edli_wages', 'employee', 'eps', 'epf_er', 'employer', 'amount'];

    public const REPORTS = [StatutoryPayment::PF, StatutoryPayment::ESI, StatutoryPayment::PT, StatutoryPayment::TDS];

    public function __construct(private readonly PayrollSettingsService $settings) {}

    /** The month's sheet a return is made from: approved or paid. */
    public function run(int $year, int $month): ?PayrollRun
    {
        return PayrollRun::query()
            ->where('year', $year)->where('month', $month)
            ->whereIn('status', [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_PAID])
            ->first();
    }

    /**
     * Who had PF this month, with the EPFO split.
     *
     * @return array{rows: list<array<string, mixed>>, totals: array<string, string>, missing_uan: list<string>}
     */
    public function pf(int $year, int $month): array
    {
        $run = $this->run($year, $month);
        if ($run === null) {
            return ['rows' => [], 'totals' => [], 'missing_uan' => []];
        }

        $lines = $this->lines($run);
        $employee = $this->byCode($run, SalaryComponent::PF);
        $wages = $this->pfWages($run);
        $ceiling = $this->settings->on($run->period_end)->pf_wage_ceiling;
        $staff = Staff::query()->whereIn('id', $lines->pluck('staff_id')->all())->pluck('pf_uan', 'id');

        $rows = [];
        $missing = [];

        foreach ($lines as $line) {
            $ee = $employee[$line->id] ?? '0';
            $er = Rupees::of($line->employer_pf);

            if (Rupees::isZero($ee) && Rupees::isZero($er)) {
                continue;
            }

            $epfWages = $wages[$line->id] ?? '0';
            if ($ceiling !== null && $ceiling !== '') {
                $epfWages = Rupees::min($epfWages, $ceiling);
            }
            $epfWages = Rupees::round($epfWages);
            $epsWages = Rupees::min($epfWages, self::EPS['wage_ceiling']);
            $eps = Rupees::min(Rupees::min(Rupees::round(Rupees::percent($epsWages, self::EPS['rate'])), self::EPS['max']), $er);

            $uan = $line->getAttribute('pf_uan') ?? $staff[$line->staff_id] ?? null;
            if ($uan === null || trim((string) $uan) === '') {
                $missing[] = $line->staff_name;
            }

            $rows[] = [
                'uan' => $uan !== null ? trim((string) $uan) : null,
                'name' => $line->staff_name,
                'employee_code' => $line->employee_code,
                'gross' => Rupees::money($line->gross_earned),
                'epf_wages' => Rupees::money($epfWages),
                'eps_wages' => Rupees::money($epsWages),
                'edli_wages' => Rupees::money($epsWages),
                'employee' => Rupees::money($ee),
                'eps' => Rupees::money($eps),
                'epf_er' => Rupees::money(Rupees::sub($er, $eps)),
                'employer' => Rupees::money($er),
                'ncp_days' => self::days($line->lop_days),
            ];
        }

        return ['rows' => $rows, 'totals' => $this->totals($rows, ['gross', 'epf_wages', 'eps_wages', 'edli_wages', 'employee', 'eps', 'epf_er', 'employer']), 'missing_uan' => $missing];
    }

    /**
     * Who had ESI this month.
     *
     * @return array{rows: list<array<string, mixed>>, totals: array<string, string>, rates: array{employee: string, employer: string}}
     */
    public function esi(int $year, int $month): array
    {
        $run = $this->run($year, $month);
        $rates = ['employee' => '0.75', 'employer' => '3.25'];
        if ($run === null) {
            return ['rows' => [], 'totals' => [], 'rates' => $rates];
        }

        $settings = $this->settings->on($run->period_end);
        $rates = ['employee' => self::pct($settings->esi_employee_rate), 'employer' => self::pct($settings->esi_employer_rate)];

        $lines = $this->lines($run);
        $employee = $this->byCode($run, SalaryComponent::ESI);
        $staff = Staff::query()->whereIn('id', $lines->pluck('staff_id')->all())->pluck('esi_number', 'id');

        $rows = [];
        foreach ($lines as $line) {
            $ee = $employee[$line->id] ?? '0';
            $er = Rupees::of($line->employer_esi);

            if (Rupees::isZero($ee) && Rupees::isZero($er)) {
                continue;
            }

            $ip = $line->getAttribute('esi_number') ?? $staff[$line->staff_id] ?? null;

            $rows[] = [
                'ip_number' => $ip !== null && trim((string) $ip) !== '' ? trim((string) $ip) : null,
                'name' => $line->staff_name,
                'employee_code' => $line->employee_code,
                'days' => self::days($line->payable_days),
                'gross' => Rupees::money($line->gross_earned),
                'employee' => Rupees::money($ee),
                'employer' => Rupees::money($er),
            ];
        }

        return ['rows' => $rows, 'totals' => $this->totals($rows, ['gross', 'employee', 'employer']), 'rates' => $rates];
    }

    /**
     * PT or TDS, staff-wise: everybody with an amount of that code.
     *
     * @return array{rows: list<array<string, mixed>>, totals: array<string, string>}
     */
    public function staffWise(string $code, int $year, int $month): array
    {
        $run = $this->run($year, $month);
        if ($run === null) {
            return ['rows' => [], 'totals' => []];
        }

        $lines = $this->lines($run);
        $amounts = $this->byCode($run, $code);
        $pan = $code === SalaryComponent::TDS
            ? Staff::query()->whereIn('id', $lines->pluck('staff_id')->all())->pluck('pan', 'id')
            : collect();

        $rows = [];
        foreach ($lines as $line) {
            $amount = $amounts[$line->id] ?? '0';
            if (Rupees::isZero($amount)) {
                continue;
            }

            $row = [
                'name' => $line->staff_name,
                'employee_code' => $line->employee_code,
                'designation' => $line->designation,
                'gross' => Rupees::money($line->gross_earned),
                'amount' => Rupees::money($amount),
            ];

            if ($code === SalaryComponent::TDS) {
                $p = $pan[$line->staff_id] ?? null;
                $row['pan'] = $p !== null && trim((string) $p) !== '' ? mb_strtoupper(trim((string) $p)) : null;
            }

            $rows[] = $row;
        }

        return ['rows' => $rows, 'totals' => $this->totals($rows, ['gross', 'amount'])];
    }

    /**
     * EPFO's ECR upload for the month: one member per line, fields joined by
     * "#~#", whole rupees:
     *
     *   UAN#~#NAME#~#GROSS WAGES#~#EPF WAGES#~#EPS WAGES#~#EDLI WAGES#~#
     *   EPF CONTRI REMITTED (EE)#~#EPS CONTRI REMITTED#~#EPF EPS DIFF REMITTED (ER)#~#
     *   NCP DAYS#~#REFUND OF ADVANCES
     *
     * Members with no UAN are left out (the portal rejects the file
     * otherwise) - the screen lists them. NCP days are rounded to whole days.
     *
     * CHECK BEFORE USE: this follows the ECR 2.0 layout as it was known when
     * written. Compare it with the current EPFO specification (and a file the
     * portal accepted) before a school uploads it; M16-01 sign-off.
     */
    public function ecr(int $year, int $month): string
    {
        $out = [];

        foreach ($this->pf($year, $month)['rows'] as $r) {
            if ($r['uan'] === null) {
                continue;
            }

            $out[] = implode('#~#', [
                preg_replace('/\D/', '', $r['uan']),
                mb_strtoupper(trim((string) preg_replace('/[#~\r\n]+/', ' ', $r['name']))),
                self::whole($r['gross']),
                self::whole($r['epf_wages']),
                self::whole($r['eps_wages']),
                self::whole($r['edli_wages']),
                self::whole($r['employee']),
                self::whole($r['eps']),
                self::whole($r['epf_er']),
                self::whole(Rupees::round($r['ncp_days'])),
                '0',
            ]);
        }

        return implode("\n", $out).($out !== [] ? "\n" : '');
    }

    // ------------------------------------------------------------ excel --

    /** One report as an .xlsx download. */
    public function xlsx(string $kind, int $year, int $month, string $title, string $fileName): StreamedResponse
    {
        return response()->streamDownload(fn () => $this->writeXlsx($kind, $year, $month, $title, 'php://output'), $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** The school's letterhead goes above the report when one is uploaded (Sheet::report()). */
    public function writeXlsx(string $kind, int $year, int $month, string $title, string $target): void
    {
        Sheet::report($target, fn (string $file, int $top) => $this->writeXlsxTo($kind, $year, $month, $title, $file, $top));
    }

    /** $top blank rows first - room for the letterhead. */
    private function writeXlsxTo(string $kind, int $year, int $month, string $title, string $target, int $top): void
    {
        [$headings, $keys, $report] = $this->table($kind, $year, $month);

        $bold = (new Style)->setFontBold();
        $writer = new Writer;
        $writer->openToFile($target);

        $sheet = $writer->getCurrentSheet();
        $sheet->setName($kind);
        for ($i = 0; $i < $top; $i++) {
            $writer->addRow(Row::fromValues([]));
        }
        $writer->addRow(Row::fromValues([$title], $bold));
        $writer->addRow(Row::fromValues([]));
        $writer->addRow(new Row(array_map(fn (string $h) => Cell::fromValue($h, $bold), $headings), Sheet::border()));
        $sheet->setSheetView((new SheetView)->setFreezeRow(4 + $top));
        $sheet->setColumnWidthForRange(16, 1, max(1, count($headings)));
        $sheet->setColumnWidth(30, array_search('name', $keys, true) + 1);

        $money = array_flip(self::MONEY_KEYS);

        foreach ($report['rows'] as $row) {
            $writer->addRow(Row::fromValues(array_map(
                fn (string $k) => isset($money[$k]) ? (float) $row[$k] : ($k === 'ncp_days' || $k === 'days' ? (float) $row[$k] : $row[$k]),
                $keys,
            ), Sheet::border()));
        }

        if ($report['rows'] !== []) {
            $writer->addRow(new Row(array_map(
                fn (string $k, int $i) => Cell::fromValue($i === 0 ? __('Total') : (isset($report['totals'][$k]) ? (float) $report['totals'][$k] : null), $bold),
                $keys,
                array_keys($keys),
            ), Sheet::border()));
        }

        $writer->close();
    }

    /**
     * Headings, row keys and the report for one kind - what the screen's
     * table and the Excel file both show.
     *
     * @return array{0: list<string>, 1: list<string>, 2: array{rows: list<array<string, mixed>>, totals: array<string, string>}}
     */
    public function table(string $kind, int $year, int $month): array
    {
        return match ($kind) {
            StatutoryPayment::PF => [
                [__('UAN'), __('Name'), __('Employee code'), __('Gross'), __('EPF wages'), __('EPS wages'), __('EDLI wages'), __('Employee 12%'), __('Employer EPS'), __('Employer EPF'), __('NCP days')],
                ['uan', 'name', 'employee_code', 'gross', 'epf_wages', 'eps_wages', 'edli_wages', 'employee', 'eps', 'epf_er', 'ncp_days'],
                $this->pf($year, $month),
            ],
            StatutoryPayment::ESI => (function () use ($year, $month) {
                $r = $this->esi($year, $month);

                return [
                    [__('IP number'), __('Name'), __('Employee code'), __('Days'), __('Gross'), __('Employee :rate%', ['rate' => $r['rates']['employee']]), __('Employer :rate%', ['rate' => $r['rates']['employer']])],
                    ['ip_number', 'name', 'employee_code', 'days', 'gross', 'employee', 'employer'],
                    $r,
                ];
            })(),
            StatutoryPayment::PT => [
                [__('Name'), __('Employee code'), __('Designation'), __('Gross'), __('Professional tax')],
                ['name', 'employee_code', 'designation', 'gross', 'amount'],
                $this->staffWise(SalaryComponent::PT, $year, $month),
            ],
            default => [
                [__('Name'), __('Employee code'), __('PAN'), __('Gross'), __('TDS')],
                ['name', 'employee_code', 'pan', 'gross', 'amount'],
                $this->staffWise(SalaryComponent::TDS, $year, $month),
            ],
        };
    }

    // ------------------------------------------------------------ reads --

    /** @return Collection<int, PayrollLine> */
    private function lines(PayrollRun $run): Collection
    {
        return PayrollLine::query()->where('run_id', $run->id)->orderBy('staff_name')->orderBy('id')->get();
    }

    /**
     * line_id => amount of the deduction with this system code.
     *
     * @return array<int, string>
     */
    private function byCode(PayrollRun $run, string $code): array
    {
        return PayrollLineComponent::query()
            ->join('payroll_lines', 'payroll_lines.id', '=', 'payroll_line_components.line_id')
            ->where('payroll_lines.run_id', $run->id)
            ->where('payroll_line_components.kind', SalaryComponent::KIND_DEDUCTION)
            ->where('payroll_line_components.system_code', $code)
            ->groupBy('payroll_line_components.line_id')
            ->selectRaw('payroll_line_components.line_id as line_id, SUM(payroll_line_components.amount) as total')
            ->pluck('total', 'line_id')
            ->map(fn ($v) => Rupees::of((string) $v))
            ->all();
    }

    /**
     * line_id => the earnings PF was worked out on: earned amounts of the
     * components that count for PF, typed ones excluded - as SalaryCalculator
     * took them. The ceiling is applied by the caller.
     *
     * @return array<int, string>
     */
    private function pfWages(PayrollRun $run): array
    {
        return PayrollLineComponent::query()
            ->join('payroll_lines', 'payroll_lines.id', '=', 'payroll_line_components.line_id')
            ->join('salary_components', 'salary_components.id', '=', 'payroll_line_components.component_id')
            ->where('payroll_lines.run_id', $run->id)
            ->where('payroll_line_components.kind', SalaryComponent::KIND_EARNING)
            ->where('payroll_line_components.is_manual', false)
            ->where('salary_components.counts_for_pf', true)
            ->groupBy('payroll_line_components.line_id')
            ->selectRaw('payroll_line_components.line_id as line_id, SUM(payroll_line_components.amount) as total')
            ->pluck('total', 'line_id')
            ->map(fn ($v) => Rupees::of((string) $v))
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    private function totals(array $rows, array $keys): array
    {
        $out = array_fill_keys($keys, '0');

        foreach ($rows as $row) {
            foreach ($keys as $k) {
                $out[$k] = Rupees::add($out[$k], $row[$k]);
            }
        }

        return array_map(fn (string $v) => Rupees::money($v), $out);
    }

    /** "2.5" / "2" from a decimal(…,1) day count. */
    private static function days(mixed $value): string
    {
        $v = Rupees::money($value);

        return rtrim(rtrim($v, '0'), '.') ?: '0';
    }

    /** "0.75" / "3.25" / "12" from a decimal(7,3) rate. */
    private static function pct(mixed $value): string
    {
        $v = bcadd(Rupees::of($value), '0', 3);

        return rtrim(rtrim($v, '0'), '.') ?: '0';
    }

    /** "1800" from "1800.00". */
    private static function whole(string $amount): string
    {
        return bcadd(Rupees::round($amount), '0', 0);
    }
}
