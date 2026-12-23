<?php

namespace App\Jobs;

use App\Models\Library\LibraryBookImport;
use App\Services\Imports\SheetImporter;
use App\Services\Library\LibraryBookImportService;
use Throwable;

/**
 * Library -> Books -> Import (L-10), on the `imports` queue. Two kinds of
 * run: the check that builds the preview (one run - reading a sheet of
 * 5,000 lines takes seconds), then the save, one chunk of the sheet per run
 * (SheetImportJob).
 */
class ImportLibraryBooks extends SheetImportJob
{
    public function handle(LibraryBookImportService $imports): void
    {
        // scope-exempt: the queue has no school in context; the row has one.
        $import = LibraryBookImport::query()->withoutGlobalScopes()->find($this->importId);

        if ($import?->status === LibraryBookImport::CHECKING) {
            $imports->check($import);

            return;
        }

        $this->run($imports);
    }

    public function failed(?Throwable $e): void
    {
        // scope-exempt: as above.
        $import = LibraryBookImport::query()->withoutGlobalScopes()->find($this->importId);

        if ($import?->status === LibraryBookImport::CHECKING) {
            app(LibraryBookImportService::class)->failed($import, $e?->getMessage() ?: __('We could not check this file. Please try again.'));

            return;
        }

        parent::failed($e);
    }

    protected function importer(): SheetImporter
    {
        return app(LibraryBookImportService::class);
    }

    protected function importModel(): string
    {
        return LibraryBookImport::class;
    }

    protected function tag(): string
    {
        return 'library-book-import';
    }
}
