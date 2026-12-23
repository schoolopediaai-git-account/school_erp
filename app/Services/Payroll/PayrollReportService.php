<?php

namespace App\Services\Payroll;

use App\Exceptions\DomainRefusal;
use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollLineComponent;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\SalaryComponent;
use App\Models\Staff;
use App\Support\Content\Words;
use App\Support\Context\SchoolContext;
use App\Support\Payroll\Rupees;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll reports (payroll design §10, M16-14): the salary register, the
 * staff-wise annual statement and the bank transfer list - plus the
 * dashboard's "This month's salary" tile.
 *
 * Read only, and read from the sheet's own snapshots: names, days, every
 * component's amount and the bank details are what was copied onto
 * `payroll_lines` / `payroll_line_components` when the sheet was built.
 * Nothing is worked out again, so a report printed today says what the
 * approved sheet said, forever (ADR-011).
 *
 * Only **approved** and **paid** sheets are reported. A draft can still
 * change; a reversed one never happened.
 *
 * Every screen and download (PayrollReports, PayrollExportController) reads
 * from here, so the file and the screen can never disagree. All money is a
 * 2-dp string added with bcmath (Rupees).
 */
class PayrollReportService
{
    /** report key => heading. The keys are the export route's `{report}`. */
    #[Words]
    public const REPORTS = [
        'register' => 'Salary register',
        'annual' => 'Staff-wise annual',
        'bank' => 'Bank transfer list',
    ];

    /** What a report reads: sheets that are final. */
    public const REPORTED = [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_PAID];

    /** An Indian IFSC: four letters, a zero, six letters or digits. */
    public const IFSC_PATTERN = '/^[A-Z]{4}0[A-Z0-9]{6}$/';

    /** Whether payroll_lines has the `held` column (Phase 2 hold); asked once per request. */
    private ?bool $hasHeld = null;

    // ------------------------------------------------------------ choosing --

    /** The approved or paid sheet of a month, if there is one. */
    public function reportedRun(int $year, int $month): ?PayrollRun
    {
        return PayrollRun::query()
            ->where('year', $year)->where('month', $month)
            ->whereIn('status', self::REPORTED)
            ->latest('id')
            ->first();
    }

    /**
     * The months that have a reported sheet, newest first: "2026-10" => "October 2026".
     *
     * @return array<string, string>
     */
    public function months(): array
    {
        return PayrollRun::query()
            ->whereIn('status', self::REPORTED)
            ->orderByDesc('year')->orderByDesc('month')
            ->get(['year', 'month'])
            ->mapWithKeys(fn (PayrollRun $r) => [
                sprintf('%04d-%02d', $r->year, $r->month) => CarbonImmutable::create($r->year, $r->month, 1)->translatedFormat('F Y'),
            ])
            ->all();
    }

    /**
     * The financial years (April to March) with a reported sheet, newest
     * first: 2026 => "2026-27".
     *
     * @return array<int, string>
     */
    public function financialYears(): array
    {
        return PayrollRun::query()
            ->whereIn('status', self::REPORTED)
            ->get(['year', 'month'])
            ->map(fn (PayrollRun $r) => self::financialYearOf($r->year, $r->month))
            ->unique()->sortDesc()->values()
            ->mapWithKeys(fn (int $fy) => [$fy => self::financialYearLabel($fy)])
            ->all();
    }

    /** The April that starts the financial year a month falls in. */
    public static function financialYearOf(int $year, int $month): int
    {
        return $month >= 4 ? $year : $year - 1;
    }

    /** 2026 => "2026-27" */
    public static function financialYearLabel(int $fy): string
    {
        return $fy.'-'.substr((string) ($fy + 1), -2);
    }

    /**
     * Every member of staff who could have a salary line, those who have
     * left as well - an annual statement is often asked for after somebody
     * goes. id => "Asha Rao (EMP-001)".
     *
     * @return array<int, string>
     */
    public function staffOptions(): array
    {
        return Staff::query()
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->get(['id', 'first_name', 'middle_name', 'last_name', 'employee_code'])
            ->mapWithKeys(fn (Staff $s) => [
                $s->id => $s->fullName().($s->employee_code ? ' ('.$s->employee_code.')' : ''),
            ])
            ->all();
    }

    // ------------------------------------------------------ salary register --

    /**
     * A month's salary register: a row per line, a column per component.
     *
     * Earning columns come first, then the deduction columns, each in the
     * components' sort order, with Gross and Deductions closing their side -
     * the way the sheet reads. A component nobody had this month gets no
     * column.
     *
     * @return array{
     *     run: PayrollRun,
     *     earnings: list<array{id: int, label: string}>,
     *     deductions: list<array{id: int, label: string}>,
     *     rows: list<array{line_id: int, staff_id: int, name: string, code: ?string, designation: ?string, department: ?string, days_in_month: string, payable_days: string, lop_days: string, amounts: array<int, string>, gross: string, deductions: string, net: string, employer_pf: string, employer_esi: string}>,
     *     totals: array{amounts: array<int, string>, gross: string, deductions: string, net: string, employer_pf: string, employer_esi: string, staff: int}
     * }
     */
    public function register(PayrollRun $run): array
    {
        $this->mustBeReported($run);

        /** @var Collection<int, PayrollLine> $lines */
        $lines = $run->lines()->with('components')->orderBy('staff_name')->orderBy('id')->get();
        [$earnings, $deductions] = $this->columnsOf($lines->flatMap(fn (PayrollLine $l) => $l->components));

        $totals = ['amounts' => [], 'gross' => '0', 'deductions' => '0', 'net' => '0', 'employer_pf' => '0', 'employer_esi' => '0'];
        $rows = [];

        foreach ($lines as $line) {
            $amounts = [];
            foreach ($line->components as $c) {
                $amounts[$c->component_id] = Rupees::money(Rupees::add($amounts[$c->component_id] ?? '0', $c->amount));
                $totals['amounts'][$c->component_id] = Rupees::add($totals['amounts'][$c->component_id] ?? '0', $c->amount);
            }

            foreach (['gross' => 'gross_earned', 'deductions' => 'total_deductions', 'net' => 'net', 'employer_pf' => 'employer_pf', 'employer_esi' => 'employer_esi'] as $key => $column) {
                $totals[$key] = Rupees::add($totals[$key], $line->{$column});
            }

            $rows[] = [
                'line_id' => $line->id,
                'staff_id' => $line->staff_id,
                'name' => $line->staff_name,
                'code' => $line->employee_code,
                'designation' => $line->designation,
                'department' => $line->department,
                'days_in_month' => self::days($line->days_in_month),
                'payable_days' => self::days($line->payable_days),
                'lop_days' => self::days($line->lop_days),
                'amounts' => $amounts,
                'gross' => Rupees::money($line->gross_earned),
                'deductions' => Rupees::money($line->total_deductions),
                'net' => Rupees::money($line->net),
                'employer_pf' => Rupees::money($line->employer_pf),
                'employer_esi' => Rupees::money($line->employer_esi),
            ];
        }

        return [
            'run' => $run,
            'earnings' => $earnings,
            'deductions' => $deductions,
            'rows' => $rows,
            'totals' => [
                'amounts' => array_map(fn (string $v) => Rupees::money($v), $totals['amounts']),
                'gross' => Rupees::money($totals['gross']),
                'deductions' => Rupees::money($totals['deductions']),
                'net' => Rupees::money($totals['net']),
                'employer_pf' => Rupees::money($totals['employer_pf']),
                'employer_esi' => Rupees::money($totals['employer_esi']),
                'staff' => count($rows),
            ],
        ];
    }

    // --------------------------------------------------- staff-wise annual --

    /**
     * Each member of staff's salary month by month across a financial year
     * (April $fy to March $fy+1): earned gross, each deduction and net, with
     * the year's totals - what a Form 16 is filled from.
     *
     * @return array{
     *     fy: int, label: string,
     *     deductions: list<array{id: int, label: string}>,
     *     staff: list<array{staff_id: int, name: string, code: ?string, designation: ?string, pf_uan: ?string,
     *         months: list<array{key: string, label: string, run_id: int, status: string, days: string, gross: string, deductions: array<int, string>, total_deductions: string, net: string}>,
     *         totals: array{gross: string, deductions: array<int, string>, total_deductions: string, net: string, months: int}}>,
     *     totals: array{gross: string, deductions: array<int, string>, total_deductions: string, net: string, staff: int}
     * }
     */
    public function annual(int $fy, ?int $staffId = null): array
    {
        $runs = PayrollRun::query()
            ->whereIn('status', self::REPORTED)
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('year', $fy)->where('month', '>=', 4))
                ->orWhere(fn ($q) => $q->where('year', $fy + 1)->where('month', '<=', 3)))
            ->get()
            ->keyBy('id');

        /** @var Collection<int, PayrollLine> $lines */
        $lines = PayrollLine::query()
            ->whereIn('run_id', $runs->keys())
            ->when($staffId !== null, fn ($q) => $q->where('staff_id', $staffId))
            ->with('components')
            ->get();

        [, $deductions] = $this->columnsOf($lines->flatMap(fn (PayrollLine $l) => $l->components));

        $grand = ['gross' => '0', 'deductions' => [], 'total_deductions' => '0', 'net' => '0'];
        $people = [];

        foreach ($lines->groupBy('staff_id') as $staffLines) {
            // April first; the latest name and code the sheet carried.
            $staffLines = $staffLines->sortBy(fn (PayrollLine $l) => sprintf('%04d%02d', $runs[$l->run_id]->year, $runs[$l->run_id]->month))->values();
            $latest = $staffLines->last();
            $sum = ['gross' => '0', 'deductions' => [], 'total_deductions' => '0', 'net' => '0'];
            $months = [];

            foreach ($staffLines as $line) {
                $run = $runs[$line->run_id];
                $cut = [];
                foreach ($line->components as $c) {
                    if ($c->kind !== SalaryComponent::KIND_DEDUCTION) {
                        continue;
                    }
                    $cut[$c->component_id] = Rupees::money(Rupees::add($cut[$c->component_id] ?? '0', $c->amount));
                    $sum['deductions'][$c->component_id] = Rupees::add($sum['deductions'][$c->component_id] ?? '0', $c->amount);
                    $grand['deductions'][$c->component_id] = Rupees::add($grand['deductions'][$c->component_id] ?? '0', $c->amount);
                }

                foreach (['gross' => 'gross_earned', 'total_deductions' => 'total_deductions', 'net' => 'net'] as $key => $column) {
                    $sum[$key] = Rupees::add($sum[$key], $line->{$column});
                    $grand[$key] = Rupees::add($grand[$key], $line->{$column});
                }

                $months[] = [
                    'key' => sprintf('%04d-%02d', $run->year, $run->month),
                    'label' => CarbonImmutable::create($run->year, $run->month, 1)->translatedFormat('M Y'),
                    'run_id' => $run->id,
                    'status' => $run->status,
                    'days' => self::days($line->payable_days),
                    'gross' => Rupees::money($line->gross_earned),
                    'deductions' => $cut,
                    'total_deductions' => Rupees::money($line->total_deductions),
                    'net' => Rupees::money($line->net),
                ];
            }

            $people[] = [
                'staff_id' => (int) $latest->staff_id,
                'name' => $latest->staff_name,
                'code' => $latest->employee_code,
                'designation' => $latest->designation,
                'pf_uan' => $latest->pf_uan,
                'months' => $months,
                'totals' => [
                    'gross' => Rupees::money($sum['gross']),
                    'deductions' => array_map(fn (string $v) => Rupees::money($v), $sum['deductions']),
                    'total_deductions' => Rupees::money($sum['total_deductions']),
                    'net' => Rupees::money($sum['net']),
                    'months' => count($months),
                ],
            ];
        }

        usort($people, fn (array $a, array $b) => [mb_strtolower($a['name']), $a['staff_id']] <=> [mb_strtolower($b['name']), $b['staff_id']]);

        return [
            'fy' => $fy,
            'label' => self::financialYearLabel($fy),
            'deductions' => $deductions,
            'staff' => $people,
            'totals' => [
                'gross' => Rupees::money($grand['gross']),
                'deductions' => array_map(fn (string $v) => Rupees::money($v), $grand['deductions']),
                'total_deductions' => Rupees::money($grand['total_deductions']),
                'net' => Rupees::money($grand['net']),
                'staff' => count($people),
            ],
        ];
    }

    // --------------------------------------------------- bank transfer list --

    /**
     * Who is paid through the bank for a sheet, and how much: name, bank,
     * account number, IFSC and net pay.
     *
     * The bank details are the ones copied onto the line when the sheet was
     * built; a line from before that copy existed falls back to the staff
     * record, as the payslip does.
     *
     * The amount is what goes with the sheet. A line on hold (Phase 2,
     * `held`) is left out - unless part of it is paid now (`pay_now`), when
     * that part is the amount (`paid_with_sheet`, a generated column) and
     * the row says `part`. Where the hold columns do not exist yet, the
     * amount is net pay. A line with nothing to pay is left out. What is
     * released from hold later is not in this list. `missing` lists each row the
     * bank would reject - no account number, or no IFSC or one that is not
     * an IFSC - with the reason. Account numbers here are in full: the
     * caller masks them for anybody without payroll.pay.
     *
     * @return array{
     *     run: PayrollRun,
     *     rows: list<array{line_id: int, staff_id: int, name: string, code: ?string, bank_name: ?string, account_no: ?string, ifsc: ?string, net: string, part: bool}>,
     *     missing: list<array{line_id: int, name: string, code: ?string, reason: string}>,
     *     total: string, held: int, nothing_to_pay: int
     * }
     */
    public function bankList(PayrollRun $run): array
    {
        $this->mustBeReported($run);

        $query = $run->lines()->with('staff:id,bank_id,bank_account_no,bank_ifsc')->orderBy('staff_name')->orderBy('id');
        $lines = $query->get();

        $rows = [];
        $missing = [];
        $total = '0';
        $held = 0;
        $nothing = 0;

        foreach ($lines as $line) {
            $isHeld = $this->isHeld($line);
            $amount = $this->paidWithSheet($line);

            if ($isHeld) {
                $held++;
            }

            if (Rupees::cmp($amount, '0') <= 0) {
                $nothing += $isHeld ? 0 : 1;

                continue;
            }

            $account = self::clean($line->bank_account_no ?? $line->staff?->bank_account_no);
            $ifsc = self::clean($line->bank_ifsc ?? $line->staff?->bank_ifsc);
            $ifsc = $ifsc !== null ? strtoupper($ifsc) : null;

            $reason = match (true) {
                $account === null && $ifsc === null => 'No account number or IFSC',
                $account === null => 'No account number',
                $ifsc === null => 'No IFSC',
                preg_match(self::IFSC_PATTERN, $ifsc) !== 1 => 'IFSC is not valid',
                default => null,
            };

            if ($reason !== null) {
                $missing[] = ['line_id' => $line->id, 'name' => $line->staff_name, 'code' => $line->employee_code, 'reason' => $reason];
            }

            $total = Rupees::add($total, $amount);
            $rows[] = [
                'line_id' => $line->id,
                'staff_id' => $line->staff_id,
                'name' => $line->staff_name,
                'code' => $line->employee_code,
                // The name from the bank list by id, so a rename shows here too.
                'bank_name' => $line->bankLabel(),
                'account_no' => $account,
                'ifsc' => $ifsc,
                'net' => Rupees::money($amount),
                'part' => $isHeld,
            ];
        }

        return ['run' => $run, 'rows' => $rows, 'missing' => $missing, 'total' => Rupees::money($total), 'held' => $held, 'nothing_to_pay' => $nothing];
    }

    /** "Salary Oct 2026" - the narration on every transfer of a sheet. */
    public static function narration(PayrollRun $run): string
    {
        return 'Salary '.CarbonImmutable::create($run->year, $run->month, 1)->format('M Y');
    }

    /**
     * Why the bank file cannot be made yet, naming who - the same sentence
     * on the reports screen and from the download route.
     *
     * @param  list<array{name: string, code: ?string, reason: string}>  $missing
     */
    public static function missingMessage(array $missing): string
    {
        $who = array_map(fn (array $m) => $m['name'].($m['code'] ? ' ['.$m['code'].']' : '').' ('.mb_strtolower(__($m['reason'])).')', $missing);

        return __('The bank cannot be sent this file yet. Add the missing bank details on the staff record: :who. A wrong detail already copied onto the approved sheet is corrected by reversing the sheet and building it again.', ['who' => implode(', ', $who)]);
    }

    // ------------------------------------------------------------ dashboard --

    /**
     * The dashboard's "This month's salary": the latest month that has a
     * sheet (a draft counts - it says so), its status, net total and how
     * many are on it. Null when no sheet has ever been built.
     *
     * Payroll has no session column, so "as per the top bar session" means
     * pay months inside that session's starts_on..ends_on: last year picked
     * in the top bar shows last year's final sheet, not this month's.
     *
     * @return array{run_id: int, year: int, month: int, label: string, status: string, net: string, gross: string, staff: int, paid_on: ?string}|null
     */
    public function latestMonth(): ?array
    {
        $session = app(SchoolContext::class)->session();

        $run = PayrollRun::query()
            ->where('status', '!=', PayrollRun::STATUS_REVERSED)
            ->when($session !== null, function ($q) use ($session) {
                $from = (int) $session->starts_on->format('Y') * 100 + (int) $session->starts_on->format('n');
                $to = (int) $session->ends_on->format('Y') * 100 + (int) $session->ends_on->format('n');

                $q->whereRaw('(`year` * 100 + `month`) BETWEEN ? AND ?', [$from, $to]);
            })
            ->orderByDesc('year')->orderByDesc('month')->orderByDesc('id')
            ->withCount('lines')
            ->first();

        if ($run === null) {
            return null;
        }

        return [
            'run_id' => $run->id,
            'year' => $run->year,
            'month' => $run->month,
            'label' => $run->label(),
            'status' => $run->status,
            'net' => Rupees::money($run->total_net),
            'gross' => Rupees::money($run->total_gross),
            'staff' => (int) $run->lines_count,
            'paid_on' => $run->paid_on?->toDateString(),
        ];
    }

    // -------------------------------------------------------------- helpers --

    /** Whether payroll_lines carries the hold flag yet (another part adds it). */
    public function supportsHold(): bool
    {
        return $this->hasHeld ??= Schema::hasColumn('payroll_lines', 'held');
    }

    private function isHeld(PayrollLine $line): bool
    {
        return $this->supportsHold() && (bool) $line->getAttribute('held');
    }

    /**
     * What goes to the bank with the sheet: `paid_with_sheet` where the hold
     * columns exist (net, or the part paid now on a held line); else net,
     * and nothing on a held line.
     */
    private function paidWithSheet(PayrollLine $line): string
    {
        if (! $this->supportsHold()) {
            return Rupees::money($line->net);
        }

        $withSheet = $line->getAttribute('paid_with_sheet');

        if ($withSheet !== null) {
            return Rupees::money($withSheet);
        }

        return $this->isHeld($line) ? '0.00' : Rupees::money($line->net);
    }

    private function mustBeReported(PayrollRun $run): void
    {
        if (! in_array($run->status, self::REPORTED, true)) {
            throw new DomainRefusal('Only an approved or paid salary sheet can be reported. This one is '.$run->status.'.', 'month');
        }
    }

    /**
     * The register's columns from the components on its lines: earnings,
     * then deductions, each by sort order. The label is the short name the
     * latest line carried.
     *
     * @param  Collection<int, PayrollLineComponent>  $components
     * @return array{0: list<array{id: int, label: string}>, 1: list<array{id: int, label: string}>}
     */
    private function columnsOf(Collection $components): array
    {
        $byId = $components->sortBy('id')->keyBy('component_id');

        $columns = fn (string $kind) => $byId
            ->filter(fn (PayrollLineComponent $c) => $c->kind === $kind)
            ->sortBy([['sort_order', 'asc'], ['component_id', 'asc']])
            ->map(fn (PayrollLineComponent $c) => ['id' => (int) $c->component_id, 'label' => $c->short_name ?: $c->name])
            ->values()->all();

        return [$columns(SalaryComponent::KIND_EARNING), $columns(SalaryComponent::KIND_DEDUCTION)];
    }

    /** "29.0" => "29", "15.5" => "15.5" */
    public static function days(mixed $days): string
    {
        $text = number_format((float) $days, 1, '.', '');

        return str_ends_with($text, '.0') ? substr($text, 0, -2) : $text;
    }

    /** Spaces taken out; blank is null. */
    private static function clean(?string $value): ?string
    {
        $value = preg_replace('/\s+/', '', (string) $value);

        return $value === '' || $value === null ? null : $value;
    }
}
