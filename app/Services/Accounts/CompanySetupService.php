<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountCompany;
use App\Models\FeeChart;
use App\Models\Lookup;
use App\Models\School;
use App\Models\User;
use App\Services\FeeCompanyService;
use App\Support\Access\Abilities;
use App\Support\Context\AccountsContext;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\DB;

/**
 * The school-level multi-company settings (multi-company plan §4.1, §5.4,
 * §5.6) and who may open which company - the Companies setup screen and the
 * staff login page call this; AccountCompanyService makes and changes the
 * companies themselves.
 *
 * Who may call it (accounts.companies) is the caller's check.
 */
class CompanySetupService
{
    public const BOARD_RULES = ['forward', 'move'];

    public const CASHIER_SCOPES = ['all', 'own'];

    public function __construct(
        private readonly AccountsContext $companies,
        private readonly SchoolContext $schools,
        private readonly AccountCompanyService $service,
        private readonly ChartOfAccountsService $chart,
    ) {}

    /**
     * The school's three settings and both maps, as they stand.
     *
     * @return array{by: string, board_rule: string, cashier_scope: string, boards: array<int, int>, charts: array<int, int>}
     */
    public function settings(): array
    {
        $school = $this->schools->school();
        $schoolId = (int) $this->schools->schoolId();

        $read = fn (string $table, string $column) => DB::table($table)->where('school_id', $schoolId)
            ->pluck('company_id', $column)->mapWithKeys(fn ($c, $k) => [(int) $k => (int) $c])->all();

        return [
            'by' => (string) ($school->accounts_company_by ?? StudentCompanyResolver::BY_BOARD),
            'board_rule' => (string) ($school->board_change_rule ?? 'forward'),
            'cashier_scope' => (string) ($school->cashier_scope ?? 'all'),
            'boards' => $read('account_company_boards', 'lookup_id'),
            'charts' => $read('account_company_fee_charts', 'fee_chart_id'),
        ];
    }

    /**
     * Save the school's settings and both maps in one go.
     *
     * @param  array<int|string, int|string|null>  $boards  board lookup id => company id ('' = none)
     * @param  array<int|string, int|string|null>  $charts  fee chart id => company id ('' = none)
     *
     * @throws DomainRefusal
     */
    public function save(string $by, string $boardRule, string $cashierScope, array $boards, array $charts): void
    {
        if (! in_array($by, [StudentCompanyResolver::BY_BOARD, StudentCompanyResolver::BY_FEE_CHART, StudentCompanyResolver::BY_MANUAL], true)) {
            throw DomainRefusal::forField('by', __('Choose how a student’s school is decided.'));
        }
        if (! in_array($boardRule, self::BOARD_RULES, true)) {
            throw DomainRefusal::forField('board_rule', __('Choose what happens when a student’s board changes.'));
        }
        if (! in_array($cashierScope, self::CASHIER_SCOPES, true)) {
            throw DomainRefusal::forField('cashier_scope', __('Choose whose fees a cashier may take.'));
        }

        $school = $this->schools->school() ?? throw new DomainRefusal(__('Set the school up first.'));
        $companyIds = AccountCompany::query()->pluck('id')->map(fn ($id) => (int) $id)->all();

        $boardIds = Lookup::query()->where('type', 'board')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $chartIds = FeeChart::query()->pluck('id')->map(fn ($id) => (int) $id)->all();

        $boardMap = $this->cleanMap($boards, $boardIds, $companyIds, 'boards');
        $chartMap = $this->cleanMap($charts, $chartIds, $companyIds, 'charts');

        DB::transaction(function () use ($school, $by, $boardRule, $cashierScope, $boardMap, $chartMap, $companyIds) {
            School::query()->whereKey($school->id)->update([
                'accounts_company_by' => $by,
                'board_change_rule' => $boardRule,
                'cashier_scope' => $cashierScope,
                'updated_at' => now(),
            ]);

            // Every company gets exactly the boards / charts mapped to it; a
            // board or chart left blank is no company's (it falls to the default).
            foreach ($companyIds as $companyId) {
                $company = AccountCompany::query()->findOrFail($companyId);
                $this->service->assignBoards($company, array_keys(array_filter($boardMap, fn (int $c) => $c === $companyId)));
                $this->service->assignFeeCharts($company, array_keys(array_filter($chartMap, fn (int $c) => $c === $companyId)));
            }
        });

        $this->forgetAll();
    }

    /**
     * The companies ticked for a user. Super admin and admin always see every
     * company and need no ticks: for them this does nothing.
     *
     * @param  list<int|string>  $companyIds
     *
     * @throws DomainRefusal
     */
    public function setUserCompanies(User $user, array $companyIds): void
    {
        if (Abilities::seesEveryCompany($user)) {
            return;
        }

        $valid = AccountCompany::query()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $ids = array_values(array_unique(array_map('intval', $companyIds)));

        if (array_diff($ids, $valid) !== []) {
            throw DomainRefusal::forField('companies', __('That accounts company is not one of this school’s.'));
        }

        DB::transaction(function () use ($user, $ids, $valid) {
            // Only this school's companies are touched; a pivot row is a pointer, not a record of money.
            DB::table('account_company_user')->where('user_id', $user->id)->whereIn('company_id', $valid)
                ->whereNotIn('company_id', $ids === [] ? [0] : $ids)->delete();

            foreach ($ids as $id) {
                DB::table('account_company_user')->updateOrInsert(
                    ['company_id' => $id, 'user_id' => $user->id],
                    ['updated_at' => now(), 'created_at' => now()],
                );
            }
        });

        $user->unsetRelation('accountCompanies');
        $this->companies->forget();
    }

    /** After any company or setting change: every per-request memory of companies and charts. */
    public function forgetAll(): void
    {
        $this->companies->forget();
        $this->chart->forget();
        $this->schools->forget();
        // The fee side's own per-request memory of companies.
        app(FeeCompanyService::class)->forget();
    }

    /**
     * @param  array<int|string, int|string|null>  $map
     * @param  list<int>  $keys
     * @param  list<int>  $companyIds
     * @return array<int, int>
     */
    private function cleanMap(array $map, array $keys, array $companyIds, string $field): array
    {
        $out = [];
        foreach ($map as $key => $companyId) {
            if ($companyId === null || $companyId === '' || (int) $companyId === 0) {
                continue;
            }
            if (! in_array((int) $key, $keys, true) || ! in_array((int) $companyId, $companyIds, true)) {
                throw DomainRefusal::forField($field, __('Pick a company from the list for each row.'));
            }
            $out[(int) $key] = (int) $companyId;
        }

        return $out;
    }
}
