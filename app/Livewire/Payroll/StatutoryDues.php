<?php

namespace App\Livewire\Payroll;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Accounts\Ledger;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\StatutoryPayment;
use App\Services\Payroll\StaffCompanyService;
use App\Services\Payroll\StatutoryReportService;
use App\Services\Payroll\StatutoryService;
use App\Support\Fees\Money;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Payroll -> PF, ESI, PT and TDS (M16-12, payroll design §7, §10, §17 Phase 2B).
 *
 * For a salary month: what the paid sheet put into each payable, what has
 * been deposited and what is left, a side panel to record a deposit (it posts
 * Dr payable / Cr bank), the deposits with a reverse, the months still
 * carrying a balance, and the four returns with their Excel (and the PF
 * ECR) downloads. The work is StatutoryService's and StatutoryReportService's;
 * this holds the month, the open panel and renders.
 */
class StatutoryDues extends Component
{
    use InteractsWithToasts;

    /** The salary month, "2026-10". */
    #[Url(as: 'month')]
    public string $month = '';

    /** The return showing: PF, ESI, PT or TDS. */
    #[Url(as: 'report')]
    public string $report = StatutoryPayment::PF;

    /** The kind the deposit panel is open for. */
    public ?string $payingKind = null;

    /** @var array{amount: string, ledger_id: string, paid_on: string, challan_no: string, note: string, allow_excess: bool} */
    public array $payment = ['amount' => '', 'ledger_id' => '', 'paid_on' => '', 'challan_no' => '', 'note' => '', 'allow_excess' => false];

    /**
     * Multi-company (plan §5.5): a month split between accounts companies is
     * deposited by each company from its own cash or bank - company id =>
     * ledger id. Empty while the month is in one company.
     *
     * @var array<int|string, string>
     */
    public array $companyLedgers = [];

    /** The deposit being reversed. */
    public ?int $reversingId = null;

    public string $reason = '';

    public function mount(): void
    {
        $this->authorize('payroll.statutory');

        if (! array_key_exists($this->month, $this->months())) {
            $latest = PayrollRun::query()->where('status', PayrollRun::STATUS_PAID)->orderByDesc('year')->orderByDesc('month')->first();
            $this->month = $latest !== null && array_key_exists(sprintf('%04d-%02d', $latest->year, $latest->month), $this->months())
                ? sprintf('%04d-%02d', $latest->year, $latest->month)
                : now()->subMonthNoOverflow()->format('Y-m');
        }

        if (! in_array($this->report, StatutoryPayment::KINDS, true)) {
            $this->report = StatutoryPayment::PF;
        }
    }

    public function updatedMonth(): void
    {
        if (! array_key_exists($this->month, $this->months())) {
            $this->month = now()->subMonthNoOverflow()->format('Y-m');
        }

        $this->payingKind = null;
        $this->reversingId = null;
    }

    public function showMonth(string $month): void
    {
        $this->month = $month;
        $this->updatedMonth();
    }

    public function showReport(string $kind): void
    {
        $this->report = in_array($kind, StatutoryPayment::KINDS, true) ? $kind : StatutoryPayment::PF;
    }

    // ------------------------------------------------------------ deposit --

    public function startPay(string $kind, StatutoryService $statutory): void
    {
        $this->authorize('payroll.pay');

        if (! in_array($kind, StatutoryPayment::KINDS, true)) {
            return;
        }

        [$year, $month] = $this->chosen();
        $balance = $statutory->balance($kind, $year, $month);

        $companies = $statutory->depositCompanies($kind, $year, $month);
        $firstBank = fn (int $company) => (string) (app(StaffCompanyService::class)->firstBankLedgerId($company) ?? '');
        $this->companyLedgers = [];
        if (count($companies) > 1) {
            foreach ($companies as $c) {
                $this->companyLedgers[$c['company_id']] = $firstBank($c['company_id']);
            }
        }

        $this->payment = [
            'amount' => bccomp($balance, '0', 2) > 0 ? rtrim(rtrim($balance, '0'), '.') : '',
            'ledger_id' => count($companies) === 1 ? $firstBank($companies[0]['company_id']) : '',
            'paid_on' => now()->toDateString(),
            'challan_no' => '',
            'note' => '',
            'allow_excess' => false,
        ];
        $this->resetValidation();
        $this->payingKind = $kind;
    }

    public function closePay(): void
    {
        $this->payingKind = null;
    }

    public function pay(StatutoryService $statutory): void
    {
        $this->authorize('payroll.pay');

        if ($this->payingKind === null) {
            return;
        }

        $this->validate([
            'payment.amount' => ['required', 'regex:/^\s*[0-9][0-9,]*(\.[0-9]{1,2})?\s*$/'],
            'payment.ledger_id' => [$this->companyLedgers === [] ? 'required' : 'nullable', 'integer'],
            'companyLedgers.*' => ['required', 'integer'],
            'payment.paid_on' => ['required', 'date_format:Y-m-d'],
            'payment.challan_no' => ['nullable', 'string', 'max:60'],
            'payment.note' => ['nullable', 'string', 'max:255'],
            'payment.allow_excess' => ['boolean'],
        ], [
            'payment.amount.regex' => __('Type an amount in rupees, like 1800.'),
        ], [
            'payment.amount' => __('amount'),
            'payment.ledger_id' => __('paid from'),
            'companyLedgers.*' => __('paid from'),
            'payment.paid_on' => __('date'),
            'payment.challan_no' => __('challan no.'),
            'payment.note' => __('note'),
        ]);

        [$year, $month] = $this->chosen();
        $kind = $this->payingKind;

        try {
            $paid = $statutory->pay(
                $kind, $year, $month,
                (string) $this->payment['amount'],
                (int) $this->payment['ledger_id'],
                $this->payment['paid_on'],
                $this->payment['challan_no'],
                $this->payment['note'],
                (bool) $this->payment['allow_excess'],
                array_map('intval', array_filter($this->companyLedgers, 'is_numeric')),
            );
        } catch (DomainRefusal $refusal) {
            $field = match ($refusal->field) {
                'amount' => 'payment.amount',
                'ledger_id' => 'payment.ledger_id',
                'paid_on' => 'payment.paid_on',
                'note' => 'payment.note',
                default => $refusal->field !== null && str_starts_with($refusal->field, 'ledgers.') ? 'companyLedgers.'.substr($refusal->field, 8) : null,
            };
            $field !== null ? $this->addError($field, $refusal->getMessage()) : $this->toastError($refusal->getMessage());

            return;
        }

        $this->payingKind = null;
        $this->toast(__(':kind for :month deposited · :amount', ['kind' => $kind, 'month' => $paid->monthLabel(), 'amount' => Money::rupees((float) $paid->amount)]));
    }

    // ------------------------------------------------------------ reverse --

    public function askReverse(int $id): void
    {
        $this->authorize('payroll.pay');

        $this->reversingId = StatutoryPayment::query()->posted()->whereKey($id)->value('id');
        $this->reason = '';
        $this->resetValidation();
    }

    public function keepPayment(): void
    {
        $this->reversingId = null;
    }

    public function reverse(StatutoryService $statutory): void
    {
        $this->authorize('payroll.pay');

        $payment = $this->reversingId !== null ? StatutoryPayment::query()->find($this->reversingId) : null;
        if ($payment === null) {
            $this->reversingId = null;

            return;
        }

        $this->validate(['reason' => ['required', 'string', 'max:255']], [], ['reason' => __('reason')]);

        try {
            $payment = $statutory->reverse($payment, $this->reason);
        } catch (DomainRefusal $refusal) {
            $this->reversingId = null;
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->reversingId = null;
        $this->toast(__('The :kind deposit of :amount is reversed. It is due again.', ['kind' => $payment->kind, 'amount' => Money::rupees((float) $payment->amount)]));
    }

    // ---------------------------------------------------------- downloads --

    public function download(string $kind, StatutoryReportService $reports): ?StreamedResponse
    {
        $this->authorize('payroll.statutory');

        if (! in_array($kind, StatutoryPayment::KINDS, true)) {
            return null;
        }

        [$year, $month] = $this->chosen();
        $label = CarbonImmutable::create($year, $month, 1)->translatedFormat('F Y');

        return $reports->xlsx(
            $kind, $year, $month,
            __(':kind report · :month', ['kind' => $kind, 'month' => $label]),
            sprintf('%s-%04d-%02d.xlsx', strtolower($kind), $year, $month),
        );
    }

    public function downloadEcr(StatutoryReportService $reports): StreamedResponse
    {
        $this->authorize('payroll.statutory');

        [$year, $month] = $this->chosen();
        $text = $reports->ecr($year, $month);

        return response()->streamDownload(fn () => print ($text), sprintf('ecr-%04d-%02d.txt', $year, $month), [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }

    // -------------------------------------------------------------- render --

    #[Layout('components.layouts.app')]
    public function render(StatutoryService $statutory, StatutoryReportService $reports): View
    {
        [$year, $month] = $this->chosen();

        $run = PayrollRun::query()->where('year', $year)->where('month', $month)
            ->where('status', '!=', PayrollRun::STATUS_REVERSED)->first();

        [$headings, $keys, $table] = $reports->table($this->report, $year, $month);
        $dues = $statutory->dues($year, $month);
        $payCompanies = $this->payingKind !== null ? $statutory->depositCompanies($this->payingKind, $year, $month) : [];

        // The "more than due" choice shows once the amount typed is over the balance.
        $typed = trim(str_replace([',', ' '], '', (string) $this->payment['amount']));
        $payBalance = $this->payingKind !== null ? $dues[$this->payingKind]['balance'] : '0.00';
        $overDue = $this->payingKind !== null && preg_match('/^\d+(\.\d+)?$/', $typed) === 1
            && bccomp($typed, bccomp($payBalance, '0', 2) > 0 ? $payBalance : '0', 2) > 0;

        return view('livewire.payroll.statutory-dues', [
            'months' => $this->months(),
            'monthLabel' => CarbonImmutable::create($year, $month, 1)->translatedFormat('F Y'),
            'run' => $run,
            'dues' => $dues,
            'payBalance' => $payBalance,
            'overDue' => $overDue,
            'payments' => $statutory->payments($year, $month),
            'outstanding' => array_values(array_filter($statutory->outstanding(), fn (array $o) => sprintf('%04d-%02d', $o['year'], $o['month']) !== $this->month)),
            'headings' => $headings,
            'keys' => $keys,
            'table' => $table,
            'missingUan' => $this->report === StatutoryPayment::PF ? $reports->pf($year, $month)['missing_uan'] : [],
            'ledgers' => count($payCompanies) === 1 ? app(StaffCompanyService::class)->cashBankLedgers($payCompanies[0]['company_id']) : [],
            'companyOptions' => count($payCompanies) > 1
                ? array_map(fn (array $c) => [...$c, 'ledgers' => app(StaffCompanyService::class)->cashBankLedgers($c['company_id'])], $payCompanies)
                : [],
            'canPay' => Gate::allows('payroll.pay'),
            'canAccounts' => Gate::allows('accounts.view'),
            'guide' => $this->guideSteps($table['rows'] !== []),
        ])->title(__('PF, ESI, PT and TDS'));
    }

    /**
     * The page's "Show me how" walk-through. A step whose thing is not on
     * screen - other months before one is open, the downloads before a
     * return has rows - is skipped by x-guide; a step about depositing or
     * reversing is left out for somebody without payroll.pay.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(bool $hasReturn): array
    {
        $canPay = Gate::allows('payroll.pay');

        // Download is shown only for a return with rows; the ECR file only on PF.
        $download = __('Press Download Excel to save the return.');
        if ($this->report === StatutoryPayment::PF) {
            $download .= ' '.__('For PF, press Download ECR file to get the file for the EPFO website.');
        }

        return [
            ['target' => '[data-guide="statutory-month"]', 'title' => __('Pick the salary month'), 'body' => __('Choose the Month the salary was for. Money is due to the government only after that month’s salary sheet is paid.')],
            ['target' => '[data-guide="statutory-dues"]', 'title' => __('What is due'), 'body' => __('One box each for PF, ESI, PT and TDS. Due is what the salary cut for the government. Deposited is what you have paid. Balance is what is still to pay.')],
            ...($canPay ? [
                ['target' => '[data-guide="statutory-deposit"]', 'title' => __('Record a deposit'), 'body' => __('After you pay on the government website, press Record deposit. Type the amount, where it was paid from, the date and the challan number, then press Record deposit again.')],
            ] : []),
            ['target' => '[data-guide="statutory-other"]', 'title' => __('Months not settled'), 'body' => __('Older months that still have money to deposit are listed here. Press Show on a month to open it.')],
            ['target' => '[data-guide="statutory-deposits"]', 'title' => __('Deposits for the month'), 'body' => __('Every deposit recorded for this month, with its date and challan number.')],
            ...($canPay ? [
                ['target' => '[data-guide="statutory-reverse"]', 'title' => __('A deposit by mistake'), 'body' => __('Press Reverse only if a deposit was recorded by mistake. Type the reason and press Reverse deposit. The amount becomes due again.')],
            ] : []),
            ['target' => '[data-guide="statutory-returns"]', 'title' => __('The returns'), 'body' => __('Press PF, ESI, PT or TDS to see each staff member’s share for this month.')],
            ...($hasReturn ? [
                ['target' => '[data-guide="statutory-download"]', 'title' => __('Download'), 'body' => $download],
            ] : []),
        ];
    }

    /** @return array{0: int, 1: int} */
    private function chosen(): array
    {
        $month = array_key_exists($this->month, $this->months()) ? $this->month : now()->subMonthNoOverflow()->format('Y-m');
        [$y, $m] = array_map('intval', explode('-', $month));

        return [$y, $m];
    }

    /**
     * This month and the 23 before it - "2026-10" => "October 2026". Dues are
     * deposited after the salary is paid, so the next month is not offered.
     *
     * @return array<string, string>
     */
    private function months(): array
    {
        $out = [];
        $at = now()->startOfMonth();

        for ($i = 0; $i < 24; $i++) {
            $out[$at->format('Y-m')] = $at->translatedFormat('F Y');
            $at = $at->subMonthNoOverflow();
        }

        return $out;
    }
}
