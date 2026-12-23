<?php

namespace App\Support\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\Ledger;
use App\Services\Accounts\ChartOfAccountsService;
use App\Support\Context\AccountsContext;

/**
 * The same ledger in another accounts company (multi-company plan §5.5).
 *
 * Payroll and the store keep ledger ids that were picked in one company -
 * a salary component's own ledger, an item category's ledger. When a
 * posting goes into another company, this finds that company's equivalent.
 * Never by name alone:
 *
 *   1. The ledger is already in the target company          -> itself.
 *   2. It has a chart system_key ('salary_teaching',
 *      'fee_head:12')                                        -> the target
 *      company's ledger with that key (laid down on first use, as the
 *      chart does for every system ledger).
 *   3. Otherwise (a ledger the school made by hand)          -> the target
 *      company's ledger whose system_key is 'mapped:<source ledger id>'.
 *      The first time, it is made: same name (with " (2)" if the name is
 *      taken there), same kind, under the target company's group with the
 *      system_key of the source ledger's nearest system group. A ledger that
 *      is itself such a copy maps back to its source in the source's company.
 *
 * Refuses (DomainRefusal) a source ledger that is not this school's, or one
 * with no system group above it.
 */
class CompanyLedgerMap
{
    public const MAPPED = 'mapped:';

    /** @var array<string, int> "ledger:company" => ledger id */
    private array $memo = [];

    public function __construct(
        private readonly AccountsContext $companies,
        private readonly ChartOfAccountsService $chart,
    ) {}

    /** The id of $ledgerId's equivalent in $companyId. */
    public function inCompany(int $ledgerId, int $companyId): int
    {
        $memo = $ledgerId.':'.$companyId;

        return $this->memo[$memo] ??= $this->resolve($ledgerId, $companyId);
    }

    private function resolve(int $ledgerId, int $companyId): int
    {
        $source = $this->find($ledgerId)
            ?? throw new DomainRefusal(__('A ledger picked in payroll or the store is no longer in Accounts (#:id).', ['id' => $ledgerId]));

        if ((int) $source->company_id === $companyId) {
            return (int) $source->id;
        }

        $key = $source->system_key;

        if ($key !== null && str_starts_with($key, self::MAPPED)) {
            $origin = $this->find((int) substr($key, strlen(self::MAPPED)));
            if ($origin !== null && (int) $origin->company_id === $companyId) {
                return (int) $origin->id;
            }
            $source = $origin ?? $source;
            $key = self::MAPPED.$source->id;
        } elseif ($key !== null) {
            try {
                return $this->companies->forCompany($companyId, fn () => $this->chart->systemLedger($key)->id);
            } catch (DomainRefusal) {
                // A system key the ready chart does not know - copy it as a hand-made ledger.
                $key = self::MAPPED.$source->id;
            }
        } else {
            $key = self::MAPPED.$source->id;
        }

        return $this->companies->forCompany($companyId, fn () => $this->copy($source, $key));
    }

    private function copy(Ledger $source, string $key): int
    {
        $existing = Ledger::query()->where('system_key', $key)->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }

        $groupKey = $this->groupKey((int) $source->account_group_id)
            ?? throw new DomainRefusal(__('The ledger “:name” is not under any of the chart’s groups, so it cannot be used in another company.', ['name' => $source->name]));

        $group = $this->chart->group($groupKey);

        $name = $source->name;
        $n = 1;
        while (Ledger::query()->where('name', $name)->exists()) {
            $name = $source->name.' ('.++$n.')';
        }

        return (int) Ledger::query()->create([
            'school_id' => $source->school_id,
            'account_group_id' => $group->id,
            'name' => $name,
            'code' => $source->code,
            'kind' => $source->kind,
            'system_key' => $key,
            'is_active' => true,
        ])->id;
    }

    /** The system_key of the nearest group with one, walking up from $groupId. */
    private function groupKey(int $groupId): ?string
    {
        $seen = [];

        while ($groupId !== 0 && ! isset($seen[$groupId])) {
            $seen[$groupId] = true;
            // scope-exempt: the source ledger's group lives in the source company.
            $group = AccountGroup::withTrashed()->withoutGlobalScope('company')->find($groupId);

            if ($group === null) {
                return null;
            }

            if ($group->system_key !== null) {
                return $group->system_key;
            }

            $groupId = (int) ($group->parent_id ?? 0);
        }

        return null;
    }

    private function find(int $id): ?Ledger
    {
        // scope-exempt: a ledger of any company of this school; the school scope still applies.
        return Ledger::withTrashed()->withoutGlobalScope('company')->find($id);
    }
}
