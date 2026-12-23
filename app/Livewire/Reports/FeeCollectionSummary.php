<?php

namespace App\Livewire\Reports;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\PicksACard;
use App\Models\AcademicSession;
use App\Models\SchoolClass;
use App\Services\FeeCollectionSummaryService;
use App\Services\FeeCompanyService;
use App\Services\FeeStandingFigures;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SchoolContext;
use App\Support\Lists\PageSizes;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Fee collection summary: one row per student for a session - each one-time
 * head, each instalment's paid / due / concession / waive off / late fee, and
 * the year's payable, paid, concession, waive off, adjusted on TC, RTE claim
 * and balance, with the whole list's totals underneath.
 *
 * Read-only. The rows, the totals and the Excel file all come from
 * FeeCollectionSummaryService (its money from FeeStandingFigures, as on Fee
 * collection head-wise), so the screen and the download agree. Rides on
 * the Fee dues ability, like the other fee reports.
 */
class FeeCollectionSummary extends Component
{
    use PicksACard;
    use WithPagination;

    public const PAGE_SIZES = [...PageSizes::OPTIONS, 200];

    #[Url]
    public ?int $session = null;

    /** Class ids; empty is every class. Several may be ticked at once (owner, 2026-10-23). */
    #[Url]
    public array $class = [];

    #[Url]
    public ?int $section = null;

    /**
     * Paid and Balance count the receipts between these dates (Y-m-d), as
     * on Fee collection head-wise; the session's first day to today when
     * blank. Kept inside the session picked.
     */
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** A FeeCollectionSummaryService::STUDENTS key. */
    #[Url]
    public string $students = 'active';

    /** A student's name or admission number. */
    #[Url]
    public string $search = '';

    #[Url]
    public int $perPage = PageSizes::DEFAULT;

    /**
     * The "School" filter (multi-company plan §4.4): an accounts company's
     * id, null for every school. Shown only with two or more companies.
     */
    #[Url]
    public ?int $company = null;

    public function mount(): void
    {
        $this->authorize('fees.dues');

        $this->session = $this->session && AcademicSession::query()->whereKey($this->session)->exists()
            ? $this->session
            : app(SchoolContext::class)->sessionId();
        $this->students = $this->validStudents($this->students);
        $this->perPage = $this->pageSize($this->perPage);
        $this->fixDates();

        $this->class = $this->validClasses($this->class);

        // A section from a bookmark that the class does not run is dropped
        // rather than silently emptying the list.
        if ($this->section && ! array_key_exists($this->section, $this->sectionOptions())) {
            $this->section = null;
        }
    }

    public function updated(string $property): void
    {
        if ($property === 'students') {
            $this->students = $this->validStudents($this->students);
        }

        if ($property === 'perPage') {
            $this->perPage = $this->pageSize($this->perPage);
        }

        // Another session: its own dates.
        if ($property === 'session') {
            $this->from = '';
            $this->to = '';
        }

        if (in_array($property, ['session', 'from', 'to'], true)) {
            $this->fixDates();
        }

        // Another session runs other sections: one it does not run is dropped.
        if ($property === 'session' && $this->section && ! array_key_exists($this->section, $this->sectionOptions())) {
            $this->section = null;
        }

        if (in_array($property, ['session', 'from', 'to', 'class', 'section', 'students', 'search', 'perPage'], true)) {
            $this->resetPage();
        }
    }

    /** A change of classes always drops the section: it belonged to the old pick. */
    public function updatedClass(): void
    {
        $this->class = $this->validClasses($this->class);
        $this->section = null;
    }

    public function clearFilters(): void
    {
        $this->reset(['class', 'section', 'students', 'search', 'company', 'card', 'from', 'to']);
        $this->fixDates();
        $this->resetPage();
    }

    /** Every student on the list, not just the page on screen, with the totals. */
    #[Can('fees.dues')]
    public function export(): StreamedResponse
    {
        $session = AcademicSession::query()->findOrFail($this->session);
        $service = app(FeeCollectionSummaryService::class);
        $label = $this->cardLabel();

        // The file follows the picked tile, and its heading names it.
        return $service->downloadTitled(
            $service->narrowed($this->report($session), $this->card),
            'fee-collection-summary-'.str_replace('/', '-', (string) $session->name).($label ? '-'.str($label)->slug() : '').'.xlsx',
            $label ? __('Collection summary - :card', ['card' => $label]) : __('Collection summary'),
        );
    }

    /** @return array<string, string> */
    protected function cardLabels(): array
    {
        return array_map(fn (string $label) => __($label), FeeCollectionSummaryService::CARDS);
    }

    private function report(AcademicSession $session): array
    {
        return app(FeeCollectionSummaryService::class)->report(
            $session,
            $this->class,
            // A section only means something under one class.
            count($this->class) === 1 ? $this->section : null,
            $this->students,
            $this->search,
            $this->company,
            $this->from,
            $this->to,
        );
    }

    /** The dates kept inside the session picked; blank ones from its first day to today. */
    private function fixDates(): void
    {
        $session = $this->session ? AcademicSession::query()->find($this->session) : null;

        if ($session !== null) {
            [$this->from, $this->to] = FeeCollectionSummaryService::dates($session, $this->from ?: null, $this->to ?: null);
        }
    }

    /**
     * Whole numbers of classes that exist, each once.
     *
     * @return list<int>
     */
    private function validClasses(array $ids): array
    {
        $known = app(ClassSectionOptions::class)->classes();

        return array_values(array_unique(array_filter(
            array_map('intval', array_filter($ids, 'is_numeric')),
            fn (int $id) => array_key_exists($id, $known),
        )));
    }

    /** Sections only once exactly one class is picked. */
    private function sectionOptions(): array
    {
        return count($this->class) === 1 ? $this->sectionsOfSession($this->class[0]) : [];
    }

    /**
     * The class's sections in the session picked on this page (its own
     * session picker, not the top bar's): sections are per session.
     *
     * @return array<int, string> section id => name
     */
    private function sectionsOfSession(?int $classId): array
    {
        if (! $classId) {
            return [];
        }

        return SchoolClass::query()->find($classId)?->sectionsIn($this->session ? (int) $this->session : null)
            ->wherePivot('is_active', true)
            ->pluck('sections.name', 'sections.id')
            ->mapWithKeys(fn ($name, $id) => [(int) $id => (string) $name])
            ->all() ?? [];
    }

    private function validStudents(string $students): string
    {
        return app(FeeStandingFigures::class)->validStudents($students);
    }

    private function pageSize(int $size): int
    {
        return PageSizes::valid($size, self::PAGE_SIZES);
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $session = AcademicSession::query()->find($this->session);
        $report = $session !== null
            ? $this->report($session)
            : ['heads' => [], 'instalments' => [], 'rows' => [], 'totals' => []];

        // The tiles keep the whole report; the list below shows only what the
        // picked tile counts, its totals worked out over those rows.
        $list = app(FeeCollectionSummaryService::class)->narrowed($report, $this->card);

        $page = new LengthAwarePaginator(
            array_slice($list['rows'], ($this->getPage() - 1) * $this->perPage, $this->perPage),
            count($list['rows']),
            $this->perPage,
            $this->getPage(),
            ['path' => route('reports.fees.summary'), 'pageName' => 'page'],
        );

        return view('livewire.reports.fee-collection-summary', [
            'report' => $report,
            'list' => $list,
            'page' => $page,
            'sessions' => AcademicSession::query()->orderByDesc('starts_on')->pluck('name', 'id')->all(),
            'classes' => app(ClassSectionOptions::class)->classes(),
            'sections' => $this->sectionOptions(),
            'studentTypes' => array_map(fn (string $label) => __($label), FeeCollectionSummaryService::STUDENTS),
            'companies' => app(FeeCompanyService::class)->filterOptions(),
            'parts' => array_map(fn (string $label) => __($label), FeeCollectionSummaryService::PARTS),
            'pageSizes' => PageSizes::labels(self::PAGE_SIZES),
        ]);
    }
}
