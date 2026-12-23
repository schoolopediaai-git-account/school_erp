<?php

namespace App\Livewire\Accounts;

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Concerns\UsesAccountsCompany;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\RecurringExpense;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\RecurringExpenseService;
use App\Support\Fees\Money;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Monthly expenses (M10-28): rent, internet, AMC - each a template with its
 * day of the month. The page shows which are due, and "Post now" makes this
 * month's payment through EntryService (cashier and approval limits apply).
 * Thin (ADR-002): RecurringExpenseService does the work.
 */
class RecurringExpenses extends Component
{
    use InteractsWithToasts;
    use UsesAccountsCompany;

    /** The list's search box: narration, paid to, ledger, account or amount. */
    #[Url(except: '')]
    public string $search = '';

    public bool $editing = false;

    public ?int $templateId = null;

    /** @var array<string, mixed> */
    public array $form = [];

    public ?int $postingId = null;

    public function mount(): void
    {
        abort_unless(Gate::allows('accounts.recurring'), 403);
        app(ChartOfAccountsService::class)->ensureInstalled();
    }

    public function startAdding(): void
    {
        $this->resetValidation();
        $this->editing = true;
        $this->templateId = null;
        $this->form = [
            'ledger_id' => '', 'through_ledger_id' => (string) (Ledger::query()->active()->where('system_key', 'bank')->value('id') ?? ''),
            'amount' => '', 'day_of_month' => '1', 'narration' => '', 'party' => '', 'is_active' => true,
        ];
    }

    public function edit(int $id): void
    {
        $t = RecurringExpense::query()->find($id);
        if ($t === null) {
            return;
        }

        $this->resetValidation();
        $this->editing = true;
        $this->templateId = $t->id;
        $this->form = [
            'ledger_id' => (string) $t->ledger_id, 'through_ledger_id' => (string) $t->through_ledger_id,
            'amount' => $t->amount, 'day_of_month' => (string) $t->day_of_month, 'narration' => $t->narration,
            'party' => (string) $t->party, 'is_active' => $t->is_active,
        ];
    }

    public function close(): void
    {
        $this->editing = false;
        $this->templateId = null;
        $this->form = [];
        $this->resetValidation();
    }

    public function save(): void
    {
        abort_unless(Gate::allows($this->templateId ? 'accounts.recurring:edit' : 'accounts.recurring:add'), 403);

        $rules = [];
        foreach (RecurringExpenseService::rules() as $field => $rule) {
            $rules['form.'.$field] = $rule;
        }

        $data = $this->validate($rules, [
            'form.amount.gt' => __('The amount must be more than zero.'),
        ], [
            'form.ledger_id' => __('expense ledger'), 'form.through_ledger_id' => __('account'),
            'form.day_of_month' => __('day of the month'), 'form.narration' => __('narration'),
        ])['form'];

        $existing = $this->templateId ? RecurringExpense::query()->find($this->templateId) : null;

        try {
            app(RecurringExpenseService::class)->save($data, $existing);
        } catch (DomainRefusal $refusal) {
            $refusal->field !== null ? $this->addError('form.'.$refusal->field, $refusal->getMessage()) : $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast($existing ? __('Monthly expense saved.') : __('Monthly expense added.'));
        $this->close();
    }

    public function askPost(int $id): void
    {
        $this->postingId = $id;
    }

    public function cancelPost(): void
    {
        $this->postingId = null;
    }

    public function postNow(): void
    {
        abort_unless(Gate::allows('accounts.recurring:add'), 403);
        $t = $this->postingId ? RecurringExpense::query()->find($this->postingId) : null;
        $this->postingId = null;
        if ($t === null) {
            return;
        }

        try {
            $voucher = app(RecurringExpenseService::class)->postNow($t, auth()->user());
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $amount = Money::rupees((float) $voucher->total_amount);
        $voucher->status === Voucher::PENDING
            ? $this->toastInfo(__(':number for :amount is saved and waits for approval.', ['number' => $voucher->number, 'amount' => $amount]))
            : $this->toast(__(':number posted · :amount', ['number' => $voucher->number, 'amount' => $amount]));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $service = app(RecurringExpenseService::class);
        $templates = $service->listQuery($this->search)->get();

        return view('livewire.accounts.recurring-expenses', [
            'templates' => $templates,
            'states' => $templates->mapWithKeys(fn ($t) => [$t->id => $service->state($t)])->all(),
            'expenseLedgers' => $this->editing ? Ledger::query()->active()->ofNature('expense')->orderBy('name')->pluck('name', 'id')->all() : [],
            'moneyLedgers' => $this->editing ? Ledger::query()->active()->ofKind(Ledger::CASH, Ledger::BANK)->orderBy('kind')->orderBy('name')->pluck('name', 'id')->all() : [],
            'posting' => $this->postingId ? ($templates->firstWhere('id', $this->postingId) ?? RecurringExpense::query()->with(['ledger:id,name', 'throughLedger:id,name'])->find($this->postingId)) : null,
            'anyTemplate' => $templates->isNotEmpty() || RecurringExpense::query()->exists(),
        ]);
    }
}
