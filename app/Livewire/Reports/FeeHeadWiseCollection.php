<?php

namespace App\Livewire\Reports;

use App\Livewire\Attributes\Can;
use App\Services\FeeCompanyService;
use App\Services\FeeHeadWiseCollectionService;
use App\Services\FeeStandingFigures;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SchoolContext;
use App\Support\Lists\PageSizes;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Fee collection head-wise: what came in over a date range, split by fee
 * head, beside each student's standing for the whole session (Payable, Paid,
 * Concession, Waive off, Balance - FeeStandingFigures, the same as the Fee
 * collection summary) - by student type, class, or student by student.
 *
 * Read-only; every figure - screen and Excel - comes from
 * FeeHeadWiseCollectionService. Rides on the Fee dues ability, like the
 * other fee reports.
 */
class FeeHeadWiseCollection extends Component
{
    use WithPagination;

    /**
     * Students a page holds in Student-wise: "Rows a page", as on the other
     * lists (owner, 2026-12-06). A class may run over two pages; its heading
     * shows on each and its subtotal under its last student. Class-wise is
     * one short page.
     */
    #[Url]
    public int $perPage = PageSizes::DEFAULT;

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    /** A payment_mode lookup code, '' for every mode. */
    #[Url]
    public string $mode = '';

    /** A FeeHeadWiseCollectionService::VIEWS key. */
    #[Url]
    public string $by = FeeHeadWiseCollectionService::VIEW_TYPES;

    /** A FeeHeadWiseCollectionService::filterTypes() key (RTE, an admission type), '' for every student. */
    #[Url]
    public string $type = '';

    /** Who is listed: a FeeStandingFigures::STUDENTS key (Active, TC taken, LWTC). */
    #[Url]
    public string $students = FeeStandingFigures::ACTIVE;

    /** A student's name or admission number. */
    #[Url]
    public string $search = '';

    /** An accounts company's id, null for every school. Shown only with two or more. */
    #[Url]
    public ?int $company = null;

    /** Which tab: the table, or the graphs (owner, 2026-11-24). Same figures, same drill-down. */
    #[Url]
    public string $tab = self::TAB_TABLE;

    public const TAB_TABLE = 'table';

    public const TAB_GRAPH = 'graph';

    public function mount(): void
    {
        $this->authorize('fees.dues');

        // The session so far: from its first day (1 April) up to today.
        $this->from = $this->validDate($this->from) ?? $this->sessionStart();
        $this->to = $this->validDate($this->to) ?? today()->toDateString();
        $this->by = $this->validView($this->by);
        $this->type = $this->validType($this->type);
        $this->students = app(FeeStandingFigures::class)->validStudents($this->students);
        $this->tab = $this->validTab($this->tab);
        $this->perPage = PageSizes::valid($this->perPage);

        if ($this->section && ! array_key_exists($this->section, app(ClassSectionOptions::class)->sections($this->class))) {
            $this->section = null;
        }
    }

    public function updated(string $property): void
    {
        if ($property === 'from') {
            $this->from = $this->validDate($this->from) ?? $this->sessionStart();
        }

        if ($property === 'to') {
            $this->to = $this->validDate($this->to) ?? today()->toDateString();
        }

        if ($property === 'by') {
            $this->by = $this->validView($this->by);
        }

        if ($property === 'type') {
            $this->type = $this->validType($this->type);
        }

        if ($property === 'students') {
            $this->students = app(FeeStandingFigures::class)->validStudents($this->students);
        }

        if ($property === 'perPage') {
            $this->perPage = PageSizes::valid($this->perPage);
        }

        if (in_array($property, ['from', 'to', 'class', 'section', 'mode', 'by', 'type', 'students', 'search', 'company', 'perPage'], true)) {
            $this->resetPage();
        }
    }

    /** A new class brings its own sections; the old one's is always dropped. */
    public function updatedClass(): void
    {
        $this->section = null;
    }

    public function showTab(string $tab): void
    {
        $this->tab = $this->validTab($tab);
    }

    /**
     * A bar clicked on the Graph tab drills down as the table does: a type
     * opens its classes, a class its students. A student's bar opens nothing.
     */
    public function chartClick(string $chart, mixed $id = null): void
    {
        if ($id === null || $id === '') {
            return;
        }

        if ($this->by === FeeHeadWiseCollectionService::VIEW_TYPES) {
            $this->drill((string) $id);
        } elseif ($this->by === FeeHeadWiseCollectionService::VIEW_CLASSES) {
            $this->drillClass((string) $id);
        }
    }

    /**
     * Drill down from Student type-wise: that type only, class by class.
     * LWTC and TC taken are already the Students filter, so they keep it.
     */
    public function drill(string $type): void
    {
        $this->type = $this->validType($type);
        $this->by = FeeHeadWiseCollectionService::VIEW_CLASSES;
        $this->resetPage();
    }

    /**
     * Drill down from Class-wise: that class and section (a "class-section"
     * group key), student by student. A type already chosen stays.
     */
    public function drillClass(string $key): void
    {
        [$classId, $sectionId] = array_map('intval', explode('-', $key.'-0'));
        $options = app(ClassSectionOptions::class);

        if (! array_key_exists($classId, $options->classes())) {
            return;
        }

        $this->class = $classId;
        $this->section = array_key_exists($sectionId, $options->sections($classId)) ? $sectionId : null;
        $this->by = FeeHeadWiseCollectionService::VIEW_STUDENTS;
        $this->resetPage();
    }

    /** Back up from a class drill-down to every class. */
    public function allClasses(): void
    {
        $this->class = null;
        $this->section = null;
        $this->by = FeeHeadWiseCollectionService::VIEW_CLASSES;
        $this->resetPage();
    }

    /** Back up from a drill-down to every student type. */
    public function allTypes(): void
    {
        $this->type = '';
        $this->by = FeeHeadWiseCollectionService::VIEW_TYPES;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['class', 'section', 'mode', 'type', 'students', 'search', 'company', 'by']);
        $this->from = $this->sessionStart();
        $this->to = today()->toDateString();
        $this->resetPage();
    }

    /**
     * One page of Student-wise: $perPage students counted across the
     * classes, each class cut down to its students on this page. A class
     * carried over from the page before is marked `continued`; `ends` marks
     * the page its last student is on, where its subtotal shows.
     *
     * @return array{groups: list<array>, total: int}
     */
    public static function page(array $groups, int $perPage, int $page): array
    {
        $first = ($page - 1) * $perPage;
        $last = $first + $perPage;
        $at = 0;
        $out = [];

        foreach ($groups as $group) {
            $count = count($group['rows']);
            $from = max($first, $at);
            $to = min($last, $at + $count);

            if ($from < $to) {
                $out[] = [
                    ...$group,
                    'rows' => array_slice($group['rows'], $from - $at, $to - $from),
                    'continued' => $from > $at,
                    'ends' => $to === $at + $count,
                ];
            }

            $at += $count;
        }

        return ['groups' => $out, 'total' => $at];
    }

    #[Can('fees.dues')]
    public function export(): StreamedResponse
    {
        $filters = $this->filters();
        $service = app(FeeHeadWiseCollectionService::class);

        return $service->download(
            $service->report($filters),
            $this->by,
            'fee-collection-head-wise-'.$filters['from'].'-to-'.$filters['to'].'.xlsx',
        );
    }

    /** @return array{from: string, to: string, class_id: ?int, section_id: ?int, mode_code: ?string, search: string, type: string, students: string, company_id: ?int} */
    private function filters(): array
    {
        [$from, $to] = $this->from <= $this->to ? [$this->from, $this->to] : [$this->to, $this->from];

        return [
            'from' => $from,
            'to' => $to,
            'class_id' => $this->class,
            'section_id' => $this->class ? $this->section : null,
            'mode_code' => $this->mode !== '' ? $this->mode : null,
            'search' => $this->search,
            'type' => $this->type,
            'students' => $this->students,
            'company_id' => app(FeeCompanyService::class)->validFilter($this->company),
        ];
    }

    private function validType(string $type): string
    {
        return array_key_exists($type, app(FeeHeadWiseCollectionService::class)->filterTypes()) ? $type : '';
    }

    private function validTab(string $tab): string
    {
        return in_array($tab, [self::TAB_TABLE, self::TAB_GRAPH], true) ? $tab : self::TAB_TABLE;
    }

    private function validView(string $view): string
    {
        return array_key_exists($view, FeeHeadWiseCollectionService::VIEWS) ? $view : FeeHeadWiseCollectionService::VIEW_TYPES;
    }

    /**
     * The first day of the chosen academic session, or 1 April of the
     * current April-March year when no session is set up (never after today).
     */
    private function sessionStart(): string
    {
        $today = today();
        $start = app(SchoolContext::class)->session()?->starts_on;

        if ($start === null || $start->gt($today)) {
            $start = $today->copy()->setDate($today->year, 4, 1);
            if ($start->gt($today)) {
                $start->subYear();
            }
        }

        return $start->toDateString();
    }

    private function validDate(string $value): ?string
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('!Y-m-d', $value)?->format('Y-m-d') === $value ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $filters = $this->filters();
        $service = app(FeeHeadWiseCollectionService::class);
        $report = $service->report($filters);

        // Class-wise and type-wise are a line a group: always one page.
        $students = $this->by === FeeHeadWiseCollectionService::VIEW_STUDENTS;
        $total = $students ? self::page($report['groups'], $this->perPage, 1)['total'] : 0;
        $current = $students ? min(max($this->getPage(), 1), max((int) ceil($total / $this->perPage), 1)) : 1;
        $groups = $students ? self::page($report['groups'], $this->perPage, $current)['groups'] : $service->groupsFor($report, $this->by);
        $paginator = new LengthAwarePaginator([], $total, $this->perPage, $current, ['pageName' => 'page']);

        return view('livewire.reports.fee-head-wise-collection', [
            'report' => $report,
            'grand' => $service->grandTotals($report, $this->by),
            // Student by student is always the table, so no charts there.
            'charts' => $this->tab === self::TAB_GRAPH && ! $students ? $service->charts($report, $this->by, $groups) : null,
            'groups' => $groups,
            'paginator' => $paginator,
            'pageCount' => $paginator->lastPage(),
            'pageSizes' => PageSizes::labels(),
            'types' => $service->types(),
            'filterTypes' => $service->filterTypes(),
            'studentChoices' => array_map(fn (string $label) => __($label), FeeStandingFigures::STUDENTS),
            'range' => $filters,
            'views' => array_map(fn (string $label) => __($label), FeeHeadWiseCollectionService::VIEWS),
            'classes' => app(ClassSectionOptions::class)->classes(),
            'sections' => app(ClassSectionOptions::class)->sections($this->class),
            'modes' => app(LookupCatalogue::class)->options('payment_mode'),
            'companies' => app(FeeCompanyService::class)->filterOptions(),
        ]);
    }
}
