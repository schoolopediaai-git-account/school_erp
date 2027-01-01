<?php

namespace App\Livewire\Reports;

use App\Livewire\Attributes\Can;
use App\Services\FeeCollectionReportService;
use App\Services\FeeCompanyService;
use App\Services\FeeEntryRemovalService;
use App\Services\FeeTransactionReportService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Lists\PageSizes;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Fee transactions: one row a payment, with how it came - the mode, the
 * transaction or cheque number, the bank and the account it went into (owner,
 * 2026-12-02). The filters are Fee collection's own, and so is every figure.
 *
 * It opens on payments alone; relief, which is no transaction, shows when
 * Show asks for it. There are no cards here to narrow the list by. The page
 * and its Delete are permissions of their own.
 *
 * From and To are the day of the payment, or the day it was entered, so old
 * payments imported today are found under today (owner, 2026-12-30).
 */
class FeeTransactionReport extends FeeCollectionReport
{
    #[Url]
    public string $show = FeeCollectionReportService::SHOW_RECEIPTS;

    /** Which day From and To are about (FeeCollectionReportService::DATES). */
    #[Url]
    public string $dateBy = FeeCollectionReportService::BY_PAYMENT;

    public function mount(): void
    {
        parent::mount();

        $this->dateBy = $this->validDateBy($this->dateBy);

        $this->card = '';
    }

    public function pickCard(string $card): void {}

    public function updatedDateBy(): void
    {
        $this->dateBy = $this->validDateBy($this->dateBy);
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('dateBy');
        parent::clearFilters();
    }

    private function validDateBy(string $dateBy): string
    {
        return array_key_exists($dateBy, FeeCollectionReportService::DATES) ? $dateBy : FeeCollectionReportService::BY_PAYMENT;
    }

    protected function pageAbility(): string
    {
        return 'reports.fees.transactions';
    }

    #[Can('reports.fees.transactions:delete')]
    public function askRemove(string $key): void
    {
        parent::askRemove($key);
    }

    #[Can('reports.fees.transactions:delete')]
    public function remove(FeeEntryRemovalService $removal): void
    {
        parent::remove($removal);
    }

    #[Can('reports.fees.transactions')]
    public function export(): StreamedResponse
    {
        $filters = $this->transactionFilters();

        return app(FeeTransactionReportService::class)->download(
            $filters,
            'fee-transactions-'.$filters['from'].'-to-'.$filters['to'].'.xlsx',
        );
    }

    /** @return array<string, mixed> */
    private function transactionFilters(): array
    {
        return ['card' => null, 'date_by' => $this->dateBy] + $this->filters();
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $reports = app(FeeCollectionReportService::class);
        $filters = $this->transactionFilters();
        $lines = $reports->lines($filters)->paginate($this->perPage);

        return view('livewire.reports.fee-transaction-report', [
            'lines' => $lines,
            'rows' => $rows = $reports->linesFor($lines->getCollection(), $filters),
            'canDelete' => Gate::allows(FeeEntryRemovalService::TRANSACTIONS),
            'removingParts' => $this->removingParts(),
            'removingRow' => $this->removing !== '' ? collect($rows)->firstWhere('key', $this->removing) : null,
            'totals' => $reports->listTotals($filters),
            'relief' => $this->show !== FeeCollectionReportService::SHOW_RECEIPTS ? $reports->reliefSummary($filters) : null,
            'shows' => array_map(fn (string $label) => __($label), FeeCollectionReportService::SHOWS),
            'dates' => array_map(fn (string $label) => __($label), FeeCollectionReportService::DATES),
            'classes' => app(ClassSectionOptions::class)->classes(),
            'sections' => app(ClassSectionOptions::class)->sections($this->class),
            'modes' => app(LookupCatalogue::class)->options('payment_mode'),
            'companies' => app(FeeCompanyService::class)->filterOptions(),
            'pageSizes' => PageSizes::labels(),
        ])->title(__('Fee transactions'));
    }
}
