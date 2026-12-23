<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\PaymentModeLedger;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherLine;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The chart of accounts as the school edits it (M10-05 ledger browse): add,
 * rename and remove ledgers and groups, switch a ledger off.
 *
 * The rules that keep the books readable live here, not in the screen:
 *
 *   - a ledger the application posts to by itself (system_key) cannot be
 *     removed, and the few it cannot work without cannot be switched off;
 *   - a ledger with entries cannot be removed - the entries would point at
 *     nothing - and cannot move to a group of another nature, which would
 *     silently turn last year's income into an asset;
 *   - cash and bank ledgers sit under an asset group;
 *   - Tally's 28 groups (is_primary) keep Tally's name and place; only the
 *     school's own groups are renamed, moved or removed.
 *
 * It also keeps the "Group check" (docs/design/accounts-tally-plan.md §3.5):
 * the ledgers and groups the school made itself, until the accountant has
 * confirmed or moved each one into the right Tally group.
 */
class LedgerMasterService
{
    /**
     * System ledgers the application posts to without asking anybody: a fee
     * receipt, a fine, a concession, the opening journal. Switching one off
     * would make those postings fail.
     */
    public const ALWAYS_ACTIVE = [
        'cash', 'opening_difference', 'surplus', 'late_fine', 'concession_allowed',
        'fee_waived', 'advance_fee', 'rte_fee_income', 'rte_receivable', 'rte_claim_short',
        'lwtc_fees_recovered', 'previous_year_fees', 'fee_refund', 'fee_refund_deduction',
    ];

    public function __construct(
        private readonly ChartOfAccountsService $chart,
        private readonly LookupCatalogue $lookups,
    ) {}

    /**
     * Every live group in tree order, each with its depth and the path of
     * names above it ("Current Assets › Cash-in-Hand").
     *
     * @return Collection<int, array{group: AccountGroup, depth: int, path: string}>
     */
    public function tree(): Collection
    {
        $this->chart->ensureInstalled();

        $groups = AccountGroup::query()->orderBy('sort_order')->orderBy('name')->get();
        $byParent = $groups->groupBy(fn (AccountGroup $g) => (int) $g->parent_id);
        $out = collect();

        $walk = function (int $parentId, int $depth, string $path) use (&$walk, $byParent, $out): void {
            foreach ($byParent->get($parentId, collect()) as $group) {
                $label = $path === '' ? $group->name : $path.' › '.$group->name;
                $out->push(['group' => $group, 'depth' => $depth, 'path' => $label]);
                $walk($group->id, $depth + 1, $label);
            }
        };
        $walk(0, 0, '');

        return $out;
    }

    /**
     * Add or edit a ledger. `$data`: account_group_id, name, code, kind,
     * bank_code (a code from the Banks list), account_no, ifsc, branch, is_active - already validated for
     * shape by the caller (LedgerRules).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws DomainRefusal
     */
    public function saveLedger(?Ledger $ledger, array $data): Ledger
    {
        $group = AccountGroup::query()->findOrFail((int) $data['account_group_id']);
        $kind = (string) $data['kind'];

        if (in_array($kind, [Ledger::CASH, Ledger::BANK], true) && $group->nature !== AccountGroup::ASSET) {
            throw DomainRefusal::forField('account_group_id', __('A cash or bank ledger belongs under an asset group, such as Cash-in-Hand or Bank Accounts.'));
        }

        if ($ledger !== null) {
            $oldNature = $ledger->group()->value('nature');

            if ($oldNature !== $group->nature && ($ledger->system_key !== null || $this->hasEntries($ledger))) {
                throw DomainRefusal::forField('account_group_id', __(':name already has entries (or the application posts to it), so it can only move to another :nature group.', [
                    'name' => $ledger->name, 'nature' => __($oldNature),
                ]));
            }

            // The application finds Cash and the bank by their kind as well as their key.
            if ($ledger->system_key !== null && $ledger->kind !== $kind) {
                throw DomainRefusal::forField('kind', __(':name is one the application posts to by itself, so its kind stays :kind.', [
                    'name' => $ledger->name, 'kind' => __($ledger->kind),
                ]));
            }

            if (! $data['is_active']) {
                $this->assertMaySwitchOff($ledger);
            }
        }

        $bank = $kind === Ledger::BANK;

        $bankId = null;
        if ($bank && filled($data['bank_code'] ?? null)) {
            $bankId = $this->lookups->find('bank', trim((string) $data['bank_code']))
                ?? throw DomainRefusal::forField('bank_code', __('Pick a bank from the list.'));
        }

        $values = [
            'account_group_id' => $group->id,
            'name' => trim((string) $data['name']),
            'code' => filled($data['code'] ?? null) ? trim((string) $data['code']) : null,
            'kind' => $kind,
            'bank_id' => $bankId,
            'account_no' => $bank && filled($data['account_no'] ?? null) ? trim((string) $data['account_no']) : null,
            'ifsc' => $bank && filled($data['ifsc'] ?? null) ? strtoupper(trim((string) $data['ifsc'])) : null,
            'branch' => $bank && filled($data['branch'] ?? null) ? trim((string) $data['branch']) : null,
            'is_active' => (bool) $data['is_active'],
        ];

        // Saved from the form, the group is the accountant's own choice:
        // the Group check has nothing left to ask about it.
        if ($ledger === null || $ledger->system_key === null) {
            $values['group_checked_at'] = now();
        }

        if ($ledger === null) {
            return Ledger::query()->create($values);
        }

        $ledger->update($values);

        return $ledger;
    }

    /** Switch a ledger off (it stays in every report) or back on. @throws DomainRefusal */
    public function toggleActive(Ledger $ledger): Ledger
    {
        if ($ledger->is_active) {
            $this->assertMaySwitchOff($ledger);
        }

        $ledger->update(['is_active' => ! $ledger->is_active]);

        return $ledger;
    }

    /** Soft delete - refused for system ledgers and ledgers with entries. @throws DomainRefusal */
    public function removeLedger(Ledger $ledger): void
    {
        if ($ledger->system_key !== null) {
            throw new DomainRefusal(__(':name is part of the ready chart and the application posts to it, so it cannot be removed. Switch it off instead if you never use it.', ['name' => $ledger->name]));
        }

        $entries = VoucherLine::query()->where('ledger_id', $ledger->id)->count();

        if ($entries > 0) {
            throw new DomainRefusal(trans_choice(
                '{1}:name has 1 entry, and an entry is never deleted - removing the ledger would leave it pointing at nothing. Switch it off instead: it stays in the reports and stops being offered.|[2,*]:name has :count entries, and an entry is never deleted - removing the ledger would leave them pointing at nothing. Switch it off instead: it stays in the reports and stops being offered.',
                $entries,
                ['name' => $ledger->name, 'count' => $entries],
            ));
        }

        if (PaymentModeLedger::query()->where('ledger_id', $ledger->id)->exists()) {
            throw new DomainRefusal(__('A payment mode lands in :name. Point that payment mode at another ledger under Accounts settings first.', ['name' => $ledger->name]));
        }

        $ledger->delete();
    }

    /**
     * Add a group under an existing one, or rename one - and move one the
     * school made to another group of the same nature (`$parentId` when
     * editing; null keeps it where it is). The nature and affects_gross
     * always come from the parent. Tally's groups are neither renamed nor
     * moved: their names are what Tally and the accountant know them by.
     *
     * @throws DomainRefusal
     */
    public function saveGroup(?AccountGroup $group, ?int $parentId, string $name): AccountGroup
    {
        $name = trim($name);

        if ($group !== null) {
            if ($group->is_primary && $name !== $group->name) {
                throw DomainRefusal::forField('name', __(':name is one of Tally’s groups, so its name stays as Tally writes it.', ['name' => $group->name]));
            }

            return DB::transaction(function () use ($group, $parentId, $name) {
                $values = ['name' => $name];

                if ($parentId !== null && $parentId !== (int) $group->parent_id) {
                    $values += $this->moveTo($group, $parentId);
                }

                if (! $group->is_system) {
                    $values['group_checked_at'] = now();
                }

                $group->update($values);

                return $group;
            });
        }

        $parent = AccountGroup::query()->find($parentId);

        if ($parent === null) {
            throw DomainRefusal::forField('parent_id', __('Choose the group the new one goes under.'));
        }

        return DB::transaction(fn () => AccountGroup::query()->create([
            'parent_id' => $parent->id,
            'name' => $name,
            'nature' => $parent->nature,
            'affects_gross' => (bool) $parent->affects_gross,
            'is_system' => false,
            'is_primary' => false,
            'group_checked_at' => now(),
            'sort_order' => (int) AccountGroup::query()->where('parent_id', $parent->id)->max('sort_order') + 10,
        ]));
    }

    /**
     * The new parent of a group the school made, checked. Run inside the
     * caller's transaction: it also sets affects_gross on the groups under it.
     *
     * @return array{parent_id: int, affects_gross: bool}
     *
     * @throws DomainRefusal
     */
    private function moveTo(AccountGroup $group, int $parentId): array
    {
        if ($group->is_system) {
            throw DomainRefusal::forField('parent_id', __(':name is part of the ready chart, so it stays where it is. You can rename it.', ['name' => $group->name]));
        }

        $parent = AccountGroup::query()->find($parentId)
            ?? throw DomainRefusal::forField('parent_id', __('Choose the group the new one goes under.'));

        if ($parent->nature !== $group->nature) {
            throw DomainRefusal::forField('parent_id', __(':name can only move under another :nature group: its ledgers would change sides in the reports.', [
                'name' => $group->name, 'nature' => __($group->nature),
            ]));
        }

        $subtree = $this->subtree($group->id);

        if (isset($subtree[$parent->id])) {
            throw DomainRefusal::forField('parent_id', __('A group cannot go under itself or a group inside it.'));
        }

        // affects_gross follows the new parent, in every group under it too.
        $gross = (bool) $parent->affects_gross;
        $below = array_diff(array_keys($subtree), [$group->id]);
        if ($below !== []) {
            AccountGroup::query()->whereIn('id', $below)->update(['affects_gross' => $gross]);
        }

        return ['parent_id' => $parent->id, 'affects_gross' => $gross];
    }

    /** @return array<int, true> the group and every group under it */
    private function subtree(int $groupId): array
    {
        $parents = AccountGroup::query()->pluck('parent_id', 'id')->all();
        $tree = [$groupId => true];

        do {
            $grew = false;
            foreach ($parents as $id => $parent) {
                if ($parent !== null && isset($tree[(int) $parent]) && ! isset($tree[(int) $id])) {
                    $tree[(int) $id] = true;
                    $grew = true;
                }
            }
        } while ($grew);

        return $tree;
    }

    /**
     * The Group check: ledgers and groups the school made itself (no
     * system_key) that nobody has confirmed since the chart moved to Tally's
     * groups. Vendors (party ledgers) and cash and bank ledgers are left out:
     * the screens that make them put them in the only right place.
     *
     * Each item carries its Tally group - the nearest of Tally's 28 at or
     * above it - and, for a ledger, the group its name suggests when that
     * is not where it is.
     *
     * @return list<array{type: string, id: int, name: string, path: string, tally: string, suggested: ?AccountGroup}>
     */
    public function groupCheck(LedgerGroupHintService $hints): array
    {
        $tree = $this->tree()->keyBy(fn (array $n) => $n['group']->id);
        $tallyOf = function (int $groupId) use ($tree): string {
            $group = $tree->get($groupId)['group'] ?? null;
            while ($group !== null && ! $group->is_primary) {
                $group = $tree->get((int) $group->parent_id)['group'] ?? null;
            }

            return $group->name ?? '';
        };

        $items = [];

        foreach (AccountGroup::query()->whereNull('system_key')->whereNull('group_checked_at')->orderBy('name')->get() as $group) {
            $items[] = [
                'type' => 'group',
                'id' => $group->id,
                'name' => $group->name,
                'path' => $tree->get((int) $group->parent_id)['path'] ?? '',
                'tally' => $tallyOf((int) $group->parent_id),
                'suggested' => null,
            ];
        }

        $ledgers = Ledger::query()
            ->whereNull('system_key')
            ->whereNull('group_checked_at')
            ->whereNotIn('kind', [Ledger::PARTY, Ledger::CASH, Ledger::BANK])
            ->orderBy('name')
            ->get();

        foreach ($ledgers as $ledger) {
            $suggested = $hints->suggest($ledger->name);

            $items[] = [
                'type' => 'ledger',
                'id' => $ledger->id,
                'name' => $ledger->name,
                'path' => $tree->get($ledger->account_group_id)['path'] ?? '',
                'tally' => $tallyOf($ledger->account_group_id),
                'suggested' => $suggested !== null && $suggested->id !== $ledger->account_group_id ? $suggested : null,
            ];
        }

        return $items;
    }

    /** The accountant says this ledger or group is in the right Tally group. */
    public function confirmGroup(string $type, int $id): void
    {
        $model = $type === 'group'
            ? AccountGroup::query()->whereNull('system_key')->findOrFail($id)
            : Ledger::query()->whereNull('system_key')->findOrFail($id);

        $model->forceFill(['group_checked_at' => now()])->save();
    }

    /** Soft delete an empty group the school added. @throws DomainRefusal */
    public function removeGroup(AccountGroup $group): void
    {
        if ($group->is_system || $group->is_primary) {
            throw new DomainRefusal(__(':name is part of the ready chart, so it cannot be removed. You can rename it.', ['name' => $group->name]));
        }

        if ($group->children()->exists() || $group->ledgers()->exists()) {
            throw new DomainRefusal(__(':name still has ledgers or groups in it. Move or remove them first.', ['name' => $group->name]));
        }

        $group->delete();
    }

    public function hasEntries(Ledger $ledger): bool
    {
        return VoucherLine::query()->withoutGlobalScope(Voucher::NOT_REMOVED)->where('ledger_id', $ledger->id)->exists();
    }

    public function maySwitchOff(Ledger $ledger): bool
    {
        $key = (string) $ledger->system_key;

        return ! in_array($key, self::ALWAYS_ACTIVE, true) && ! str_starts_with($key, 'fee_head:');
    }

    /** @throws DomainRefusal */
    private function assertMaySwitchOff(Ledger $ledger): void
    {
        if (! $this->maySwitchOff($ledger)) {
            throw DomainRefusal::forField('is_active', __('The application posts to :name by itself (fee receipts, fines, opening balances), so it stays active.', ['name' => $ledger->name]));
        }
    }
}
