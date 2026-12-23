<?php

namespace App\Livewire\Accounts\Concerns;

use App\Services\Accounts\AccountsSessionWindow;
use Carbon\CarbonImmutable;

/**
 * A ledger statement (Ledger Vouchers) shown inside a screen - the drawer on
 * Accounts → Ledgers and the vendor's Ledger Vouchers tab: a From / To range
 * with the same quick dates as Account reports, and pages of lines like the
 * reports' line books (Reports::PER_PAGE).
 *
 * The range opens on the top-bar session (AccountsSessionWindow), its first
 * day to today. The lines are paged by the database
 * (LedgerBalanceService::statementPage()), each with its running balance
 * over the whole range, so every page's balances are right.
 *
 * The component must use Livewire\WithPagination; the statement pages under
 * their own name, so a list paged on the same screen keeps its page.
 */
trait PagesALedgerStatement
{
    /** Lines per statement page - the same as Account reports. */
    public const STATEMENT_PER_PAGE = 100;

    public const STATEMENT_PAGE_NAME = 'statementPage';

    public string $statementFrom = '';

    public string $statementTo = '';

    /** Voucher no., a ledger or party name, narration or an amount: narrows the lines. */
    public string $statementSearch = '';

    /** Back to the session's range, no search and the first page - on opening another statement. */
    public function resetStatementRange(): void
    {
        $this->statementSearch = '';
        [$this->statementFrom, $this->statementTo] = app(AccountsSessionWindow::class)->defaultRange();
        $this->resetPage(self::STATEMENT_PAGE_NAME);
    }

    /**
     * Today, this month, last month, this session, previous session - the
     * picks of Account reports, counted from the session's own day.
     */
    public function statementQuick(string $pick): void
    {
        $window = app(AccountsSessionWindow::class);
        $day = CarbonImmutable::parse($window->defaultDate());
        [$sessionStart] = $window->bounds();

        [$from, $to] = match ($pick) {
            'today' => [$day, $day],
            'month' => [$day->startOfMonth(), $day],
            'last-month' => [$day->subMonthNoOverflow()->startOfMonth(), $day->subMonthNoOverflow()->endOfMonth()],
            'previous-session' => array_slice($window->previousBounds(), 0, 2),
            default => [$sessionStart, $day],
        };

        $this->statementFrom = $from->toDateString();
        $this->statementTo = $to->toDateString();
        $this->resetPage(self::STATEMENT_PAGE_NAME);
    }

    public function updatedStatementFrom(): void
    {
        $this->resetPage(self::STATEMENT_PAGE_NAME);
    }

    public function updatedStatementTo(): void
    {
        $this->resetPage(self::STATEMENT_PAGE_NAME);
    }

    public function updatedStatementSearch(): void
    {
        $this->statementSearch = mb_substr($this->statementSearch, 0, 100);
        $this->resetPage(self::STATEMENT_PAGE_NAME);
    }

    /**
     * The range to read, always usable: an empty or broken date falls back to
     * the session's, and From after To is turned round.
     *
     * @return array{0: string, 1: string}
     */
    protected function statementRange(): array
    {
        [$defaultFrom, $defaultTo] = app(AccountsSessionWindow::class)->defaultRange();
        $from = self::statementDate($this->statementFrom) ?? $defaultFrom;
        $to = self::statementDate($this->statementTo) ?? $defaultTo;

        return $from <= $to ? [$from, $to] : [$to, $from];
    }

    private static function statementDate(string $value): ?string
    {
        try {
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? CarbonImmutable::parse($value)->toDateString() : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
