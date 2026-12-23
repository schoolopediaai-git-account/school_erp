<?php

namespace App\Livewire\Accounts;

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Concerns\ExplainsReportTiles;
use App\Livewire\Accounts\Concerns\UsesAccountsCompany;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\AccountReportService;
use App\Services\Accounts\AccountsSessionWindow;
use App\Services\Accounts\DayBookService;
use App\Services\Accounts\TallyReportService;
use App\Services\Accounts\VoucherLineSearch;
use App\Support\Access\AccountsAbilities;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Account reports (M10-06, M10-30, M10-31, M10-07): one screen, a report
 * picker and an explicit From-To range (TASKS.md standing rule 4). Trial
 * balance and balance sheet read as of the To date; the month-wise comparison
 * reads the financial year holding the From date.
 *
 * Read-only. Every figure comes from AccountReportService; the component
 * holds the choice and draws AccountReportService::table(). A ledger name is
 * a drill-down to its statement for the same range. Excel and PDF are plain
 * links to AccountReportExportController with the same choice.
 *
 * Tally's way of reading (M10-73): a group name drills into its Group
 * Summary, a ledger name into its statement (Ledger Vouchers), a voucher
 * number opens the voucher in the day book. Each step down is remembered in
 * `trail`, so Esc (back()) climbs back up one step at a time. The keys -
 * Enter, Esc, F2 for the period, Alt+F1 for the detailed view - are Alpine
 * on the page; folding a group open is Alpine too, with no server trip.
 */
class Reports extends Component
{
    use ExplainsReportTiles;
    use UsesAccountsCompany;
    use WithPagination;

    /** Lines per page on the cash book, bank book and ledger statement. */
    public const PER_PAGE = 100;

    /** Receipts & Payments: vouchers the search box lists at most. */
    public const FOUND_LIMIT = 50;

    #[Url(as: 'report')]
    public string $report = 'cash';

    #[Url(as: 'from')]
    public string $from = '';

    #[Url(as: 'to')]
    public string $to = '';

    /** Cash book: one cash ledger or null for all; bank book: the bank; ledger statement: any. */
    #[Url(as: 'ledger')]
    public ?int $ledger = null;

    /** Group Summary, Group Vouchers and the columnar report: the group. */
    #[Url(as: 'group')]
    public ?int $group = null;

    /**
     * The line reports' search box: voucher no., a ledger or party name,
     * narration or an amount narrows the lines (VoucherLineSearch).
     */
    #[Url(except: '')]
    public string $search = '';

    /**
     * The reports drilled down from, most recent last, for Esc.
     *
     * @var list<array{report: string, ledger: ?int, group: ?int}>
     */
    public array $trail = [];

    public function mount(): void
    {
        // Each report is its own tick (owner, 2026-12-12): the one asked for,
        // else the first this person has.
        $open = array_values(array_filter(array_keys(AccountReportService::REPORTS), fn (string $key) => self::mayOpen($key)));
        abort_if($open === [], 403);

        $this->report = in_array($this->report, $open, true) ? $this->report : $open[0];
        // Opens on the session in the top bar; any other dates can still be typed.
        [$start, $end] = app(AccountsSessionWindow::class)->defaultRange();
        $this->from = $this->validDate($this->from) ?? $start;
        $this->to = $this->validDate($this->to) ?? $end;
    }

    public function show(string $report): void
    {
        if (! array_key_exists($report, AccountReportService::REPORTS) || ! self::mayOpen($report)) {
            return;
        }

        // A ledger chosen for one report is rarely right for another.
        if ($report !== $this->report) {
            $this->ledger = null;
            $this->group = null;
        }

        $this->report = $report;
        $this->trail = [];
        $this->resetPage();
    }

    /**
     * Today, this month, last month, this session, previous session - all
     * counted from the session's own day (defaultDate()), so an old session
     * picked in the top bar reads its own months. The old 'fy' / 'last-fy'
     * picks still work and mean the session ones.
     */
    public function quick(string $pick): void
    {
        $window = app(AccountsSessionWindow::class);
        $day = CarbonImmutable::parse($window->defaultDate());
        [$sessionStart] = $window->bounds();

        [$from, $to] = match ($pick) {
            'today' => [$day, $day],
            'month' => [$day->startOfMonth(), $day],
            'last-month' => [$day->subMonthNoOverflow()->startOfMonth(), $day->subMonthNoOverflow()->endOfMonth()],
            'previous-session', 'last-fy' => array_slice($window->previousBounds(), 0, 2),
            default => [$sessionStart, $day],
        };

        $this->from = $from->toDateString();
        $this->to = $to->toDateString();
        $this->resetPage();
    }

    /** A ledger's name, clicked: its statement for the same range. */
    public function drill(int $ledgerId): void
    {
        $this->remember();
        $this->report = 'ledger';
        $this->ledger = $ledgerId;
        $this->group = null;
        $this->resetPage();
        $this->dispatch('report-drilled');
    }

    /** A group's name, clicked: its Group Summary for the same range. */
    public function drillGroup(int $groupId): void
    {
        $this->remember();
        $this->report = 'group';
        $this->group = $groupId;
        $this->ledger = null;
        $this->resetPage();
        $this->dispatch('report-drilled');
    }

    /** From a Group Summary to every voucher under the group (Group Vouchers). */
    public function groupVouchers(): void
    {
        if ($this->group === null) {
            return;
        }

        $this->remember();
        $this->report = 'group-vouchers';
        $this->resetPage();
        $this->dispatch('report-drilled');
    }

    /** Esc: one step back up the drill. */
    public function back(): void
    {
        $last = array_pop($this->trail);

        if ($last === null) {
            return;
        }

        $this->report = array_key_exists($last['report'], AccountReportService::REPORTS) ? $last['report'] : 'cash';
        $this->ledger = $last['ledger'];
        $this->group = $last['group'];
        $this->resetPage();
        $this->dispatch('report-drilled');
    }

    /**
     * Whether the report may be opened on its own: its tick. A ledger's or a
     * group's figures reached by clicking a line (drill) need no tick of
     * their own - they are what the report already showed.
     */
    public static function mayOpen(string $report): bool
    {
        $page = AccountsAbilities::report($report);

        return $page !== null && Gate::allows($page);
    }

    private function remember(): void
    {
        $this->trail[] = ['report' => $this->report, 'ledger' => $this->ledger, 'group' => $this->group];
        // A long walk keeps its last steps only.
        $this->trail = array_slice($this->trail, -20);
    }

    public function updated(string $property): void
    {
        if ($property === 'search') {
            $this->search = mb_substr($this->search, 0, 100);
        }

        if (in_array($property, ['from', 'to', 'ledger', 'group', 'search'], true)) {
            $this->resetPage();
        }

        // The columnar report reads a group or a ledger, never both.
        if ($this->report === 'columnar' && $property === 'group' && $this->group !== null) {
            $this->ledger = null;
        }
        if ($this->report === 'columnar' && $property === 'ledger' && $this->ledger !== null) {
            $this->group = null;
        }
    }

    #[Layout('components.layouts.app')]
    public function render(AccountReportService $reports, VoucherLineSearch $lineSearch)
    {
        $problem = null;
        $table = null;
        $lines = null;

        if ($this->report === 'ledger' && $this->ledger === null) {
            $problem = __('Pick a ledger to see its Ledger Vouchers.');
        } elseif (in_array($this->report, ['group', 'group-vouchers'], true) && $this->group === null) {
            $problem = __('Pick a group to open.');
        } elseif ($this->report === 'columnar' && $this->group === null && $this->ledger === null) {
            $problem = __('Pick a group or a ledger to lay out month by month.');
        } else {
            try {
                $table = $reports->table($reports->report($this->report, $this->from, $this->to, $this->ledger, $this->group));
            } catch (DomainRefusal $e) {
                $problem = $e->getMessage();
            }
        }

        // The books can run to thousands of lines: the screen pages the lines
        // between the opening and the totals; the files carry all of them.
        $lineReport = in_array($this->report, AccountReportService::LINE_REPORTS, true);
        $searching = $lineReport && trim($this->search) !== '';

        if ($table !== null && $lineReport) {
            // The search narrows the lines before paging; the opening and
            // closing lines stay the books' own figures.
            $table = $lineSearch->tableRows($table, $this->search);
            $body = array_slice($table['rows'], 1, -2);
            $page = max(1, $this->getPage());
            $lines = new LengthAwarePaginator(array_slice($body, ($page - 1) * self::PER_PAGE, self::PER_PAGE), count($body), self::PER_PAGE, $page, ['path' => route('accounts.reports'), 'pageName' => 'page']);
            $table['rows'] = array_merge([$table['rows'][0]], $lines->items(), array_slice($table['rows'], -2));
        }

        $query = ['report' => $this->report, 'from' => $this->from, 'to' => $this->to, 'ledger' => $this->ledger, 'group' => $this->group, 'search' => $searching ? trim($this->search) : null];

        return view('livewire.accounts.reports', [
            'reportTabs' => array_map(fn (string $label) => __($label), AccountReportService::REPORTS),
            'table' => $table,
            'lines' => $lines,
            'jumps' => $this->jumps($table),
            'found' => $table !== null ? $this->found() : null,
            'lineReport' => $lineReport,
            'searching' => $searching,
            'problem' => $problem,
            'ledgerOptions' => $this->ledgerOptions($reports),
            'groupOptions' => in_array($this->report, ['group', 'group-vouchers', 'columnar'], true) ? $reports->tally()->groupPickList() : null,
            'tree' => in_array($this->report, TallyReportService::TREES, true),
            'canOpenVoucher' => Gate::allows('accounts.view'),
            'asOf' => in_array($this->report, AccountReportService::AS_OF, true),
            'excel' => route('accounts.reports.export', ['format' => 'xlsx'] + array_filter($query, fn ($v) => $v !== null)),
            'pdf' => route('accounts.reports.export', ['format' => 'pdf'] + array_filter($query, fn ($v) => $v !== null)),
        ]);
    }

    /**
     * Receipts & Payments: the cash and bank vouchers of these dates the
     * search finds (a fee receipt no. is in its voucher's narration). The
     * report's own figures are never narrowed. Null when nothing is typed.
     *
     * @return array{vouchers: Collection<int, Voucher>, total: int}|null
     */
    private function found(): ?array
    {
        if ($this->report !== 'receipts' || trim($this->search) === '') {
            return null;
        }

        $query = app(DayBookService::class)
            ->vouchers(['from' => $this->from, 'to' => $this->to, 'search' => trim($this->search)])
            ->whereIn('status', Voucher::COUNTED)
            ->whereHas('lines', fn ($l) => $l->whereHas('ledger', fn ($q) => $q->whereIn('kind', [Ledger::CASH, Ledger::BANK])));

        return ['total' => (clone $query)->count(), 'vouchers' => $query->limit(self::FOUND_LIMIT)->get()];
    }

    /**
     * Receipts & Payments: its main headings, for the "Go to" buttons.
     * `row` is the line's place in the table.
     *
     * @param  array<string, mixed>|null  $table
     * @return list<array{label: string, row: int}>
     */
    private function jumps(?array $table): array
    {
        if ($this->report !== 'receipts' || $table === null) {
            return [];
        }

        $jumps = [];
        foreach ($table['rows'] as $i => $row) {
            if ($row['kind'] === 'heading') {
                $jumps[] = ['label' => (string) $row['cells'][0], 'row' => $i];
            }
        }

        return $jumps;
    }

    /**
     * The ledger picker for this report: cash ledgers (with "all"), bank
     * ledgers, or every ledger; null when the report takes none.
     *
     * @return array<int|string, string>|null
     */
    private function ledgerOptions(AccountReportService $reports): ?array
    {
        return match ($this->report) {
            'cash' => $reports->ofKind('cash'),
            'bank' => $reports->ofKind('bank'),
            'ledger', 'columnar' => $reports->pickList(),
            default => null,
        };
    }

    private function validDate(string $value): ?string
    {
        try {
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? CarbonImmutable::parse($value)->toDateString() : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
