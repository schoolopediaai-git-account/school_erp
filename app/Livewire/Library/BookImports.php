<?php

namespace App\Livewire\Library;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\ImportsASheet;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Library\Library;
use App\Models\Library\LibraryBookImport;
use App\Services\Library\LibraryBookImportService;
use App\Support\Access\LibraryScope;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Import books from Excel (LIBRARY_PLAN.md §5; L-10). Thin (ADR-002): the
 * upload, the preview and the list of imports; every step is
 * LibraryBookImportService's, and every import is found through the
 * libraries this login works in (LibraryScope).
 *
 * Three states on one page: nothing uploaded (the sample file and the
 * upload), a sheet being checked or waiting in preview (counts, values not
 * on a list, the lines in red, Save), and the recent imports with their
 * progress. The poll runs only while something is checking or saving.
 */
class BookImports extends Component
{
    use ImportsASheet, InteractsWithToasts, WithFileUploads, WithPagination;

    /** The library the next sheet goes into. */
    public ?int $libraryId = null;

    public bool $confirmingSave = false;

    public function mount(LibraryScope $scope): void
    {
        abort_unless(Gate::allows('library.books'), 403);

        $this->libraryId = $scope->current()?->id;
    }

    /** Upload and check: the preview is built on the queue. */
    #[Can('library.books:add')]
    public function check(LibraryBookImportService $imports, LibraryScope $scope): void
    {
        $library = Library::query()->find($this->libraryId);

        if ($library === null || ! $scope->allows($library)) {
            $this->addError('libraryId', __('Choose the library these books go into.'));

            return;
        }

        $this->validateFile();

        try {
            $imports->start($this->file, auth()->user(), $library);
        } catch (DomainRefusal $e) {
            $this->addError('file', $e->getMessage());

            return;
        }

        $this->reset('file');
        $this->resetPage();
    }

    #[Can('library.books:add')]
    public function addToList(string $type, string $value, LibraryBookImportService $imports): void
    {
        $import = $this->pendingImport();

        if ($import === null) {
            return;
        }

        try {
            $imports->addToList($import, $type, $value);
            $this->toast(__('“:value” is added to the list. Checking your file again…', ['value' => $value]));
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());
        }
    }

    #[Can('library.books:add')]
    public function save(LibraryBookImportService $imports): void
    {
        $this->confirmingSave = false;
        $import = $this->pendingImport();

        if ($import === null) {
            return;
        }

        try {
            $imports->confirm($import);
            $this->toast(trans_choice('{1}Saving 1 line now. You can leave this page.|[2,*]Saving :count lines now. You can leave this page.', (int) ($import->preview['good'] ?? 0), ['count' => number_format((int) ($import->preview['good'] ?? 0))]));
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());
        }
    }

    public function discard(LibraryBookImportService $imports): void
    {
        $import = $this->pendingImport();

        if ($import !== null && $import->status === LibraryBookImport::PREVIEW) {
            $imports->discard($import);
            $this->toast(__('File cancelled. Nothing from it was saved.'));
        }
    }

    public function sample(LibraryBookImportService $imports): StreamedResponse
    {
        return $imports->sample();
    }

    public function badLines(LibraryBookImportService $imports): ?StreamedResponse
    {
        $import = $this->pendingImport();

        return $import ? $imports->badLines($import) : null;
    }

    public function notImported(int $id, LibraryBookImportService $imports): ?StreamedResponse
    {
        $import = app(LibraryScope::class)->onLibraries(LibraryBookImport::query())->find($id);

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
    public function render(LibraryBookImportService $imports, LibraryScope $scope)
    {
        $pending = $this->pendingImport();
        $recent = $imports->recentFor($scope->ids());

        return view('livewire.library.book-imports', [
            'library' => $scope->current(),
            'libraries' => $scope->libraries(),
            'pending' => $pending,
            'badRows' => $pending?->status === LibraryBookImport::PREVIEW
                ? $pending->rejects()->orderBy('row_number')->paginate(20, pageName: 'lines')
                : null,
            'imports' => $recent,
            'running' => $pending?->status === LibraryBookImport::CHECKING || $recent->contains(fn (LibraryBookImport $i) => $i->isWaiting()),
            // The busy cover while the sheet is checked or saved on the queue.
            'background' => $this->checkedImportProgress($pending, $recent),
            'canImport' => Gate::allows('library.books:add'),
            'listNames' => ['library_category' => __('book categories'), 'library_language' => __('book languages')],
        ]);
    }

    private function pendingImport(): ?LibraryBookImport
    {
        $user = auth()->user();

        return $user ? app(LibraryBookImportService::class)->pending($user, app(LibraryScope::class)->ids()) : null;
    }
}
