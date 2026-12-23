<?php

namespace App\Livewire\Accounts;

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Concerns\UsesAccountsCompany;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Services\Accounts\AccountsAnalyticsService;
use App\Services\Accounts\AccountsSessionWindow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Accounts analysis (M10-52..M10-55, plan section 5.11): KPI tiles and the
 * charts, one filter bar over all of them.
 *
 * The component holds the filters - in the URL, so a view can be bookmarked
 * or sent - and asks AccountsAnalyticsService for every figure. A click on a
 * bar narrows the other charts (a cross-filter, shown as a removable chip) or
 * opens the entries behind it. Saved views are the same filters under a name.
 */
class Analysis extends Component
{
    use InteractsWithToasts;
    use UsesAccountsCompany;

    /** Any date in the financial year; normalised to its 1 April. */
    #[Url]
    public string $fy = '';

    /** 'Y-m' months inside the year. */
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public bool $compare = false;

    #[Url]
    public ?int $group = null;

    #[Url]
    public ?int $ledger = null;

    #[Url]
    public ?int $money = null;

    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    public string $viewName = '';

    public function mount(): void
    {
        abort_unless(Gate::allows('accounts.analysis'), 403);
        $this->tidy();
    }

    public function updated(string $property): void
    {
        if ($property === 'fy') {
            // A new year starts on its whole span.
            $this->from = '';
            $this->to = '';
        }

        if ($property === 'class') {
            $this->section = null;
        }

        if ($property === 'group') {
            $this->ledger = null;
        }

        $this->tidy();
    }

    /**
     * A click on a chart. Months narrow the range, a category narrows the
     * ledgers, a class narrows the fee charts; a day, a vendor or an ageing
     * bucket opens the entries behind it instead.
     */
    public function crossFilter(string $chart, int|string|null $id): void
    {
        if ($id === null || $id === '') {
            return;
        }

        $id = (string) $id;
        $service = app(AccountsAnalyticsService::class);
        $f = $this->filters();

        switch ($chart) {
            case 'income':
            case 'surplus':
            case 'salary':
            case 'mode':
                $this->pickMonth($id);
                break;
            case 'expense':
                if ($service->expenseCategories($f)['level'] === 'group') {
                    $this->group = (int) $id;
                } else {
                    $this->ledger = (int) $id;
                }
                break;
            case 'yardstick':
                $this->ledger = (int) $id;
                break;
            case 'fee-class':
                $this->class = (int) $id ?: null;
                $this->section = null;
                break;
            case 'money':
                $this->redirectRoute('accounts.daybook', ['from' => $id, 'to' => $id], navigate: true);

                return;
            case 'vendors':
                $this->redirectRoute('accounts.reports', ['report' => 'ledger', 'ledger' => (int) $id] + $this->rangeQuery(), navigate: true);

                return;
            case 'fee-ageing':
                $this->redirectRoute('fees.dues', array_filter(['bucket' => $id, 'class' => $this->class, 'section' => $this->section]), navigate: true);

                return;
        }

        $this->tidy();
    }

    /** Take one filter off - a chip's cross. */
    public function clear(string $filter): void
    {
        if ($filter === 'months') {
            $this->from = '';
            $this->to = '';
        }
        if ($filter === 'group' || $filter === 'ledger') {
            $this->ledger = null;
            $this->group = $filter === 'group' ? null : $this->group;
        }
        if ($filter === 'money') {
            $this->money = null;
        }
        if ($filter === 'class' || $filter === 'section') {
            $this->section = null;
            $this->class = $filter === 'class' ? null : $this->class;
        }

        $this->tidy();
    }

    public function clearAll(): void
    {
        $this->reset(['from', 'to', 'group', 'ledger', 'money', 'class', 'section', 'compare']);
        $this->tidy();
    }

    public function saveView(): void
    {
        abort_unless(Gate::allows('accounts.analysis'), 403);

        try {
            $view = app(AccountsAnalyticsService::class)->saveView((int) auth()->id(), $this->viewName, $this->filters());
            $this->viewName = '';
            $this->toast(__('Saved the view ":n".', ['n' => $view->name]));
        } catch (DomainRefusal $e) {
            $this->addError('viewName', $e->getMessage());
        }
    }

    public function openView(int $id): void
    {
        $view = app(AccountsAnalyticsService::class)->view((int) auth()->id(), $id);

        if ($view === null) {
            $this->toastError(__('That view is no longer there.'));

            return;
        }

        foreach (['fy', 'from', 'to'] as $key) {
            $this->{$key} = (string) ($view->filters[$key] ?? '');
        }
        $this->compare = (bool) ($view->filters['compare'] ?? false);
        foreach (['group', 'ledger', 'money', 'class', 'section'] as $key) {
            $this->{$key} = isset($view->filters[$key]) ? (int) $view->filters[$key] : null;
        }

        $this->tidy();
        $this->toastInfo(__('Opened ":n".', ['n' => $view->name]));
    }

    public function deleteView(int $id): void
    {
        if (app(AccountsAnalyticsService::class)->deleteView((int) auth()->id(), $id)) {
            $this->toast(__('View deleted.'));
        }
    }

    /** @return array{fy: string, from: string, to: string, compare: bool, group: ?int, ledger: ?int, money: ?int, class: ?int, section: ?int} */
    public function filters(): array
    {
        return app(AccountsAnalyticsService::class)->normalise([
            'fy' => $this->fy, 'from' => $this->from, 'to' => $this->to, 'compare' => $this->compare,
            'group' => $this->group, 'ledger' => $this->ledger, 'money' => $this->money,
            'class' => $this->class, 'section' => $this->section,
        ], $this->sessionDay());
    }

    /**
     * The day the page reads "now" from: today, or the session's own day
     * when another session is picked in the top bar - so the year and its
     * months open on that session.
     */
    private function sessionDay(): CarbonImmutable
    {
        return CarbonImmutable::parse(app(AccountsSessionWindow::class)->defaultDate());
    }

    #[Layout('components.layouts.app')]
    public function render(AccountsAnalyticsService $service)
    {
        $f = $this->filters();
        $options = $service->options();
        $flows = $service->incomeExpense($f);
        [$rangeFrom, $rangeTo] = $service->range($f);

        return view('livewire.accounts.analysis', [
            'f' => $f,
            'options' => $options,
            'sections' => $service->sectionsOf($f['class']),
            'months' => $service->fyMonths($f['fy']),
            'rangeFrom' => $rangeFrom,
            'rangeTo' => $rangeTo,
            'kpis' => $service->kpis($f),
            'flows' => $flows,
            'expense' => $service->expenseCategories($f),
            'feeClass' => $service->feeByClass($f),
            'feeMode' => $service->feeByMode($f),
            'feeAgeing' => $service->feeAgeing($f),
            'moneyDaily' => $service->moneyDaily($f),
            'salary' => $service->salaryRatio($f),
            'yardstick' => $service->expenseVsYardstick($f),
            'vendors' => $service->vendorsChart($f),
            'forecast' => $service->forecast(),
            'chips' => $this->chips($f, $options),
            'views' => $service->views((int) auth()->id()),
            'entriesUrl' => $this->entriesUrl($f),
        ]);
    }

    private function pickMonth(string $month): void
    {
        if (preg_match('/^\d{4}-\d{2}$/', $month) === 1) {
            $this->from = $month;
            $this->to = $month;
        }
    }

    /** Writes the normalised filters back, so the URL never carries a stale value. */
    private function tidy(): void
    {
        $f = $this->filters();
        $this->fy = $f['fy'];
        $this->from = $f['from'];
        $this->to = $f['to'];
        $this->section = $f['section'];
    }

    /** @return array{from: string, to: string} */
    private function rangeQuery(): array
    {
        [$from, $to] = app(AccountsAnalyticsService::class)->range($this->filters());

        return ['from' => $from, 'to' => $to];
    }

    /**
     * The filters that narrow the page, as removable chips.
     *
     * @param  array<string, mixed>  $f
     * @param  array<string, array<int|string, string>>  $options
     * @return list<array{key: string, label: string}>
     */
    private function chips(array $f, array $options): array
    {
        $chips = [];
        $month = fn (string $m) => CarbonImmutable::parse($m.'-01')->format('M Y');

        // The year's default span (April to this month, or the whole of a past
        // year) is no filter; anything narrower is.
        $default = app(AccountsAnalyticsService::class)->normalise(['fy' => $f['fy']], $this->sessionDay());
        if ($f['from'] !== $default['from'] || $f['to'] !== $default['to']) {
            $chips[] = ['key' => 'months', 'label' => $f['from'] === $f['to'] ? $month($f['from']) : $month($f['from']).' – '.$month($f['to'])];
        }
        if ($f['group'] !== null) {
            $chips[] = ['key' => 'group', 'label' => __('Group').': '.($options['groups'][$f['group']] ?? '#'.$f['group'])];
        }
        if ($f['ledger'] !== null) {
            $chips[] = ['key' => 'ledger', 'label' => __('Ledger').': '.($options['ledgers'][$f['ledger']] ?? '#'.$f['ledger'])];
        }
        if ($f['money'] !== null) {
            $chips[] = ['key' => 'money', 'label' => __('Cash / bank').': '.($options['money'][$f['money']] ?? '#'.$f['money'])];
        }
        if ($f['class'] !== null) {
            $chips[] = ['key' => 'class', 'label' => __('Class').': '.($options['classes'][$f['class']] ?? '#'.$f['class'])];
        }
        if ($f['section'] !== null) {
            $chips[] = ['key' => 'section', 'label' => __('Section').': '.(app(AccountsAnalyticsService::class)->sectionsOf($f['class'])[$f['section']] ?? '#'.$f['section'])];
        }

        return $chips;
    }

    /** "View entries": the ledger statement when one ledger is picked, else the day book, same dates. */
    private function entriesUrl(array $f): ?string
    {
        [$from, $to] = app(AccountsAnalyticsService::class)->range($f);
        $ledger = $f['ledger'] ?? $f['money'];

        if ($ledger !== null && Gate::allows('accounts.reports')) {
            return route('accounts.reports', ['report' => 'ledger', 'ledger' => $ledger, 'from' => $from, 'to' => $to]);
        }

        return Gate::allows('accounts.daybook') ? route('accounts.daybook', ['from' => $from, 'to' => $to]) : null;
    }
}
