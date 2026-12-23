<?php

namespace App\Livewire\Inventory;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\ImportsASheet;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Inventory\StockImport;
use App\Models\Inventory\Store;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\StockImportService;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Opening stock from Excel - template, upload, good and bad lines
 * (inventory-module.md §4, M19-21). Thin (ADR-002): every step is
 * StockImportService's, the same flow and the same look as Library ->
 * Import books.
 *
 * Three states on one page: nothing uploaded (the template and the upload,
 * with the store blank Store cells go into and the opening date), a sheet
 * being checked or waiting in preview (counts, the lines in red, Save), and
 * the recent imports with their progress. The poll runs only while
 * something is checking or saving.
 */
class OpeningImport extends Component
{
    use ImportsASheet, InteractsWithToasts, WithFileUploads, WithPagination;

    /** The store a line with a blank Store cell goes into. */
    public string $storeId = '';

    /** The date the opening entries carry, Y-m-d. */
    public string $openingDate = '';

    public bool $confirmingSave = false;

    public function mount(InventoryMasterService $masters): void
    {
        abort_unless(Gate::allows('inventory.settings'), 403);

        $settings = $masters->ensureStarter();
        $this->storeId = (string) ($settings->default_store_id ?? array_key_first($masters->storeOptions()) ?? '');
        $this->openingDate = now()->toDateString();
    }

    /** Upload and check: the preview is built on the queue. */
    public function check(StockImportService $imports): void
    {
        abort_unless(Gate::allows('inventory.settings'), 403);

        $this->validate([
            'storeId' => ['required', 'integer'],
            'openingDate' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ], [
            'storeId.required' => __('Choose the store these items are in.'),
            'openingDate.before_or_equal' => __('The date cannot be in the future.'),
        ], ['openingDate' => __('date of the stock')]);

        $store = Store::query()->whereKey((int) $this->storeId)->where('is_active', true)->first();

        if ($store === null) {
            $this->addError('storeId', __('Choose the store these items are in.'));

            return;
        }

        $this->validateFile();

        try {
            $imports->start($this->file, auth()->user(), $store, $this->openingDate);
        } catch (DomainRefusal $e) {
            $this->addError($e->field === 'storeId' ? 'storeId' : 'file', $e->getMessage());

            return;
        }

        $this->reset('file');
        $this->resetPage(pageName: 'lines');
    }

    public function save(StockImportService $imports): void
    {
        abort_unless(Gate::allows('inventory.settings'), 403);

        $this->confirmingSave = false;
        $import = $this->pendingImport();

        if ($import === null) {
            return;
        }

        try {
            $imports->confirm($import, auth()->user());
            $good = (int) ($import->preview['good'] ?? 0);
            $this->toast(trans_choice('{1}Saving 1 line — you can leave this page.|[2,*]Saving :count lines — you can leave this page.', $good, ['count' => number_format($good)]));
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());
        }
    }

    public function discard(StockImportService $imports): void
    {
        $import = $this->pendingImport();

        if ($import !== null && $import->status === StockImport::PREVIEW) {
            $imports->discard($import);
            $this->toast(__('That sheet was thrown away. Nothing from it was saved.'));
        }
    }

    public function sample(StockImportService $imports): StreamedResponse
    {
        abort_unless(Gate::allows('inventory.settings'), 403);

        return $imports->sample();
    }

    public function badLines(StockImportService $imports): ?StreamedResponse
    {
        $import = $this->pendingImport();

        return $import ? $imports->badLines($import) : null;
    }

    public function notImported(int $id, StockImportService $imports): ?StreamedResponse
    {
        abort_unless(Gate::allows('inventory.settings'), 403);

        $import = StockImport::query()->find($id);

        if ($import === null) {
            return null;
        }

        try {
            return $imports->notImported($import);
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return null;
        }
    }

    #[Layout('components.layouts.app')]
    public function render(StockImportService $imports, InventoryMasterService $masters)
    {
        $pending = $this->pendingImport();
        $recent = $imports->recentImports();

        return view('livewire.inventory.opening-import', [
            'pending' => $pending,
            'badRows' => $pending?->status === StockImport::PREVIEW
                ? $pending->rejects()->orderBy('row_number')->paginate(20, pageName: 'lines')
                : null,
            'imports' => $recent,
            'running' => $pending?->status === StockImport::CHECKING || $recent->contains(fn (StockImport $i) => $i->isWaiting()),
            // The busy cover while the sheet is checked or saved on the queue.
            'background' => $this->checkedImportProgress($pending, $recent),
            'stores' => $masters->storeOptions(),
            'canSave' => Gate::allows('inventory.entry'),
        ]);
    }

    private function pendingImport(): ?StockImport
    {
        $user = auth()->user();

        return $user ? app(StockImportService::class)->pending($user) : null;
    }
}
