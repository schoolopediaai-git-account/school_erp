<?php

namespace App\Livewire\Settings;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\ReportsProgress;
use App\Services\SubjectImportService;
use App\Support\Imports\NotImported;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Settings -> Subjects -> Import from Excel: a drawer over the subject list.
 *
 * Download the sample, upload the filled sheet, see each line with what will
 * happen to it, then Import. Thin (ADR-002): reading and saving are
 * SubjectImportService's. Import reads the uploaded file again rather than
 * trusting the preview sent back from the browser.
 *
 * The check after an upload and Import report their steps (ReportsProgress):
 * reading the file, checking the lines and, on Import, saving the subjects -
 * with real counts.
 */
class SubjectImport extends Component
{
    use InteractsWithToasts, ReportsProgress, WithFileUploads;

    public bool $open = false;

    /** @var TemporaryUploadedFile|null */
    public $file = null;

    /**
     * What each line of the checked file will do - for showing only.
     *
     * @var list<array<string, mixed>>
     */
    #[Locked]
    public array $lines = [];

    public bool $confirming = false;

    /** The "not imported" workbook of the lines with mistakes (NotImported's id), or null with none. */
    #[Locked]
    public ?string $notImported = null;

    /**
     * After an import that left lines out: what it did. The drawer stays
     * open on it, with the lines left out to download.
     *
     * @var array{added: int, updated: int, left_out: int}|null
     */
    #[Locked]
    public ?array $imported = null;

    #[On('open-subject-import')]
    public function openDrawer(): void
    {
        abort_unless(Gate::allows('subjects.manage:add'), 403);

        $this->resetDrawer();
        $this->open = true;
    }

    public function close(): void
    {
        $this->resetDrawer();
        $this->open = false;
    }

    public function sample(SubjectImportService $imports): StreamedResponse
    {
        abort_unless(Gate::allows('subjects.manage:add'), 403);

        return $imports->sample();
    }

    /** A new file throws away the old preview and is checked at once. */
    public function updatedFile(SubjectImportService $imports): void
    {
        $this->lines = [];
        $this->notImported = null;
        $this->imported = null;
        $this->resetErrorBag('file');

        if (! $this->validFile()) {
            return;
        }

        $this->progressSteps($this->checkSteps());

        try {
            $lines = $imports->check($this->file, $this->maySetResult(), $this->mayUpdate(), $this->progressReporter(['read' => 1, 'check' => 2]));
            $this->lines = $this->strip($lines);
            $this->notImported = $imports->notImported($this->file, $lines);
        } catch (DomainRefusal $e) {
            $this->addError('file', $e->getMessage());

            return;
        }

        $this->progressDone();
    }

    public function clearFile(): void
    {
        $this->reset('file', 'lines', 'confirming', 'notImported', 'imported');
        $this->resetErrorBag('file');
    }

    public function askToImport(): void
    {
        if ($this->counts()['good'] > 0) {
            $this->confirming = true;
        }
    }

    public function import(SubjectImportService $imports): void
    {
        abort_unless(Gate::allows('subjects.manage:add'), 403);

        $this->confirming = false;

        if (! $this->validFile()) {
            return;
        }

        $this->progressSteps([...$this->checkSteps(), ['label' => __('Saving the subjects'), 'unit' => __('subjects'), 'weight' => 3]]);

        try {
            $lines = $imports->check($this->file, $this->maySetResult(), $this->mayUpdate(), $this->progressReporter(['read' => 1, 'check' => 2]));
            $this->progress(3);
            $counts = $imports->import($lines, $this->maySetResult(), $this->progressReporter(3));
            // The lines the import itself left out - not a later check's,
            // which would see the subjects just added as already there.
            $notImported = $imports->notImported($this->file, $lines);
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->progressDone();

        $this->toast(__(':added subjects added, :updated updated.', ['added' => $counts['added'], 'updated' => $counts['updated']]));
        $this->dispatch('subjects-imported');

        $leftOut = count(array_filter($lines, fn (array $line) => $line['action'] === SubjectImportService::ERROR));

        if ($leftOut === 0) {
            $this->close();

            return;
        }

        // Lines were left out: stay open on the result, with them to download.
        $this->imported = ['added' => $counts['added'], 'updated' => $counts['updated'], 'left_out' => $leftOut];
        $this->notImported = $notImported;
        $this->lines = [];
        $this->reset('file');
    }

    /** The lines with mistakes, to fix and upload again (NotImported). */
    public function downloadNotImported(): ?BinaryFileResponse
    {
        abort_unless(Gate::allows('subjects.manage:add'), 403);

        $download = NotImported::download($this->notImported, 'subjects');

        if ($download === null) {
            $this->toastError(__('The list is no longer there. Upload the file again.'));
        }

        return $download;
    }

    /**
     * Reading the sheet and checking its lines - after an upload, and again
     * on Import, which never trusts the preview.
     *
     * @return list<array{label: string, unit?: string, weight: int}>
     */
    private function checkSteps(): array
    {
        return [
            ['label' => __('Reading the file'), 'unit' => __('rows read'), 'weight' => 1],
            ['label' => __('Checking the lines'), 'unit' => __('lines'), 'weight' => 2],
        ];
    }

    private function validFile(): bool
    {
        $this->validate([
            'file' => ['required', 'file', 'max:2048', 'extensions:xlsx,csv'],
        ], [
            'file.required' => __('Choose the Excel file to import.'),
            'file.extensions' => __('Upload the sheet as an Excel workbook (.xlsx) or a CSV file.'),
            'file.max' => __('The file must be under 2 MB.'),
        ]);

        return true;
    }

    private function maySetResult(): bool
    {
        return Gate::allows('subjects.result');
    }

    private function mayUpdate(): bool
    {
        return Gate::allows('subjects.manage:edit');
    }

    /**
     * The preview without what only the save needs.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function strip(array $lines): array
    {
        return array_map(fn (array $l) => [
            'line' => $l['line'],
            'code' => $l['code'],
            'name' => $l['name'],
            'action' => $l['action'],
            'errors' => $l['errors'],
            'classes' => $l['classes'],
        ], $lines);
    }

    /** @return array{add: int, update: int, error: int, good: int} */
    private function counts(): array
    {
        $by = array_count_values(array_column($this->lines, 'action'));
        $add = $by[SubjectImportService::ADD] ?? 0;
        $update = $by[SubjectImportService::UPDATE] ?? 0;

        return ['add' => $add, 'update' => $update, 'error' => $by[SubjectImportService::ERROR] ?? 0, 'good' => $add + $update];
    }

    private function resetDrawer(): void
    {
        $this->reset('file', 'lines', 'confirming', 'notImported', 'imported');
        $this->resetErrorBag();
    }

    public function render()
    {
        return view('livewire.settings.subject-import', [
            'counts' => $this->counts(),
            'maySetResult' => $this->maySetResult(),
        ]);
    }
}
