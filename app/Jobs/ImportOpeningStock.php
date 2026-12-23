<?php

namespace App\Jobs;

use App\Models\Inventory\StockImport;
use App\Services\Imports\SheetImporter;
use App\Services\Inventory\StockImportService;
use Throwable;

/**
 * Inventory -> Opening stock (M19-21), on the `imports` queue. Two kinds of
 * run, as for library books: the check that builds the preview (one run),
 * then the save, as many opening entries per run as fit (SheetImportJob).
 */
class ImportOpeningStock extends SheetImportJob
{
    public function handle(StockImportService $imports): void
    {
        // scope-exempt: the queue has no school in context; the row has one.
        $import = StockImport::query()->withoutGlobalScopes()->find($this->importId);

        if ($import?->status === StockImport::CHECKING) {
            $imports->check($import);

            return;
        }

        $this->run($imports);
    }

    public function failed(?Throwable $e): void
    {
        // scope-exempt: as above.
        $import = StockImport::query()->withoutGlobalScopes()->find($this->importId);

        if ($import?->status === StockImport::CHECKING) {
            app(StockImportService::class)->failed($import, $e?->getMessage() ?: __('The sheet could not be checked.'));

            return;
        }

        parent::failed($e);
    }

    protected function importer(): SheetImporter
    {
        return app(StockImportService::class);
    }

    protected function importModel(): string
    {
        return StockImport::class;
    }

    protected function tag(): string
    {
        return 'opening-stock-import';
    }
}
