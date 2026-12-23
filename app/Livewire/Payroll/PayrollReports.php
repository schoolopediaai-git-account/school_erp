<?php

namespace App\Livewire\Payroll;

use App\Http\Requests\Payroll\PayrollReportRequest;
use App\Services\Payroll\PayrollReportService;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Payroll -> Payroll reports (payroll design §10, M16-14).
 *
 * Three tabs - the salary register of a month, the staff-wise annual of a
 * financial year (everyone, or one member of staff), and the bank transfer
 * list of a month - each previewed a page at a time, with its Excel download
 * and, for whoever pays salaries, the month's NEFT file.
 *
 * Thin (ADR-002): the filters live here and in the URL; every figure comes
 * from PayrollReportService, the same rows the downloads write. Account
 * numbers are masked on screen unless the person holds payroll.pay.
 */
class PayrollReports extends Component
{
    use WithPagination;

    public const PER_PAGE = 25;

    #[Url]
    public string $tab = 'register';

    /** "2026-10"; empty means the latest month with an approved sheet. */
    #[Url]
    public string $month = '';

    /** The April a financial year starts in; empty means the latest. */
    #[Url]
    public string $fy = '';

    /** A staff id for the annual, or empty for everyone. */
    #[Url]
    public string $staff = '';

    public function mount(PayrollReportService $reports): void
    {
        $this->authorize('payroll.reports');
        $this->settle($reports);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['tab', 'month', 'fy', 'staff'], true)) {
            $this->settle(app(PayrollReportService::class));
            $this->resetPage();
        }
    }

    public function showTab(string $tab): void
    {
        $this->tab = $tab;
        $this->updated('tab');
    }

    /** The annual of one member of staff, from the everyone list. */
    public function pickStaff(int $staffId): void
    {
        $this->staff = (string) $staffId;
        $this->updated('staff');
    }

    /** Anything not offered falls back to the latest that is - never an error page. */
    private function settle(PayrollReportService $reports): void
    {
        if (! array_key_exists($this->tab, PayrollReportService::REPORTS)) {
            $this->tab = 'register';
        }

        $months = $reports->months();
        if (! array_key_exists($this->month, $months)) {
            $this->month = (string) (array_key_first($months) ?? '');
        }

        $years = $reports->financialYears();
        if (! ctype_digit($this->fy) || ! array_key_exists((int) $this->fy, $years)) {
            $this->fy = (string) (array_key_first($years) ?? '');
        }

        $rules = PayrollReportRequest::rulesFor('annual');
        if ($this->staff !== '' && validator(['fy' => $this->fy ?: '2000', 'staff' => $this->staff], $rules)->fails()) {
            $this->staff = '';
        }
    }

    /**
     * One page of a list.
     *
     * @template T
     *
     * @param  list<T>  $rows
     * @return LengthAwarePaginator<int, T>
     */
    private function page(array $rows): LengthAwarePaginator
    {
        $page = max(1, $this->getPage());

        return new LengthAwarePaginator(
            array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
            count($rows),
            self::PER_PAGE,
            $page,
        );
    }

    #[Layout('components.layouts.app')]
    public function render(PayrollReportService $reports): View
    {
        $months = $reports->months();
        $years = $reports->financialYears();
        $canPay = Gate::allows('payroll.pay');
        $run = null;
        $data = null;
        $rows = null;

        if ($this->month !== '' && $this->tab !== 'annual') {
            [$y, $m] = array_map('intval', explode('-', $this->month));
            $run = $reports->reportedRun($y, $m);
        }

        if ($this->tab === 'register' && $run !== null) {
            $data = $reports->register($run);
            $rows = $this->page($data['rows']);
        } elseif ($this->tab === 'bank' && $run !== null) {
            $data = $reports->bankList($run);
            $rows = $this->page($data['rows']);
        } elseif ($this->tab === 'annual' && $this->fy !== '') {
            $data = $reports->annual((int) $this->fy, $this->staff !== '' ? (int) $this->staff : null);
            // One person: their months, never paged (twelve at most). Everyone: a row each, paged.
            $rows = $this->staff === '' ? $this->page($data['staff']) : null;
        }

        return view('livewire.payroll.payroll-reports', [
            'reportNames' => PayrollReportService::REPORTS,
            'months' => $months,
            'years' => $years,
            'staffOptions' => $this->tab === 'annual' ? $reports->staffOptions() : [],
            'run' => $run,
            'data' => $data,
            'rows' => $rows,
            'canPay' => $canPay,
            'missingMessage' => $this->tab === 'bank' && $data !== null && $data['missing'] !== [] ? PayrollReportService::missingMessage($data['missing']) : null,
            'guide' => $this->guideSteps($canPay),
        ])->title(__('Payroll reports'));
    }

    /**
     * The page's "Show me how" walk-through - one for all three tabs, so it
     * does not start again on a tab change. A step whose thing is not on the
     * tab showing ("Month by month" off the annual list, the downloads before
     * there is a report) is skipped by x-guide; the NEFT file is left out
     * for somebody who does not pay salaries.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(bool $canPay): array
    {
        return [
            ['target' => '[data-guide="reports"]', 'title' => __('Payroll reports'), 'body' => __('These reports are made only from approved and paid salary sheets, exactly as they were approved.')],
            ['target' => '[data-guide="report-tabs"]', 'title' => __('Pick a report'), 'body' => __('Press Salary register for one month’s salary sheet, Staff-wise annual for each person’s year from April to March, or Bank transfer list for the money to send to each bank account.')],
            ['target' => '[data-guide="report-filter"]', 'title' => __('Month or year'), 'body' => __('Choose the Month. On Staff-wise annual, choose the Financial year, and one staff member or Everyone.')],
            ['target' => '[data-guide="report-body"]', 'title' => __('Read the report'), 'body' => __('The boxes on top show the totals. The table below has one row for each person.')],
            ['target' => '[data-guide="report-month-by-month"]', 'title' => __('Month by month'), 'body' => __('Press Month by month on a row to see that person’s salary for each month of the year. It helps when filling Form 16.')],
            ['target' => '[data-guide="report-download"]', 'title' => __('Download Excel'), 'body' => __('Press Download Excel to save the report you are looking at.')],
            ...($canPay ? [
                ['target' => '[data-guide="report-neft"]', 'title' => __('NEFT file for the bank'), 'body' => __('On Bank transfer list, press NEFT file (Excel) or NEFT file (CSV) and upload it to your bank. It shows only when everyone has an account number and a correct IFSC.')],
            ] : []),
        ];
    }
}
