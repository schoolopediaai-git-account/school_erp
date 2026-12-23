<?php

namespace App\Livewire\Accounts;

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Concerns\UsesAccountsCompany;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Accounts\Ledger;
use App\Services\Accounts\AccountsSessionWindow;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\LedgerBalanceService;
use App\Services\Accounts\LedgerMasterService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Bank Accounts (owner, 2026-10-11): every ledger under the Bank Accounts
 * group with its closing balance on a day (Dr / Cr, M10-64), Cash-in-Hand
 * beside it, and adding one.
 *
 * A bank account is a bank ledger under the Bank Accounts group - the same
 * row Ledgers edits, saved through LedgerMasterService - so it is at once
 * offered on Receipt / Payment / Contra vouchers and in the Bank Book.
 * Balances are LedgerBalanceService's, posted vouchers only.
 *
 * Seeing it needs accounts.view; adding and changing, accounts.settings
 * (the same as Ledgers).
 */
class BankAccounts extends Component
{
    use InteractsWithToasts;
    use UsesAccountsCompany;

    /** Balances as on this day. */
    #[Url(as: 'on', except: '')]
    public string $asOn = '';

    /** 'add' or 'edit' while the side panel is open. */
    #[Url(as: 'panel', except: '')]
    public string $panel = '';

    #[Url(as: 'account', except: null)]
    public ?int $accountId = null;

    /** @var array{name: string, bank_code: string, account_no: string, ifsc: string, branch: string, is_active: bool} */
    public array $form = [];

    public function mount(ChartOfAccountsService $chart): void
    {
        abort_unless(Gate::allows('accounts.bank-accounts'), 403);

        $chart->ensureInstalled();

        if (! $this->validDate($this->asOn)) {
            $this->asOn = '';
        }

        // A bookmarked or linked panel ("Add bank account" on the entry form)
        // opens the way its button does.
        match (true) {
            $this->panel === 'add' && $this->canManage() => $this->add(),
            $this->panel === 'edit' && $this->accountId !== null && $this->canManage() => $this->edit($this->accountId),
            default => $this->close(),
        };
    }

    public function add(): void
    {
        abort_unless($this->canManage(), 403);

        $this->resetValidation();
        $this->panel = 'add';
        $this->accountId = null;
        $this->form = ['name' => '', 'bank_code' => '', 'account_no' => '', 'ifsc' => '', 'branch' => '', 'is_active' => true];
    }

    public function edit(int $id): void
    {
        abort_unless($this->canManage(), 403);

        $ledger = Ledger::query()->ofKind(Ledger::BANK)->find($id);
        if ($ledger === null) {
            $this->close();

            return;
        }

        $this->resetValidation();
        $this->panel = 'edit';
        $this->accountId = $ledger->id;
        $this->form = [
            'name' => $ledger->name,
            'bank_code' => (string) $ledger->bank_code,
            'account_no' => (string) $ledger->account_no,
            'ifsc' => (string) $ledger->ifsc,
            'branch' => (string) $ledger->branch,
            'is_active' => (bool) $ledger->is_active,
        ];
    }

    public function close(): void
    {
        $this->panel = '';
        $this->accountId = null;
        $this->form = [];
        $this->resetValidation();
    }

    public function save(LedgerMasterService $master, ChartOfAccountsService $chart, LookupCatalogue $lookups): void
    {
        abort_unless($this->canManage(), 403);

        $this->validate([
            'form.bank_code' => ['required', Rule::in($lookups->codes('bank'))],
            'form.account_no' => ['required', 'string', 'regex:/^[A-Za-z0-9]{6,20}$/'],
            'form.ifsc' => ['nullable', 'regex:/^[A-Za-z]{4}0[A-Za-z0-9]{6}$/'],
            'form.branch' => ['nullable', 'string', 'max:120'],
            'form.name' => ['nullable', 'string', 'max:120'],
            'form.is_active' => ['boolean'],
        ], [
            'form.bank_code.required' => __('Select the bank.'),
            'form.bank_code.in' => __('Select the bank from the list.'),
            'form.account_no.required' => __('Enter the account number.'),
            'form.account_no.regex' => __('An account number is 6 to 20 letters or digits, with no spaces.'),
            'form.ifsc.regex' => __('An IFSC is 11 characters, like SBIN0001234.'),
        ]);

        $existing = $this->accountId !== null ? Ledger::query()->ofKind(Ledger::BANK)->findOrFail($this->accountId) : null;
        $bankId = $lookups->id('bank', $this->form['bank_code']);
        $accountNo = trim($this->form['account_no']);

        $twice = Ledger::query()->ofKind(Ledger::BANK)
            ->where('bank_id', $bankId)->where('account_no', $accountNo)
            ->when($existing, fn ($q) => $q->whereKeyNot($existing->id))
            ->exists();
        if ($twice) {
            $this->addError('form.account_no', __('This account is already added.'));

            return;
        }

        // Named after its bank unless the accountant names it: "HDFC Bank A/c".
        $name = trim($this->form['name']) !== ''
            ? trim($this->form['name'])
            : __(':bank A/c', ['bank' => $lookups->labelFor('bank', $this->form['bank_code'])]).' '.substr($accountNo, -4);

        $taken = Ledger::query()->where('name', $name)->when($existing, fn ($q) => $q->whereKeyNot($existing->id))->exists();
        if ($taken) {
            $this->addError('form.name', __('A ledger called “:name” already exists. Give this account another name.', ['name' => $name]));

            return;
        }

        try {
            $ledger = $master->saveLedger($existing, [
                'account_group_id' => $existing?->account_group_id ?? $chart->group('bank_accounts')->id,
                'name' => $name,
                'code' => $existing?->code,
                'kind' => Ledger::BANK,
                'bank_code' => $this->form['bank_code'],
                'account_no' => $accountNo,
                'ifsc' => $this->form['ifsc'],
                'branch' => $this->form['branch'],
                'is_active' => $existing === null ? true : (bool) $this->form['is_active'],
            ]);
        } catch (DomainRefusal $refusal) {
            $field = in_array($refusal->field, ['name', 'bank_code', 'account_no', 'ifsc', 'branch', 'is_active'], true) ? 'form.'.$refusal->field : null;
            $field ? $this->addError($field, $refusal->getMessage()) : $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast($existing ? __(':name saved.', ['name' => $ledger->name]) : __(':name added under Bank Accounts.', ['name' => $ledger->name]));
        $this->close();
    }

    #[Layout('components.layouts.app')]
    public function render(LedgerBalanceService $balances)
    {
        $on = $this->validDate($this->asOn) ? $this->asOn : app(AccountsSessionWindow::class)->defaultDate();

        $banks = Ledger::query()->ofKind(Ledger::BANK)->orderByDesc('is_active')->orderBy('name')->get();
        $cash = Ledger::query()->ofKind(Ledger::CASH)->active()->orderBy('name')->get();
        $amounts = $balances->balances([...$banks->modelKeys(), ...$cash->modelKeys()], $on);

        $sum = fn ($ledgers) => array_reduce($ledgers->all(), fn (string $total, Ledger $l) => bcadd($total, $amounts[$l->id] ?? '0.00', 2), '0.00');
        $inBanks = $sum($banks);
        $inCash = $sum($cash);

        return view('livewire.accounts.bank-accounts', [
            'banks' => $banks,
            'cash' => $cash,
            'amounts' => $amounts,
            'on' => $on,
            'inBanks' => $inBanks,
            'inCash' => $inCash,
            'total' => bcadd($inBanks, $inCash, 2),
            'canManage' => $this->canManage(),
            'canReports' => Gate::allows('accounts.reports'),
            'bankOptions' => $this->panel !== '' ? app(LookupCatalogue::class)->options('bank') : [],
            'editing' => $this->panel === 'edit' && $this->accountId ? Ledger::query()->find($this->accountId) : null,
        ]);
    }

    private function canManage(): bool
    {
        return Gate::allows('accounts.bank-accounts:edit');
    }

    private function validDate(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false;
    }
}
