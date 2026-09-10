<?php

namespace App\Livewire;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\StudentService;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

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

    public function confirmDelete(int $id): void
    {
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

    #[Layout('components.layouts.app')]
    public function render()
    {
        $students = Student::query()
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section', 'father', 'photo'])
            ->search($this->search)
            ->when($this->status !== '', fn ($q) => $q->where('status', $this->status))
            ->when($this->class, fn ($q) => $q->whereHas(
                'currentEnrollment',
                fn ($e) => $e->where('school_class_id', $this->class),
            ))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate($this->perPage);

        return view('livewire.student-list', [
            'students' => $students,
            'classes' => SchoolClass::query()->ordered()->pluck('name', 'id')->all(),
            'confirming' => $this->confirmingId ? Student::find($this->confirmingId) : null,
        ]);
    }
}
