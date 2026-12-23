<?php

namespace App\Livewire\Accounts;

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Concerns\UsesAccountsCompany;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Accounts\AccountPeriod;
use App\Models\Accounts\AccountSetting;
use App\Models\Accounts\FinancialYear;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\PaymentModeLedger;
use App\Models\Lookup;
use App\Models\User;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\FinancialYearService;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * How this school keeps its books (M10-13, M10-15): cash or accrual basis,
 * the limits that decide approvals, which ledger each payment mode lands in,
 * and the month locks of a financial year.
 *
 * The page needs accounts.settings; locking and unlocking a month needs
 * accounts.lock on top (the principal's, not the accountant's). Closing a
 * year is the year-end checklist's job (M10-34, Accounts\YearEnd): each year
 * here links to it.
 */
class AccountSettings extends Component
{
    use InteractsWithToasts;
    use UsesAccountsCompany;

    /** @var array{basis: string, approval_limit_amount: string, cashier_limit_amount: string, petty_cash_float_amount: string} */
    public array $form = [];

    /** @var array<int|string, string> payment mode lookup id => ledger id */
    public array $modeLedgers = [];

    /** The financial year whose months are shown. */
    #[Url(as: 'year', except: null)]
    public ?int $yearId = null;

    public function mount(ChartOfAccountsService $chart, FinancialYearService $years): void
    {
        abort_unless(Gate::allows('accounts.settings'), 403);

        $chart->ensureInstalled();

        $settings = AccountSetting::current();
        $this->form = [
            'basis' => $settings->basis,
            'approval_limit_amount' => (string) $settings->approval_limit_amount,
            'cashier_limit_amount' => (string) $settings->cashier_limit_amount,
            'petty_cash_float_amount' => (string) $settings->petty_cash_float_amount,
        ];

        $current = $years->current();
        if ($this->yearId === null || ! FinancialYear::query()->whereKey($this->yearId)->exists()) {
            $this->yearId = $current->id;
        }

        foreach ($this->modes() as $mode) {
            $this->modeLedgers[$mode->id] = (string) $chart->ledgerForPaymentMode($mode)->id;
        }
    }

    /** @return Collection<int, Lookup> */
    private function modes()
    {
        return Lookup::query()
            ->visibleTo(app(SchoolContext::class)->schoolId())
            ->where('type', 'payment_mode')
            ->where('is_active', true)
            ->get();
    }

    #[Can('accounts.settings:edit')]
    public function save(): void
    {
        foreach (['approval_limit_amount', 'cashier_limit_amount', 'petty_cash_float_amount'] as $key) {
            $this->form[$key] = str_replace([',', '₹', ' '], '', trim((string) $this->form[$key]));
        }

        $money = ['required', 'regex:/^\d{1,10}(\.\d{1,2})?$/'];

        $this->validate([
            'form.basis' => ['required', Rule::in([AccountSetting::CASH, AccountSetting::ACCRUAL])],
            'form.approval_limit_amount' => $money,
            'form.cashier_limit_amount' => $money,
            'form.petty_cash_float_amount' => $money,
        ], [
            'form.*.regex' => __('Type an amount in rupees, like 10000 or 10000.50.'),
        ], [
            'form.basis' => __('basis'), 'form.approval_limit_amount' => __('approval limit'),
            'form.cashier_limit_amount' => __('cashier limit'), 'form.petty_cash_float_amount' => __('petty cash float'),
        ]);

        AccountSetting::current()->fill([
            'basis' => $this->form['basis'],
            'approval_limit_amount' => bcadd($this->form['approval_limit_amount'], '0', 2),
            'cashier_limit_amount' => bcadd($this->form['cashier_limit_amount'], '0', 2),
            'petty_cash_float_amount' => bcadd($this->form['petty_cash_float_amount'], '0', 2),
        ])->save();

        $this->toast(__('Accounts settings saved.'));
    }

    /** A payment mode's ledger was picked: save it straight away. */
    public function updatedModeLedgers(mixed $value, string $lookupId): void
    {
        if ($this->denies('accounts.settings')) {
            return;
        }

        $chart = app(ChartOfAccountsService::class);
        $mode = $this->modes()->firstWhere('id', (int) $lookupId);
        abort_if($mode === null, 404);

        try {
            $mapping = $chart->mapPaymentMode($mode, (int) $value);
        } catch (DomainRefusal $e) {
            $this->modeLedgers[$lookupId] = (string) $chart->ledgerForPaymentMode($mode)->id;
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast(__(':mode now posts to :ledger.', ['mode' => $mode->name, 'ledger' => $mapping->ledger?->name]));
    }

    #[Can('accounts.lock')]
    public function lock(string $month, FinancialYearService $years): void
    {
        $date = $this->monthOfYear($month);
        $years->lockMonth($date, auth()->id());

        $this->toast(__(':month is locked. No voucher can be entered or cancelled in it until it is unlocked.', ['month' => $date->format('F Y')]));
    }

    #[Can('accounts.lock')]
    public function unlock(string $month, FinancialYearService $years): void
    {
        $date = $this->monthOfYear($month);
        $years->unlockMonth($date, auth()->id());

        $this->toast(__(':month is open again.', ['month' => $date->format('F Y')]));
    }

    /** A month of the year on screen, refusing anything else. */
    private function monthOfYear(string $month): CarbonImmutable
    {
        $year = FinancialYear::query()->findOrFail($this->yearId);
        $date = CarbonImmutable::createFromFormat('Y-m-d', $month);

        abort_if($date === null || $date->toDateString() < (string) CarbonImmutable::parse($year->starts_on)->toDateString()
            || $date->toDateString() > CarbonImmutable::parse($year->ends_on)->toDateString(), 404);

        return $date->startOfMonth();
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $year = FinancialYear::query()->findOrFail($this->yearId);
        $start = CarbonImmutable::parse($year->starts_on)->startOfMonth();

        $periods = AccountPeriod::query()
            ->where('financial_year_id', $year->id)
            ->get()
            ->keyBy(fn (AccountPeriod $p) => $p->month_start->format('Y-m-d'));

        $userIds = $periods->flatMap(fn (AccountPeriod $p) => [$p->locked_by, $p->unlocked_by])->filter()->unique();
        $users = User::query()->whereIn('id', $userIds)->pluck('name', 'id');

        $months = collect(range(0, 11))->map(function (int $i) use ($start, $periods, $users) {
            $month = $start->addMonths($i);
            $period = $periods->get($month->toDateString());

            return [
                'key' => $month->toDateString(),
                'label' => $month->format('F Y'),
                'locked' => $period?->isLocked() ?? false,
                'locked_at' => $period?->locked_at,
                'locked_by' => $period?->locked_by ? $users->get($period->locked_by) : null,
                'unlocked_at' => $period?->unlocked_at,
                'unlocked_by' => $period?->unlocked_by ? $users->get($period->unlocked_by) : null,
            ];
        });

        $moneyLedgers = Ledger::query()->active()->ofKind(Ledger::CASH, Ledger::BANK)->orderBy('kind')->orderBy('name')->get();
        $mapped = PaymentModeLedger::query()->pluck('ledger_id', 'lookup_id');

        return view('livewire.accounts.account-settings', [
            'year' => $year,
            'years' => FinancialYear::query()->orderByDesc('starts_on')->get(),
            'months' => $months,
            'modes' => $this->modes(),
            'mapped' => $mapped,
            'ledgerOptions' => $moneyLedgers->mapWithKeys(fn (Ledger $l) => [(string) $l->id => $l->name])->all(),
            'canLock' => Gate::allows('accounts.lock'),
        ]);
    }
}
