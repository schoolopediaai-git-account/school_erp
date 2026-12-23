<?php

namespace App\Services\Chatbot\Data\Topics;

use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollRun;
use App\Models\Staff;
use App\Services\Chatbot\Data\Ask;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\Chatbot\Data\Topic;
use App\Services\Payroll\PayrollRunService;
use App\Support\Access\StaffSelfScope;
use App\Support\Chatbot\ChatReply;
use App\Support\Fees\Money;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The payroll questions: a month's salary sheet and where it stands, one
 * staff member's salary for the office, and "my payslip" for anyone on the
 * staff.
 *
 * Salary is private. Somebody else's is only for roles with payroll.view -
 * the ability every payroll screen asks - and only one person at a time:
 * there is no "everyone's salary" answer, the sheet's totals instead. "My
 * payslip" reads through StaffSelfScope::onPayslips(), exactly what the
 * app's Payslips screen shows: the person's own, from approved or paid
 * sheets only. Never a bank account, PAN or Aadhaar. Read-only.
 */
class Payroll extends Topic
{
    private const MONTHS = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'];

    private const SALARY = ['salary', 'salaries', 'salarie', 'payslip', 'payslips', 'pay slip', 'salary slip', 'net pay', 'take home', 'wages'];

    /** Words that are never a staff member's name. */
    private const NOT_A_NAME = [
        'salary', 'salaries', 'salarie', 'payslip', 'payslips', 'pay', 'slip', 'net', 'gross', 'take', 'home', 'wages', 'payroll',
        'sheet', 'status', 'statu', 'paid', 'prepared', 'approved', 'ready', 'done', 'total', 'has', 'been', 'yet', 'month', 'thismonth', 'lastmonth', 'this', 'last', 'of', 'for', 'the', 'what', 'is', 'was',
        'staff', 'teacher', 'employee', 'deduction', 'deductions', 'earned', 'ctc', 'sir', 'madam', 'maam', 'mam', 'mr', 'mrs', 'ms',
    ];

    public function __construct(
        private readonly StaffSelfScope $self,
        private readonly PayrollRunService $runs,
    ) {}

    public function questions(): array
    {
        $month = ['month' => DataTopics::PROPERTIES['month']];

        return [
            // First: "my net salary" is the asking person's own, never a search for a name.
            'payroll_my_payslip' => [
                'label' => 'My payslip',
                'audience' => 'staff',
                'abilities' => [],
                'words' => [['my', 'mine'], self::SALARY],
                'examples' => [
                    'My last payslip',
                    'What is my salary this month?',
                    'My net pay for September',
                    'Has my salary been paid?',
                ],
                'description' => 'The asking staff member\'s own payslip - the latest, or of a month: net pay, gross, deductions and whether it is paid. Only their own, only from approved or paid sheets.',
                'properties' => $month,
            ],

            'payroll_staff_salary' => [
                'label' => 'A staff member’s salary for a month',
                'audience' => 'staff',
                'abilities' => ['payroll.view'],
                'words' => [self::SALARY, ['net', 'gross', 'deduction', 'deductions', 'earned', 'ctc', 'of']],
                'examples' => [
                    'Net salary of a staff member for September',
                    'Salary of a teacher last month',
                    'Gross salary of a staff member',
                ],
                'description' => 'One staff member\'s salary on a month\'s sheet (the latest by default): net pay, gross earned, deductions and payable days. One person at a time - never a list.',
                'properties' => $month + [
                    'name' => ['type' => 'string', 'description' => 'the staff member\'s name as the person typed it'],
                    'staff_id' => ['type' => 'integer', 'description' => 'the staff member, when already chosen'],
                ],
                'required' => ['name'],
            ],

            'payroll_month_status' => [
                'label' => 'This month’s salary sheet',
                'audience' => 'staff',
                'abilities' => ['payroll.view'],
                'words' => [
                    ['payroll', 'salary', 'salaries', 'salarie', 'salary sheet', 'wages'],
                    ['status', 'statu', 'prepared', 'approved', 'paid', 'sheet', 'total', 'count', 'done', 'ready', 'thismonth', 'lastmonth', 'month', ...self::MONTHS],
                ],
                'examples' => [
                    'Payroll status this month',
                    'Is the salary paid this month?',
                    'Total salary for September',
                    'Salary sheet of last month',
                ],
                'description' => 'A month\'s salary sheet (this month by default): prepared, approved or paid, how many staff, and the total gross, deductions and net pay.',
                'properties' => $month,
            ],
        ];
    }

    public function answer(Ask $ask): ChatReply
    {
        return match ($ask->question) {
            'payroll_my_payslip' => $this->mine($ask),
            'payroll_staff_salary' => $this->staffSalary($ask),
            default => $this->monthStatus($ask),
        };
    }

    // ------------------------------------------------------------ answers

    private function mine(Ask $ask): ChatReply
    {
        try {
            $query = $this->self->onPayslips(PayrollLine::query(), $ask->user);
        } catch (AuthorizationException $e) {
            return $this->answered($ask, $e->getMessage());
        }

        $month = $ask->month();
        $line = $query->with('run')
            ->when($month !== null, fn (Builder $q) => $q->whereHas('run', fn (Builder $r) => $r->where('year', $month[0])->where('month', $month[1])))
            ->orderByDesc(PayrollRun::query()->select('period_start')->whereColumn('payroll_runs.id', 'payroll_lines.run_id'))
            ->orderByDesc('id')
            ->first();

        if ($line === null) {
            return $this->answered($ask, $month !== null
                ? 'There is no payslip for '.$this->monthName($month[0], $month[1]).' yet. A payslip shows here once the month’s salary sheet is approved.'
                : 'You have no payslip yet. A payslip shows here once a month’s salary sheet is approved.');
        }

        /** @var PayrollRun $run */
        $run = $line->run;
        $text = 'Your payslip for '.$this->monthName($run->year, $run->month)
            .($line->payslip_no ? ' (No. '.$line->payslip_no.')' : '').': net pay '.$this->rupees($line->net)
            .' - gross earned '.$this->rupees($line->gross_earned).', deductions '.$this->rupees($line->total_deductions).'. '
            .$this->paidState($run, $line);

        return $this->answered($ask, $text);
    }

    private function staffSalary(Ask $ask): ChatReply
    {
        $staff = $this->staff($ask);

        if ($staff instanceof ChatReply) {
            return $staff;
        }

        // "Net salary for September" names nobody: the month's sheet.
        if ($staff === null) {
            return $this->monthStatus($ask, false);
        }

        $month = $ask->month();
        $line = PayrollLine::query()->with('run')
            ->where('staff_id', $staff->id)
            ->whereHas('run', fn (Builder $r) => $r->where('status', '!=', PayrollRun::STATUS_REVERSED)
                ->when($month !== null, fn (Builder $q) => $q->where('year', $month[0])->where('month', $month[1])))
            ->orderByDesc(PayrollRun::query()->select('period_start')->whereColumn('payroll_runs.id', 'payroll_lines.run_id'))
            ->first();

        $name = $staff->fullName();

        if ($line === null) {
            return $this->answered($ask, $month !== null
                ? $name.' is not on the salary sheet for '.$this->monthName($month[0], $month[1]).'.'
                : $name.' is not on any salary sheet yet.', [
                    $this->link($ask->user, 'Payroll', 'payroll.index', [], 'payroll.view'),
                ]);
        }

        /** @var PayrollRun $run */
        $run = $line->run;
        $days = rtrim(rtrim((string) $line->payable_days, '0'), '.');
        $of = rtrim(rtrim((string) $line->days_in_month, '0'), '.');

        $text = $name.($line->designation ? ' ('.$line->designation.')' : '').' - '.$this->monthName($run->year, $run->month)
            .': net pay '.$this->rupees($line->net)
            .' (gross earned '.$this->rupees($line->gross_earned).', deductions '.$this->rupees($line->total_deductions)
            .'; '.$days.' of '.$of.' days payable). '
            .($run->status === PayrollRun::STATUS_DRAFT ? 'The sheet is still a draft, so this may change.' : $this->paidState($run, $line));

        return $this->answered($ask, $text, [
            $run->status === PayrollRun::STATUS_DRAFT
                ? $this->link($ask->user, 'Open the salary sheet', 'payroll.run', ['run' => $run->id], 'payroll.view')
                : $this->link($ask->user, 'Payslip', 'payroll.payslip', ['line' => $line->id], 'payroll.view'),
        ]);
    }

    private function monthStatus(Ask $ask, bool $lookForName = true): ChatReply
    {
        // "Salary of Anita for September": one person's, not the sheet's. A
        // word that is nobody's name ("is the salary paid") is no person.
        if ($lookForName && $this->nameWords($ask) !== []) {
            $staff = $this->staff($ask, quiet: true);

            if ($staff !== null) {
                return $staff instanceof ChatReply ? $staff : $this->staffSalary($ask);
            }
        }

        $today = CarbonImmutable::today();
        $asked = $ask->month();
        [$year, $month] = $asked ?? [$today->year, $today->month];
        $run = $this->runs->liveRun($year, $month);
        $prefix = '';

        if ($run === null && $asked === null) {
            $run = PayrollRun::query()->where('status', '!=', PayrollRun::STATUS_REVERSED)->orderByDesc('period_start')->first();
            $prefix = 'The salary sheet for '.$this->monthName($year, $month).' has not been prepared yet. ';
        }

        if ($run === null) {
            return $this->answered($ask, $prefix !== ''
                ? 'No salary sheet has been prepared yet.'
                : 'The salary sheet for '.$this->monthName($year, $month).' has not been prepared yet.', [
                    $this->link($ask->user, 'Payroll', 'payroll.index', ['month' => sprintf('%04d-%02d', $year, $month)], 'payroll.view'),
                ]);
        }

        $lines = PayrollLine::query()->where('run_id', $run->id);
        $staffCount = (clone $lines)->count();
        $held = (clone $lines)->where('held', true)->whereNull('released_at')->count();

        $state = match ($run->status) {
            PayrollRun::STATUS_DRAFT => 'prepared (draft) - not approved yet',
            PayrollRun::STATUS_APPROVED => 'approved'.($run->approved_at ? ' on '.$run->approved_at->format('d/m/Y') : '').' - not paid yet',
            default => 'paid'.($run->paid_on ? ' on '.$run->paid_on->format('d/m/Y') : ''),
        };

        $text = $prefix.($prefix !== '' ? 'The latest is ' : 'The salary sheet for ').$this->monthName($run->year, $run->month).($prefix !== '' ? ': ' : ' is ').$state.'. '
            .$staffCount.' '.($staffCount === 1 ? 'staff member' : 'staff members').', net pay '.$this->rupees($run->total_net)
            .' (gross '.$this->rupees($run->total_gross).', deductions '.$this->rupees($run->total_deductions).').'
            .($held > 0 ? ' '.$held.' '.($held === 1 ? 'salary is' : 'salaries are').' on hold.' : '');

        return $this->answered($ask, $text, [
            $this->link($ask->user, 'Open the salary sheet', 'payroll.run', ['run' => $run->id], 'payroll.view'),
        ]);
    }

    // ------------------------------------------------------------ reading

    /**
     * The one staff member the question names: by id when one was picked,
     * else by first / last name. Null: no name given (or, $quiet, nobody of
     * that name). Several: "Which one?".
     */
    private function staff(Ask $ask, bool $quiet = false): Staff|ChatReply|null
    {
        $id = $ask->int('staff_id') ?? $ask->int('staff');

        if ($id !== null) {
            return Staff::query()->find($id) ?? $this->clarify($ask, 'That staff member is not on this school’s staff.');
        }

        $words = $this->nameWords($ask);

        if ($words === []) {
            return null;
        }

        /** @var Collection<int, Staff> $found */
        $found = Staff::query()
            ->where(fn (Builder $q) => $q->whereIn('first_name', $words)->orWhereIn('last_name', $words))
            ->limit(50)
            ->get();

        if ($found->isEmpty()) {
            return $quiet ? null : $this->clarify($ask, 'No staff member called "'.implode(' ', $words).'" was found.');
        }

        // The most of the typed words matched wins: "Anita Rao" over another Anita.
        $score = fn (Staff $s) => count(array_intersect($words, array_map('mb_strtolower', array_filter([$s->first_name, $s->middle_name, $s->last_name]))));
        $top = $found->max($score);
        $best = $found->filter(fn (Staff $s) => $score($s) === $top)->values();

        if ($best->count() > 1) {
            $keep = array_filter(['month' => ($m = $ask->month()) !== null ? sprintf('%04d-%02d', $m[0], $m[1]) : null]);

            return $this->clarify($ask, 'Which staff member?', $best->take(8)->map(fn (Staff $s) => [
                'key' => $ask->key().'?'.http_build_query(['staff' => $s->id] + $keep),
                'label' => $s->fullName().($s->employee_code ? ' ('.$s->employee_code.')' : ''),
            ])->all());
        }

        return $best->first();
    }

    /** @return list<string> */
    private function nameWords(Ask $ask): array
    {
        return array_values(array_unique(array_filter(
            array_map('mb_strtolower', $ask->nameWords()),
            fn (string $w) => mb_strlen($w) >= 2 && ! in_array($w, self::NOT_A_NAME, true) && ! in_array($w, self::MONTHS, true) && ! ctype_digit($w),
        )));
    }

    /** Where an approved or paid line stands - held, part paid, paid. */
    private function paidState(PayrollRun $run, PayrollLine $line): string
    {
        if ($line->held && $line->released_at === null) {
            $now = $line->pay_now !== null && bccomp((string) $line->pay_now, '0', 2) > 0 ? $this->rupees($line->pay_now) : null;

            return $now !== null ? $now.' is paid with the sheet; the rest is on hold.' : 'This salary is on hold - not paid yet.';
        }

        if ($line->released_at !== null) {
            return 'Paid'.($line->release_paid_on ? ' on '.$line->release_paid_on->format('d/m/Y') : '').' (after a hold).';
        }

        return $run->status === PayrollRun::STATUS_PAID
            ? 'Paid'.($run->paid_on ? ' on '.$run->paid_on->format('d/m/Y') : '').'.'
            : 'Approved - not paid yet.';
    }

    private function monthName(int $year, int $month): string
    {
        return CarbonImmutable::create($year, $month, 1)->format('F Y');
    }

    private function rupees(mixed $amount): string
    {
        // As the salary sheet shows it (payroll-run-sheet: Money::rupees).
        return Money::rupees((float) $amount);
    }
}
