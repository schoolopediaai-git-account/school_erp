<?php

namespace App\Livewire\Reports;

use App\Livewire\Attributes\Can;
use App\Services\ReceiptModeChangeReportService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Receipt mode changes (owner, 2026-11-20): every "Change mode" made on
 * Collect fees - the receipt, the student, what it was and what it became
 * (mode and bank account), why, who and when. Read-only; newest first.
 *
 * Rides on the Fee dues ability, as the other fee reports do. Thin
 * (ADR-002): the rows and the Excel file are ReceiptModeChangeReportService's.
 */
class ReceiptModeChanges extends Component
{
    use WithPagination;

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** Receipt number, student name or admission number. */
    #[Url]
    public string $search = '';

    public function mount(): void
    {
        $this->authorize('fees.dues');

        [$from, $to] = $this->defaultRange();
        $this->from = $this->validDate($this->from) ?? $from;
        $this->to = $this->validDate($this->to) ?? $to;
    }

    public function updated(string $property): void
    {
        [$from, $to] = $this->defaultRange();

        if ($property === 'from') {
            $this->from = $this->validDate($this->from) ?? $from;
        }

        if ($property === 'to') {
            $this->to = $this->validDate($this->to) ?? $to;
        }

        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('search');
        [$this->from, $this->to] = $this->defaultRange();
        $this->resetPage();
    }

    /** @return array{0: string, 1: string} the session so far */
    private function defaultRange(): array
    {
        $session = app(SchoolContext::class)->session();
        $today = now()->toDateString();

        if ($session === null || $session->starts_on === null) {
            return [$today, $today];
        }

        $from = $session->starts_on->toDateString();

        return $from <= $today ? [$from, $today] : [$from, $from];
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

    /**
     * Every change the filters select as a spreadsheet, not just the page on
     * screen - the same filters, through the same service the table reads.
     */
    #[Can('fees.dues')]
    public function export(): StreamedResponse
    {
        $filters = $this->filters();

        return app(ReceiptModeChangeReportService::class)->download(
            $filters,
            'receipt-mode-changes-'.$filters['from'].'-to-'.$filters['to'].'.xlsx',
        );
    }

    /**
     * The filters in the shape the service takes; dates typed the wrong way
     * round are read the right way round.
     *
     * @return array{from: string, to: string, search: string}
     */
    private function filters(): array
    {
        [$from, $to] = $this->from <= $this->to ? [$this->from, $this->to] : [$this->to, $this->from];

        return ['from' => $from, 'to' => $to, 'search' => $this->search];
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        return view('livewire.reports.receipt-mode-changes', [
            'changes' => app(ReceiptModeChangeReportService::class)->query($this->filters())->paginate(25),
        ]);
    }
}
