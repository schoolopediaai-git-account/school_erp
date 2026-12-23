<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountCompany;
use App\Models\Accounts\Ledger;
use App\Models\User;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\StudentCompanyResolver;
use App\Support\Access\Abilities;
use App\Support\Context\AccountsContext;
use App\Support\Context\SchoolContext;
use Illuminate\Contracts\Database\Query\Builder as QueryContract;
use Illuminate\Support\Facades\DB;

/**
 * What the fee screens need to know about accounts companies (multi-company
 * plan §4.3, §4.4, §5.6) - one door, so Collect fees, LWTC, the fee reports
 * and the API all read the same answer:
 *
 *   - which company a student's money goes into, and its short name for the
 *     chip on the counter (only while the school has two or more companies);
 *   - the bank accounts money may be deposited in - only the ledgers of the
 *     student's own company - and the check that a picked one is one of them;
 *   - the cashier rule (schools.cashier_scope): `all` lets every cashier take
 *     any student's fees; `own` lets a non-admin take fees only for students
 *     of the companies ticked for them (AccountsContext::allowedCompanies);
 *   - the "School" filter of the fee reports, as a query constraint.
 *
 * The student -> company answer itself is StudentCompanyResolver's.
 */
class FeeCompanyService
{
    public const CASHIER_ALL = 'all';

    public const CASHIER_OWN = 'own';

    /** @var array<int, AccountCompany>|null */
    private ?array $active = null;

    public function __construct(
        private readonly AccountsContext $companies,
        private readonly StudentCompanyResolver $resolver,
        private readonly SchoolContext $schools,
        private readonly ChartOfAccountsService $chart,
    ) {}

    /** The school's active companies, default first. @return array<int, AccountCompany> id => company */
    public function activeCompanies(): array
    {
        return $this->active ??= AccountCompany::query()->active()
            ->orderByDesc('is_default')->orderBy('sort_order')->orderBy('name')
            ->get()
            ->keyBy('id')
            ->all();
    }

    /** Two or more active companies: only then is a company shown or filtered anywhere on the fee screens. */
    public function isMulti(): bool
    {
        return count($this->activeCompanies()) > 1;
    }

    /**
     * The "School" filter's choices: id => the company's name. Empty while
     * the school has a single company (the filter is then not shown).
     *
     * @return array<int, string>
     */
    public function filterOptions(): array
    {
        if (! $this->isMulti()) {
            return [];
        }

        return array_map(fn (AccountCompany $c) => (string) $c->name, $this->activeCompanies());
    }

    public function companyIdFor(int $studentId): int
    {
        return $this->resolver->companyIdFor($studentId);
    }

    /**
     * The short name on the counter's chip, or null while there is only one
     * company (nothing to tell apart).
     */
    public function chipFor(int $studentId): ?string
    {
        if (! $this->isMulti()) {
            return null;
        }

        $company = $this->activeCompanies()[$this->companyIdFor($studentId)] ?? null;

        return $company?->displayName();
    }

    /**
     * The bank accounts in use of the student's company, labelled the way the
     * counter shows them: "School Fees A/c · State Bank of India · A/c 3012…".
     *
     * @return array<int, string> ledger id => label
     */
    public function bankAccountsFor(?int $studentId): array
    {
        $companyId = $studentId !== null ? $this->companyIdFor($studentId) : $this->companies->defaultCompanyId();

        return $this->companies->forCompany($companyId, fn () => Ledger::query()
            ->where('kind', Ledger::BANK)
            ->where('is_active', true)
            ->orderByRaw("system_key = 'bank' DESC")
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Ledger $ledger) => [(int) $ledger->id => implode(' · ', array_filter([
                $ledger->name,
                ($bank = $ledger->bankName()) !== null && ! str_contains(mb_strtolower($ledger->name), mb_strtolower($bank)) ? $bank : null,
                filled($ledger->account_no) ? __('A/c :no', ['no' => $ledger->account_no]) : null,
            ]))])
            ->all());
    }

    /**
     * The bank account a payment mode lands in for this student's company
     * (Accounts settings), or null when it lands in cash / no bank exists yet.
     */
    public function defaultBankFor(?int $studentId, string $modeCode): ?int
    {
        $companyId = $studentId !== null ? $this->companyIdFor($studentId) : $this->companies->defaultCompanyId();

        try {
            $ledger = $this->companies->forCompany($companyId, fn () => $this->chart->ledgerForPaymentMode($modeCode));
        } catch (DomainRefusal) {
            return null;
        }

        return $ledger->kind === Ledger::BANK ? (int) $ledger->id : null;
    }

    /**
     * Refuse a deposit account that is not one of the student's company's
     * bank accounts in use.
     *
     * @throws DomainRefusal
     */
    public function assertDepositLedger(?int $studentId, int $ledgerId, string $field = 'deposit_ledger_id'): void
    {
        if (! array_key_exists($ledgerId, $this->bankAccountsFor($studentId))) {
            throw DomainRefusal::forField($field, $this->isMulti()
                ? __('Pick one of the bank accounts of :company.', ['company' => $this->companyNameFor($studentId)])
                : __("Pick one of the school's bank accounts."));
        }
    }

    // ------------------------------------------------------------- cashier

    /** The school's rule: 'all' (default) or 'own'. */
    public function cashierScope(): string
    {
        $scope = (string) ($this->schools->school()->cashier_scope ?? self::CASHIER_ALL);

        return $scope === self::CASHIER_OWN ? self::CASHIER_OWN : self::CASHIER_ALL;
    }

    /**
     * The companies whose students this user may take fees for; null means
     * every student (rule 'all', an admin, one company only).
     *
     * @return list<int>|null
     */
    public function cashierCompanyIds(?User $user = null): ?array
    {
        $user ??= auth()->user();

        if ($this->cashierScope() !== self::CASHIER_OWN || ! $this->isMulti()) {
            return null;
        }

        if (! $user instanceof User || Abilities::seesEveryCompany($user)) {
            return null;
        }

        return $this->companies->allowedCompanies($user)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    public function mayCollectFor(int $studentId, ?User $user = null): bool
    {
        $allowed = $this->cashierCompanyIds($user);

        return $allowed === null || in_array($this->companyIdFor($studentId), $allowed, true);
    }

    /** @throws DomainRefusal */
    public function assertMayCollectFor(int $studentId, ?User $user = null): void
    {
        if (! $this->mayCollectFor($studentId, $user)) {
            throw new DomainRefusal(__('This student’s fees are taken at the :company counter. You can take fees only for students of your own school.', [
                'company' => $this->companyNameFor($studentId),
            ]));
        }
    }

    // ------------------------------------------------------------- filters

    /**
     * Keep only rows whose student is in one of $companyIds. $column names
     * the student id column of the query ("fee_receipts.student_id").
     *
     * Board and manual mode are one sub-query on students; fee-chart mode
     * asks the resolver for the school's students (the chart a student
     * follows needs the class's charts too) and filters by id.
     *
     * @template TQuery of QueryContract
     *
     * @param  TQuery  $query
     * @param  list<int>  $companyIds
     * @return TQuery
     */
    public function constrainStudents(QueryContract $query, string $column, array $companyIds): QueryContract
    {
        $companyIds = array_values(array_unique(array_map('intval', $companyIds)));
        $live = array_keys($this->activeCompanies());
        $default = $this->companies->defaultCompanyId();
        $withDefault = in_array($default, $companyIds, true);
        $schoolId = (int) $this->schools->schoolId();

        $mode = $this->resolver->mode();

        if ($mode === StudentCompanyResolver::BY_FEE_CHART) {
            $ids = $this->studentIdsIn($companyIds);
            $query->whereIn($column, $ids === [] ? [0] : $ids);

            return $query;
        }

        if ($mode === StudentCompanyResolver::BY_MANUAL) {
            $query->whereIn($column, function ($s) use ($schoolId, $companyIds, $withDefault, $live) {
                $s->select('students.id')->from('students')
                    ->where('students.school_id', $schoolId)
                    ->where(function ($w) use ($companyIds, $withDefault, $live) {
                        $w->whereIn('students.account_company_id', $companyIds === [] ? [0] : $companyIds);

                        // No company, or one switched off: the default company.
                        if ($withDefault) {
                            $w->orWhereNull('students.account_company_id')
                                ->orWhereNotIn('students.account_company_id', $live === [] ? [0] : $live);
                        }
                    });
            });

            return $query;
        }

        $boards = DB::table('account_company_boards')->where('school_id', $schoolId)
            ->whereIn('company_id', $live === [] ? [0] : $live)
            ->pluck('company_id', 'lookup_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $wanted = array_keys(array_filter($boards, fn (int $c) => in_array($c, $companyIds, true)));
        $mapped = array_keys($boards);

        $query->whereIn($column, function ($s) use ($schoolId, $wanted, $mapped, $withDefault) {
            $s->select('students.id')->from('students')
                ->where('students.school_id', $schoolId)
                ->where(function ($w) use ($wanted, $mapped, $withDefault) {
                    $w->whereIn('students.board_id', $wanted === [] ? [0] : $wanted);

                    // No board, or a board with no live company: the default company.
                    if ($withDefault) {
                        $w->orWhereNull('students.board_id')
                            ->orWhereNotIn('students.board_id', $mapped === [] ? [0] : $mapped);
                    }
                });
        });

        return $query;
    }

    /**
     * Every student (removed too) of the school in these companies.
     *
     * @param  list<int>  $companyIds
     * @return list<int>
     */
    public function studentIdsIn(array $companyIds): array
    {
        // scope-exempt: removed students still have receipts on the reports; the school is pinned.
        $all = DB::table('students')->where('school_id', $this->schools->schoolId())->pluck('id')->map(fn ($id) => (int) $id)->all();
        $out = [];

        foreach (array_chunk($all, 1000) as $chunk) {
            foreach ($this->resolver->companyIdsFor($chunk) as $studentId => $companyId) {
                if (in_array($companyId, $companyIds, true)) {
                    $out[] = $studentId;
                }
            }
        }

        return $out;
    }

    /** A company id from a filter, or null when it is not one of the active companies (no filter). */
    public function validFilter(mixed $companyId): ?int
    {
        if (! filled($companyId) || ! is_numeric($companyId) || ! $this->isMulti()) {
            return null;
        }

        return array_key_exists((int) $companyId, $this->activeCompanies()) ? (int) $companyId : null;
    }

    public function nameOf(int $companyId): string
    {
        return (string) ($this->activeCompanies()[$companyId]->name ?? '');
    }

    private function companyNameFor(?int $studentId): string
    {
        $id = $studentId !== null ? $this->companyIdFor($studentId) : $this->companies->defaultCompanyId();

        return $this->nameOf($id) ?: __('the other school');
    }

    /** After a company or a setting changes in this request. */
    public function forget(): void
    {
        $this->active = null;
    }
}
