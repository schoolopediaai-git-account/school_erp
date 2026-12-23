<?php

namespace App\Livewire\Concerns;

use App\Services\Imports\SheetImporter;
use App\Support\Progress\BackgroundProgress;
use App\Support\Queue\WebQueueRunner;
use Illuminate\Database\Eloquent\Model;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * The upload and the poll of an import page (Students -> Import, Staff ->
 * Import): the chosen file, its checks, and the tick that keeps the queue
 * moving while an import runs. Needs WithFileUploads on the component.
 *
 * And the busy cover while that import runs (owner, 2026-11-13): the same
 * card as the steps of Import or Check, built on every poll from the import's
 * row (BackgroundProgress) and handed to <x-busy-overlay :background="…">.
 * A sheet waiting in preview for "Save" shows no card - the person has to
 * read it and press Save.
 */
trait ImportsASheet
{
    /** @var TemporaryUploadedFile|null */
    public $file = null;

    public function updatedFile(): void
    {
        $this->resetErrorBag('file');
        $this->validateFile();
    }

    public function clearFile(): void
    {
        $this->reset('file');
        $this->resetErrorBag('file');
    }

    /**
     * The poll while an import is running. It works the queue itself for a
     * few seconds, so the import moves even where nothing else drives the
     * queue (`php artisan serve`, a host without PHP-FPM).
     */
    public function tick(WebQueueRunner $runner): void
    {
        $runner->drain(8);
    }

    /**
     * The cover while a sheet of Students or Staff is saved on the queue:
     * the file kept (done in the request), the import started (QUEUED), then
     * "717 of 3,623 rows" as the rows are saved (RUNNING). Null when nothing
     * of the list is running.
     *
     * @param  iterable<Model>  $imports  the page's recent imports
     * @return array{steps: list<string>, step: int, count: ?string, note: ?string, percent: ?int, finished: bool}|null
     */
    protected function sheetImportProgress(iterable $imports): ?array
    {
        $import = $this->runningImport($imports);

        if ($import === null) {
            return null;
        }

        $steps = [
            ['label' => __('Saving the file'), 'weight' => 1],
            ['label' => __('Starting the import'), 'weight' => 1],
            ['label' => __('Saving the rows'), 'unit' => __('rows'), 'weight' => 8],
        ];

        return $this->savingProgress($import, $steps);
    }

    /**
     * The cover of a page that checks the sheet first and saves it only
     * after "Save" (Library books, Inventory opening stock):
     *   - CHECKING: the file kept, then the lines being checked (no count on
     *     the way - the check reads the whole sheet at once, so the bar moves
     *     without a number);
     *   - PREVIEW: no card, the page shows what was found;
     *   - QUEUED / RUNNING: checked, saving started, "120 of 450 lines".
     *
     * @param  Model|null  $pending  this person's sheet being checked or in preview
     * @param  iterable<Model>  $recent  the saved or saving imports
     * @return array{steps: list<string>, step: int, count: ?string, note: ?string, percent: ?int, finished: bool}|null
     */
    protected function checkedImportProgress(?Model $pending, iterable $recent): ?array
    {
        if ($pending !== null && $pending->getAttribute('status') === 'CHECKING' && ! BackgroundProgress::isStale($pending)) {
            $total = (int) $pending->getAttribute('total_rows');

            return BackgroundProgress::at(
                [['label' => __('Saving the file'), 'weight' => 1], ['label' => __('Checking the lines'), 'weight' => 4]],
                2,
                note: (string) $pending->getAttribute('original_name'),
                count: $total > 0 ? trans_choice('{1}1 line|[2,*]:count lines', $total, ['count' => number_format($total)]) : null,
                counted: false,
            );
        }

        $import = $this->runningImport($recent);

        if ($import === null) {
            return null;
        }

        return $this->savingProgress($import, [
            ['label' => __('Checking the lines'), 'weight' => 1],
            ['label' => __('Starting to save'), 'weight' => 1],
            ['label' => __('Saving the lines'), 'unit' => __('lines'), 'weight' => 8],
        ]);
    }

    /** @param  iterable<Model>  $imports */
    private function runningImport(iterable $imports): ?Model
    {
        foreach ($imports as $import) {
            if (in_array($import->getAttribute('status'), ['QUEUED', 'RUNNING'], true) && ! BackgroundProgress::isStale($import)) {
                return $import;
            }
        }

        return null;
    }

    /**
     * Steps 1 done, step 2 while QUEUED, step 3 with the rows saved while RUNNING.
     *
     * @param  list<array{label: string, unit?: string, weight: int}>  $steps
     * @return array{steps: list<string>, step: int, count: ?string, note: ?string, percent: ?int, finished: bool}
     */
    private function savingProgress(Model $import, array $steps): array
    {
        $name = (string) $import->getAttribute('original_name');

        if ($import->getAttribute('status') !== 'RUNNING') {
            return BackgroundProgress::at($steps, 2, note: $name);
        }

        $total = (int) $import->getAttribute('total_rows');

        return BackgroundProgress::at($steps, 3, min((int) $import->getAttribute('processed_rows'), $total), $total, $name);
    }

    private function validateFile(): void
    {
        $this->validate([
            'file' => ['required', 'file', 'max:'.SheetImporter::MAX_KB, 'extensions:xlsx,csv'],
        ], [
            'file.required' => __('Choose the Excel file to import.'),
            'file.extensions' => __('Upload the sheet as an Excel workbook (.xlsx) or a CSV file.'),
            'file.max' => __('The file must be under 10 MB.'),
        ]);
    }
}
