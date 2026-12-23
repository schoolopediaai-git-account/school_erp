<?php

namespace App\Livewire\Payroll;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Accounts\Ledger;
use App\Models\Payroll\StaffAdvance;
use App\Models\Staff;
use App\Services\Payroll\StaffAdvanceService;
use App\Services\Payroll\StaffCompanyService;
use App\Support\Context\AccountsContext;
use App\Support\Fees\Money;
use App\Support\Imports\Sheet;
use App\Support\Payroll\Rupees;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Payroll -> Staff advances (M16-11; payroll design §8, accounts design
 * §5.2).
 *
 * Every advance with what is left of it; giving one (in the side panel);
 * one advance's schedule with its recoveries, where a month can be skipped,
 * the instalment changed, the rest repaid in cash, or a mistaken advance
 * cancelled; and the outstanding-advances report with its Excel. Every step
 * is StaffAdvanceService's; this holds what is open and renders.
 */
class StaffAdvances extends Component
{
    use InteractsWithToasts, WithPagination;

    public const FILTERS = ['open', 'closed', 'cancelled', 'all'];

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'status')]
    public string $status = 'open';

    public bool $giving = false;

    /** @var array{staff_id: string, given_on: string, amount: string, instalment_amount: string, instalments: string, starts: string, through_ledger_id: string, note: string} */
    public array $form = [
        'staff_id' => '', 'given_on' => '', 'amount' => '', 'instalment_amount' => '', 'instalments' => '',
        'starts' => '', 'through_ledger_id' => '', 'note' => '',
    ];

    /** The advance whose schedule is open. */
    public ?int $openId = null;

    public string $skipMonth = '';

    public string $newInstalment = '';

    /** @var array{through_ledger_id: string, paid_on: string, note: string} */
    public array $repay = ['through_ledger_id' => '', 'paid_on' => '', 'note' => ''];

    public bool $closing = false;

    public bool $cancelling = false;

    public string $cancelReason = '';

    public function mount(): void
    {
        $this->authorize('payroll.advances');

        if (! in_array($this->status, self::FILTERS, true)) {
            $this->status = 'open';
        }
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        if (! in_array($this->status, self::FILTERS, true)) {
            $this->status = 'open';
        }
        $this->resetPage();
    }

    // -------------------------------------------------------------- give --

    public function startGive(): void
    {
        $this->authorize('payroll.pay');

        $this->form = [
            'staff_id' => '',
            'given_on' => now()->toDateString(),
            'amount' => '',
            'instalment_amount' => '',
            'instalments' => '',
            'starts' => now()->addMonthNoOverflow()->format('Y-m'),
            'through_ledger_id' => (string) (Ledger::query()->active()->ofKind(Ledger::CASH)->orderBy('id')->value('id') ?? ''),
            'note' => '',
        ];
        $this->resetValidation();
        $this->openId = null;
        $this->giving = true;
    }

    /**
     * Multi-company (plan §5.5): the advance is given in the person's primary
     * company, so "Paid from" lists that company's cash and bank.
     */
    public function updatedFormStaffId(): void
    {
        $company = $this->givingCompanyId();
        $ledgers = app(StaffCompanyService::class)->cashBankLedgers($company);

        if (! isset($ledgers[(int) $this->form['through_ledger_id']])) {
            $this->form['through_ledger_id'] = (string) ($this->firstCash($company) ?? '');
        }
    }

    private function givingCompanyId(): int
    {
        $staffId = $this->form['staff_id'] ?? '';

        return is_numeric($staffId)
            ? app(StaffCompanyService::class)->primaryCompanyId((int) $staffId)
            : app(AccountsContext::class)->defaultCompanyId();
    }

    private function firstCash(int $company): ?int
    {
        $id = app(AccountsContext::class)->forCompany($company, fn () => Ledger::query()->active()->ofKind(Ledger::CASH)->orderBy('id')->value('id'));

        return $id !== null ? (int) $id : null;
    }

    public function closeGive(): void
    {
        $this->giving = false;
    }

    public function give(StaffAdvanceService $advances): void
    {
        $this->authorize('payroll.pay');

        $this->validate([
            'form.staff_id' => ['required', 'integer'],
            'form.given_on' => ['required', 'date_format:Y-m-d'],
            'form.amount' => ['required', 'regex:/^\s*[0-9][0-9,]*\s*$/'],
            'form.instalment_amount' => ['nullable', 'required_without:form.instalments', 'regex:/^\s*[0-9][0-9,]*\s*$/'],
            'form.instalments' => ['nullable', 'integer', 'min:1', 'max:120'],
            'form.starts' => ['required', 'date_format:Y-m'],
            'form.through_ledger_id' => ['required', 'integer'],
            'form.note' => ['nullable', 'string', 'max:255'],
        ], [
            'form.amount.regex' => __('Type the amount in whole rupees, like 10000.'),
            'form.instalment_amount.regex' => __('Type the instalment in whole rupees, like 2000.'),
            'form.instalment_amount.required_without' => __('Type the monthly instalment, or the number of instalments.'),
        ], [
            'form.staff_id' => __('staff member'),
            'form.given_on' => __('date given'),
            'form.amount' => __('amount'),
            'form.instalment_amount' => __('monthly instalment'),
            'form.instalments' => __('number of instalments'),
            'form.starts' => __('recovery starts'),
            'form.through_ledger_id' => __('paid from'),
        ]);

        $staff = Staff::query()->find((int) $this->form['staff_id']);

        if ($staff === null) {
            $this->addError('form.staff_id', __('Choose the staff member.'));

            return;
        }

        try {
            $advance = $advances->give($staff, $this->form);
        } catch (DomainRefusal $refusal) {
            $this->refused($refusal, collect(array_keys($this->form))->mapWithKeys(fn (string $k) => [$k => 'form.'.$k])->all());

            return;
        }

        $this->giving = false;
        $this->toast(__('Advance of :amount given to :name · :instalment a month from :month', [
            'amount' => Money::rupees((float) $advance->amount),
            'name' => $staff->fullName(),
            'instalment' => Money::rupees((float) $advance->instalment_amount),
            'month' => StaffAdvanceService::monthLabel($advance->starts_year, $advance->starts_month),
        ]));
    }

    // ---------------------------------------------------------- schedule --

    public function open(int $id): void
    {
        $advance = StaffAdvance::query()->find($id);
        $this->openId = $advance?->id;
        $this->giving = false;
        $this->closing = false;
        $this->cancelling = false;
        $this->skipMonth = '';
        $this->newInstalment = $advance !== null ? (string) (int) $advance->instalment_amount : '';
        $company = $advance !== null ? app(StaffAdvanceService::class)->advanceCompanyId($advance) : app(AccountsContext::class)->defaultCompanyId();
        $this->repay = ['through_ledger_id' => (string) ($this->firstCash($company) ?? ''), 'paid_on' => now()->toDateString(), 'note' => ''];
        $this->resetValidation();
    }

    public function closeSchedule(): void
    {
        $this->openId = null;
    }

    public function skip(StaffAdvanceService $advances): void
    {
        $this->authorize('payroll.prepare');

        $this->validate(['skipMonth' => ['required', 'date_format:Y-m']], [], ['skipMonth' => __('month')]);

        $advance = $this->current();
        if ($advance === null) {
            return;
        }

        [$y, $m] = array_map('intval', explode('-', $this->skipMonth));

        try {
            $advances->skip($advance, $y, $m);
        } catch (DomainRefusal $refusal) {
            $this->refused($refusal, ['month' => 'skipMonth']);

            return;
        }

        $this->skipMonth = '';
        $this->toast(__(':month skipped. If its salary sheet is a draft, build it again.', ['month' => StaffAdvanceService::monthLabel($y, $m)]));
    }

    public function unskip(StaffAdvanceService $advances, int $year, int $month): void
    {
        $this->authorize('payroll.prepare');

        $advance = $this->current();
        if ($advance === null) {
            return;
        }

        try {
            $advances->unskip($advance, $year, $month);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast(__('The instalment of :month will be cut again.', ['month' => StaffAdvanceService::monthLabel($year, $month)]));
    }

    public function changeInstalment(StaffAdvanceService $advances): void
    {
        $this->authorize('payroll.prepare');

        $advance = $this->current();
        if ($advance === null) {
            return;
        }

        try {
            $advance = $advances->changeInstalment($advance, $this->newInstalment);
        } catch (DomainRefusal $refusal) {
            $this->refused($refusal, ['instalment_amount' => 'newInstalment']);

            return;
        }

        $this->toast(__('The instalment is now :amount a month.', ['amount' => Money::rupees((float) $advance->instalment_amount)]));
    }

    public function askClose(): void
    {
        $this->authorize('payroll.pay');
        $this->validateRepay();
        $this->closing = true;
    }

    public function keepOpen(): void
    {
        $this->closing = false;
    }

    public function closeEarly(StaffAdvanceService $advances): void
    {
        $this->authorize('payroll.pay');

        $this->validateRepay();

        $advance = $this->current();
        if ($advance === null) {
            return;
        }

        $balance = $advances->balance($advance);

        try {
            $advances->closeEarly($advance, $this->repay['through_ledger_id'], $this->repay['paid_on'], $this->repay['note']);
        } catch (DomainRefusal $refusal) {
            $this->closing = false;
            $this->refused($refusal, ['through_ledger_id' => 'repay.through_ledger_id', 'paid_on' => 'repay.paid_on']);

            return;
        }

        $this->closing = false;
        $this->toast(__('Repayment of :amount received; the advance is closed.', ['amount' => Money::rupees((float) $balance)]));
    }

    public function askCancel(): void
    {
        $this->authorize('payroll.pay');
        $this->cancelReason = '';
        $this->resetValidation();
        $this->cancelling = true;
    }

    public function keepAdvance(): void
    {
        $this->cancelling = false;
    }

    public function cancel(StaffAdvanceService $advances): void
    {
        $this->authorize('payroll.pay');

        $this->validate(['cancelReason' => ['required', 'string', 'max:255']], [], ['cancelReason' => __('reason')]);

        $advance = $this->current();
        if ($advance === null) {
            return;
        }

        try {
            $advances->cancel($advance, $this->cancelReason);
        } catch (DomainRefusal $refusal) {
            $this->cancelling = false;
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->cancelling = false;
        $this->toast(__('The advance of :amount is cancelled and its voucher reversed in accounts.', ['amount' => Money::rupees((float) $advance->amount)]));
    }

    // ------------------------------------------------------------ report --

    /** The outstanding advances, one row each, as an Excel workbook. */
    public function download(StaffAdvanceService $advances): StreamedResponse
    {
        $this->authorize('payroll.advances');

        $rows = $advances->outstanding();
        $file = 'Outstanding staff advances '.now()->format('Y-m-d').'.xlsx';

        // The school's letterhead above it when one is uploaded (Sheet::report()).
        return Sheet::downloadReport(Str::of($file)->replace('/', '-')->toString(), function (string $target, int $top) use ($rows) {
            $bold = (new Style)->setFontBold();
            $writer = new Writer;
            $writer->openToFile($target);
            $writer->getCurrentSheet()->setName('Outstanding advances');

            for ($i = 0; $i < $top; $i++) {
                $writer->addRow(Row::fromValues([]));
            }

            $writer->addRow(Row::fromValues([__('Outstanding staff advances as on :date', ['date' => now()->format('d/m/Y')])], $bold));
            $writer->addRow(Row::fromValues([]));
            $writer->addRow(new Row(array_map(fn (string $h) => Cell::fromValue($h, $bold), [
                __('Staff'), __('Employee code'), __('Given on'), __('Amount'), __('Recovered'), __('Balance'), __('Monthly instalment'), __('Recovery from'), __('Note'),
            ]), Sheet::border()));

            $total = '0';
            foreach ($rows as $row) {
                $a = $row['advance'];
                $total = Rupees::add($total, $row['balance']);
                $writer->addRow(Row::fromValues([
                    $row['staff_name'],
                    $row['employee_code'] ?? '',
                    $a->given_on->format('d/m/Y'),
                    (float) $a->amount,
                    (float) $row['recovered'],
                    (float) $row['balance'],
                    (float) $a->instalment_amount,
                    StaffAdvanceService::monthLabel($a->starts_year, $a->starts_month),
                    $a->note ?? '',
                ], Sheet::border()));
            }

            $writer->addRow(Row::fromValues([]));
            $writer->addRow(new Row([Cell::fromValue(__('Total outstanding'), $bold), Cell::fromValue(''), Cell::fromValue(''), Cell::fromValue(''), Cell::fromValue(''), Cell::fromValue((float) Rupees::money($total), $bold)], Sheet::border()));
            $writer->close();
        });
    }

    // ----------------------------------------------------------- helpers --

    private function validateRepay(): void
    {
        $this->validate([
            'repay.through_ledger_id' => ['required', 'integer'],
            'repay.paid_on' => ['required', 'date_format:Y-m-d'],
            'repay.note' => ['nullable', 'string', 'max:255'],
        ], [], ['repay.through_ledger_id' => __('received into'), 'repay.paid_on' => __('date received')]);
    }

    private function current(): ?StaffAdvance
    {
        return $this->openId !== null ? StaffAdvance::query()->find($this->openId) : null;
    }

    /**
     * A refusal shown on its field when the screen has one, else as a toast.
     *
     * @param  array<string, string>  $fields  the service's field => this screen's property
     */
    private function refused(DomainRefusal $refusal, array $fields): void
    {
        $field = $refusal->field !== null ? ($fields[$refusal->field] ?? null) : null;

        $field !== null ? $this->addError($field, $refusal->getMessage()) : $this->toastError($refusal->getMessage());
    }

    /** @return array<string, string> "2026-11" => "November 2026", from last month to a year ahead */
    private function monthOptions(): array
    {
        $out = [];
        $month = CarbonImmutable::now()->startOfMonth()->subMonth();

        for ($i = 0; $i < 14; $i++, $month = $month->addMonth()) {
            $out[$month->format('Y-m')] = $month->format('F Y');
        }

        return $out;
    }

    #[Layout('components.layouts.app')]
    public function render(StaffAdvanceService $advances): View
    {
        $term = trim($this->search);

        $list = StaffAdvance::query()
            ->with(['staff' => fn ($q) => $q->withTrashed()])
            ->when($this->status !== 'all', fn (Builder $q) => $q->where('status', $this->status))
            ->when($term !== '', fn (Builder $q) => $q->whereHas('staff', fn (Builder $s) => $s->withTrashed()->search($term)))
            ->orderByDesc('given_on')->orderByDesc('id')
            ->paginate(25);

        $balances = $advances->balances($list->getCollection()->pluck('id')->all());
        $outstanding = $advances->outstanding();

        $open = $this->current();
        $canPay = Gate::allows('payroll.pay');
        $companies = app(StaffCompanyService::class);
        $ledgerCompany = $this->giving ? $this->givingCompanyId() : ($open !== null ? $advances->advanceCompanyId($open) : null);
        $ledgers = ($this->giving || $open !== null) && $canPay && $ledgerCompany !== null
            ? $companies->cashBankLedgers($ledgerCompany)
            : [];

        return view('livewire.payroll.staff-advances', [
            'list' => $list,
            'balances' => $balances,
            'outstanding' => $outstanding,
            'outstandingTotal' => array_reduce($outstanding, fn (string $sum, array $r) => Rupees::add($sum, $r['balance']), '0'),
            'monthlyTotal' => array_reduce($outstanding, fn (string $sum, array $r) => Rupees::add($sum, Rupees::min($r['advance']->instalment_amount, $r['balance'])), '0'),
            'open' => $open,
            'openBalance' => $open !== null ? $advances->balance($open) : null,
            'schedule' => $open !== null ? $advances->schedule($open) : [],
            'skips' => $open?->skips()->orderBy('year')->orderBy('month')->get() ?? collect(),
            'staffOptions' => $this->giving
                ? Staff::query()->whereIn('status', ['ACTIVE', 'ON_LEAVE'])->orderBy('first_name')->orderBy('last_name')->get()
                    ->mapWithKeys(fn (Staff $s) => [(string) $s->id => $s->fullName().($s->employee_code ? ' · '.$s->employee_code : '')])->all()
                : [],
            'ledgers' => $ledgers,
            // Multi-company: which school's books the advance is in - shown only when there are several.
            'multiCompany' => $multi = $companies->multiCompany(),
            'ledgerCompany' => $multi && $ledgerCompany !== null ? $companies->companyName($ledgerCompany) : null,
            'months' => $this->monthOptions(),
            'can' => [
                'pay' => $canPay,
                'prepare' => Gate::allows('payroll.prepare'),
                'accounts' => Gate::allows('accounts.view'),
            ],
            'guide' => $this->guideSteps(),
        ])->title(__('Staff advances'));
    }

    /**
     * The page's "Show me how" walk-through. A step whose thing is not on
     * screen - Schedule on an empty list - is skipped by x-guide; a step about
     * a button the role does not have is left out here, and Schedule says
     * only what the role can change there.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        $pay = Gate::allows('payroll.pay');
        $prepare = Gate::allows('payroll.prepare');

        $schedule = __('Press Schedule on a row to see that advance month by month: what was cut and what is still to come.');
        if ($prepare) {
            $schedule .= ' '.__('There you can skip a month or change the monthly instalment.');
        }
        if ($pay) {
            $schedule .= ' '.__('If the staff member pays back the rest in cash, record it there too.');
        }

        return [
            ['target' => '[data-guide="advance-totals"]', 'title' => __('What is still to come back'), 'body' => __('Outstanding is what staff still owe. Next month’s instalments is what the next salary sheet will cut.')],
            ...($pay ? [
                ['target' => '[data-guide="advance-give"]', 'title' => __('Give an advance'), 'body' => __('Press Give an advance. Choose the staff member, type the amount and where it was paid from, then the monthly instalment and the month to start cutting. Press Give advance to save.')],
            ] : []),
            ['target' => '[data-guide="advance-filters"]', 'title' => __('Find an advance'), 'body' => __('Type a name or employee code. Choose Show to see advances being recovered, recovered, cancelled or all.')],
            ['target' => '[data-guide="advance-schedule"]', 'title' => __('Month by month'), 'body' => $schedule],
            ['target' => '[data-guide="advance-report"]', 'title' => __('Outstanding advances'), 'body' => __('What each staff member still owes as on today, with the total at the bottom.')],
            ['target' => '[data-guide="advance-download"]', 'title' => __('Download'), 'body' => __('Press Download Excel to save this list as an Excel file.')],
        ];
    }
}
