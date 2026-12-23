<?php

namespace App\Livewire\Accounts;

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Concerns\UsesAccountsCompany;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\PicksACard;
use App\Models\Accounts\FinancialYear;
use App\Services\Accounts\BudgetService;
use App\Services\Accounts\FinancialYearService;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Budget and budget vs actual (M10-32).
 *
 * Two tabs over one financial year: "Against actual" (everyone with
 * accounts.reports) and "Set budget" (accounts.settings) - one amount per
 * income and expense ledger, with buttons that fill the boxes from last
 * year's actuals or last year's budget. Thin (ADR-002): BudgetService does
 * every sum and every write.
 */
class Budgets extends Component
{
    use InteractsWithToasts;
    use PicksACard;
    use UsesAccountsCompany;

    #[Url(as: 'year')]
    public ?int $yearId = null;

    #[Url(as: 'tab', except: 'actual')]
    public string $tab = 'actual';

    /** Actuals up to this date (Y-m-d); blank = the whole year. */
    #[Url(as: 'upto', except: '')]
    public string $upTo = '';

    /** The budget as typed: ledger id => amount. @var array<int|string, string> */
    public array $amounts = [];

    public bool $dirty = false;

    /** Each tab's page tick. */
    private const TAB_ABILITY = ['actual' => 'accounts.report.budget-actual', 'set' => 'accounts.budgets'];

    public function mount(): void
    {
        abort_unless(Gate::any(['accounts.budgets', 'accounts.report.budget-actual']), 403);

        $current = app(FinancialYearService::class)->current();
        if ($this->yearId === null || ! FinancialYear::query()->whereKey($this->yearId)->exists()) {
            $this->yearId = $current->id;
        }
        // Budget vs Actual and Budgets are two ticks (owner, 2026-12-12): the
        // tab asked for, else the one this person has.
        if (! in_array($this->tab, ['actual', 'set'], true) || ! Gate::allows(self::TAB_ABILITY[$this->tab])) {
            $this->tab = Gate::allows(self::TAB_ABILITY['actual']) ? 'actual' : 'set';
        }

        $this->loadAmounts();
    }

    public function updatedYearId(): void
    {
        $this->loadAmounts();
    }

    public function updatedAmounts(): void
    {
        $this->dirty = true;
    }

    public function showTab(string $tab): void
    {
        if (in_array($tab, ['actual', 'set'], true) && Gate::allows(self::TAB_ABILITY[$tab])) {
            $this->tab = $tab;
            $this->card = '';
        }
    }

    /**
     * The Income and Expenses tiles narrow "Against actual" to that one
     * table: each tile is the sum of exactly the ledgers of its nature.
     *
     * @return array<string, string>
     */
    protected function cardLabels(): array
    {
        return ['income' => __('Income'), 'expense' => __('Expenses')];
    }

    public function copyLastYearActuals(): void
    {
        $this->fillFrom(fn (BudgetService $s, FinancialYear $y) => $s->lastYearActuals($y), __('Filled from last year’s actuals. Check the figures, then save.'), __('The books have no figures for last year.'));
    }

    public function copyLastYearBudget(): void
    {
        $this->fillFrom(fn (BudgetService $s, FinancialYear $y) => $s->lastYearBudget($y), __('Filled from last year’s budget. Check the figures, then save.'), __('Last year has no budget.'));
    }

    public function save(): void
    {
        abort_unless(Gate::allows('accounts.budgets:edit'), 403);

        $this->resetValidation();

        try {
            $count = app(BudgetService::class)->save($this->year(), $this->amounts, auth()->id());
        } catch (DomainRefusal $refusal) {
            $refusal->field !== null ? $this->addError($refusal->field, $refusal->getMessage()) : $this->toastError($refusal->getMessage());

            return;
        }

        $this->dirty = false;
        $this->loadAmounts();
        $this->toast(trans_choice('{0}Budget cleared.|{1}Budget saved for 1 ledger.|[2,*]Budget saved for :count ledgers.', $count, ['count' => $count]));
    }

    /**
     * @param  callable(BudgetService, FinancialYear): array<int, string>  $source
     */
    private function fillFrom(callable $source, string $done, string $empty): void
    {
        abort_unless(Gate::allows('accounts.budgets:edit'), 403);

        $figures = $source(app(BudgetService::class), $this->year());
        if ($figures === []) {
            $this->toastInfo($empty);

            return;
        }

        foreach ($figures as $ledgerId => $amount) {
            // Whole rupees: a budget is a round figure.
            $this->amounts[$ledgerId] = (string) (int) ceil((float) $amount);
        }

        $this->dirty = true;
        $this->toastInfo($done);
    }

    private function loadAmounts(): void
    {
        $this->amounts = array_map(fn ($v) => rtrim(rtrim($v, '0'), '.'), app(BudgetService::class)->amounts($this->year()));
        $this->dirty = false;
        $this->resetValidation();
    }

    private function year(): FinancialYear
    {
        return FinancialYear::query()->findOrFail($this->yearId);
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $service = app(BudgetService::class);
        $year = $this->year();
        $upTo = preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->upTo) ? $this->upTo : null;

        return view('livewire.accounts.budgets', [
            'year' => $year,
            'years' => FinancialYear::query()->orderByDesc('starts_on')->pluck('name', 'id')->all(),
            'report' => $this->tab === 'actual' ? $service->report($year, $upTo) : null,
            'ledgers' => $this->tab === 'set' ? $service->ledgers() : collect(),
            'canEdit' => Gate::allows('accounts.budgets:edit'),
            'canActual' => Gate::allows(self::TAB_ABILITY['actual']),
            'canSet' => Gate::allows(self::TAB_ABILITY['set']),
        ]);
    }
}
