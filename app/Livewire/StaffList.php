<?php

namespace App\Livewire;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Staff;
use App\Services\StaffService;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Staff directory. Thin (ADR-002): filters, an action, render().
 *
 * Filters live in the URL so back-button, refresh and a shared link all land on
 * the same list somebody was looking at.
 */
class StaffList extends Component
{
    use InteractsWithToasts, WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $department = '';

    #[Url]
    public string $status = '';

    /** '' = everyone, 'yes' = teaching, 'no' = non-teaching. */
    #[Url]
    public string $teaching = '';

    #[Url]
    public int $perPage = 15;

    /** The person pending deletion - the dialog has to name them. */
    public ?int $confirmingId = null;

    /** The person open in the side panel, in the URL like the filters. */
    #[Url(as: 'person')]
    public ?int $viewingId = null;

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);
    }

    public function updated(string $property): void
    {
        // Any filter change starts the list again, or page 4 of a 2-page
        // result shows an empty screen that looks like a bug.
        if (in_array($property, ['search', 'department', 'status', 'teaching', 'perPage'], true)) {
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

    public function delete(StaffService $staff): void
    {
        $person = Staff::findOrFail($this->confirmingId);
        $name = $person->fullName();

        $staff->delete($person);

        $this->confirmingId = null;
        $this->toast(__(':name has been removed from the directory.', ['name' => $name]));
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'department', 'status', 'teaching']);
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->department !== '' || $this->status !== '' || $this->teaching !== '';
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $catalogue = app(LookupCatalogue::class);

        $people = Staff::query()
            ->with(['photo', 'role'])
            ->search($this->search)
            ->when($this->status !== '', fn ($q) => $q->where('status_id', app(LookupCatalogue::class)->find('staff_status', $this->status)))
            ->when($this->teaching !== '', fn ($q) => $q->where('is_teaching', $this->teaching === 'yes'))
            ->when($this->department !== '', fn ($q) => $q->where(
                'department_id',
                $catalogue->id('department', $this->department),
            ))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate($this->perPage);

        return view('livewire.staff-list', [
            'people' => $people,
            'departments' => $catalogue->options('department'),
            'statuses' => $catalogue->options('staff_status'),
            'confirming' => $this->confirmingId ? Staff::find($this->confirmingId) : null,
            'viewing' => $this->viewingId
                ? Staff::with(['photo', 'role', 'reportsTo', 'documents'])->find($this->viewingId)
                : null,
        ]);
    }
}
