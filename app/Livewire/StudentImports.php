<?php

namespace App\Livewire;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\ImportsASheet;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\ReportsProgress;
use App\Models\StudentImport;
use App\Services\StudentImportService;
use App\Support\Access\ParentScope;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Students -> Import. Thin (ADR-002): an upload, the list of imports, and a
 * poll that keeps the queue moving while one is running (ImportsASheet).
 *
 * Import and Build change list show their steps on the busy cover as they
 * go (ReportsProgress), with real row counts. The rows themselves are saved
 * by the queued job; its progress is the list's own, kept moving by the poll.
 *
 * Importing adds students and changes existing ones, so it needs both Add and
 * Edit on the Students page - and the whole register (students.all), since an
 * admission number on the sheet can be anybody's. Anybody who may open
 * Students can read the list of imports.
 */
class StudentImports extends Component
{
    use ImportsASheet, InteractsWithToasts, ReportsProgress, WithFileUploads;

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);
        // A parent reads their own children; the school's imports are not theirs.
        abort_if($this->isParent(), 403);
    }

    public function canImport(): bool
    {
        return Gate::allows('students.view:add')
            && Gate::allows('students.view:edit')
            && app(TeachingScope::class)->seesEverything(auth()->user());
    }

    public function import(StudentImportService $imports): void
    {
        if ($this->denies('students.view:add') || $this->denies('students.view:edit')) {
            return;
        }

        abort_unless($this->canImport(), 403);

        $this->validateFile();

        $this->progressSteps($this->importSteps());
        $progress = $this->progressReporter(['save' => 1, 'read' => 2, 'start' => 3]);

        try {
            $import = $imports->start($this->file, auth()->user(), app(SchoolContext::class)->sessionId(), $progress);
        } catch (DomainRefusal $e) {
            $this->addError('file', $e->getMessage());

            return;
        }

        $this->progressDone();
        $this->reset('file');
        $this->toast(__(':name is being imported. Progress shows below - you can leave this page.', ['name' => $import->original_name]));
    }

    /**
     * "Build change list" on an import made before imports kept one: its
     * change list built from the stored sheet (SheetImporter::rebuildChanges).
     */
    public function rebuildChanges(int $id, StudentImportService $imports): void
    {
        if ($this->denies('students.view:add') || $this->denies('students.view:edit')) {
            return;
        }

        abort_unless($this->canImport(), 403);

        $import = StudentImport::query()->findOrFail($id);

        $this->progressSteps($this->rebuildSteps());

        try {
            $imports->rebuildChanges($import, $this->progressReporter(['match' => 1, 'save' => 2]));
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->progressDone();
        $this->toast($imports->rebuildMessage());
    }

    /**
     * The busy cover's steps for Import: the file kept, read row by row (the
     * check made before it is accepted), and the import queued - the rows
     * themselves are saved in the background, shown in the list below.
     *
     * @return list<array{label: string, unit?: string, weight: int}>
     */
    private function importSteps(): array
    {
        return [
            ['label' => __('Saving the file'), 'weight' => 1],
            ['label' => __('Reading the file'), 'unit' => __('rows read'), 'weight' => 4],
            ['label' => __('Starting the import'), 'weight' => 1],
        ];
    }

    /**
     * The busy cover's steps for Build change list.
     *
     * @return list<array{label: string, unit?: string, weight: int}>
     */
    private function rebuildSteps(): array
    {
        return [
            ['label' => __('Matching the rows to people'), 'unit' => __('rows'), 'weight' => 4],
            ['label' => __('Saving the change list'), 'unit' => __('changes'), 'weight' => 1],
        ];
    }

    public function template(StudentImportService $imports): StreamedResponse
    {
        return $imports->template();
    }

    private function isParent(): bool
    {
        return app(ParentScope::class)->isParent(auth()->user()) && ! app(TeachingScope::class)->seesEverything(auth()->user());
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $service = app(StudentImportService::class);
        // Only the imports made into the session picked in the top bar.
        $imports = $service->recent(sessionId: app(SchoolContext::class)->sessionId());

        return view('livewire.student-imports', [
            'imports' => $imports,
            'running' => $imports->contains(fn ($import) => $import->isWaiting()),
            // The busy cover while the rows are saved on the queue.
            'background' => $this->sheetImportProgress($imports),
            'canImport' => $this->canImport(),
            // The imports that already have a change list, in one query.
            'withChanges' => $service->idsWithChanges($imports),
            'guide' => $this->guideSteps(),
        ]);
    }

    /**
     * The walk-through balloons. Each names a real thing on the page
     * (`data-guide`); one that is not on screen is skipped.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        return [
            ['target' => '[data-guide="how-it-works"]', 'title' => __('How it works'), 'body' => __('Read these points once. They say how each row of the sheet is read, and what happens to empty cells.')],
            ['target' => '[data-guide="template"]', 'title' => __('Download an empty sheet'), 'body' => __('Gives an Excel file with the right column names. You can also start from the Students export, which already has your students in it.')],
            ['target' => '[data-guide="upload"]', 'title' => __('Upload a sheet'), 'body' => __('Choose the filled .xlsx or .csv file, up to 10 MB, and press Import. Remove takes the chosen file off before you import it.')],
            ['target' => '[data-guide="imports"]', 'title' => __('What happens next'), 'body' => __('The sheet is read in the background. A row with an admission number already in the school updates that student. A row with no number updates the one student with the same name, or adds a new student if nobody has that name. If several students have that name, the row is left out until you fill in the admission number. You can leave this page - the progress shows here.')],
            ['target' => '[data-guide="imports"]', 'title' => __('Rows not imported'), 'body' => __('A row with a mistake is skipped, never half saved. Press Download rows not imported to get those rows back in an Excel file, with the same columns. Its last column, "Why not imported", says what is wrong in each row. Fix them in that file and upload it here again.')],
            ['target' => '[data-guide="back"]', 'title' => __('Back to students'), 'body' => __('Goes back to the student list, where the new and changed students now show.')],
        ];
    }
}
