<?php

namespace App\Livewire\Accounts;

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Concerns\ExplainsReportTiles;
use App\Livewire\Accounts\Concerns\UsesAccountsCompany;
use App\Services\Accounts\AccountsSessionWindow;
use App\Services\Accounts\ConsolidatedReportService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Consolidated reports (M10-101, multi-company plan §6 "Dono milakar"):
 * several accounts companies side by side - Balance Sheet, Income &
 * Expenditure or Trial Balance, one column per company and a Total. Read only.
 *
 * The component holds the choice and draws ConsolidatedReportService::table();
 * the figures come from the service. Excel and PDF are plain links to
 * ConsolidatedReportExportController with the same choice.
 */
class Consolidated extends Component
{
    use ExplainsReportTiles;
    use UsesAccountsCompany;

    #[Url(as: 'report')]
    public string $report = 'balance';

    #[Url(as: 'from')]
    public string $from = '';

    #[Url(as: 'to')]
    public string $to = '';

    /** @var list<int|string> the ticked companies */
    #[Url(as: 'companies')]
    public array $companies = [];

    public function mount(ConsolidatedReportService $service): void
    {
        abort_unless(Gate::allows('accounts.report.consolidated'), 403);

        $this->report = array_key_exists($this->report, ConsolidatedReportService::REPORTS) ? $this->report : 'balance';
        // Opens on the session in the top bar; any other dates can still be typed.
        [$start, $end] = app(AccountsSessionWindow::class)->defaultRange();
        $this->from = $this->validDate($this->from) ?? $start;
        $this->to = $this->validDate($this->to) ?? $end;

        // Only companies this user may open; none asked for = every one of them.
        $allowed = array_keys($service->companyOptions());
        $picked = array_values(array_intersect($allowed, array_map('intval', $this->companies)));
        $this->companies = array_map('strval', $picked !== [] ? $picked : array_slice($allowed, 0, ConsolidatedReportService::MAX_COMPANIES));
    }

    public function show(string $report): void
    {
        if (array_key_exists($report, ConsolidatedReportService::REPORTS)) {
            $this->report = $report;
        }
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
    }

    #[Layout('components.layouts.app')]
    public function render(ConsolidatedReportService $service)
    {
        $options = $service->companyOptions();
        $ids = array_values(array_map('intval', $this->companies));
        $problem = null;
        $table = null;

        try {
            $table = $service->table($service->report($this->report, $ids, $this->from, $this->to));
        } catch (DomainRefusal $e) {
            $problem = $e->getMessage();
        }

        $query = ['report' => $this->report, 'from' => $this->from, 'to' => $this->to, 'companies' => $ids];

        return view('livewire.accounts.consolidated', [
            'reportTabs' => array_map(fn (string $label) => __($label), ConsolidatedReportService::REPORTS),
            'companyOptions' => $options,
            'table' => $table,
            'problem' => $problem,
            'asOf' => in_array($this->report, ConsolidatedReportService::AS_OF, true),
            'excel' => route('accounts.consolidated.export', ['format' => 'xlsx'] + $query),
            'pdf' => route('accounts.consolidated.export', ['format' => 'pdf'] + $query),
        ]);
    }

    private function validDate(string $value): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        return checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4)) ? $value : null;
    }
}
