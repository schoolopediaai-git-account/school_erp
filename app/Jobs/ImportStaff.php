<?php

namespace App\Jobs;

use App\Models\StaffImport;
use App\Services\Imports\SheetImporter;
use App\Services\StaffImportService;

/**
 * Staff -> Import, on the `imports` queue: one chunk of the sheet per run
 * (SheetImportJob).
 */
class ImportStaff extends SheetImportJob
{
    public function handle(StaffImportService $imports): void
    {
        $this->run($imports);
    }

    protected function importer(): SheetImporter
    {
        return app(StaffImportService::class);
    }

    protected function importModel(): string
    {
        return StaffImport::class;
    }

    protected function tag(): string
    {
        return 'staff-import';
    }
}
