<?php

namespace App\Livewire\Fees;

use App\Models\FeeDemand;
use App\Models\FeeTcAdjustment;
use App\Services\FeeCompanyService;
use App\Services\FeeDefaulterRuleService;
use App\Services\FeeReportService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Who owes what, and for how long (M08-12).
 *
 * Two readings of one list. **Dues** is everybody with a balance, including
 * instalments not yet due - the figure the office quotes. **Defaulters** is
 * only money that is genuinely late, bucketed by age.
 *
 * The aging buckets are the part the legacy system could not produce at all:
 * its defaulter screen gave a total per student and no sense of how old the
 * money was, which is the only question a principal actually asks. "Four lakh
 * outstanding" and "four lakh outstanding, three of it past ninety days" are
 * different schools.
 *
 * A row opens to show the bill lines behind it, so a clerk never has to leave
 * the list to answer "which quarter".
 *
 * Export to Excel writes the list as it stands - the view, the filters and
 * the sort - with its total, and the aging bands on a second sheet.
 *
 * Each row has one Actions menu (owner, 2026-12-22): show the lines, Collect,
 * and Print demand slip - the student's fee demand slip for the fees the row
 * counts, in a new tab (FeeDemandSlipController), with its own permission.
 */
class FeeDues extends Component
{
    use WithPagination;

    /**
     * Rows a page (owner, 2026-12-04: no page over a second). The whole list
     * - 1,400 students on Sophia - was 4,500 Blade views and 4 MB of HTML;
     * the totals and the aging boxes still count every row.
     */
    public const PER_PAGE = 50;

    /** The columns a heading can sort the list by (sorted()). */
    private const SORTS = ['name', 'class', 'oldest', 'balance'];

    #[Url]
    public string $view = 'dues';

    #[Url]
    public string $search = '';

    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    #[Url]
    public string $bucket = '';

    #[Url]
    public string $min = '';

    /** The column the list is sorted by, one of SORTS. Class order by default. */
    #[Url]
    public string $sort = 'class';

    #[Url]
    public string $dir = 'asc';

    /**
     * The "School" filter (multi-company plan §4.4): an accounts company's
     * id, null for every school. Shown only with two or more companies.
     */
    #[Url]
    public ?int $company = null;

    /** The student whose bill lines are open. */
    public ?int $openId = null;

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        // A section only means something under its class.
        if ($this->class === null) {
            $this->section = null;
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['view', 'search', 'class', 'section', 'bucket', 'min', 'company'], true)) {
            $this->openId = null;
            $this->resetPage();
        }

        // A section belongs to a class here; changing the class drops it.
        if ($property === 'class') {
            $this->section = null;
        }
    }

    /**
     * A heading clicked: sort by it, or turn the direction round when it is
     * already the one in use.
     */
    public function sortOn(string $column): void
    {
        if (! in_array($column, self::SORTS, true)) {
            return;
        }

        $this->dir = $this->sort === $column && $this->dir === 'asc' ? 'desc' : 'asc';
        $this->sort = $column;
        $this->resetPage();
    }

    public function toggle(int $studentId): void
    {
        $this->openId = $this->openId === $studentId ? null : $studentId;
    }

    public function showBucket(string $bucket): void
    {
        $this->view = 'defaulters';
        $this->bucket = $this->bucket === $bucket ? '' : $bucket;
        $this->openId = null;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'class', 'section', 'bucket', 'min', 'company']);
        $this->openId = null;
        $this->resetPage();
    }

    /**
     * The list in the order the headings ask for. The whole list is on one
     * page, so it is sorted here rather than in the query. Money as numbers;
     * a student with no class this session goes last either way; the name,
     * then the student, breaks every tie.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function sorted(Collection $rows): Collection
    {
        $sort = in_array($this->sort, self::SORTS, true) ? $this->sort : 'class';
        $flip = $this->dir === 'desc' ? -1 : 1;

        return $rows->sort(function (array $a, array $b) use ($sort, $flip): int {
            // A student with no class this session goes last, either way.
            if ($sort === 'class' && ($blank = ($a['class_sequence'] === null) <=> ($b['class_sequence'] === null))) {
                return $blank;
            }

            $by = match ($sort) {
                'class' => ($a['class_sequence'] <=> $b['class_sequence']) ?: strnatcasecmp($a['class'], $b['class']),
                'oldest' => $a['oldest_due'] <=> $b['oldest_due'],
                'balance' => $a['balance'] <=> $b['balance'],
                default => strnatcasecmp($a['name'], $b['name']),
            };

            return $flip * $by
                ?: strnatcasecmp($a['name'], $b['name'])
                ?: $a['student_id'] <=> $b['student_id'];
        })->values();
    }

    /**
     * The list as the screen shows it - the view, the filters, the sort -
     * in an Excel file, with its total and the aging bands.
     *
     * Each student is one row: their details first, then every instalment
     * they still owe, a due date and an amount column per instalment
     * (owner, 2026-11-26). The Defaulters view carries only the late
     * instalments, never ones still to come.
     */
    public function export(): StreamedResponse
    {
        abort_unless(Gate::allows('fees.dues'), 403);

        $reports = app(FeeReportService::class);
        $rows = $this->rows($reports);
        $tcTaken = $this->tcTaken($rows);
        $totals = $reports->totals($rows);
        $defaulters = $this->view === 'defaulters';

        // Every student's outstanding instalments, in a fixed number of queries.
        $owed = $reports->linesForStudents($rows->pluck('student_id')->all(), lateOnly: $defaulters);

        // One pair of columns per instalment anybody on the list owes, in the
        // order they fall due: "Tuition Fee · Instalment 3".
        $columns = $owed->flatten(1)
            ->sortBy(fn ($line) => [$line->due_date?->format('Y-m-d') ?? '9999', (int) $line->instalment_seq, (string) $line->head?->name])
            ->map(fn ($line) => self::instalmentColumn($line))
            ->unique()->values()->all();
        $at = array_flip($columns);

        $instalments = function (int $studentId) use ($owed, $columns, $at): array {
            $cells = array_fill(0, count($columns) * 2, '');

            foreach ($owed->get($studentId, collect()) as $line) {
                $i = $at[self::instalmentColumn($line)] * 2;
                // The same instalment twice (a split head) adds up.
                $cells[$i] = $line->due_date?->format('d-m-Y') ?? '';
                $cells[$i + 1] = round((float) ($cells[$i + 1] ?: 0) + (float) $line->balance, 2);
            }

            return $cells;
        };

        $columnTotals = array_fill(0, count($columns) * 2, '');
        foreach ($owed->flatten(1) as $line) {
            $i = $at[self::instalmentColumn($line)] * 2 + 1;
            $columnTotals[$i] = round((float) ($columnTotals[$i] ?: 0) + (float) $line->balance, 2);
        }

        $blank = array_fill(0, count($columns) * 2, '');

        $lines = (function () use ($rows, $tcTaken, $totals, $instalments, $columnTotals, $blank) {
            foreach ($rows as $row) {
                yield [
                    $row['name'],
                    (string) $row['admission_no'],
                    $row['rte'] ? __('Yes') : __('No'),
                    $row['class'],
                    $row['oldest_due']->format('d-m-Y'),
                    (int) $row['days_overdue'],
                    $row['days_overdue'] > 0 ? __(':band days', ['band' => $row['bucket']]) : __('Not due yet'),
                    (int) $row['lines'],
                    (float) $row['balance'],
                    in_array((int) $row['student_id'], $tcTaken, true) ? __('TC taken') : '',
                    ...$instalments((int) $row['student_id']),
                ];
            }

            yield [];
            yield [__('Total'), trans_choice('{0}nobody|{1}1 student|[2,*]:count students', $totals['students'], ['count' => $totals['students']]), '', '', '', '', '', '', (float) $totals['total'], '', ...$columnTotals];
            yield [__('Of it late'), '', '', '', '', '', '', '', (float) $totals['overdue'], '', ...$blank];
        })();

        $headings = [
            __('Student'), __('Adm. no'), __('RTE'), __('Class'), __('Oldest due'), __('Days late'),
            __('Age'), __('Lines'), $defaulters ? __('Late amount') : __('Balance'), __('Note'),
        ];
        foreach ($columns as $column) {
            $headings[] = __(':instalment - due date', ['instalment' => $column]);
            $headings[] = __(':instalment - amount', ['instalment' => $column]);
        }

        $aging = collect($this->aging($reports))
            ->map(fn (array $figures, string $band) => [__(':band days', ['band' => $band]), (int) $figures['count'], (float) $figures['total']])
            ->values()->all();

        // A picked band is named in the file and on its sheet (owner, 2026-12-13).
        $band = $this->bucket !== '' ? __(':band days', ['band' => $this->bucket]) : null;
        $name = ($defaulters ? 'fee-defaulters' : 'fee-dues').($band ? '-'.str($this->bucket)->replace('+', '-plus')->slug() : '').'-'.now()->format('Y-m-d').'.xlsx';
        $sheetName = ($defaulters ? __('Defaulters') : __('All dues')).($band ? ' - '.$band : '');

        // The instalment names are long; give their columns room.
        $widths = [1 => 30];
        foreach (array_keys($columns) as $n) {
            $widths[11 + $n * 2] = 14;
            $widths[12 + $n * 2] = 28;
        }

        return response()->streamDownload(
            fn () => Sheet::writeBook('php://output', [
                [
                    'name' => $sheetName,
                    'headings' => $headings,
                    'rows' => $lines,
                    'widths' => $widths,
                ],
                [
                    'name' => __('How late'),
                    'headings' => [__('Days late'), __('Students'), __('Amount')],
                    'rows' => $aging,
                ],
            ], letterhead: true),
            $name,
            ['Content-Type' => Sheet::MIME],
        );
    }

    /** The name of an instalment's columns: "Tuition Fee · Instalment 3". */
    private static function instalmentColumn(FeeDemand $line): string
    {
        return trim(($line->head?->name ?? __('Fee')).' · '.$line->instalmentLabel());
    }

    /** @return array<string, mixed> what the service filters the list by */
    private function filters(): array
    {
        return [
            'class' => $this->class,
            'section' => $this->section,
            'bucket' => $this->bucket ?: null,
            'search' => $this->search ?: null,
            'min' => $this->min !== '' ? (float) $this->min : null,
            'company' => $this->company,
        ];
    }

    /** @return Collection<int, array<string, mixed>> the list, filtered and sorted */
    private function rows(FeeReportService $reports): Collection
    {
        return $this->sorted($this->view === 'defaulters'
            ? $reports->defaulters($this->filters())
            : $reports->dues($this->filters()));
    }

    /**
     * Students whose other dues were closed on TC (owner, 2026-11-19).
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<int>
     */
    private function tcTaken(Collection $rows): array
    {
        return FeeTcAdjustment::query()
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->whereIn('student_id', $rows->pluck('student_id')->all())
            ->standing()
            ->pluck('student_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * Aging is always read from everything overdue, not from the filtered
     * list - otherwise clicking a bucket would empty the very summary that
     * was used to choose it.
     *
     * @return array<string, array{count: int, total: float}>
     */
    private function aging(FeeReportService $reports): array
    {
        return $reports->aging($reports->defaulters([
            'company' => $this->company,
            'class' => $this->class,
            'section' => $this->section,
            'search' => $this->search ?: null,
        ]));
    }

    /**
     * The open row's instalments: the unpaid ones and, marked Paid, those
     * paid in full (owner, 2026-12-22), by due date. On Defaulters only those
     * due before the defaulter day. Cancelled, carried and split lines are
     * not bills any more, so not here.
     *
     * @return Collection<int, FeeDemand> each with `balance` and `paid`
     */
    private function openRowLines(int $studentId): Collection
    {
        return FeeDemand::query()
            ->where('student_id', $studentId)
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->open()
            ->when($this->view === 'defaulters', fn ($q) => $q->where('due_date', '<', app(FeeDefaulterRuleService::class)->lateBefore()->toDateString()))
            ->withSum('entries as balance', 'amount')
            ->with('head')
            ->orderBy('due_date')
            ->orderBy('id')
            ->get()
            ->each(fn (FeeDemand $line) => $line->setAttribute('paid', (float) $line->balance <= 0.004));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $reports = app(FeeReportService::class);
        $rows = $this->rows($reports);
        $page = max(1, $this->getPage());
        $paged = new LengthAwarePaginator(
            $rows->forPage($page, self::PER_PAGE)->values(),
            $rows->count(),
            self::PER_PAGE,
            $page,
            ['path' => route('fees.dues'), 'pageName' => 'page'],
        );

        return view('livewire.fees.fee-dues', [
            'rows' => $paged,
            'tcTaken' => $this->tcTaken(collect($paged->items())),
            'totals' => $reports->totals($rows),
            'aging' => $this->aging($reports),
            'lines' => $this->openId ? $this->openRowLines($this->openId) : collect(),
            'classes' => app(ClassSectionOptions::class)->classes(),
            'sections' => app(ClassSectionOptions::class)->sections($this->class),
            'companies' => app(FeeCompanyService::class)->filterOptions(),
            'guide' => $this->guideSteps(),
        ]);
    }

    /**
     * The "Show me how" balloons. Each names a real thing on the page
     * (`data-guide`); one not on screen - the row buttons on an empty list -
     * is skipped by x-guide. Collect is a step only for somebody who may take
     * money (`fees.collect`); the rest of the page is read-only.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        $steps = [
            ['target' => '[data-guide="dues-view"]', 'title' => __('All dues or only late ones'), 'body' => __('All dues shows everybody who still has to pay, even fees that are not due yet. Defaulters shows only fees that are late.')],
            ['target' => '[data-guide="dues-aging"]', 'title' => __('How late the money is'), 'body' => __('Each box shows the money that is late by that many days, and how many students owe it. Press a box to see only those students. Press it again to see everybody.')],
            ['target' => '[data-guide="dues-filters"]', 'title' => __('Find students'), 'body' => __('Type a name or admission number, or choose a class and a section. In At least, type an amount to hide small balances.')],
            ['target' => '[data-guide="dues-list"]', 'title' => __('The list'), 'body' => __('Each row is one student and the total they owe. Press a heading like Balance to sort by it. Press a name to open that student’s fee record.')],
        ];

        // One Actions menu a row: say only what this person's menu holds.
        $body = [__('Press Actions on a row, then Show lines to see each fee and its due date.')];

        if (Gate::allows('fees.collect')) {
            $body[] = __('Collect opens Collect fees with that student, ready to take the payment.');
        }

        if (Gate::allows('reports.fees.demand-slip')) {
            $body[] = __('Print demand slip prints a slip for the parent, with each fee, the late fee and the total.');
        }

        $steps[] = ['target' => '[data-guide="dues-actions"]', 'title' => __('What is owed'), 'body' => implode(' ', $body)];

        return $steps;
    }
}
