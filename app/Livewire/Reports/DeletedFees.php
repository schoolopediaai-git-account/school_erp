<?php

namespace App\Livewire\Reports;

use App\Livewire\Attributes\Can;
use App\Services\DeletedFeesReportService;
use App\Services\FeeCompanyService;
use App\Services\FeeEntryRemovalService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SchoolContext;
use App\Support\Lists\PageSizes;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Attributes\Layout;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Deleted fees (owner, 2026-12-02): every fee, waive off and concession that
 * was deleted - what it was, who deleted it, when and why. Read-only, and a
 * permission of its own. The filters are Fee collection's.
 */
class DeletedFees extends FeeCollectionReport
{
    public function mount(): void
    {
        $asked = $this->from !== '';

        parent::mount();

        // The session so far: a deletion is rare, and today alone is empty.
        if (! $asked) {
            $this->from = $this->sessionStart();
        }
    }

    public function clearFilters(): void
    {
        parent::clearFilters();

        $this->from = $this->sessionStart();
    }

    public function pickCard(string $card): void {}

    public function askRemove(string $key): void {}

    public function remove(FeeEntryRemovalService $removal): void {}

    protected function pageAbility(): string
    {
        return 'reports.fees.deleted';
    }

    #[Can('reports.fees.deleted')]
    public function export(): StreamedResponse
    {
        $filters = $this->filters();

        return app(DeletedFeesReportService::class)->download($filters, 'deleted-fees-'.$filters['from'].'-to-'.$filters['to'].'.xlsx');
    }

    private function sessionStart(): string
    {
        $start = app(SchoolContext::class)->session()?->starts_on?->toDateString() ?? $this->to;

        return min($start, $this->to);
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $report = app(DeletedFeesReportService::class);
        $query = $report->query($this->filters());

        return view('livewire.reports.deleted-fees', [
            'total' => (float) (clone $query)->reorder()->sum('amount'),
            'deletions' => $query->paginate($this->perPage),
            'typeOf' => $report->typeOf(...),
            'classes' => app(ClassSectionOptions::class)->classes(),
            'sections' => app(ClassSectionOptions::class)->sections($this->class),
            'modes' => app(LookupCatalogue::class)->options('payment_mode'),
            'companies' => app(FeeCompanyService::class)->filterOptions(),
            'pageSizes' => PageSizes::labels(),
        ])->title(__('Deleted fees'));
    }
}
