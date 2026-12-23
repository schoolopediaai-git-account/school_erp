<?php

namespace App\Livewire\Settings;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Services\AcademicStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Gate;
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
 *
 * The ticks and seats belong to the session picked in the top bar
 * (sections-per-session-plan.md); a closed session's are only shown.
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
        if ($this->denies($this->editingClass ? 'classes.manage:edit' : 'classes.manage:add')) {
            return;
        }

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

    #[Can('classes.manage:delete')]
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

    #[Can('classes.manage:edit')]
    public function toggleSection(int $sectionId, AcademicStructureService $structure): void
    {
        $class = SchoolClass::findOrFail($this->selected);
        $section = Section::findOrFail($sectionId);
        $this->assignmentRevision++;

        if ($this->sessionClosed()) {
            $this->toastError(__('This session is closed; its sections are not changed.'));

            return;
        }

        $wasAssigned = $class->sections()->wherePivot('is_active', true)->where('sections.id', $sectionId)->exists();

        try {
            if ($wasAssigned) {
                $droppedSubjects = $structure->detachSection($class, $section);
                $this->toast(__('Section :section removed from :class.', [
                    'section' => $section->name,
                    'class' => $class->name,
                ]).($droppedSubjects === [] ? '' : ' '.__(':subjects taught only in that section, so taken off :class too.', [
                    'subjects' => implode(', ', $droppedSubjects),
                    'class' => $class->name,
                ])));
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

    #[Can('classes.manage:edit')]
    public function setCapacity(int $sectionId, ?string $capacity, AcademicStructureService $structure): void
    {
        $class = SchoolClass::findOrFail($this->selected);
        $section = Section::findOrFail($sectionId);
        $seats = $capacity === '' || $capacity === null ? null : (int) $capacity;

        if ($this->sessionClosed()) {
            $this->toastError(__('This session is closed; its sections are not changed.'));

            return;
        }

        $structure->setSectionCapacity($class, $section, $seats);

        $this->toast($seats === null
            ? __('Seat limit cleared for :class section :section.', ['class' => $class->name, 'section' => $section->name])
            : __(':class section :section set to :seats seats.', ['class' => $class->name, 'section' => $section->name, 'seats' => $seats]));
    }

    /** A closed session's sections are only shown. */
    private function sessionClosed(): bool
    {
        return (bool) app(SchoolContext::class)->session()?->isClosed();
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $selectedClass = $this->selected
            ? SchoolClass::query()->with('sections')->find($this->selected)
            : null;

        return view('livewire.settings.class-master', [
            // This session's on-roll count (owner, 2026-11-24), the number the
            // dashboard and attendance quote - not every enrolment ever.
            // Remove still refuses on any enrolment (AcademicStructureService).
            'classes' => SchoolClass::query()
                ->withCount(['enrollments' => fn ($q) => $q->onRoll(app(SchoolContext::class)->sessionId())])
                ->ordered()
                ->get(),
            'sections' => Section::query()->orderBy('name')->get(),
            'selectedClass' => $selectedClass,
            // Ticked: the sections the class runs in the session picked in the
            // top bar (a row kept switched off only for old records is not).
            'assigned' => $selectedClass?->sections->where('pivot.is_active', true)->keyBy('id') ?? collect(),
            'sessionName' => app(SchoolContext::class)->session()?->name,
            'sessionClosed' => $this->sessionClosed(),
            'streams' => app(LookupCatalogue::class)->options('stream'),
            'guides' => $this->guides(),
        ]);
    }

    /**
     * The "Show me how" walk-throughs: the page's, the class form's and the
     * remove box's. The list is cards on a phone and a table from xl, so the
     * steps about a class's buttons point at the list as a whole. A step
     * about a button the role does not have is left out here.
     *
     * @return array<string, list<array{target?: string, title: string, body: string}>>
     */
    private function guides(): array
    {
        return [
            'page' => [
                ['title' => __('Classes'), 'body' => __('This is the list of classes the school teaches, like Nursery to Class XII. Each class can have sections, like A and B.')],
                ...(Gate::allows('classes.manage:add') ? [
                    ['target' => '[data-guide="new-class"]', 'title' => __('Add a class'), 'body' => __('Press New class. A form opens to type its Code, Name and Order.')],
                ] : []),
                ['target' => '[data-guide="class-list"]', 'title' => __('Pick a class'), 'body' => __('Click a class, or press Sections on a phone, to see the sections it runs.')],
                ['target' => '[data-guide="class-list"]', 'title' => __('Tick its sections'), 'body' => __('Tick each section the class runs and type its Seats. Only ticked sections are offered when you admit a student. A section with students in it cannot be unticked.')],
                ...(Gate::allows('classes.manage:edit') ? [
                    ['target' => '[data-guide="class-list"]', 'title' => __('Edit a class'), 'body' => __('Press Edit to change a class’s code, name or order. A new name shows everywhere at once.')],
                ] : []),
                ...(Gate::allows('classes.manage:delete') ? [
                    ['target' => '[data-guide="class-list"]', 'title' => __('Delete a class'), 'body' => __('Press Delete to remove a class. A class with students in it cannot be removed.')],
                ] : []),
                ['target' => '[data-guide="sections-link"]', 'title' => __('Need a new section?'), 'body' => __('Press Sections to add a section like A or B. Then come back here and tick it.')],
            ],
            'form' => [
                ['target' => '[data-guide="cf-code"]', 'title' => __('Code'), 'body' => __('A short code printed on marksheets, like VI or XII.')],
                ['target' => '[data-guide="cf-name"]', 'title' => __('Name'), 'body' => __('The full name, like Class VI. It shows on every screen.')],
                ['target' => '[data-guide="cf-order"]', 'title' => __('Order'), 'body' => __('A number for the teaching order. A smaller number comes first: Nursery 10, Class I 40.')],
                ['target' => '[data-guide="cf-stream"]', 'title' => __('Stream'), 'body' => __('Only for Classes XI and XII, like Science or Commerce. Leave it on No stream for the others.')],
                ['target' => '[data-guide="cf-save"]', 'title' => __('Save'), 'body' => __('Save class adds it to the list; Save changes keeps your edit. Cancel closes the form without saving.')],
            ],
            'delete' => [
                ['title' => __('Remove the class'), 'body' => __('The class is taken off the list.')],
                ['title' => __('Students in it?'), 'body' => __('A class with students in it cannot be removed. Mark it inactive instead.')],
                ['title' => __('Remove or go back'), 'body' => __('Press Remove class to remove it. Press Cancel to keep it.')],
            ],
        ];
    }
}
