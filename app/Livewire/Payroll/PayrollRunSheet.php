<?php

namespace App\Livewire\Payroll;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Accounts\Ledger;
use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollRun;
use App\Services\Payroll\PayrollRunService;
use App\Services\Payroll\StaffCompanyService;
use App\Support\Fees\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Payroll -> one month's salary sheet (M16-04, M16-06; payroll design §3,
 * §5, §7, §16.3).
 *
 * The staff rows with their days, cut, gross, deductions and net; a row
 * opens to its components, where a draft takes typed amounts (TDS, a bonus,
 * an arrear). Then the sheet's steps: build again, approve, pay (in the side
 * panel) and reverse. Every step is PayrollRunService's; this holds what is
 * open and renders.
 *
 * Phase 2A (§17): an open row also takes the hours of somebody paid by the
 * hour (draft), a hold or part payment (draft or approved), and - once the
 * sheet is paid - the later payment of what was held (in the side panel).
 */
class PayrollRunSheet extends Component
{
    use InteractsWithToasts, WithPagination;

    public PayrollRun $run;

    #[Url(as: 'q')]
    public string $search = '';

    /** The row whose components are showing. */
    public ?int $openLineId = null;

    /** @var array<int|string, string> component_id => amount typed for the open row */
    public array $amounts = [];

    public bool $approving = false;

    public bool $paying = false;

    /** @var array{ledger_id: string, paid_on: string} */
    public array $payment = ['ledger_id' => '', 'paid_on' => ''];

    public bool $reversing = false;

    public string $reason = '';

    /** Hours worked, for the open row of somebody paid by the hour. */
    public string $hours = '';

    /** @var array{reason: string, pay_now: string} a hold being put on the open row */
    public array $hold = ['reason' => '', 'pay_now' => ''];

    /** The line whose held salary is being paid. */
    public ?int $releasingId = null;

    /** @var array{ledger_id: string, paid_on: string} */
    public array $release = ['ledger_id' => '', 'paid_on' => ''];

    /**
     * Multi-company (plan §5.5): a payment split between accounts companies
     * is paid by each company from its own cash or bank - company id =>
     * ledger id. Empty while the payment is in one company.
     *
     * @var array<int|string, string>
     */
    public array $companyLedgers = [];

    public function mount(PayrollRun $run): void
    {
        $this->authorize('payroll.view');

        $this->run = $run;
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
        $this->openLineId = null;
    }

    // ----------------------------------------------------------- a row --

    public function toggle(int $lineId): void
    {
        if ($this->openLineId === $lineId) {
            $this->openLineId = null;

            return;
        }

        $line = $this->run->lines()->with('components')->find($lineId);
        $this->openLineId = $line?->id;
        $this->amounts = [];
        $this->hours = $line?->hours !== null ? rtrim(rtrim((string) $line->hours, '0'), '.') : '';
        $this->hold = ['reason' => '', 'pay_now' => ''];
        $this->resetValidation();

        if ($line !== null) {
            foreach ($line->components as $c) {
                if ($c->is_manual) {
                    $this->amounts[$c->component_id] = rtrim(rtrim((string) $c->amount, '0'), '.');
                }
            }
        }
    }

    public function saveAmounts(PayrollRunService $runs): void
    {
        $this->authorize('payroll.prepare');

        $line = $this->openLineId !== null ? $this->run->lines()->with('components')->find($this->openLineId) : null;

        if ($line === null) {
            return;
        }

        $this->validate(
            ['amounts.*' => ['nullable', 'regex:/^\s*[0-9][0-9,]*(\.[0-9]{1,2})?\s*$/']],
            ['amounts.*.regex' => __('Type an amount in rupees, like 1500.')],
        );

        $typable = $runs->typableComponents()->keyBy('id');
        $current = $line->components->keyBy('component_id');
        $changed = 0;

        try {
            foreach ($this->amounts as $componentId => $typed) {
                $componentId = (int) $componentId;
                if (! $typable->has($componentId)) {
                    continue;
                }

                $typed = trim(str_replace(',', '', (string) $typed));
                $was = $current->get($componentId)?->amount;

                if ($was !== null ? bccomp($was, $typed === '' ? '0' : $typed, 2) === 0 : ($typed === '' || bccomp($typed, '0', 2) === 0)) {
                    continue;
                }

                $line = $runs->setManual($line, $componentId, $typed);
                $changed++;
            }
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->run->refresh();

        if ($changed === 0) {
            $this->toastInfo(__('Nothing changed.'));

            return;
        }

        $this->toast(__(':name · net pay now :net', ['name' => $line->staff_name, 'net' => Money::rupees((float) $line->net)]));
    }

    public function saveHours(PayrollRunService $runs): void
    {
        $this->authorize('payroll.prepare');

        $line = $this->openLine();
        if ($line === null) {
            return;
        }

        $this->validate(['hours' => ['nullable', 'regex:/^\s*[0-9]{1,3}(\.[0-9]{1,2})?\s*$/']], ['hours.regex' => __('Type the hours worked, from 0 to 744, like 42.5.')]);

        try {
            $line = $runs->setHours($line, $this->hours);
        } catch (DomainRefusal $refusal) {
            $refusal->field === 'hours' ? $this->addError('hours', $refusal->getMessage()) : $this->toastError($refusal->getMessage());

            return;
        }

        $this->run->refresh();
        $this->toast(__(':name · net pay now :net', ['name' => $line->staff_name, 'net' => Money::rupees((float) $line->net)]));
    }

    // ------------------------------------------------------------- hold --

    public function holdLine(PayrollRunService $runs): void
    {
        $this->authorize('payroll.pay');

        $line = $this->openLine();
        if ($line === null) {
            return;
        }

        $this->validate([
            'hold.reason' => ['required', 'string', 'max:255'],
            'hold.pay_now' => ['nullable', 'regex:/^\s*[0-9][0-9,]*(\.[0-9]{1,2})?\s*$/'],
        ], ['hold.pay_now.regex' => __('Type the part paid now in rupees, like 10000.')], ['hold.reason' => __('reason'), 'hold.pay_now' => __('paid now')]);

        try {
            $line = $runs->hold($line, $this->hold['reason'], $this->hold['pay_now']);
        } catch (DomainRefusal $refusal) {
            $field = ['hold_reason' => 'hold.reason', 'pay_now' => 'hold.pay_now'][$refusal->field ?? ''] ?? null;
            $field !== null ? $this->addError($field, $refusal->getMessage()) : $this->toastError($refusal->getMessage());

            return;
        }

        $this->hold = ['reason' => '', 'pay_now' => ''];
        $this->toast($line->pay_now !== null
            ? __(':name · :part paid with the sheet, :rest held', ['name' => $line->staff_name, 'part' => Money::rupees((float) $line->pay_now), 'rest' => Money::rupees((float) bcsub((string) $line->net, (string) $line->pay_now, 2))])
            : __(':name · salary of :net held', ['name' => $line->staff_name, 'net' => Money::rupees((float) $line->net)]));
    }

    public function unholdLine(PayrollRunService $runs): void
    {
        $this->authorize('payroll.pay');

        $line = $this->openLine();
        if ($line === null) {
            return;
        }

        try {
            $line = $runs->unhold($line);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast(__(':name · hold removed; the whole net pay goes with the sheet.', ['name' => $line->staff_name]));
    }

    public function startRelease(int $lineId): void
    {
        $this->authorize('payroll.pay');

        $line = $this->run->lines()->find($lineId);
        if ($line === null) {
            return;
        }

        $this->releasingId = $line->id;
        $companies = app(PayrollRunService::class)->releaseCompanies($line);
        $this->companyLedgers = $this->startingLedgers($companies);
        $own = count($companies) === 1 ? $this->ledgerOptions($companies) : [];
        $this->release = [
            'ledger_id' => (string) ($own === [] ? '' : (isset($own[(int) $this->run->paid_through_ledger_id])
                ? $this->run->paid_through_ledger_id
                : (app(StaffCompanyService::class)->firstBankLedgerId($companies[0]['company_id']) ?? ''))),
            'paid_on' => now()->toDateString(),
        ];
        $this->resetValidation();
    }

    public function closeRelease(): void
    {
        $this->releasingId = null;
    }

    public function releaseLine(PayrollRunService $runs): void
    {
        $this->authorize('payroll.pay');

        $line = $this->releasingId !== null ? $this->run->lines()->find($this->releasingId) : null;
        if ($line === null) {
            return;
        }

        $this->validate([
            'release.ledger_id' => [$this->companyLedgers === [] ? 'required' : 'nullable', 'integer'],
            'companyLedgers.*' => ['required', 'integer'],
            'release.paid_on' => ['required', 'date_format:Y-m-d'],
        ], [], ['release.ledger_id' => __('paid from'), 'companyLedgers.*' => __('paid from'), 'release.paid_on' => __('date')]);

        $owed = $line->owed();

        try {
            $line = $runs->release($line, (int) $this->release['ledger_id'], $this->release['paid_on'], $this->typedCompanyLedgers());
        } catch (DomainRefusal $refusal) {
            $field = ['ledger_id' => 'release.ledger_id', 'paid_on' => 'release.paid_on'][$refusal->field ?? ''] ?? $this->companyLedgerField($refusal->field);
            $field !== null ? $this->addError($field, $refusal->getMessage()) : $this->toastError($refusal->getMessage());

            return;
        }

        $this->releasingId = null;
        $this->toast(__(':name · held salary of :amount paid', ['name' => $line->staff_name, 'amount' => Money::rupees((float) $owed)]));
    }

    private function openLine(): ?PayrollLine
    {
        return $this->openLineId !== null ? $this->run->lines()->find($this->openLineId) : null;
    }

    // -------------------------------------------------------- the sheet --

    public function rebuild(PayrollRunService $runs): void
    {
        $this->authorize('payroll.prepare');

        try {
            $this->run = $runs->generate($this->run->year, $this->run->month);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->openLineId = null;
        $this->toast(__('The :month sheet is built again.', ['month' => $this->run->label()]));
    }

    public function askApprove(): void
    {
        $this->authorize('payroll.approve');
        $this->approving = true;
    }

    public function cancelApprove(): void
    {
        $this->approving = false;
    }

    public function approve(PayrollRunService $runs): void
    {
        $this->authorize('payroll.approve');

        try {
            $this->run = $runs->approve($this->run);
        } catch (DomainRefusal $refusal) {
            $this->approving = false;
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->approving = false;
        $this->openLineId = null;
        $this->toast(__('The :month sheet is approved and its payslips numbered.', ['month' => $this->run->label()]));
    }

    public function startPay(): void
    {
        $this->authorize('payroll.pay');

        $companies = app(PayrollRunService::class)->payingCompanies($this->run);
        $this->companyLedgers = $this->startingLedgers($companies);
        $this->payment = [
            'ledger_id' => (string) (count($companies) === 1
                ? (app(StaffCompanyService::class)->firstBankLedgerId($companies[0]['company_id']) ?? '')
                : ($companies === [] ? (Ledger::query()->active()->ofKind(Ledger::BANK)->orderBy('id')->value('id') ?? '') : '')),
            'paid_on' => now()->toDateString(),
        ];
        $this->resetValidation();
        $this->paying = true;
    }

    public function closePay(): void
    {
        $this->paying = false;
    }

    public function pay(PayrollRunService $runs): void
    {
        $this->authorize('payroll.pay');

        $this->validate([
            'payment.ledger_id' => [$this->companyLedgers === [] ? 'required' : 'nullable', 'integer'],
            'companyLedgers.*' => ['required', 'integer'],
            'payment.paid_on' => ['required', 'date_format:Y-m-d'],
        ], [], [
            'payment.ledger_id' => __('paid from'),
            'companyLedgers.*' => __('paid from'),
            'payment.paid_on' => __('date'),
        ]);

        try {
            $this->run = $runs->pay($this->run, (int) $this->payment['ledger_id'], $this->payment['paid_on'], $this->typedCompanyLedgers());
        } catch (DomainRefusal $refusal) {
            $field = match ($refusal->field) {
                'ledger_id' => 'payment.ledger_id',
                'paid_on' => 'payment.paid_on',
                default => $this->companyLedgerField($refusal->field),
            };
            $field !== null ? $this->addError($field, $refusal->getMessage()) : $this->toastError($refusal->getMessage());

            return;
        }

        $this->paying = false;
        $this->run->refresh();
        $this->run->voucher_id === null
            ? $this->toastError(__('Paid, but the voucher could not be posted to accounts. Ask the accountant to run payroll:post-accounts once the month is open.'))
            : $this->toast(__('The :month salary is paid · :net', ['month' => $this->run->label(), 'net' => Money::rupees((float) bcsub((string) $this->run->total_net, (string) $this->run->lines()->where('held', true)->sum('held_amount'), 2))]));
    }

    public function askReverse(): void
    {
        $this->authorize('payroll.approve');
        $this->reason = '';
        $this->resetValidation();
        $this->reversing = true;
    }

    public function keepRun(): void
    {
        $this->reversing = false;
    }

    public function reverse(PayrollRunService $runs): void
    {
        $this->authorize('payroll.approve');

        $this->validate(['reason' => ['required', 'string', 'max:255']], [], ['reason' => __('reason')]);

        try {
            $this->run = $runs->reverse($this->run, $this->reason);
        } catch (DomainRefusal $refusal) {
            $this->reversing = false;
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->reversing = false;
        $this->toast(__('The :month sheet is reversed. The month can be built again from Salary sheets.', ['month' => $this->run->label()]));
    }

    // ------------------------------------------------------ companies --

    /**
     * A first pick per company - its first bank account - when the payment
     * is split between companies; nothing for one company.
     *
     * @param  list<array{company_id: int, name: string, amount: string}>  $companies
     * @return array<int, string>
     */
    private function startingLedgers(array $companies): array
    {
        if (count($companies) < 2) {
            return [];
        }

        $out = [];
        foreach ($companies as $c) {
            $out[$c['company_id']] = (string) (app(StaffCompanyService::class)->firstBankLedgerId($c['company_id']) ?? '');
        }

        return $out;
    }

    /** @return array<int, int> */
    private function typedCompanyLedgers(): array
    {
        $out = [];
        foreach ($this->companyLedgers as $company => $ledger) {
            if (is_numeric($ledger)) {
                $out[(int) $company] = (int) $ledger;
            }
        }

        return $out;
    }

    /** 'ledgers.5' (the service's field) -> 'companyLedgers.5' (the drawer's). */
    private function companyLedgerField(?string $field): ?string
    {
        return $field !== null && str_starts_with($field, 'ledgers.') ? 'companyLedgers.'.substr($field, 8) : null;
    }

    /**
     * The one "Paid from" list: the cash and bank of the payment's only
     * company (the default company's while the split cannot be made).
     *
     * @param  list<array{company_id: int, name: string, amount: string}>  $companies
     * @return array<int, string>
     */
    private function ledgerOptions(array $companies): array
    {
        if (count($companies) === 1) {
            return app(StaffCompanyService::class)->cashBankLedgers($companies[0]['company_id']);
        }

        return $companies === [] ? Ledger::query()->active()->ofKind(Ledger::CASH, Ledger::BANK)->orderBy('kind')->orderBy('name')->pluck('name', 'id')->all() : [];
    }

    /**
     * @param  list<array{company_id: int, name: string, amount: string}>  $companies
     * @return list<array{company_id: int, name: string, amount: string, ledgers: array<int, string>}>
     */
    private function companyLedgerOptions(array $companies): array
    {
        return array_map(fn (array $c) => [...$c, 'ledgers' => app(StaffCompanyService::class)->cashBankLedgers($c['company_id'])], $companies);
    }

    /** "SBI Current A/c", or per company "School A: SBI · School B: HDFC". */
    private function paidThroughLabel(PayrollRunService $runs, PayrollRun $run): ?string
    {
        $names = app(StaffCompanyService::class);
        $parts = [];

        foreach ($runs->paidFrom($run) as $row) {
            $ledger = $names->ledgerName($row['ledger_id']) ?? '—';
            $parts[] = $row['name'] !== null ? $row['name'].': '.$ledger : $ledger;
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    #[Layout('components.layouts.app')]
    public function render(): View
    {
        $runs = app(PayrollRunService::class);
        $run = $this->run;
        $term = trim($this->search);

        $lines = $run->lines()
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('staff_name', 'like', "%{$term}%")->orWhere('employee_code', 'like', "%{$term}%")))
            ->orderBy('staff_name')->orderBy('id')
            ->paginate(50);

        $open = $this->openLineId !== null ? $run->lines()->with('components')->find($this->openLineId) : null;
        $draft = $run->isDraft();
        $releasing = $this->releasingId !== null ? $run->lines()->find($this->releasingId) : null;
        $payCompanies = $this->paying ? $runs->payingCompanies($run) : ($releasing !== null ? $runs->releaseCompanies($releasing) : []);

        return view('livewire.payroll.payroll-run-sheet', [
            'lines' => $lines,
            'open' => $open,
            'staffCount' => $run->lines()->count(),
            'heldTotal' => (string) $run->lines()->where('held', true)->sum('held_amount'),
            'heldCount' => $run->lines()->where('held', true)->count(),
            'releasing' => $releasing,
            'teachingGross' => (string) $run->lines()->where('is_teaching', true)->sum('gross_earned'),
            'warnings' => $draft ? $runs->warnings($run->year, $run->month, $run) : null,
            'typable' => $draft && $open !== null ? $runs->typableComponents() : collect(),
            'ledgers' => $this->paying || $releasing !== null ? $this->ledgerOptions($payCompanies) : [],
            'companyOptions' => count($payCompanies) > 1 ? $this->companyLedgerOptions($payCompanies) : [],
            'paidThrough' => $this->paidThroughLabel($runs, $run),
            'can' => [
                'prepare' => Gate::allows('payroll.prepare'),
                'approve' => Gate::allows('payroll.approve'),
                'pay' => Gate::allows('payroll.pay'),
                'decide' => Gate::allows('payroll.approve_deductions'),
                'accounts' => Gate::allows('accounts.view'),
            ],
            'guide' => $this->guideSteps(),
        ]);
    }

    /**
     * The page's "Show me how" walk-through, for this sheet as it stands:
     * a step about a button the sheet does not show now - Approve on a paid
     * sheet, Pay salary on a draft - or that the role does not have is left
     * out, since the steps' text is in the page. The warnings, when there are
     * none, are skipped by x-guide.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        $status = $this->run->status;
        $draft = $status === PayrollRun::STATUS_DRAFT;
        $prepare = Gate::allows('payroll.prepare');
        $approve = Gate::allows('payroll.approve');
        $pay = Gate::allows('payroll.pay');

        $details = __('Press Details on a row to see that person’s earnings and deductions. Press Hide to close it.');
        if ($draft && $prepare) {
            $details .= ' '.__('On a draft, type TDS, a bonus or an arrear there and press Save amounts.');
        }
        if ($pay && in_array($status, [PayrollRun::STATUS_DRAFT, PayrollRun::STATUS_APPROVED], true)) {
            $details .= ' '.__('To stop someone’s salary for now, type the reason and press Hold salary.');
        }

        return [
            ['target' => '[data-guide="sheet-status"]', 'title' => __('Where the sheet stands'), 'body' => match ($status) {
                PayrollRun::STATUS_DRAFT => __('This sheet is a draft: it can still change.'),
                PayrollRun::STATUS_APPROVED => __('This sheet is locked: nothing on it can change. The salary is still to be paid.'),
                PayrollRun::STATUS_PAID => __('This sheet is paid: the salary has gone out.'),
                default => __('This sheet was undone. The month can be built again on Salary sheets.'),
            }],
            ['target' => '[data-guide="sheet-totals"]', 'title' => __('The totals'), 'body' => __('Gross pay, deductions and net pay for everybody on this sheet, and the school’s own share of PF and ESI.')],
            ['target' => '[data-guide="sheet-attention"]', 'title' => __('Fix these first'), 'body' => __('Something changed after the sheet was made, or days still wait for a decision. Do what each line says, then build the sheet again.')],
            ['target' => '[data-guide="sheet-search"]', 'title' => __('Find a person'), 'body' => __('Type a name or employee code to find one person on the sheet.')],
            ['target' => '[data-guide="sheet-details"]', 'title' => __('One person’s pay'), 'body' => $details],
            ...($draft && $prepare ? [
                ['target' => '[data-guide="sheet-rebuild"]', 'title' => __('Build again'), 'body' => __('Press Build again after a salary, a deduction or an advance changes. Every line is worked out afresh; amounts typed on the sheet are kept.')],
            ] : []),
            ...($draft && $approve ? [
                ['target' => '[data-guide="sheet-approve"]', 'title' => __('Approve'), 'body' => __('When the sheet is right, press Approve. It is locked and every payslip gets a number. After that nothing on it can change.')],
            ] : []),
            ...($status === PayrollRun::STATUS_APPROVED && $pay ? [
                ['target' => '[data-guide="sheet-pay"]', 'title' => __('Pay salary'), 'body' => __('Press Pay salary, choose the bank or cash it was paid from and the date, then press Record payment. Bank file gives the Excel list for the bank.')],
            ] : []),
            ['target' => '[data-guide="sheet-payslips"]', 'title' => __('Payslips'), 'body' => __('Press Payslips to open every payslip in a new tab, ready to print.')],
            ...($approve && in_array($status, [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_PAID], true) ? [
                ['target' => '[data-guide="sheet-reverse"]', 'title' => __('Undo a mistake'), 'body' => __('Found a mistake after approving? Press Reverse and write the reason. The month can then be built again.')],
            ] : []),
        ];
    }
}
