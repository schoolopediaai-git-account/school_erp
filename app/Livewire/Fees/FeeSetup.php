<?php

namespace App\Livewire\Fees;

use App\Models\FeeChart;
use App\Services\FeeChartClassService;
use App\Services\FeeChartService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Fee setup (M08-22), laid out like the school's paper fee chart (owner,
 * 2026-10-13: "fee setup ka pura layout change hoga, 1st screen yea hoga").
 *
 * The first screen is the class fee chart (ClassFeeChart): a row per class,
 * a column per instalment of every fee head, typed in and saved. Everything
 * that used to be the three-step wizard is a shortcut on that screen, each
 * its own small component:
 *
 *   - **+ Fee head** - FeeHeadDrawer (name, kind, instalment plan, who pays);
 *     a head for picked students opens PickHeadStudents and sits in the
 *     strip under the chart (PickedHeads), never on the chart;
 *   - **+ Instalment** - InstalmentDrawer (a plan's dates);
 *   - **Add class** - on the chart itself (FeeChartClassService);
 *   - **Settings** - FeeSettingsDrawer (mid-year admissions, collect in
 *     order, the late fee rule - LateFeeRule - and the RTE note);
 *   - **Give fees to students** - beside Save, for the classes ticked on
 *     the chart: it opens its own page, GiveFees (fees.setup.give).
 *
 * The tabs are Class fee chart · Who pays what (FeeOverview). The late fee
 * rule had its own tab from 2026-10-14; it moved into Settings (owner,
 * 2026-11-24: "late fee tab ke details ko setting button main move kardo").
 * An old ?tab=fine link lands on the chart with Settings open.
 *
 * "Assign to students" (FeeAssignments, TickGroups - fee groups given by
 * ticks) is HIDDEN from the tab bar by the owner (2026-10-14: "is tab ka to
 * abhi jaruri nahi hai"). Its components, services and tests are kept as they
 * are, only not reachable from here. An old ?tab=students link lands on the
 * chart - or, when it names a class, on Give fees for that class (assignUrl).
 *
 * Several fee charts (owner, 2026-10-31: "chhote class ka fees structure
 * alag rakh sake, bade class ke liye bhi alag, layout same type hi hoga"):
 * each chart is today's layout for its own classes and heads. This class
 * holds which one is open (`?chart=`) and draws the switcher over it - one
 * button per chart, only when there are two or more. The chart itself is
 * mounted afresh for each (its key carries the id), so switching reads that
 * chart's rows and columns; unsaved typing is guarded by fee-chart.js, which
 * asks before any `role="tab"` outside the grid is followed. Making, renaming
 * and deleting charts is FeeChartDrawer's.
 *
 * This class only holds the tab and the chart; the old wizard's links
 * (?tab=lists&step=2) land on the chart.
 */
class FeeSetup extends Component
{
    /** The class fee chart: every class's fee, typed in like the paper chart (ClassFeeChart). */
    public const TAB_CHART = 'chart';

    /**
     * The late fee rule's old tab. Not a tab any more (2026-11-24): the rule
     * is in Settings, and a link to it lands on the chart with Settings open.
     */
    public const TAB_FINE = 'fine';

    /**
     * Give fees groups to students by ticks (FeeAssignments, TickGroups).
     * Hidden by the owner (2026-10-14): not a tab any more; a link to it is
     * sent on (mount).
     */
    public const TAB_STUDENTS = 'students';

    /** Who pays what: every student with the groups and heads they carry (FeeOverview). */
    public const TAB_OVERVIEW = 'overview';

    private const TABS = [self::TAB_CHART, self::TAB_OVERVIEW];

    #[Url]
    public string $tab = self::TAB_CHART;

    /** The fee chart open on the Class fee chart tab; null is the first one. */
    #[Url]
    public ?int $chart = null;

    /** Came by an old ?tab=fine link: Settings (with the late fee) opens on load. */
    #[Locked]
    public bool $openSettings = false;

    public function mount(): void
    {
        abort_unless(Gate::allows('fees.setup'), 403);

        // A link to the hidden "Assign to students" tab that names a class
        // ("Assign fees" on Who pays what) goes where fees are given now.
        if ($this->tab === self::TAB_STUDENTS && ($class = filter_var(request()->query('class'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) !== false) {
            $this->tab = self::TAB_CHART;
            $this->redirect(self::assignUrl($class), navigate: true);

            return;
        }

        $this->openSettings = $this->tab === self::TAB_FINE;
        $this->tab = in_array($this->tab, self::TABS, true) ? $this->tab : self::TAB_CHART;
    }

    /**
     * Where a student's fees are given now that "Assign to students" is
     * hidden: Give fees for their class (it lists the class's students, with
     * a tick on everyone still without the fees), or the class fee chart when
     * the class is not known.
     */
    public static function assignUrl(?int $classId = null): string
    {
        return $classId !== null && $classId > 0
            ? route('fees.setup.give', ['classes' => (string) $classId])
            : route('fees.setup');
    }

    public function showTab(string $tab): void
    {
        $this->tab = in_array($tab, self::TABS, true) ? $tab : self::TAB_CHART;
    }

    /** A chart's button on the switcher: that chart's rows and columns. */
    public function showChart(int $id): void
    {
        $this->chart = (int) app(FeeChartService::class)->find($id)->id;
    }

    /**
     * A chart was made, renamed, filled, emptied or deleted (FeeChartDrawer):
     * the switcher reads the charts again (this render). A new chart is
     * opened by pressing its button in the browser (`fee-chart-open`), not
     * here, so typing not saved on the chart on screen is asked about first.
     */
    #[On('fee-charts-changed')]
    public function chartsChanged(?int $open = null): void
    {
        if ($open !== null) {
            $this->dispatch('fee-chart-open', id: $open);
        }
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $session = app(SchoolContext::class)->session();
        $closed = $session === null || $session->isClosed();
        $canEdit = Gate::allows('fees.setup:edit');
        $canAdd = Gate::allows('fees.setup:add');

        $charts = $this->tab === self::TAB_CHART && $session !== null ? $this->chartList() : [];
        $current = $charts === [] ? null : app(FeeChartService::class)->find($this->chart);

        return view('livewire.fees.fee-setup', [
            'charts' => $charts,
            'current' => $current,
            'canAddChart' => ! $closed && $canAdd,
            'canChangeCharts' => ! $closed && ($canAdd || $canEdit || Gate::allows('fees.setup:delete')),
            'session' => $session,
            'closed' => $closed,
            'canEdit' => $canEdit,
            'canAdd' => $canAdd,
            'guideId' => match ($this->tab) {
                self::TAB_OVERVIEW => 'fee-setup-overview',
                default => 'fee-setup-chart',
            },
            'guide' => match ($this->tab) {
                self::TAB_OVERVIEW => $session === null ? [] : $this->overviewGuideSteps(! $closed && Gate::allows('fees.setup:delete')),
                default => $canEdit || $canAdd ? $this->guideSteps(count($charts) > 1, ! $closed && $canAdd) : [],
            },
        ]);
    }

    /**
     * The walk-through for Who pays what. The tab's markup is FeeOverview's;
     * a target its state does not show (the table on an empty session, the
     * "give fees" note once fees are given) is skipped by the guide.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function overviewGuideSteps(bool $canUnassign): array
    {
        return [
            [
                'target' => '[data-guide="overview-totals"]',
                'title' => __('The numbers at the top'),
                'body' => __('How many students there are, how many have fees, and the money billed, paid and still due. Click No fees yet to see who has no fees.'),
            ],
            [
                'target' => '[data-guide="overview-give"]',
                'title' => __('No fees given yet'),
                'body' => __('Nobody has fees yet. Type the fees on the class fee chart, then press Give fees to students.'),
            ],
            [
                'target' => '[data-guide="overview-filters"]',
                'title' => __('Find students'),
                'body' => __('Pick a class, a section or a fee group, or type a name. The list and the numbers change at once.'),
            ],
            [
                'target' => '[data-guide="overview-table"]',
                'title' => __('One line for each student'),
                'body' => __('Each line shows the student\'s fee groups and fee heads, the bill for the year, what is paid and what is due. Click a column name to sort.'),
            ],
            [
                'target' => '[data-guide="overview-actions"]',
                'title' => __('Actions'),
                'body' => $canUnassign
                    ? __('Open Actions on a line to collect the fee or give fees. A fee given by mistake can be taken off here, but only while nothing is paid.')
                    : __('Open Actions on a line to collect the fee or give fees to the student.'),
            ],
            ...(Gate::allows('fees.setup:add') || $canUnassign ? [[
                'target' => '[data-guide="overview-bulk"]',
                'title' => __('Many students at once'),
                'body' => __('Select the students, or press Select all for everybody on every page. Pick a fee group, then press Assign or Unassign. You are asked first, and a student who has paid keeps their fees.'),
            ]] : []),
            [
                'target' => '[data-guide="overview-export"]',
                'title' => __('Export to Excel'),
                'body' => __('Downloads everybody the filters show, on every page, as one Excel file.'),
            ],
        ];
    }

    /**
     * The walk-through balloons for the chart. Each names a real thing on the
     * page (`data-guide`); one whose thing is not on screen - a button a role
     * cannot see - is skipped rather than pointed at.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(bool $manyCharts, bool $canMakeCharts): array
    {
        return [
            [
                'target' => '[data-guide="chart"]',
                'title' => __('The fee chart'),
                'body' => __('A row for each class, a column for each instalment of each fee head - like the school\'s paper chart. Type the amounts; the totals for an existing and a new student follow.'),
            ],
            ...($manyCharts ? [[
                'target' => '[data-guide="chart-switch"]',
                'title' => __('Your fee charts'),
                'body' => __('Each button is one fee chart with its own classes, like small classes and big classes. Press one to see and type its fees. Save before you move to another.'),
            ]] : []),
            ...($canMakeCharts ? [[
                'target' => '[data-guide="new-chart"]',
                'title' => __('A separate chart'),
                'body' => __('Small classes pay different fees from big classes? Press New fee chart, give it a name and tick its classes. It looks just like this one.'),
            ]] : []),
            [
                'target' => '[data-guide="add-head"]',
                'title' => __('Add a fee head'),
                'body' => __('Tuition, admission, computer, exam - each head is a group of columns. Pick when it falls due and who pays it.'),
            ],
            [
                'target' => '[data-guide="add-instalment"]',
                'title' => __('Instalments and due dates'),
                'body' => __('Add an instalment, take one out, or move a due date. Click a head\'s name on the chart to change the head itself.'),
            ],
            [
                'target' => '[data-guide="add-class"]',
                'title' => __('Your classes'),
                'body' => __('Only the classes added here are on the chart. Tick several at once and press Add.'),
            ],
            [
                'target' => '[data-guide="save"]',
                'title' => __('Save, then give the fees'),
                'body' => __('Save fees keeps the amounts and charges nobody. Then tick the classes and press Give fees to students: it bills their students, after showing you who gets what.'),
            ],
            [
                'target' => '[data-guide="settings"]',
                'title' => __('Settings'),
                'body' => __('How a child admitted after the session began is billed, the order fees are taken in, and the late fee.'),
            ],
        ];
    }

    /**
     * The charts for the switcher, in order: id, name and its classes in
     * short.
     *
     * @return list<array{id: int, name: string, classes: string, count: int}>
     */
    private function chartList(): array
    {
        $chartClasses = app(FeeChartClassService::class);

        return app(FeeChartService::class)->charts()
            ->map(function (FeeChart $chart) use ($chartClasses): array {
                /** @var list<string> $names */
                $names = $chartClasses->classes($chart)->map(fn ($class) => (string) $class->name)->values()->all();

                return [
                    'id' => (int) $chart->id,
                    'name' => (string) $chart->name,
                    'classes' => self::shortClasses($names),
                    'count' => count($names),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * A chart's classes in a few words: none, one or two by name, or the
     * first and the last for more ("P.Group–UKG").
     *
     * @param  list<string>  $names  in the school's class order
     */
    public static function shortClasses(array $names): string
    {
        return match (count($names)) {
            0 => __('No classes yet'),
            1, 2 => implode(', ', $names),
            default => $names[0].'–'.$names[count($names) - 1],
        };
    }

    /** "12,000", or "12,000.50" when there are paise - how a set amount is shown in its box. */
    public static function figure(?float $amount): string
    {
        if ($amount === null) {
            return '';
        }

        return Money::group($amount, paise: fmod(round($amount * 100), 100.0) !== 0.0);
    }

    /** "₹12,000", or "₹12,000.50" when there are paise. */
    public static function rupees(float $amount): string
    {
        return Money::rupees($amount, paise: fmod(round($amount * 100), 100.0) !== 0.0);
    }
}
