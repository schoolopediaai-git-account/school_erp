<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountPeriod;
use App\Models\Accounts\FinancialYear;
use App\Support\Context\AccountsContext;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Financial years and month locks (ADR-022, M10-13).
 *
 * A financial year is never set up by hand: forDate() returns the year a date
 * falls in, making it the first time (1 April to 31 March, named "2026-27").
 * A month is open until somebody with accounts.lock locks it; a locked month,
 * or a closed year, takes no voucher.
 *
 * Years and month locks are each company's own (multi-company contract §4):
 * everything here acts on the current accounts company (AccountsContext).
 * `$schoolId` is still accepted and still pins the school.
 */
class FinancialYearService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly AccountsContext $companies,
    ) {}

    /** The financial year a date falls in, made the first time it is asked for. */
    public function forDate(CarbonInterface|string $date, ?int $schoolId = null): FinancialYear
    {
        $schoolId ??= $this->context->schoolId();
        $companyId = $this->companies->companyId();
        [$startsOn, $endsOn, $name] = self::bounds($date);

        $existing = FinancialYear::query()
            ->where('school_id', $schoolId)
            ->whereDate('starts_on', $startsOn)
            ->first();

        if ($existing) {
            return $existing;
        }

        // insertOrIgnore on the unique (company, starts_on): two first
        // vouchers of a new year at once make one row between them.
        DB::table('financial_years')->insertOrIgnore([
            'school_id' => $schoolId,
            'company_id' => $companyId,

            'name' => $name,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'status' => FinancialYear::OPEN,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return FinancialYear::query()
            ->where('school_id', $schoolId)
            ->whereDate('starts_on', $startsOn)
            ->firstOrFail();
    }

    /** Today's financial year. */
    public function current(): FinancialYear
    {
        return $this->forDate(CarbonImmutable::today());
    }

    /**
     * Start, end and name of the year a date falls in, without touching the
     * database: 2026-10-02 -> ['2026-04-01', '2027-03-31', '2026-27'].
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function bounds(CarbonInterface|string $date): array
    {
        $date = CarbonImmutable::parse($date);
        $startYear = $date->month >= 4 ? $date->year : $date->year - 1;

        return [
            sprintf('%04d-04-01', $startYear),
            sprintf('%04d-03-31', $startYear + 1),
            sprintf('%04d-%02d', $startYear, ($startYear + 1) % 100),
        ];
    }

    public function isMonthLocked(CarbonInterface|string $date, ?int $schoolId = null): bool
    {
        return AccountPeriod::query()
            ->where('school_id', $schoolId ?? $this->context->schoolId())
            ->whereDate('month_start', CarbonImmutable::parse($date)->startOfMonth()->toDateString())
            ->whereNotNull('locked_at')
            ->exists();
    }

    /**
     * Refuses, with a sentence, a date no voucher may carry: a locked month
     * or a closed year.
     *
     * @throws DomainRefusal
     */
    public function assertOpen(CarbonInterface|string $date, ?int $schoolId = null): FinancialYear
    {
        $year = $this->forDate($date, $schoolId);
        $date = CarbonImmutable::parse($date);

        if (! $year->isOpen()) {
            throw DomainRefusal::forField('voucher_date', __('The financial year :year is closed. Nothing can be entered in it.', ['year' => $year->name]));
        }

        if ($this->isMonthLocked($date, $schoolId)) {
            throw DomainRefusal::forField('voucher_date', __(':month is locked. Ask the principal to unlock it, or date the entry in an open month.', ['month' => $date->format('F Y')]));
        }

        return $year;
    }

    public function lockMonth(CarbonInterface|string $date, ?int $userId = null): AccountPeriod
    {
        $month = CarbonImmutable::parse($date)->startOfMonth();
        $period = $this->period($month);

        $period->fill(['locked_at' => now(), 'locked_by' => $userId ?? auth()->id()])->save();

        return $period;
    }

    public function unlockMonth(CarbonInterface|string $date, ?int $userId = null): AccountPeriod
    {
        $month = CarbonImmutable::parse($date)->startOfMonth();
        $period = $this->period($month);

        $period->fill([
            'locked_at' => null,
            'locked_by' => null,
            'unlocked_at' => now(),
            'unlocked_by' => $userId ?? auth()->id(),
        ])->save();

        return $period;
    }

    /** Close a year after audit (the year-end checklist is M10-34). */
    public function close(FinancialYear $year, ?int $userId = null): FinancialYear
    {
        $year->fill(['status' => FinancialYear::CLOSED, 'closed_at' => now(), 'closed_by' => $userId ?? auth()->id()])->save();

        return $year;
    }

    public function reopen(FinancialYear $year): FinancialYear
    {
        $year->fill(['status' => FinancialYear::OPEN, 'closed_at' => null, 'closed_by' => null])->save();

        return $year;
    }

    private function period(CarbonImmutable $month): AccountPeriod
    {
        $year = $this->forDate($month);

        return AccountPeriod::query()->firstOrNew(
            ['school_id' => $year->school_id, 'month_start' => $month->toDateString()],
            ['financial_year_id' => $year->id],
        );
    }
}
