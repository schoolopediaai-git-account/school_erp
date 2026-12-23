<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The academic session picked in the top bar, as Accounts reads it (owner,
 * 2026-12-06). One place for every Accounts screen's dates:
 *
 * - View: a screen opens on the session - its start to today, or the whole
 *   session when an old one is picked (defaultRange()). The dates can still
 *   be changed to anything, inside or outside the session.
 * - Entry: a voucher typed on a screen must fall inside the session
 *   (assertContains()); its date starts on defaultDate(). Vouchers the system
 *   posts itself (fee receipts, salary, late fees...) are not checked.
 * - A locked session does not stop accounts; month locks and Year End do.
 *
 * The financial year (1 April - 31 March, FinancialYearService) stays the
 * legal year: month locks, Year End, voucher numbers and opening balances.
 * With no session at all, the financial year of today stands in.
 */
class AccountsSessionWindow
{
    public function __construct(private readonly SchoolContext $context) {}

    /** The session in the top bar, or null when the school has none. */
    public function session(): ?AcademicSession
    {
        return $this->context->session();
    }

    /**
     * The session's first and last day and its name; the financial year of
     * today when there is no session.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string}
     */
    public function bounds(): array
    {
        $session = $this->session();

        if ($session !== null && $session->starts_on !== null && $session->ends_on !== null) {
            return [
                CarbonImmutable::parse($session->starts_on->toDateString()),
                CarbonImmutable::parse($session->ends_on->toDateString()),
                (string) $session->name,
            ];
        }

        [$start, $end, $name] = FinancialYearService::bounds(CarbonImmutable::today());

        return [CarbonImmutable::parse($start), CarbonImmutable::parse($end), $name];
    }

    /**
     * The session before this one (by start date), for the "Previous session"
     * quick pick; the year before when there is none.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string}
     */
    public function previousBounds(): array
    {
        [$start, $end] = $this->bounds();
        $session = $this->session();

        $previous = $session === null ? null : AcademicSession::query()
            ->where('school_id', $session->school_id)
            ->whereDate('starts_on', '<', $start->toDateString())
            ->orderByDesc('starts_on')
            ->first();

        if ($previous !== null) {
            return [
                CarbonImmutable::parse($previous->starts_on->toDateString()),
                CarbonImmutable::parse($previous->ends_on->toDateString()),
                (string) $previous->name,
            ];
        }

        $prevStart = $start->subYear();
        $prevEnd = $end->subYear();

        return [$prevStart, $prevEnd, $prevStart->format('Y').'-'.$prevEnd->format('y')];
    }

    /** Whether a date falls inside the session (first and last day included). */
    public function contains(CarbonInterface|string $date): bool
    {
        [$start, $end] = $this->bounds();
        $day = CarbonImmutable::parse($date)->toDateString();

        return $day >= $start->toDateString() && $day <= $end->toDateString();
    }

    /**
     * The day a new voucher starts on: today inside the session; the
     * session's last day for an old session, its first day for a future one.
     */
    public function defaultDate(?CarbonInterface $today = null): string
    {
        [$start, $end] = $this->bounds();
        $today = CarbonImmutable::parse(($today ?? CarbonImmutable::today())->toDateString());

        return match (true) {
            $today->lt($start) => $start->toDateString(),
            $today->gt($end) => $end->toDateString(),
            default => $today->toDateString(),
        };
    }

    /**
     * A report's opening range: the session's first day to today, or to the
     * session's last day when it is over. A future session opens on its
     * first day alone.
     *
     * @return array{0: string, 1: string} Y-m-d from, to
     */
    public function defaultRange(?CarbonInterface $today = null): array
    {
        [$start] = $this->bounds();

        return [$start->toDateString(), $this->defaultDate($today)];
    }

    /**
     * Refuses a date outside the session - for vouchers typed on a screen.
     *
     * @throws DomainRefusal
     */
    public function assertContains(CarbonInterface|string $date, string $field = 'date'): void
    {
        if ($this->contains($date)) {
            return;
        }

        [, , $name] = $this->bounds();

        throw DomainRefusal::forField($field, __('This date is outside session :session. Change the session in the top bar.', ['session' => $name]));
    }
}
