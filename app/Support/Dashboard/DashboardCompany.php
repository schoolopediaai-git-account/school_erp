<?php

namespace App\Support\Dashboard;

use App\Models\Accounts\AccountCompany;
use App\Models\FeeReceipt;
use App\Models\Student;
use App\Models\User;
use App\Services\Accounts\DashboardMoneyService;
use App\Services\Accounts\StudentCompanyResolver;
use App\Support\Context\AccountsContext;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * The dashboard's Company filter (multi-company plan §6) - web dashboard,
 * the app's home (Api\V1\DashboardController) alike.
 *
 * The choice is the companies the user may open (AccountsContext::
 * allowedCompanies) and "All" - which is every one of those, added up, never
 * a company they may not open. The books' figures are read company by
 * company (DashboardMoneyService inside AccountsContext::forCompany) and
 * added; fee figures keep the students whose company (StudentCompanyResolver)
 * is one of those chosen.
 */
final class DashboardCompany
{
    public const ALL = 'all';

    /**
     * The dropdown: id => name, only when the user may open more than one.
     *
     * @return array<string, string>
     */
    public static function options(User $user): array
    {
        $companies = app(AccountsContext::class)->allowedCompanies($user);

        return $companies->count() > 1
            ? $companies->mapWithKeys(fn (AccountCompany $c) => [(string) $c->id => $c->name])->all()
            : [];
    }

    /**
     * The companies a pick stands for: one company, or every company the user
     * may open for "All" / blank / anything they may not open.
     *
     * @return list<int>
     */
    public static function companyIds(User $user, ?string $pick): array
    {
        $allowed = app(AccountsContext::class)->allowedCompanies($user)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        if ($pick !== null && $pick !== '' && $pick !== self::ALL && in_array((int) $pick, $allowed, true)) {
            return [(int) $pick];
        }

        return $allowed;
    }

    /** The pick as it should stay in the address: a company the user may open, else ''. */
    public static function normalise(User $user, ?string $pick): string
    {
        return $pick !== null && $pick !== '' && $pick !== self::ALL && array_key_exists($pick, self::options($user)) ? $pick : '';
    }

    /**
     * DashboardMoneyService::summary() for these companies, added up; none
     * given reads every active company. Null only when the school has no
     * active company at all.
     *
     * @param  list<string>  $parts
     * @param  list<int>  $companyIds
     * @return array<string, mixed>|null
     */
    public static function money(array $parts, CarbonImmutable $today, array $companyIds): ?array
    {
        $context = app(AccountsContext::class);
        $sum = null;

        // Somebody given the money cards but no accounts company (a director,
        // say, owner 2026-12-23) reads the whole school's totals - every
        // active company added up - as the fee figures already do.
        if ($companyIds === []) {
            $companyIds = AccountCompany::query()->active()->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        foreach ($companyIds as $id) {
            // A fresh service per company: AccountReportService keeps the
            // ledger list of the first company it read for its lifetime.
            $m = $context->forCompany($id, fn () => app(DashboardMoneyService::class)->summary($parts, $today));
            $sum = $sum === null ? $m : self::add($sum, $m);
        }

        return $sum;
    }

    /**
     * The student ids whose fees count for these companies; null when every
     * company of the school is chosen (no filter at all).
     *
     * @param  list<int>  $companyIds
     * @return list<int>|null
     */
    public static function studentIds(array $companyIds): ?array
    {
        $all = AccountCompany::query()->pluck('id')->map(fn ($id) => (int) $id)->all();

        if (array_diff($all, $companyIds) === []) {
            return null;
        }

        $ids = Student::query()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $map = app(StudentCompanyResolver::class)->companyIdsFor($ids);

        return array_values(array_map('intval', array_keys(array_filter($map, fn (int $c) => in_array($c, $companyIds, true)))));
    }

    /**
     * The latest receipts of these students in the session picked in the top
     * bar, as FeeReportService::latestReceipts().
     *
     * @param  list<int>  $studentIds
     * @return EloquentCollection<int, FeeReceipt>
     */
    public static function latestReceipts(array $studentIds, int $limit = 5): EloquentCollection
    {
        return FeeReceipt::query()
            ->issued()
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->whereIn('student_id', $studentIds === [] ? [0] : $studentIds)
            ->with(['mode', 'student.currentEnrollment.schoolClass', 'student.currentEnrollment.section'])
            ->orderByDesc('receipt_date')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    private static function add(array $a, array $b): array
    {
        $money = ['fee_today', 'fee_month', 'other_income_month', 'income_month', 'expense_month', 'surplus_month', 'cash', 'bank', 'cash_bank'];

        foreach ($money as $key) {
            if ($a[$key] !== null && $b[$key] !== null) {
                $a[$key] = bcadd((string) $a[$key], (string) $b[$key], 2);
            }
        }

        if ($a['trend'] !== null && $b['trend'] !== null) {
            $byMonth = (new Collection($b['trend']))->keyBy('month');
            $a['trend'] = array_map(fn (array $row) => [
                ...$row,
                'income' => bcadd((string) $row['income'], (string) ($byMonth[$row['month']]['income'] ?? '0'), 2),
                'expense' => bcadd((string) $row['expense'], (string) ($byMonth[$row['month']]['expense'] ?? '0'), 2),
            ], $a['trend']);
        }

        if ($a['pending'] !== null && $b['pending'] !== null) {
            $a['pending'] = (int) $a['pending'] + (int) $b['pending'];
        }

        if ($a['vendors'] !== null && $b['vendors'] !== null) {
            $a['vendors'] = [
                'due' => bcadd((string) $a['vendors']['due'], (string) $b['vendors']['due'], 2),
                'overdue' => bcadd((string) $a['vendors']['overdue'], (string) $b['vendors']['overdue'], 2),
            ];
        }

        $a['empty'] = $a['empty'] && $b['empty'];

        return $a;
    }
}
