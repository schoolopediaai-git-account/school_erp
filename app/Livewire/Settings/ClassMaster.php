<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Services\AcademicStructureService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Class master, and which sections each class runs.
 *
 * Sections themselves are their own master - a section belongs to the school,
 * not to a class. What lives here is the link between the two, and it is a real
 * foreign key (school_class_section), so an assignment with students behind it
 * cannot be removed.
 */
class ClassMaster extends Component
{
    use InteractsWithToasts;

    #[Url]
    public ?int $selected = null;

    /** @var array<string, mixed> */
    public array $classForm = [];

    public ?int $editingClass = null;

    public ?int $confirmingClass = null;

    /**
     * Whether the add/edit form is open. Server state for the same reason the
     * section master uses it: a client-only flag drifts out of step with
     * $editingClass the moment either changes without the other.
     */
    public bool $showClassForm = false;

    /**
     * Bumped on every assignment attempt and mixed into each row's wire:key.
     *
     * A checkbox is toggled by the browser before the server has a say. When
     * the service refuses, the server state has not changed, so Livewire's diff
     * finds nothing to patch and the box stays visually ticked - showing the
     * opposite of what the database holds. Changing the key forces the row to
     * be rebuilt from server state either way.
     */
    public int $assignmentRevision = 0;

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        $this->resetClassForm();
        $this->selected ??= SchoolClass::query()->ordered()->value('id');
    }

    // ---------------------------------------------------------------- classes

    public function resetClassForm(): void
    {
        $this->editingClass = null;
        $this->showClassForm = false;
        $this->classForm = ['code' => '', 'name' => '', 'sequence' => '', 'stream_code' => '', 'is_active' => true];
        $this->resetValidation();
    }

    public function startAddingClass(): void
    {
        $this->editingClass = null;
        $this->classForm = ['code' => '', 'name' => '', 'sequence' => '', 'stream_code' => '', 'is_active' => true];
        $this->resetValidation();
        $this->showClassForm = true;
    }

    public function editClass(int $id): void
    {
        $class = SchoolClass::findOrFail($id);

        $this->editingClass = $class->id;
        $this->classForm = $class->only(['code', 'name', 'sequence', 'stream_code', 'is_active']);
        $this->resetValidation();
        $this->showClassForm = true;
    }

    public function saveClass(AcademicStructureService $structure): void
    {
        // A removed class does not hold its code against a new one.
        $unique = Rule::unique('school_classes', 'code')->ignore($this->editingClass)->whereNull('deleted_at');

        $this->validate([
            'classForm.code' => ['required', 'string', 'max:10', $unique],
            'classForm.name' => ['required', 'string', 'max:60'],
            'classForm.sequence' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'classForm.stream_code' => ['nullable', Rule::in(app(LookupCatalogue::class)->codes('stream'))],
        ], [], [
            'classForm.code' => 'code',
            'classForm.name' => 'name',
            'classForm.sequence' => 'order',
            'classForm.stream_code' => 'stream',
        ]);

        $class = $structure->saveClass(
            $this->classForm,
            $this->editingClass ? SchoolClass::findOrFail($this->editingClass) : null,
        );

        $this->selected = $class->id;
        $this->resetClassForm();
        $this->toast(__(':name saved.', ['name' => $class->name]));
    }

    public function deleteClass(AcademicStructureService $structure): void
    {
        try {
            $class = SchoolClass::findOrFail($this->confirmingClass);
            $structure->deleteClass($class);
            $this->toast(__(':name removed.', ['name' => $class->name]));
        } catch (RuntimeException $e) {
            // The rule lives in the service; the screen only reports it - and a
            // refusal must not be dressed in success green.
            $this->toastError($e->getMessage());
        }

        $this->confirmingClass = null;
        $this->selected = SchoolClass::query()->ordered()->value('id');
    }

    // ----------------------------------------------- class-section assignment

    public function toggleSection(int $sectionId, AcademicStructureService $structure): void
    {
        $class = SchoolClass::findOrFail($this->selected);
        $section = Section::findOrFail($sectionId);

        $wasAssigned = $class->sections()->where('sections.id', $sectionId)->exists();
        $this->assignmentRevision++;

        try {
            if ($wasAssigned) {
                $structure->detachSection($class, $section);
                $this->toast(__('Section :section removed from :class.', [
                    'section' => $section->name,
                    'class' => $class->name,
                ]));
            } else {
                $structure->assignSection($class, $section, 40);
                $this->toast(__('Section :section added to :class.', [
                    'section' => $section->name,
                    'class' => $class->name,
                ]));
            }
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());
        }
    }

    public function setCapacity(int $sectionId, ?string $capacity, AcademicStructureService $structure): void
    {
        $class = SchoolClass::findOrFail($this->selected);
        $section = Section::findOrFail($sectionId);
        $seats = $capacity === '' || $capacity === null ? null : (int) $capacity;

        $structure->setSectionCapacity($class, $section, $seats);

        $this->toast($seats === null
            ? __('Seat limit cleared for :class section :section.', ['class' => $class->name, 'section' => $section->name])
            : __(':class section :section set to :seats seats.', ['class' => $class->name, 'section' => $section->name, 'seats' => $seats]));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $selectedClass = $this->selected
            ? SchoolClass::query()->with('sections')->find($this->selected)
            : null;

        return view('livewire.settings.class-master', [
            'classes' => SchoolClass::query()->withCount('enrollments')->ordered()->get(),
            'sections' => Section::query()->orderBy('name')->get(),
            'selectedClass' => $selectedClass,
            'assigned' => $selectedClass?->sections->keyBy('id') ?? collect(),
            'streams' => app(LookupCatalogue::class)->options('stream'),
        ]);
    }
}
