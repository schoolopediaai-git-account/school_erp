<?php

namespace App\Livewire;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\StudentExportService;
use App\Services\StudentService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Student register. Thin (ADR-002): filters, an action, render().
 *
 * Filters live in the URL so back-button, refresh and a shared link all land on
 * the same list a clerk was looking at.
 */
class StudentList extends Component
{
    use InteractsWithToasts, WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public ?int $class = null;

    #[Url]
    public string $status = '';

    #[Url]
    public int $perPage = 15;

    /** Student pending deletion - the confirm dialog needs to name them. */
    public ?int $confirmingId = null;

    /**
     * The student open in the side panel. In the URL, so refresh keeps it
     * open and a clerk can send a colleague straight to one record.
     */
    #[Url(as: 'student')]
    public ?int $viewingId = null;

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);
    }

    public function updated(string $property): void
    {
        // Any filter change starts the list again, or page 4 of a 2-page result
        // shows an empty screen that looks like a bug.
        if (in_array($property, ['search', 'class', 'status', 'perPage'], true)) {
            $this->resetPage();
        }
    }

    public function view(int $id): void
    {
        $this->viewingId = $id;
    }

    public function closeView(): void
    {
        $this->viewingId = null;
    }

    public function confirmDelete(int $id): void
    {
        // Deleting from inside the panel: the panel goes, the dialog stays.
        $this->viewingId = null;
        $this->confirmingId = $id;
    }

    public function cancelDelete(): void
    {
        $this->confirmingId = null;
    }

    public function delete(StudentService $students): void
    {
        $student = Student::findOrFail($this->confirmingId);
        $name = $student->fullName();

        $students->delete($student);

        $this->confirmingId = null;
        $this->toast(__(':name has been removed from the register.', ['name' => $name]));
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'class', 'status']);
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->class !== null || $this->status !== '';
    }

    /**
     * The students on screen - every page of them, not only this one - as an
     * Excel workbook with their parents (StudentExportService).
     */
    public function export(StudentExportService $export): StreamedResponse
    {
        abort_unless(Gate::allows('students.export'), 403);

        return $export->download($this->filtered(), 'students-'.now()->format('Y-m-d').'.xlsx');
    }

    /** @return Builder<Student> the register as the filters leave it */
    private function filtered(): Builder
    {
        return Student::query()
            ->search($this->search)
            ->when($this->status !== '', fn ($q) => $q->where('status_id', app(LookupCatalogue::class)->find('student_status', $this->status)))
            ->when($this->class, fn ($q) => $q->whereHas(
                'currentEnrollment',
                fn ($e) => $e->where('school_class_id', $this->class),
            ));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $students = $this->filtered()
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section', 'father', 'photo'])
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate($this->perPage);

        return view('livewire.student-list', [
            'students' => $students,
            'classes' => SchoolClass::query()->ordered()->pluck('name', 'id')->all(),
            'statuses' => app(LookupCatalogue::class)->options('student_status'),
            'confirming' => $this->confirmingId ? Student::find($this->confirmingId) : null,
            // find(), not findOrFail(): a stale ?student= in a bookmark for a
            // removed record just leaves the panel closed.
            'viewing' => $this->viewingId
                ? Student::with([
                    'currentEnrollment.schoolClass', 'currentEnrollment.section', 'guardians', 'documents', 'photo', 'family',
                    'familyMembers.currentEnrollment.schoolClass', 'familyMembers.currentEnrollment.section', 'familyMembers.photo',
                ])
                    ->find($this->viewingId)
                : null,
        ]);
    }
}
