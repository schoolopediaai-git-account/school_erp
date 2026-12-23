<?php

namespace App\Livewire\Accounts;

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Concerns\PagesALedgerStatement;
use App\Livewire\Accounts\Concerns\UsesAccountsCompany;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\Ledger;
use App\Models\Lookup;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\LedgerBalanceService;
use App\Services\Accounts\LedgerGroupHintService;
use App\Services\Accounts\LedgerMasterService;
use App\Support\Context\AccountsContext;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The chart of accounts (M10-05 ledger browse): every group with its
 * ledgers and each ledger's balance, read from the voucher lines.
 *
 * Reading needs accounts.view (the route); adding, editing, switching off
 * and removing need accounts.settings. A ledger's statement opens in a
 * drawer, From / To (the top-bar session to start with) and paged
 * (PagesALedgerStatement). The rules about what may change live in
 * LedgerMasterService; this component holds the form and shows refusals.
 *
 * Tally's groups (M10-61): Add ledger suggests a group from the words of the
 * name (LedgerGroupHintService), and the "Group check" lists the ledgers and
 * groups the school made itself until the accountant confirms or moves them.
 */
class Ledgers extends Component
{
    use InteractsWithToasts;
    use PagesALedgerStatement;
    use UsesAccountsCompany;
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $nature = '';

    /**
     * The shortcut row (owner, 2026-11-21): one top-level head - Current
     * Liabilities, Fixed Assets - shown with every group under it; null for
     * all. A group's id, so a link to it can be kept or sent on.
     */
    #[Url(except: null)]
    public ?int $head = null;

    /** The ledger form: null closed, 0 adding, an id editing. */
    public ?int $editing = null;

    /** @var array<string, mixed> */
    public array $form = [];

    /**
     * The group was filled in from the name's suggestion, not picked: a
     * changed name may change it again. Picking a group ends that.
     */
    public bool $groupFromHint = false;

    /** The group form: null closed, 0 adding, an id renaming. */
    public ?int $editingGroup = null;

    /** @var array{parent_id: string, name: string} */
    public array $groupForm = ['parent_id' => '', 'name' => ''];

    public ?int $confirmingRemove = null;

    public ?int $confirmingGroupRemove = null;

    /** The ledger whose statement is open. */
    public ?int $statementOf = null;

    public function mount(ChartOfAccountsService $chart): void
    {
        abort_unless(Gate::allows('accounts.ledgers'), 403);

        $chart->ensureInstalled();
        $this->resetForm();
    }

    // ----------------------------------------------------------- ledger form

    public function resetForm(): void
    {
        $this->editing = null;
        $this->confirmingRemove = null;
        $this->groupFromHint = false;
        $this->form = [
            'account_group_id' => '', 'name' => '', 'code' => '', 'kind' => Ledger::GENERAL,
            'bank_code' => '', 'account_no' => '', 'ifsc' => '', 'branch' => '', 'is_active' => true,
        ];
        $this->resetValidation();
    }

    #[Can('accounts.ledgers:add')]
    public function startAdding(?int $groupId = null): void
    {
        $this->resetForm();
        $this->statementOf = null;
        $this->editing = 0;
        $this->form['account_group_id'] = $groupId ? (string) $groupId : '';

        // A ledger added under Bank accounts is almost always a bank.
        if ($groupId && AccountGroup::query()->whereKey($groupId)->value('system_key') === 'bank_accounts') {
            $this->form['kind'] = Ledger::BANK;
        }
    }

    /**
     * Add ledger: the name, typed, fills in the group it suggests - only
     * while the accountant has not picked one himself.
     */
    public function updatedForm(mixed $value, string $key): void
    {
        if ($key === 'account_group_id') {
            $this->groupFromHint = false;

            return;
        }

        if ($key !== 'name' || $this->editing !== 0) {
            return;
        }

        if ($this->form['account_group_id'] !== '' && ! $this->groupFromHint) {
            return;
        }

        $suggested = app(LedgerGroupHintService::class)->suggest((string) $value);
        $this->form['account_group_id'] = $suggested ? (string) $suggested->id : '';
        $this->groupFromHint = $suggested !== null;
    }

    /** Take the suggested group (the line under the Group field). */
    #[Can('accounts.ledgers:edit')]
    public function useSuggestedGroup(LedgerGroupHintService $hints): void
    {
        $suggested = $hints->suggest((string) ($this->form['name'] ?? ''));

        if ($suggested !== null) {
            $this->form['account_group_id'] = (string) $suggested->id;
            $this->groupFromHint = false;
        }
    }

    #[Can('accounts.ledgers:edit')]
    public function edit(int $id): void
    {
        $ledger = Ledger::query()->findOrFail($id);

        $this->resetForm();
        $this->statementOf = null;
        $this->editing = $ledger->id;
        $this->form = [
            'account_group_id' => (string) $ledger->account_group_id,
            'name' => $ledger->name,
            'code' => (string) $ledger->code,
            'kind' => $ledger->kind,
            'bank_code' => (string) $ledger->bank_code,
            'account_no' => (string) $ledger->getAttribute('account_no'),
            'ifsc' => (string) $ledger->getAttribute('ifsc'),
            'branch' => (string) $ledger->getAttribute('branch'),
            'is_active' => (bool) $ledger->is_active,
        ];
    }

    /** @return array<string, mixed> */
    public static function ledgerRules(?int $schoolId, ?int $ignoreId): array
    {
        // Names are unique per company (each company keeps its own books), so
        // company B may have its own "HDFC Bank" even when company A has one.
        $companyId = app(AccountsContext::class)->companyId();

        return [
            'form.account_group_id' => ['required', 'integer', Rule::exists('account_groups', 'id')->where('school_id', $schoolId)->where('company_id', $companyId)->whereNull('deleted_at')],
            'form.name' => ['required', 'string', 'max:120', Rule::unique('ledgers', 'name')->where('school_id', $schoolId)->where('company_id', $companyId)->whereNull('deleted_at')->ignore($ignoreId)],
            'form.code' => ['nullable', 'string', 'max:30'],
            'form.kind' => ['required', Rule::in(Ledger::KINDS)],
            'form.bank_code' => ['nullable', 'string', Rule::in(app(LookupCatalogue::class)->codes('bank'))],
            'form.account_no' => ['nullable', 'string', 'max:40', 'regex:/^[0-9A-Za-z\- ]+$/'],
            'form.ifsc' => ['nullable', 'string', 'regex:/^[A-Za-z]{4}0[A-Za-z0-9]{6}$/'],
            'form.branch' => ['nullable', 'string', 'max:120'],
            'form.is_active' => ['boolean'],
        ];
    }

    public function save(LedgerMasterService $master): void
    {
        abort_unless(Gate::allows($this->editing ? 'accounts.ledgers:edit' : 'accounts.ledgers:add'), 403);

        $schoolId = app(SchoolContext::class)->schoolId();

        $this->validate(self::ledgerRules($schoolId, $this->editing ?: null), [
            'form.name.unique' => __('Another ledger already has this name.'),
            'form.ifsc.regex' => __('An IFSC is 11 characters: 4 letters, a zero, then 6 letters or digits — SBIN0001234.'),
            'form.account_no.regex' => __('An account number is digits (and letters for a few banks), nothing else.'),
        ], [
            'form.account_group_id' => __('group'), 'form.name' => __('name'), 'form.code' => __('code'), 'form.kind' => __('kind'),
            'form.bank_code' => __('bank'), 'form.account_no' => __('account number'), 'form.ifsc' => __('IFSC'), 'form.branch' => __('branch'),
        ]);

        $ledger = $this->editing ? Ledger::query()->findOrFail($this->editing) : null;

        try {
            $saved = $master->saveLedger($ledger, $this->form);
        } catch (DomainRefusal $e) {
            $e->field ? $this->addError('form.'.$e->field, $e->getMessage()) : $this->toastError($e->getMessage());

            return;
        }

        $this->toast($ledger ? __(':name saved.', ['name' => $saved->name]) : __(':name added.', ['name' => $saved->name]));
        $this->resetForm();
    }

    #[Can('accounts.ledgers:edit')]
    public function toggleActive(int $id, LedgerMasterService $master): void
    {
        $ledger = Ledger::query()->findOrFail($id);

        try {
            $master->toggleActive($ledger);
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast($ledger->is_active
            ? __(':name is active again.', ['name' => $ledger->name])
            : __(':name is switched off. Its entries stay in every report; it is no longer offered for new ones.', ['name' => $ledger->name]));
    }

    #[Can('accounts.ledgers:delete')]
    public function confirmRemove(int $id): void
    {
        $this->confirmingRemove = Ledger::query()->findOrFail($id)->id;
    }

    #[Can('accounts.ledgers:delete')]
    public function remove(LedgerMasterService $master): void
    {
        $ledger = Ledger::query()->findOrFail($this->confirmingRemove);
        $this->confirmingRemove = null;

        try {
            $master->removeLedger($ledger);
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast(__(':name removed.', ['name' => $ledger->name]));
        $this->resetForm();
    }

    // ----------------------------------------------------------- group check

    /** "Looks right": the ledger or group stays where it is and leaves the list. */
    #[Can('accounts.ledgers:edit')]
    public function confirmGroupCheck(string $type, int $id, LedgerMasterService $master): void
    {
        $master->confirmGroup($type === 'group' ? 'group' : 'ledger', $id);
        $this->toast(__('Marked as in the right group.'));
    }

    /** "Move": the ledger's form, with the suggested group already chosen. */
    #[Can('accounts.ledgers:edit')]
    public function moveToSuggested(int $id, int $groupId): void
    {
        $this->edit($id);
        $this->form['account_group_id'] = (string) AccountGroup::query()->findOrFail($groupId)->id;
    }

    // ------------------------------------------------------------ group form

    #[Can('accounts.ledgers:add')]
    public function startAddingGroup(?int $parentId = null): void
    {
        $this->resetForm();
        $this->statementOf = null;
        $this->editingGroup = 0;
        $this->groupForm = ['parent_id' => $parentId ? (string) $parentId : '', 'name' => ''];
    }

    #[Can('accounts.ledgers:edit')]
    public function editGroup(int $id): void
    {
        $group = AccountGroup::query()->findOrFail($id);

        if ($group->is_primary) {
            $this->toastError(__(':name is one of Tally’s groups, so its name stays as Tally writes it.', ['name' => $group->name]));

            return;
        }

        $this->resetForm();
        $this->statementOf = null;
        $this->editingGroup = $group->id;
        $this->groupForm = ['parent_id' => (string) $group->parent_id, 'name' => $group->name];
    }

    public function closeGroup(): void
    {
        $this->editingGroup = null;
        $this->confirmingGroupRemove = null;
        $this->groupForm = ['parent_id' => '', 'name' => ''];
        $this->resetValidation();
    }

    public function saveGroup(LedgerMasterService $master): void
    {
        abort_unless(Gate::allows($this->editingGroup ? 'accounts.ledgers:edit' : 'accounts.ledgers:add'), 403);

        $schoolId = app(SchoolContext::class)->schoolId();
        $companyId = app(AccountsContext::class)->companyId();
        $adding = $this->editingGroup === 0;

        $this->validate([
            'groupForm.parent_id' => [$adding ? 'required' : 'nullable', 'integer', Rule::exists('account_groups', 'id')->where('school_id', $schoolId)->where('company_id', $companyId)->whereNull('deleted_at')],
            'groupForm.name' => ['required', 'string', 'max:80',
                Rule::unique('account_groups', 'name')->where('school_id', $schoolId)->where('company_id', $companyId)->whereNull('deleted_at')->ignore($adding ? null : $this->editingGroup)],
        ], ['groupForm.name.unique' => __('Another group already has this name.')], ['groupForm.parent_id' => 'parent group', 'groupForm.name' => 'name']);

        try {
            // Editing, a parent only moves a group the school made (the field
            // is not shown for the others; the service refuses them anyway).
            $group = $master->saveGroup(
                $adding ? null : AccountGroup::query()->findOrFail($this->editingGroup),
                filled($this->groupForm['parent_id']) ? (int) $this->groupForm['parent_id'] : null,
                $this->groupForm['name'],
            );
        } catch (DomainRefusal $e) {
            $this->addError('groupForm.'.($e->field ?? 'name'), $e->getMessage());

            return;
        }

        $this->toast($adding ? __(':name added.', ['name' => $group->name]) : __(':name saved.', ['name' => $group->name]));
        $this->closeGroup();
    }

    #[Can('accounts.ledgers:delete')]
    public function removeGroup(LedgerMasterService $master): void
    {
        $group = AccountGroup::query()->findOrFail($this->confirmingGroupRemove);
        $this->confirmingGroupRemove = null;

        try {
            $master->removeGroup($group);
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast(__(':name removed.', ['name' => $group->name]));
        $this->closeGroup();
    }

    // ------------------------------------------------------------- statement

    public function openStatement(int $id): void
    {
        $this->resetForm();
        $this->editingGroup = null;
        $this->statementOf = Ledger::query()->findOrFail($id)->id;
        $this->resetStatementRange();
    }

    public function closeStatement(): void
    {
        $this->statementOf = null;
        $this->statementSearch = '';
    }

    #[Layout('components.layouts.app')]
    public function render(LedgerMasterService $master, LedgerBalanceService $balances, LedgerGroupHintService $hints)
    {
        $tree = $master->tree();
        $canManage = Gate::any(['accounts.ledgers:add', 'accounts.ledgers:edit', 'accounts.ledgers:delete']);

        // The group the typed name points at, offered under the Group field
        // while it is not the one chosen.
        $suggested = $this->editing !== null && filled($this->form['name'] ?? null) ? $hints->suggest((string) $this->form['name']) : null;
        if ($suggested !== null && (string) $suggested->id === (string) $this->form['account_group_id']) {
            $suggested = null;
        }

        $ledgers = Ledger::query()
            ->when($this->search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', '%'.$this->search.'%')
                ->orWhere('code', 'like', '%'.$this->search.'%')
                // The bank's name comes from the Banks list, so search it there.
                ->orWhereIn('bank_id', Lookup::query()->where('type', 'bank')->where('name', 'like', '%'.$this->search.'%')->select('id'))))
            ->orderBy('name')
            ->get()
            ->groupBy('account_group_id');

        $sums = $balances->balances();
        $filtering = $this->search !== '' || $this->nature !== '';

        // Each group's top-level head: the tree is in order, a head first and
        // everything under it after, so the last depth-0 group seen is the head.
        $headOf = [];
        $currentHead = null;
        foreach ($tree as $node) {
            if ($node['depth'] === 0) {
                $currentHead = $node['group']->id;
            }
            $headOf[$node['group']->id] = $currentHead;
        }

        // A head that is not one (an old link, another company's): show all.
        if ($this->head !== null && ($headOf[$this->head] ?? null) !== $this->head) {
            $this->head = null;
        }

        // The shortcut row: every head of the nature picked, with how many
        // ledgers sit anywhere under it (the search applied).
        $heads = $tree
            ->filter(fn (array $node) => $node['depth'] === 0 && ($this->nature === '' || $node['group']->nature === $this->nature))
            ->map(fn (array $node) => [
                'id' => $node['group']->id,
                'name' => $node['group']->name,
                'count' => collect($headOf)->filter(fn ($h) => $h === $node['group']->id)->keys()->sum(fn ($id) => $ledgers->get($id, collect())->count()),
            ])
            ->values();

        // A group shows when its nature matches and, while searching, when it
        // holds a match - so the list never fills with empty headings.
        $sections = $tree
            ->filter(fn (array $node) => $this->nature === '' || $node['group']->nature === $this->nature)
            ->filter(fn (array $node) => $this->search === '' || $ledgers->has($node['group']->id))
            ->filter(fn (array $node) => $this->head === null || $headOf[$node['group']->id] === $this->head)
            ->map(fn (array $node) => $node + ['ledgers' => $ledgers->get($node['group']->id, collect())])
            ->values();

        $statementLedger = $this->statementOf ? Ledger::query()->with('group')->find($this->statementOf) : null;
        [$statementFrom, $statementTo] = $this->statementRange();
        // One page of lines from the database; the drawer's search narrows
        // them, while opening and closing stay the ledger's own figures.
        $statement = $statementLedger
            ? $balances->statementPage($statementLedger->id, $statementFrom, $statementTo, $this->statementSearch, self::STATEMENT_PER_PAGE, self::STATEMENT_PAGE_NAME)
            : null;

        return view('livewire.accounts.ledgers', [
            'sections' => $sections,
            'heads' => $heads,
            'balances' => $sums,
            'filtering' => $filtering,
            'groupOptions' => $tree->mapWithKeys(fn (array $n) => [(string) $n['group']->id => $n['path']])->all(),
            'groups' => $tree->keyBy(fn (array $n) => $n['group']->id),
            'canManage' => $canManage,
            'groupCheck' => $canManage && $this->search === '' && $this->nature === '' ? $master->groupCheck($hints) : [],
            'suggestedGroup' => $suggested,
            'editingLedger' => $this->editing ? Ledger::query()->find($this->editing) : null,
            'confirming' => $this->confirmingRemove ? Ledger::query()->find($this->confirmingRemove) : null,
            'confirmingGroup' => $this->confirmingGroupRemove ? AccountGroup::query()->find($this->confirmingGroupRemove) : null,
            'master' => $master,
            'banks' => app(LookupCatalogue::class)->options('bank'),
            'statementLedger' => $statementLedger,
            'statement' => $statement,
            'statementRangeFrom' => $statementFrom,
            'statementRangeTo' => $statementTo,
        ]);
    }
}
