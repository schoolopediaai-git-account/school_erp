<?php

namespace App\Livewire\Reports;

use App\Livewire\Attributes\Can;
use App\Services\SmartClass\ElibraryReport as ElibraryReportService;
use App\Support\SmartClass\MainNames;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reports -> E-library report (docs/design/smart-class-elibrary-plan.md 9.5;
 * E8.2, E8.3): each PDF opened between two dates, how many times and by how
 * many different people; a PDF clicked shows who opened it, in a drawer.
 *
 * Read-only and thin: every figure is the ElibraryReport service's. The
 * filters live in the address, so a link reopens the same report.
 */
class ElibraryReport extends Component
{
    use WithPagination;

    public const PER_PAGE = 25;

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** '' both kinds, 'class' or 'general'. */
    #[Url]
    public string $kind = '';

    /** Class subjects only: an E-library class (sc_classes.id). */
    #[Url(as: 'class')]
    public ?int $classId = null;

    #[Url(as: 'subject')]
    public ?int $subjectId = null;

    /** The PDF whose readers are open in the drawer. */
    #[Url(as: 'pdf')]
    public ?int $documentId = null;

    public function mount(): void
    {
        $this->authorize('elibrary.reports');

        $this->from = $this->validDate($this->from) ?? now()->startOfMonth()->toDateString();
        $this->to = $this->validDate($this->to) ?? now()->toDateString();
        $this->normaliseFilters();
    }

    public function updated(string $property): void
    {
        if ($property === 'from') {
            $this->from = $this->validDate($this->from) ?? now()->startOfMonth()->toDateString();
        }

        if ($property === 'to') {
            $this->to = $this->validDate($this->to) ?? now()->toDateString();
        }

        // The kind changes what the class and subject lists hold; the class
        // changes the subjects. Whatever was picked below is emptied.
        if ($property === 'kind') {
            $this->classId = null;
            $this->subjectId = null;
        }

        if ($property === 'classId') {
            $this->subjectId = null;
        }

        $this->normaliseFilters();

        if (in_array($property, ['from', 'to', 'kind', 'classId', 'subjectId'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
        $this->kind = '';
        $this->classId = null;
        $this->subjectId = null;
        $this->resetPage();
    }

    public function open(int $documentId): void
    {
        $this->authorize('elibrary.reports');

        $this->documentId = $documentId;
        $this->resetPage('readersPage');
    }

    public function closeReaders(): void
    {
        $this->documentId = null;
    }

    /** Every PDF the filters select (all pages, not only this one), as a workbook. */
    #[Can('elibrary.reports')]
    public function export(): ?StreamedResponse
    {
        $report = app(ElibraryReportService::class);
        $filters = $this->filters();

        if ($report->totals($filters)['documents'] === 0) {
            return null;
        }

        return $report->download($filters, 'elibrary-report-'.$this->from.'-to-'.$this->to.'.xlsx');
    }

    /** @return array{from: string, to: string, kind: ?string, class_id: ?int, subject_id: ?int} */
    private function filters(): array
    {
        return [
            'from' => $this->from,
            'to' => $this->to,
            'kind' => $this->kind ?: null,
            'class_id' => $this->classId,
            'subject_id' => $this->subjectId,
        ];
    }

    private function normaliseFilters(): void
    {
        if (! in_array($this->kind, ElibraryReportService::KINDS, true)) {
            $this->kind = '';
        }

        if ($this->kind !== 'class') {
            $this->classId = null;
        }

        // The later date can never come first.
        if ($this->from > $this->to) {
            [$this->from, $this->to] = [$this->to, $this->from];
        }
    }

    private function validDate(string $value): ?string
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('!Y-m-d', $value)?->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    #[Layout('components.layouts.app')]
    public function render(ElibraryReportService $report, MainNames $names)
    {
        $filters = $this->filters();

        $rows = $report->rows($filters, self::PER_PAGE);
        $documentIds = collect($rows->items())->pluck('document_id')->all();
        if ($this->documentId) {
            $documentIds[] = $this->documentId;
        }

        $readers = $this->documentId
            ? $report->readers($this->documentId, ['from' => $this->from, 'to' => $this->to])
            : null;

        return view('livewire.reports.elibrary-report', [
            'rows' => $rows,
            'totals' => $report->totals($filters),
            'docs' => $report->describe($documentIds),
            'classes' => $report->classOptions(),
            'subjects' => $report->subjectOptions($this->kind, $this->classId),
            'readers' => $readers,
            'names' => $names,
        ]);
    }
}
