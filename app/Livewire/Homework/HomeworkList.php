<?php

namespace App\Livewire\Homework;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Homework;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\HomeworkService;
use App\Support\Access\TeachingScope;
use App\Support\Context\SessionDates;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Homework (M06-01): a teacher sets it to a class-section they teach; a
 * parent reads what their children have been set.
 *
 * Thin by ADR-002. Who may see which homework, who may set it where, and
 * every rule about a title, a date, a link or a file are HomeworkService's
 * answers - the same ones /api/v1/homework gets. This screen holds the
 * filters and the form, and shows the list.
 *
 * "Done" is the parent's half: a parent marks a child's homework done here
 * or on the app (HomeworkService::markDone), and the teacher who set it is
 * told. Staff read "3 / 30" on the list and who it was in the side panel.
 */
class HomeworkList extends Component
{
    use InteractsWithToasts, WithFileUploads, WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public ?int $class = null;

    /** A section of the chosen class; none until a class is picked. */
    #[Url]
    public ?int $section = null;

    #[Url]
    public ?int $subject = null;

    /** A parent's one child; null for all of them. */
    #[Url(as: 'child')]
    public ?int $student = null;

    #[Url]
    public int $perPage = 15;

    /** The homework open in the side panel, in the URL so a link reopens it. */
    #[Url(as: 'homework')]
    public ?int $viewingId = null;

    /** The homework in the form: null closed, 0 while setting a new one. */
    public ?int $editingId = null;

    /** @var array<string, mixed> */
    public array $form = [];

    /** The file picked in the form, stored on Save. */
    public ?TemporaryUploadedFile $attachment = null;

    /** Homework waiting on the Remove dialog, which names it. */
    public ?int $confirmingId = null;

    /**
     * classOptions() for this request; never sent to the browser.
     *
     * @var list<array{id: int, name: string, code: string, sections: list<array{id: int, name: string}>, subjects: list<array{id: int, name: string}>}>|null
     */
    private ?array $classOptionsCache = null;

    public function mount(): void
    {
        abort_unless(auth()->check() && Gate::allows('homework.view'), 403);
    }

    public function updated(string $property): void
    {
        // A changed filter starts the list again, or page 4 of a 2-page
        // result shows an empty screen that looks like a bug.
        if (in_array($property, ['search', 'class', 'section', 'subject', 'student', 'perPage'], true)) {
            $this->resetPage();
        }
    }

    /** A new class starts with no section picked; a subject it lacks is dropped. */
    public function updatedClass(): void
    {
        $class = $this->classOption($this->class);
        $this->section = null;

        if ($this->subject && $class && ! collect($class['subjects'])->contains('id', $this->subject)) {
            $this->subject = null;
        }
    }

    /** The form's class changed: its sections and subjects come with it. */
    public function updatedForm(mixed $value, ?string $key = null): void
    {
        if (! in_array($key, ['school_class_id', 'section_id'], true)) {
            return;
        }

        // A new class always starts with no section picked.
        if ($key === 'school_class_id') {
            $this->form['section_id'] = null;
        }

        // A subject teacher's subjects differ from section to section.
        if (! empty($this->form['subject_id']) && ! array_key_exists((int) $this->form['subject_id'], $this->formSubjects())) {
            $this->form['subject_id'] = null;
        }
    }

    /** Checked as soon as it is picked, not only on Save. */
    public function updatedAttachment(): void
    {
        $this->validateOnly('attachment', $this->fileRules(), $this->fileMessages());
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'class', 'section', 'subject', 'student');
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->class || $this->section || $this->subject || $this->student;
    }

    // --------------------------------------------------------------- panel

    public function view(int $id): void
    {
        $this->editingId = null;
        $this->viewingId = $id;
    }

    #[Can('homework.view:add')]
    public function compose(): void
    {
        $this->viewingId = null;
        $this->editingId = 0;
        $this->attachment = null;
        $this->resetValidation();

        // The class and section the list is showing are the likeliest ones.
        $class = $this->classOption($this->class);
        $sections = collect($class['sections'] ?? []);
        $section = $this->section ?: ($sections->count() === 1 ? (int) $sections->first()['id'] : null);

        $this->form = [
            'school_class_id' => $class ? (int) $class['id'] : null,
            'section_id' => $class ? $section : null,
            'subject_id' => $class ? $this->subject : null,
            'title' => '',
            'description' => '',
            // Today, or the session's last day once the picked session is over.
            'assigned_on' => SessionDates::defaultDay()->toDateString(),
            'due_on' => '',
            'link_url' => '',
            'remove_attachment' => false,
        ];
    }

    #[Can('homework.view:edit')]
    public function edit(int $id, HomeworkService $homework): void
    {
        $item = $homework->query($this->user())->find($id);

        if (! $item) {
            $this->closePanel();

            return;
        }

        $this->viewingId = null;
        $this->editingId = $item->id;
        $this->attachment = null;
        $this->resetValidation();
        $this->form = [
            'school_class_id' => (int) $item->school_class_id,
            'section_id' => (int) $item->section_id,
            'subject_id' => $item->subject_id ? (int) $item->subject_id : null,
            'title' => $item->title,
            'description' => $item->description ?? '',
            'assigned_on' => $item->assigned_on?->toDateString() ?? '',
            'due_on' => $item->due_on?->toDateString() ?? '',
            'link_url' => $item->link_url ?? '',
            'remove_attachment' => false,
        ];
    }

    public function closePanel(): void
    {
        $this->viewingId = null;
        $this->editingId = null;
        $this->form = [];
        $this->attachment = null;
        $this->resetValidation();
    }

    /** Take the file off - on Save, so Cancel still keeps it. */
    public function toggleRemoveAttachment(): void
    {
        $this->form['remove_attachment'] = empty($this->form['remove_attachment']);
    }

    public function save(HomeworkService $homework): void
    {
        if ($this->editingId === null || $this->denies($this->editingId ? 'homework.view:edit' : 'homework.view:add')) {
            return;
        }

        $this->validate($this->fileRules(), $this->fileMessages());

        $existing = $this->editingId ? $homework->query($this->user())->find($this->editingId) : null;

        if ($this->editingId && ! $existing) {
            $this->toastError(__('This homework is no longer on the list.'));
            $this->closePanel();

            return;
        }

        try {
            $saved = $homework->save($this->user(), $this->form, $this->attachment, $existing);
        } catch (DomainRefusal $refusal) {
            // A refusal about one box is shown under that box; anything else
            // is a toast, since there is no box to point at.
            if ($refusal->field) {
                $this->addError($refusal->field === 'attachment' ? 'attachment' : 'form.'.$refusal->field, $refusal->getMessage());
            } else {
                $this->toastError($refusal->getMessage());
            }

            return;
        }

        $this->closePanel();
        $this->toast($existing
            ? __('Homework changed.')
            : __('Homework set for :class. Parents see it on the app.', ['class' => $saved->classLabel()]));
    }

    // ---------------------------------------------------------------- done

    /** A parent: this child has done it and handed it in. */
    public function markDone(int $homeworkId, int $studentId, HomeworkService $homework): void
    {
        $this->changeDone($homeworkId, $studentId, $homework, true);
    }

    /** A parent: that was a wrong tap - not done after all. */
    public function undoDone(int $homeworkId, int $studentId, HomeworkService $homework): void
    {
        $this->changeDone($homeworkId, $studentId, $homework, false);
    }

    private function changeDone(int $homeworkId, int $studentId, HomeworkService $homework, bool $done): void
    {
        // Only homework this person can see, and only a child on the roll -
        // an id from the page is never trusted as a key.
        $item = $homework->query($this->user())->find($homeworkId);
        $child = Student::query()->find($studentId);

        if (! $item || ! $child) {
            $this->toastError(__('This homework is no longer on the list.'));

            return;
        }

        try {
            $done
                ? $homework->markDone($this->user(), $item, $child)
                : $homework->undoDone($this->user(), $item, $child);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast($done
            ? __('Marked done for :name. :teacher is told.', ['name' => $child->first_name, 'teacher' => $item->createdBy?->name ?? __('The teacher')])
            : __('Marked not done for :name.', ['name' => $child->first_name]));
    }

    // -------------------------------------------------------------- remove

    public function confirmRemove(int $id): void
    {
        // Removing from inside the panel: the panel goes, the dialog stays.
        $this->viewingId = null;
        $this->editingId = null;
        $this->confirmingId = $id;
    }

    public function cancelRemove(): void
    {
        $this->confirmingId = null;
    }

    #[Can('homework.view:delete')]
    public function remove(HomeworkService $homework): void
    {
        $item = $this->confirmingId ? $homework->query($this->user())->find($this->confirmingId) : null;
        $this->confirmingId = null;

        if (! $item) {
            return;
        }

        try {
            $homework->delete($this->user(), $item);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast(__('“:title” removed.', ['title' => $item->title]));
    }

    // ------------------------------------------------------------- helpers

    private function user(): User
    {
        /** @var User */
        return auth()->user();
    }

    private function isParent(): bool
    {
        return app(TeachingScope::class)->isParent($this->user());
    }

    /**
     * What this person may set homework to - memoised for the request, since
     * the filters, the form and the hooks all read it.
     *
     * @return list<array{id: int, name: string, code: string, sections: list<array{id: int, name: string}>, subjects: list<array{id: int, name: string}>}>
     */
    private function classOptions(): array
    {
        return $this->classOptionsCache ??= app(HomeworkService::class)->classOptions($this->user());
    }

    /** @return array{id: int, name: string, code: string, sections: list<array{id: int, name: string}>, subjects: list<array{id: int, name: string}>}|null */
    private function classOption(?int $id): ?array
    {
        return $id ? collect($this->classOptions())->firstWhere('id', $id) : null;
    }

    /**
     * The subjects a filter or the form offers: the chosen class's, or every
     * class's together before one is chosen.
     *
     * @return array<int, string>
     */
    private function subjectsFor(?int $classId): array
    {
        $class = $this->classOption($classId);

        /** @var Collection<int, array{id: int, name: string}> $subjects */
        $subjects = $class
            ? collect($class['subjects'])
            : collect($this->classOptions())->flatMap(fn ($c) => $c['subjects'])->unique('id')->sortBy('name');

        return $this->subjectLabels($subjects);
    }

    /**
     * Each subject as the dropdown reads it: "English (ENG · Theory)".
     *
     * @param  Collection<int, array{id: int, name: string}>  $subjects
     * @return array<int, string>
     */
    private function subjectLabels(Collection $subjects): array
    {
        $models = Subject::query()->whereKey($subjects->pluck('id'))->get()->keyBy('id');

        return $subjects->mapWithKeys(fn ($s) => [$s['id'] => $models->get($s['id'])?->fullLabel() ?? $s['name']])->all();
    }

    /**
     * The subjects the form offers: the chosen section's - a subject teacher
     * gets only what they teach there - or the class's before a section is
     * chosen.
     *
     * @return array<int, string>
     */
    private function formSubjects(): array
    {
        $classId = (int) ($this->form['school_class_id'] ?? 0);

        if ($classId === 0) {
            return [];
        }

        $section = collect($this->classOption($classId)['sections'] ?? [])->firstWhere('id', (int) ($this->form['section_id'] ?? 0));

        return $section
            ? $this->subjectLabels(collect($section['subjects']))
            : $this->subjectsFor($classId);
    }

    /** @return array<int, string> */
    private function sectionsFor(?int $classId): array
    {
        return collect($this->classOption($classId)['sections'] ?? [])
            ->mapWithKeys(fn ($s) => [$s['id'] => $s['name']])
            ->all();
    }

    /** @return array<string, list<string>> */
    private function fileRules(): array
    {
        return ['attachment' => ['nullable', 'file', 'mimes:pdf,doc,docx', 'max:'.Homework::MAX_ATTACHMENT_KB]];
    }

    /** @return array<string, string> */
    private function fileMessages(): array
    {
        return [
            'attachment.mimes' => __('Attach a PDF or a Word file.'),
            'attachment.max' => __('The file is larger than :size MB.', ['size' => Homework::MAX_ATTACHMENT_KB / 1024]),
        ];
    }

    #[Layout('components.layouts.app')]
    public function render(HomeworkService $homework)
    {
        $user = $this->user();
        $isParent = $this->isParent();

        $items = $homework->query($user, [
            'school_class_id' => $isParent ? null : $this->class,
            'section_id' => $isParent ? null : $this->section,
            'subject_id' => $isParent ? null : $this->subject,
            'student_id' => $isParent ? $this->student : null,
            'search' => $this->search,
        ])->paginate($this->perPage);

        // Visible only if the service lets this person see it: a stale or
        // hand-typed ?homework= opens nothing rather than somebody else's.
        $viewing = $this->viewingId ? $homework->query($user)->find($this->viewingId) : null;
        $editing = $this->editingId ? $homework->query($user)->find($this->editingId) : null;
        $confirming = $this->confirmingId ? $homework->query($user)->find($this->confirmingId) : null;

        // Signed, short-lived addresses for the files on this page only.
        $files = collect($items->items())
            ->when($viewing, fn ($c) => $c->push($viewing))
            ->when($editing, fn ($c) => $c->push($editing))
            ->filter(fn (Homework $h) => $h->hasAttachment())
            ->mapWithKeys(fn (Homework $h) => [$h->id => $homework->attachmentUrl($h)])
            ->all();

        $classes = collect($this->classOptions())->mapWithKeys(fn ($c) => [$c['id'] => $c['name']])->all();

        // Staff reading one homework see who in the section has done it.
        $doneList = null;

        if ($viewing && ! $isParent) {
            try {
                $doneList = $homework->doneList($user, $viewing);
            } catch (DomainRefusal) {
                $doneList = null;
            }
        }

        return view('livewire.homework.homework-list', [
            'items' => $items,
            'files' => $files,
            'isParent' => $isParent,
            'children' => $homework->children($user),
            'classes' => $classes,
            'sections' => $this->sectionsFor($this->class),
            'subjects' => $this->subjectsFor($this->class),
            'formSections' => $this->sectionsFor(isset($this->form['school_class_id']) ? (int) $this->form['school_class_id'] : null),
            'formSubjects' => $this->formSubjects(),
            'viewing' => $viewing,
            'editing' => $editing,
            'confirming' => $confirming,
            'doneList' => $doneList,
            'guide' => $this->guideSteps($isParent),
            // The panels' and the remove box's own walk-throughs, while open.
            'formGuide' => $this->editingId !== null ? $this->formGuideSteps($this->editingId !== 0) : [],
            'viewGuide' => $viewing ? $this->viewGuideSteps($isParent) : [],
            'removeGuide' => $confirming ? $this->removeGuideSteps() : [],
        ])->title(__('Homework'));
    }

    /**
     * The "Show me how" walk-through: a parent's, or the staff one. Assign
     * homework and the row menu are only there for roles that may add or
     * change homework, the child buttons only for a parent of two or more,
     * and the row balloons only with homework on the list; a balloon whose
     * thing is not on screen is skipped.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(bool $isParent): array
    {
        if ($isParent) {
            return [
                [
                    'title' => __("Your children's homework"),
                    'body' => __('This page shows the homework the school has set for your children, newest first.'),
                ],
                [
                    'target' => '[data-guide="child"]',
                    'title' => __('Pick a child'),
                    'body' => __("Press a child's name to see only their homework. All children shows everyone's again."),
                ],
                [
                    'target' => '[data-guide="homework-row"]',
                    'title' => __('Read the homework'),
                    'body' => __('Press a homework to read what to do. Any file or link from the teacher opens from there.'),
                ],
                [
                    'target' => '[data-guide="done"]',
                    'title' => __('Tell the teacher it is done'),
                    'body' => __('When your child has done it and handed it in, mark it as done here. The teacher is told.'),
                ],
            ];
        }

        return array_values(array_filter([
            [
                'target' => '[data-guide="filters"]',
                'title' => __('Pick a class'),
                'body' => __('Choose a Class, then a Section and a Subject, to see only that homework. Search finds a title. Clear shows all the homework again.'),
            ],
            Gate::allows('homework.view:add') ? [
                'target' => '[data-guide="assign"]',
                'title' => __('Set new homework'),
                'body' => __('Press Assign homework. Pick the class, section and subject, write what to do, and save. Parents see it on the app.'),
            ] : null,
            [
                'target' => '[data-guide="homework-row"]',
                'title' => __('Open a homework'),
                'body' => __('Click a row to read it and see which children have done it. A file or a link under Material opens in a new tab.'),
            ],
            [
                'target' => '[data-guide="done"]',
                'title' => __('Who has done it'),
                'body' => __('Done shows how many children were marked as done by their parents, out of the whole section.'),
            ],
            Gate::allows('homework.view:edit') || Gate::allows('homework.view:delete') ? [
                'target' => '[data-guide="row-actions"]',
                'title' => __('Change or remove'),
                'body' => match (true) {
                    Gate::allows('homework.view:edit') && Gate::allows('homework.view:delete') => __('Edit in Actions opens the homework to change it. Remove takes it away from the class and its parents, after asking you.'),
                    Gate::allows('homework.view:edit') => __('Edit in Actions opens the homework to change it.'),
                    default => __('Remove in Actions takes the homework away from the class and its parents, after asking you.'),
                },
            ] : null,
        ]));
    }

    /**
     * The walk-through of the panel that sets or changes homework. The form
     * only opens for somebody who may save it.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function formGuideSteps(bool $changing): array
    {
        return array_values(array_filter([
            [
                'target' => '[data-guide="hw-who"]',
                'title' => __('Who it is for'),
                'body' => __('Pick the Class, then the Section. A Subject is not a must.'),
            ],
            [
                'target' => '[data-guide="hw-what"]',
                'title' => __('Homework details'),
                'body' => __('Give it a clear title, like "Chapter 4, exercise 2". Write the questions or pages below, and the date it is due.'),
            ],
            [
                'target' => '[data-guide="hw-material"]',
                'title' => __('A file or a link'),
                'body' => __('Add a link, a PDF or Word file, both, or neither. Parents open them from the app.'),
            ],
            [
                'target' => '[data-guide="hw-save"]',
                'title' => $changing ? __('Save changes') : __('Assign homework'),
                'body' => $changing
                    ? __('Save changes keeps what you changed. Parents see the new version. Cancel closes the panel without saving.')
                    : __('Press Assign homework to save it. The parents of that section see it on the app at once. Cancel closes the panel without saving.'),
            ],
            $changing && Gate::allows('homework.view:delete') ? [
                'target' => '[data-guide="hw-remove"]',
                'title' => __('Remove homework'),
                'body' => __('Takes the homework away from the class and its parents. It asks you first.'),
            ] : null,
        ]));
    }

    /**
     * The walk-through of the panel that shows one homework: a parent's, or
     * the staff one with only the buttons they have.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function viewGuideSteps(bool $isParent): array
    {
        if ($isParent) {
            return [
                [
                    'target' => '[data-guide="hw-view-what"]',
                    'title' => __('Homework details'),
                    'body' => __('Here is what the teacher wants done, and by when.'),
                ],
                [
                    'target' => '[data-guide="hw-view-material"]',
                    'title' => __('A file or a link'),
                    'body' => __('Press it to open the file or the link from the teacher.'),
                ],
                [
                    'target' => '[data-guide="hw-view-done"]',
                    'title' => __('Tell the teacher it is done'),
                    'body' => __('Once your child has done it and handed it in, mark it here. Undo takes the mark back.'),
                ],
            ];
        }

        return array_values(array_filter([
            [
                'target' => '[data-guide="hw-view-what"]',
                'title' => __('Homework details'),
                'body' => __('What the class was asked to do, as the parents see it.'),
            ],
            [
                'target' => '[data-guide="hw-view-material"]',
                'title' => __('A file or a link'),
                'body' => __('Press it to open the file or the link, as a parent would.'),
            ],
            [
                'target' => '[data-guide="hw-view-who"]',
                'title' => __('Who has done it'),
                'body' => __('Every child of the section by roll number. Done means a parent has marked it finished.'),
            ],
            Gate::allows('homework.view:edit') ? [
                'target' => '[data-guide="hw-view-edit"]',
                'title' => __('Change it'),
                'body' => __('Edit opens the form to change this homework.'),
            ] : null,
            Gate::allows('homework.view:delete') ? [
                'target' => '[data-guide="hw-view-remove"]',
                'title' => __('Remove homework'),
                'body' => __('Takes the homework away from the class and its parents. It asks you first.'),
            ] : null,
        ]));
    }

    /**
     * The walk-through of the box that asks before homework is removed.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function removeGuideSteps(): array
    {
        return [
            [
                'title' => __('Remove this homework'),
                'body' => __('The class and its parents stop seeing it. The record and its file are kept, not erased.'),
            ],
            [
                'title' => __('Do it, or cancel'),
                'body' => __('Press Remove homework to take it away. Cancel closes the box and changes nothing.'),
            ],
            [
                'title' => __('After it is removed'),
                'body' => __('The homework goes from this list and from the parents app.'),
            ],
        ];
    }
}
