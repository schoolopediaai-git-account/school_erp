<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Section;
use App\Services\AcademicStructureService;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;
use RuntimeException;

/**
 * Section master.
 *
 * Sections are their own list, not a property of a class. A school has one
 * "Section A" and many classes run it; modelling it per class would give
 * fifteen unrelated A's and no way to ask "how many sections do we have".
 *
 * Which classes run which section is the assignment on the class screen, and
 * it is a real foreign-key link (school_class_section). This screen shows that
 * link from the section's side, so removing a section that is in use is a
 * refusal with a reason rather than a silent cascade.
 */
class SectionMaster extends Component
{
    use InteractsWithToasts;

    /** @var array<string, mixed> */
    public array $form = [];

    public ?int $editing = null;

    /**
     * Whether the add/edit panel is open. Server state, not an Alpine flag:
     * editing opens it, saving closes it, and a test can assert on it. A
     * client-only toggle drifts out of step with $editing the moment either
     * changes without the other.
     */
    public bool $showForm = false;

    public ?int $confirmingDelete = null;

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        $this->resetForm();
    }

    public function resetForm(): void
    {
        $this->editing = null;
        $this->showForm = false;
        $this->form = ['name' => '', 'is_active' => true];
        $this->resetValidation();
    }

    public function startAdding(): void
    {
        $this->editing = null;
        $this->form = ['name' => '', 'is_active' => true];
        $this->resetValidation();
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $section = Section::findOrFail($id);

        $this->editing = $section->id;
        $this->form = ['name' => $section->name, 'is_active' => $section->is_active];
        $this->resetValidation();
        $this->showForm = true;
    }

    public function save(AcademicStructureService $structure): void
    {
        // A removed section does not hold its name against a new one.
        $unique = Rule::unique('sections', 'name')->ignore($this->editing)->whereNull('deleted_at');

        $this->validate(
            ['form.name' => ['required', 'string', 'max:10', $unique]],
            ['form.name.unique' => __('A section with that name already exists.')],
            ['form.name' => 'section name'],
        );

        $structure->saveSection(
            $this->form,
            $this->editing ? Section::findOrFail($this->editing) : null,
        );

        $this->resetForm();
        $this->toast(__('Section :name saved.', ['name' => $this->form['name']]));
    }

    public function delete(AcademicStructureService $structure): void
    {
        try {
            $section = Section::findOrFail($this->confirmingDelete);
            $structure->deleteSection($section);
            $this->toast(__('Section :name removed.', ['name' => $section->name]));
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());
        }

        $this->confirmingDelete = null;
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        return view('livewire.settings.section-master', [
            'sections' => Section::query()
                ->with('schoolClasses:id,code,name')
                ->withCount(['schoolClasses', 'enrollments'])
                ->orderBy('name')
                ->get(),
            'confirming' => $this->confirmingDelete ? Section::find($this->confirmingDelete) : null,
        ]);
    }
}
