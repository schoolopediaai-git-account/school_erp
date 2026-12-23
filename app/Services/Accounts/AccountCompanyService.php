<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountCompany;
use App\Support\Context\AccountsContext;
use Illuminate\Support\Facades\DB;

/**
 * Making and changing accounts companies (multi-company plan §3.1, §6).
 *
 * A new company gets its own chart at once (`chart`: 'school' = the full
 * school chart, the default; 'tally' = Tally's 28 groups and the essential
 * ledgers only - ChartOfAccountsService). Exactly one company of the school
 * is the default; the default cannot be switched off. A company is never
 * deleted here - one with vouchers stays, switched off.
 *
 * Who may do this (accounts.companies) is the caller's check.
 */
class AccountCompanyService
{
    /** Fields a caller may set. */
    private const FIELDS = [
        'name', 'short_name', 'kind_id', 'address', 'phone', 'email', 'logo_path', 'pan',
        'registration_no', 'reg_12a', 'reg_80g', 'books_from', 'own_letterhead',
        'receipt_series', 'receipt_prefix', 'is_active', 'sort_order',
    ];

    public function __construct(
        private readonly AccountsContext $companies,

        private readonly ChartOfAccountsService $chart,
    ) {}

    /**
     * @param  array<string, mixed>  $data  FIELDS, plus `chart` ('school'|'tally') and `is_default`
     *
     * @throws DomainRefusal
     */
    public function create(array $data): AccountCompany
    {
        $chart = (string) ($data['chart'] ?? AccountCompany::CHART_SCHOOL);
        if (! in_array($chart, [AccountCompany::CHART_SCHOOL, AccountCompany::CHART_TALLY], true)) {
            throw DomainRefusal::forField('chart', __('Choose the school chart or Tally’s groups for the new company.'));
        }

        $values = $this->clean($data);
        $this->assertNameFree($values['name']);

        // The school's existing default is made first, so the new one is never the only one by accident.
        $this->companies->defaultCompanyId();

        $company = DB::transaction(function () use ($values, $chart, $data) {
            $company = AccountCompany::query()->create($values + [
                'chart' => $chart,
                'is_default' => false,
                'is_active' => true,
                'sort_order' => (int) AccountCompany::query()->max('sort_order') + 10,
            ]);

            if (! empty($data['is_default'])) {
                $this->makeDefault($company);
            }

            return $company;
        });

        $this->companies->forget();
        $this->chart->forget();

        $this->companies->forCompany($company->id, fn () => $this->chart->install());

        return $company->refresh();
    }

    /**
     * @param  array<string, mixed>  $data  FIELDS (the chart is fixed once made)
     *
     * @throws DomainRefusal
     */
    public function update(AccountCompany $company, array $data): AccountCompany
    {
        $values = $this->clean($data + ['name' => $company->name], partial: true);

        if (isset($values['name']) && $values['name'] !== $company->name) {
            $this->assertNameFree($values['name'], $company->id);
        }

        if (array_key_exists('is_active', $values) && ! $values['is_active'] && $company->is_default) {
            throw DomainRefusal::forField('is_active', __('The default company cannot be switched off. Make another company the default first.'));
        }

        $company->fill($values)->save();
        $this->companies->forget();

        return $company->refresh();
    }

    /** Make this company the school's default (and no other). */
    public function setDefault(AccountCompany $company): AccountCompany
    {
        if (! $company->is_active) {
            throw new DomainRefusal(__('Switch :name on before making it the default company.', ['name' => $company->name]));
        }

        DB::transaction(fn () => $this->makeDefault($company));
        $this->companies->forget();

        return $company->refresh();
    }

    /** Switch a company off: its books stay, nothing new posts to it. Never the default. */
    public function deactivate(AccountCompany $company): AccountCompany
    {
        if ($company->is_default) {
            throw new DomainRefusal(__('The default company cannot be switched off. Make another company the default first.'));
        }

        $company->fill(['is_active' => false])->save();
        $this->companies->forget();

        return $company->refresh();
    }

    /**
     * The boards whose students post into this company (schools.accounts_company_by
     * = board). A board moves here from any other company; boards left out
     * are no longer this company's.
     *
     * @param  list<int>  $boardLookupIds  lookups of type board
     */
    public function assignBoards(AccountCompany $company, array $boardLookupIds): void
    {
        $this->assign('account_company_boards', 'lookup_id', $company, $boardLookupIds);
    }

    /**
     * The fee charts whose students post into this company
     * (schools.accounts_company_by = fee_chart). Same rules as assignBoards().
     *
     * @param  list<int>  $feeChartIds
     */
    public function assignFeeCharts(AccountCompany $company, array $feeChartIds): void
    {
        $this->assign('account_company_fee_charts', 'fee_chart_id', $company, $feeChartIds);
    }

    /** @param  list<int>  $ids */
    private function assign(string $table, string $column, AccountCompany $company, array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $schoolId = (int) $company->school_id;

        DB::transaction(function () use ($table, $column, $company, $ids, $schoolId) {
            // A mapping row is a pointer, not a record of money: replacing it is
            // how a board or chart moves company.
            DB::table($table)->where('company_id', $company->id)->whereNotIn($column, $ids === [] ? [0] : $ids)->delete();

            foreach ($ids as $id) {
                DB::table($table)->updateOrInsert(
                    ['school_id' => $schoolId, $column => $id],
                    ['company_id' => $company->id, 'updated_at' => now(), 'created_at' => now()],
                );
            }
        });
    }

    private function makeDefault(AccountCompany $company): void
    {
        AccountCompany::query()->whereKeyNot($company->id)->where('is_default', true)->update(['is_default' => false]);
        $company->fill(['is_default' => true])->save();
    }

    private function assertNameFree(string $name, ?int $exceptId = null): void
    {
        $taken = AccountCompany::query()
            ->where('name', $name)
            ->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))
            ->exists();

        if ($taken) {
            throw DomainRefusal::forField('name', __('There is already a company called “:name”.', ['name' => $name]));
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function clean(array $data, bool $partial = false): array
    {
        $values = array_intersect_key($data, array_flip(self::FIELDS));

        if (! $partial || array_key_exists('name', $values)) {
            $values['name'] = mb_substr(trim((string) ($values['name'] ?? '')), 0, 150);

            if ($values['name'] === '') {
                throw DomainRefusal::forField('name', __('Give the company a name.'));
            }
        }

        if (! $partial || array_key_exists('short_name', $values)) {
            $short = trim((string) ($values['short_name'] ?? ''));
            $values['short_name'] = mb_substr($short !== '' ? $short : (string) ($values['name'] ?? ''), 0, 30);
        }

        if (isset($values['receipt_series']) && ! in_array($values['receipt_series'], [AccountCompany::SERIES_SHARED, AccountCompany::SERIES_OWN], true)) {
            throw DomainRefusal::forField('receipt_series', __('A company’s receipts either share the school’s series or have their own.'));
        }

        foreach (['address', 'phone', 'email', 'pan', 'registration_no', 'reg_12a', 'reg_80g', 'receipt_prefix', 'logo_path'] as $field) {
            if (array_key_exists($field, $values)) {
                $values[$field] = ($v = trim((string) $values[$field])) === '' ? null : $v;
            }
        }

        if (isset($values['pan'])) {
            $values['pan'] = strtoupper((string) $values['pan']);
        }

        return $values;
    }
}
