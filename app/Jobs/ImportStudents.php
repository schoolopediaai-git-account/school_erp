<?php

namespace App\Jobs;

use App\Models\StudentImport;
use App\Services\Imports\SheetImporter;
use App\Services\StudentImportService;

/**
 * Students -> Import, on the `imports` queue: one chunk of the sheet per run
 * (SheetImportJob).
 */
class ImportStudents extends SheetImportJob
{
    public function handle(StudentImportService $imports): void
    {
        $this->run($imports);
    }

    protected function importer(): SheetImporter
    {
        return app(StudentImportService::class);
    }

    protected function importModel(): string
    {
        return StudentImport::class;
    }

    protected function tag(): string
    {
        return 'student-import';
    }
}
