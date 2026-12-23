<?php

namespace App\Livewire\Settings;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Section;
use App\Services\AcademicStructureService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\Gate;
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
        if ($this->denies($this->editing ? 'sections.manage:edit' : 'sections.manage:add')) {
            return;
        }

        // A removed section does not hold its name against a new one.
        $unique = Rule::unique('sections', 'name')->ignore($this->editing)->whereNull('deleted_at');

        $this->validate(
            ['form.name' => ['required', 'string', 'max:15', $unique]],
            ['form.name.unique' => __('A section with that name already exists.')],
            ['form.name' => __('section name')],
        );

        $structure->saveSection(
            $this->form,
            $this->editing ? Section::findOrFail($this->editing) : null,
        );

        $this->resetForm();
        $this->toast(__('Section :name saved.', ['name' => $this->form['name']]));
    }

    #[Can('sections.manage:delete')]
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
                // The classes running it in the session picked in the top bar.
                ->with(['schoolClasses' => fn ($q) => $q->select(['school_classes.id', 'school_classes.code', 'school_classes.name'])->wherePivot('is_active', true)])
                // This session's on-roll count (owner, 2026-11-24), the number
                // the dashboard and attendance quote.
                ->withCount(['schoolClasses' => fn ($q) => $q->where('school_class_section.is_active', true), 'enrollments' => fn ($q) => $q->onRoll(app(SchoolContext::class)->sessionId())])
                ->orderBy('name')
                ->get(),
            // The remove box counts every enrolment ever: any one of them
            // blocks Remove (AcademicStructureService::deleteSection).
            'confirming' => $this->confirmingDelete ? Section::query()->withCount('enrollments')->find($this->confirmingDelete) : null,
            'guides' => $this->guides(),
        ]);
    }

    /**
     * The "Show me how" walk-throughs: the page's, the section form's and the
     * remove box's. The list is cards on a phone and a table from md, so the
     * steps about a section's buttons point at the list as a whole. A step
     * about a button the role does not have is left out here.
     *
     * @return array<string, list<array{target?: string, title: string, body: string}>>
     */
    private function guides(): array
    {
        return [
            'page' => [
                ['title' => __('Sections'), 'body' => __('Sections are the groups inside a class, like A, B or Blue. There is one list for the whole school.')],
                ...(Gate::allows('sections.manage:add') ? [
                    ['target' => '[data-guide="new-section"]', 'title' => __('Add a section'), 'body' => __('Press New section. A form opens to type its name.')],
                ] : []),
                ['target' => '[data-guide="section-list"]', 'title' => __('Your sections'), 'body' => __('Each section shows the classes that run it, how many students are in it, and if it is Active.')],
                ...(Gate::allows('sections.manage:edit') ? [
                    ['target' => '[data-guide="section-list"]', 'title' => __('Edit a section'), 'body' => __('Press Edit to rename a section, or to make it inactive so new admissions do not get it.')],
                ] : []),
                ...(Gate::allows('sections.manage:delete') ? [
                    ['target' => '[data-guide="section-list"]', 'title' => __('Delete a section'), 'body' => __('Press Delete to remove a section that has no students. It is taken off every class.')],
                ] : []),
                ['target' => '[data-guide="classes-link"]', 'title' => __('Give sections to classes'), 'body' => __('Press Classes, click a class and tick the sections it runs. A new section is not used until a class has it.')],
                ['target' => '[data-guide="section-help"]', 'title' => __('Cannot delete a section?'), 'body' => __('A section with students in it cannot be removed. Edit it and untick Active, so it is not offered for new admissions.')],
            ],
            'form' => [
                ['target' => '[data-guide="sf-name"]', 'title' => __('Section name'), 'body' => __('Type a short name, like A, B or Blue.')],
                ['target' => '[data-guide="sf-active"]', 'title' => __('Active'), 'body' => __('Keep it ticked to offer the section for new admissions. Untick it to stop that. Students already in it stay.')],
                ['target' => '[data-guide="sf-save"]', 'title' => __('Save'), 'body' => __('Save section adds it to the list; Save changes keeps your edit. Cancel closes the form without saving.')],
            ],
            'delete' => [
                ['title' => __('Remove the section'), 'body' => __('The section is taken off the list and off every class that runs it.')],
                ['title' => __('Students in it?'), 'body' => __('A section with students in it cannot be removed. Edit it and untick Active instead.')],
                ['title' => __('Remove or go back'), 'body' => __('Press Remove section to remove it. Press Cancel to keep it.')],
            ],
        ];
    }
}
