<?php

namespace App\Livewire\Accounts;

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Concerns\UsesAccountsCompany;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\AccountsSessionWindow;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\EntryService;
use App\Services\Accounts\VoucherEntryService;
use App\Support\Fees\Money;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The four entry drawers - income, expense, transfer, journal (M10-05).
 *
 * One component, embedded on the accounts dashboard, the day book and the
 * entry desk; a button anywhere dispatches `open-entry` with the kind and the
 * drawer opens. It holds the form and nothing else: EntryService turns the
 * form into a voucher and decides whether it posts, waits for approval or is
 * refused (M10-24). On success it tells the page (`voucher-posted`) so the
 * page's figures refresh.
 *
 * Every dropdown is read from the ledgers table - the school's own chart.
 */
class EntryForm extends Component
{
    use InteractsWithToasts;
    use UsesAccountsCompany;

    /** Which drawer is open: one of EntryService::KINDS, or null for none. */
    public ?string $kind = null;

    public string $date = '';

    public string $amount = '';

    /** The income head or expense type. */
    public ?int $ledgerId = null;

    /** The cash or bank ledger the money came into / went out of. */
    public ?int $throughId = null;

    /**
     * Cash or bank, asked first (owner, 2026-10-11: "bank select kare tab
     * bank account choose karne ka option"): Bank then shows only the bank
     * accounts, each with its bank and last digits. throughId is what posts.
     */
    public string $mode = 'cash';

    public ?int $fromId = null;

    public ?int $toId = null;

    /** Received from / paid to - free text, written into the narration. */
    public string $party = '';

    /** Reference or bill number. */
    public string $reference = '';

    public string $narration = '';

    /** @var list<array{ledger_id: ?int, side: string, amount: string}> */
    public array $lines = [];

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);
    }

    #[On('open-entry')]
    public function open(string $kind): void
    {
        if (! in_array($kind, EntryService::KINDS, true)) {
            return;
        }

        if (! Gate::allows(EntryService::abilityFor($kind))) {
            $this->toastError($kind === EntryService::JOURNAL
                ? __('Journal entries need the “Post journal entries” permission. Ask the admin.')
                : __('Entering income and expenses needs the “Enter income and expenses” permission. Ask the admin.'));

            return;
        }

        app(ChartOfAccountsService::class)->ensureInstalled();

        $this->resetForm();
        $this->kind = $kind;

        // The usual case first: cash for an expense or an income.
        if (in_array($kind, [EntryService::INCOME, EntryService::EXPENSE], true)) {
            $this->mode = 'cash';
            $this->throughId = $this->cashAccount();
        }
        if ($kind === EntryService::JOURNAL) {
            $this->lines = [
                ['ledger_id' => null, 'side' => 'Dr', 'amount' => ''],
                ['ledger_id' => null, 'side' => 'Cr', 'amount' => ''],
            ];
        }
    }

    /** Cash or Bank picked: the one account of that kind, else the person chooses. */
    public function updatedMode(): void
    {
        $this->mode = $this->mode === 'bank' ? 'bank' : 'cash';
        $this->throughId = $this->mode === 'cash' ? $this->cashAccount() : $this->onlyAccount(Ledger::BANK);
        $this->resetValidation('throughId');
    }

    public function close(): void
    {
        $this->kind = null;
        $this->resetValidation();
    }

    public function addLine(): void
    {
        if (count($this->lines) < 30) {
            $this->lines[] = ['ledger_id' => null, 'side' => 'Dr', 'amount' => ''];
        }
    }

    public function removeLine(int $index): void
    {
        if (count($this->lines) > 2) {
            unset($this->lines[$index]);
            $this->lines = array_values($this->lines);
        }
    }

    public function save(): void
    {
        if ($this->kind === null) {
            return;
        }

        $kind = $this->kind;

        if (! Gate::allows(EntryService::abilityFor($kind))) {
            $this->toastError(__('You may not post this kind of entry.'));

            return;
        }

        $data = $this->validate(EntryService::rules($kind), [
            'toId.different' => __('Choose two different accounts.'),
            'amount.gt' => __('The amount must be more than zero.'),
            'amount.decimal' => __('Use at most two decimals (paise).'),
        ], [
            'ledgerId' => $kind === EntryService::INCOME ? __('income head') : __('expense type'),
            'throughId' => $this->mode === 'bank' ? __('bank account') : __('cash account'),
            'fromId' => __('from'),
            'toId' => __('to'),
            'lines.*.ledger_id' => __('ledger'),
            'lines.*.amount' => __('amount'),
        ]);

        try {
            // Typed by a person: the date falls inside the top-bar session.
            app(AccountsSessionWindow::class)->assertContains((string) $data['date']);

            $voucher = app(EntryService::class)->record($kind, $data, auth()->user());
        } catch (DomainRefusal $refusal) {
            // PostingService names its own fields; the date box here is `date`.
            $field = $refusal->field === 'voucher_date' ? 'date' : $refusal->field;

            if ($field !== null && $this->fieldOnForm($field)) {
                $this->addError($field, $refusal->getMessage());
            } else {
                $this->toastError($refusal->getMessage());
            }

            return;
        }

        $amount = Money::rupees((float) $voucher->total_amount);

        if ($voucher->status === Voucher::PENDING) {
            $this->toastInfo(__(':number for :amount is saved and waits for approval. It counts in no balance until it is approved.', [
                'number' => $voucher->number, 'amount' => $amount,
            ]));
        } else {
            $this->toast(__(':number posted · :amount', ['number' => $voucher->number, 'amount' => $amount]));
        }

        $this->kind = null;
        $this->dispatch('voucher-posted', id: $voucher->id);
    }

    private function fieldOnForm(string $field): bool
    {
        $root = explode('.', $field)[0];

        return in_array($root, ['date', 'amount', 'ledgerId', 'throughId', 'fromId', 'toId', 'party', 'reference', 'narration', 'lines'], true);
    }

    /** The school's Cash ledger, or the only cash account there is. */
    private function cashAccount(): ?int
    {
        return Ledger::query()->active()->where('system_key', 'cash')->value('id') ?? $this->onlyAccount(Ledger::CASH);
    }

    /** The id of the only active account of a kind, or null when there are none or several. */
    private function onlyAccount(string $kind): ?int
    {
        $ids = Ledger::query()->active()->ofKind($kind)->limit(2)->pluck('id');

        return $ids->count() === 1 ? (int) $ids->first() : null;
    }

    private function resetForm(): void
    {
        $this->reset(['amount', 'ledgerId', 'throughId', 'mode', 'fromId', 'toId', 'party', 'reference', 'narration', 'lines']);
        $this->date = app(AccountsSessionWindow::class)->defaultDate();
        $this->resetValidation();
    }

    public function render()
    {
        $options = [];
        $totals = ['dr' => 0.0, 'cr' => 0.0];

        if ($this->kind !== null) {
            $accounts = Ledger::query()->active()->ofKind(Ledger::CASH, Ledger::BANK)->orderBy('kind')->orderBy('name')->get();
            $money = $accounts->mapWithKeys(fn (Ledger $l) => [$l->id => $l->moneyLabel()])->all();
            $ofKind = fn (string $kind) => $accounts->where('kind', $kind)->mapWithKeys(fn (Ledger $l) => [$l->id => $l->moneyLabel()])->all();
            $through = ['cash' => $ofKind(Ledger::CASH), 'bank' => $ofKind(Ledger::BANK)];

            $options = match ($this->kind) {
                // RTE money goes in through Vouchers -> Receipt, which asks for the session.
                EntryService::INCOME => ['heads' => Ledger::query()->active()->ofNature('income')
                    ->where(fn ($q) => $q->whereNull('system_key')->orWhere('system_key', '!=', VoucherEntryService::RTE_LEDGER))
                    ->orderBy('name')->pluck('name', 'id')->all()] + $through,
                EntryService::EXPENSE => ['heads' => Ledger::query()->active()->ofNature('expense')->orderBy('name')->pluck('name', 'id')->all()] + $through,
                EntryService::TRANSFER => ['money' => $money],
                default => ['all' => Ledger::query()->active()->orderBy('name')->pluck('name', 'id')->all()],
            };

            foreach ($this->lines as $line) {
                $value = is_numeric($line['amount'] ?? null) ? (float) $line['amount'] : 0.0;
                $totals[$line['side'] === 'Cr' ? 'cr' : 'dr'] += $value;
            }
        }

        return view('livewire.accounts.entry-form', [
            'options' => $options,
            'totals' => $totals,
            'canAddBank' => Gate::allows('accounts.settings'),
            'titles' => [
                EntryService::INCOME => __('Add income'),
                EntryService::EXPENSE => __('Add expense'),
                EntryService::TRANSFER => __('Transfer between cash and bank'),
                EntryService::JOURNAL => __('Journal entry'),
            ],
        ]);
    }
}
