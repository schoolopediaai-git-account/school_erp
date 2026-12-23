<?php

namespace App\Livewire\Academics;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Subject;
use App\Services\AcademicStructureService;
use App\Services\TeacherAssignmentService;
use App\Services\TimetableSetupService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Academics -> Class teachers: one section at a time, its class teacher and
 * who teaches each of its subjects. The one place in the ERP these are set;
 * the timetable, marks entry and a teacher's own view read them.
 *
 * Pick the class and the section (two dropdowns, or the list of every
 * section with what it still lacks), then a teacher for each row. The
 * dropdowns only pick; Save writes the whole section in one go (owner,
 * 2026-11-21). Leaving a section with picks not saved asks first.
 * "Same for every section" and "Copy to the other sections" do a class with
 * four sections in one go, from what is saved.
 *
 * Thin (ADR-002): TeacherAssignmentService reads and writes.
 */
class ClassTeachers extends Component
{
    use InteractsWithToasts;

    #[Url]
    public ?int $class = null;

    /** 0 for a class without sections. */
    #[Url]
    public ?int $section = null;

    /** The pickers, as the page binds them: '' or a staff id. Saved only by save(). */
    public string $classTeacher = '';

    /** @var array<int|string, string> subject id => staff id */
    public array $teacherOf = [];

    /** What is saved for the section open, to tell what the pickers changed. */
    #[Locked]
    public string $savedClassTeacher = '';

    /** @var array<int|string, string> subject id => staff id, as saved */
    #[Locked]
    public array $savedTeacherOf = [];

    /** The section the pickers belong to; the dropdowns go back to it while asking. */
    #[Locked]
    public ?int $loadedClass = null;

    #[Locked]
    public ?int $loadedSection = null;

    /**
     * Where somebody asked to go with picks not saved: the page asks before
     * throwing them away.
     *
     * @var array{class: ?int, section: ?int}|null
     */
    #[Locked]
    public ?array $leaveTo = null;

    /**
     * A teacher picked as class teacher who already looks after another
     * section: Save asks before giving them this one too (owner, 2026-10-16).
     */
    #[Locked]
    public ?int $askClassTeacher = null;

    /** Settings: how many sections one teacher may be class teacher of. */
    public bool $limitOpen = false;

    public string $limit = '';

    public function mount(TeacherAssignmentService $assign): void
    {
        abort_unless(Gate::allows('academics.teachers'), 403);

        $overview = $assign->overview();
        $here = $overview->first(fn ($r) => $r['class']->id === $this->class && $r['key'] === (int) $this->section)
            ?? $overview->first(fn ($r) => $r['class']->id === $this->class);

        // Without a section asked for: the first one that still needs somebody.
        $here ??= $overview->first(fn ($r) => $r['missing'] > 0 || ! $r['class_teacher']) ?? $overview->first();
        $this->class = $here['class']->id ?? null;
        $this->section = $here['key'] ?? null;
        $this->load($assign);
    }

    /**
     * Another class starts with no section picked; the sheet waits for one.
     * A class without sections opens at once (its key is 0). The dropdown
     * stays where it was until the move is allowed.
     */
    public function updatedClass(TeacherAssignmentService $assign): void
    {
        $noSections = $this->class && ! app(ClassSectionOptions::class)->sections($this->class);
        $to = ['class' => $this->class, 'section' => $noSections ? 0 : null];

        $this->class = $this->loadedClass;
        $this->section = $this->loadedSection;
        $this->go($to, $assign);
    }

    public function updatedSection(TeacherAssignmentService $assign): void
    {
        $to = ['class' => $this->class, 'section' => $this->section];

        $this->section = $this->loadedSection;
        $this->go($to, $assign);
    }

    public function open(int $classId, int $sectionKey, TeacherAssignmentService $assign): void
    {
        $this->go(['class' => $classId, 'section' => $sectionKey], $assign);
    }

    /** The next section of the school that still needs somebody. */
    public function nextSection(TeacherAssignmentService $assign): void
    {
        $overview = $assign->overview()->values();
        $at = $overview->search(fn ($r) => $r['class']->id === $this->class && $r['key'] === (int) $this->section);
        $after = $at === false ? $overview : $overview->slice($at + 1)->concat($overview->take($at));
        $next = $after->first(fn ($r) => $r['missing'] > 0 || ! $r['class_teacher']);

        if ($next) {
            $this->go(['class' => $next['class']->id, 'section' => $next['key']], $assign);
        }
    }

    /** The yes to "leave without saving?": the picks are thrown away. */
    public function discardAndLeave(TeacherAssignmentService $assign): void
    {
        $to = $this->leaveTo;

        if ($to === null) {
            return;
        }

        $this->class = $to['class'];
        $this->section = $to['section'];
        $this->load($assign);
    }

    public function stay(): void
    {
        $this->leaveTo = null;
    }

    /** How many pickers differ from what is saved. */
    public function unsaved(): int
    {
        $changed = $this->classTeacher !== $this->savedClassTeacher ? 1 : 0;

        foreach ($this->savedTeacherOf as $subjectId => $saved) {
            $changed += (string) ($this->teacherOf[$subjectId] ?? '') !== $saved ? 1 : 0;
        }

        return $changed;
    }

    /**
     * Save: the class teacher and every subject teacher of the section, in
     * one go. A class teacher who already looks after another section (and
     * may take one more) is asked about first; at the limit the service says
     * why not and nothing is saved.
     */
    public function save(TeacherAssignmentService $assign): void
    {
        if ($this->refused() || ! $this->sheetOpen()) {
            return;
        }

        if ($this->unsaved() === 0) {
            $this->toastInfo(__('Nothing has changed.'));

            return;
        }

        if ($this->classTeacher !== '' && $this->classTeacher !== $this->savedClassTeacher) {
            $staff = Staff::findOrFail((int) $this->classTeacher);
            $elsewhere = $assign->classTeacherElsewhere($staff, $this->schoolClass(), $this->sectionModel());

            if ($elsewhere->isNotEmpty() && $elsewhere->count() < $this->classTeacherLimit()) {
                $this->askClassTeacher = $staff->id;

                return;
            }
        }

        $this->persist($assign);
    }

    /** The yes to "already class teacher of ... - this one too?": saves the section. */
    public function confirmClassTeacher(TeacherAssignmentService $assign): void
    {
        $id = $this->askClassTeacher;
        $this->askClassTeacher = null;

        if ($id === null || (string) $id !== $this->classTeacher || $this->refused() || ! $this->sheetOpen()) {
            return;
        }

        $this->persist($assign);
    }

    /** No: the class teacher goes back to the saved one; the other picks stay, not saved. */
    public function cancelClassTeacher(): void
    {
        $this->askClassTeacher = null;
        $this->classTeacher = $this->savedClassTeacher;
    }

    /** Settings: the limit, as saved. */
    public function openLimit(): void
    {
        if ($this->denies('academics.teachers:edit')) {
            return;
        }

        $this->limit = (string) $this->classTeacherLimit();
        $this->resetErrorBag('limit');
        $this->limitOpen = true;
    }

    public function closeLimit(): void
    {
        $this->limitOpen = false;
        $this->resetErrorBag('limit');
    }

    /**
     * How many sections one teacher may be class teacher of - the admin's or
     * principal's call (Edit on this page). Lowering it takes nobody off a
     * section; it stops new ones past the limit.
     */
    public function saveLimit(): void
    {
        if ($this->denies('academics.teachers:edit')) {
            return;
        }

        $this->validate([
            'limit' => ['required', 'integer', 'min:1', 'max:'.School::MAX_CLASS_TEACHER_LIMIT],
        ], [], ['limit' => __('number of sections')]);

        $school = app(SchoolContext::class)->school();
        abort_if($school === null, 404);

        $school->update(['class_teacher_limit' => (int) $this->limit]);
        app(SchoolContext::class)->forget();

        $this->limitOpen = false;
        $this->toast((int) $this->limit === 1
            ? __('One teacher can now be class teacher of 1 section.')
            : __('One teacher can now be class teacher of up to :count sections.', ['count' => (int) $this->limit]));
    }

    private function classTeacherLimit(): int
    {
        return app(SchoolContext::class)->school()?->classTeacherLimit() ?? School::DEFAULT_CLASS_TEACHER_LIMIT;
    }

    /** This section's teacher of one subject, or of every subject, in every section. */
    public function spread(?int $subjectId, TeacherAssignmentService $assign): void
    {
        if ($this->refused()) {
            return;
        }

        // Copying takes what is saved; picks not saved would be left behind.
        if ($this->unsaved() > 0) {
            $this->toastError(__('Save the changes first, then copy them.'));

            return;
        }

        $subject = $subjectId ? $this->subject($subjectId) : null;

        try {
            $changed = $assign->spread($this->schoolClass(), $this->sectionModel(), $subject);
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast($changed
            ? trans_choice('{1}1 teacher given to the other sections.|[2,*]:count teachers given to the other sections.', $changed, ['count' => $changed])
            : __('The other sections have the same teachers already.'));
    }

    /**
     * A subject dragged to a new place: the class's order on this page, in
     * every section. Saved at once; teachers picked and not saved stay.
     *
     * @param  list<int|string>  $ids
     */
    public function arrangeSubjects(array $ids, TeacherAssignmentService $assign): void
    {
        if ($this->refused() || ! $this->sheetOpen()) {
            return;
        }

        $assign->arrange($this->schoolClass(), array_map('intval', array_filter($ids, 'is_numeric')));
        $this->toast(__('Subject order saved.'));
    }

    /** One place up (-1) or down (1), for the keyboard. */
    public function moveSubject(int $id, int $by, TeacherAssignmentService $assign): void
    {
        if ($this->refused() || ! $this->sheetOpen()) {
            return;
        }

        $ids = $assign->sheet($this->schoolClass(), $this->sectionModel())['subjects']->map(fn ($row) => $row['subject']->id)->all();
        $from = array_search($id, $ids, true);
        $to = $from === false ? null : $from + ($by < 0 ? -1 : 1);

        if ($to === null || ! isset($ids[$to])) {
            return;
        }

        [$ids[$from], $ids[$to]] = [$ids[$to], $ids[$from]];
        $this->arrangeSubjects($ids, $assign);
    }

    /** Read-only without Edit, and in a closed session. */
    public function readOnly(): bool
    {
        return ! Gate::allows('academics.teachers:edit')
            || (bool) app(SchoolContext::class)->session()?->isClosed();
    }

    private function refused(): bool
    {
        if ($this->denies('academics.teachers:edit')) {
            return true;
        }

        if ($this->readOnly()) {
            $this->toastError(__('This session is closed; its teachers are not changed.'));

            return true;
        }

        return false;
    }

    /** The picks that differ from what is saved, written in one go. */
    private function persist(TeacherAssignmentService $assign): void
    {
        $changes = ['subjects' => []];

        if ($this->classTeacher !== $this->savedClassTeacher) {
            $changes['class_teacher'] = $this->classTeacher === '' ? null : Staff::findOrFail((int) $this->classTeacher);
        }

        foreach ($this->savedTeacherOf as $subjectId => $saved) {
            $picked = (string) ($this->teacherOf[$subjectId] ?? '');

            if ($picked !== $saved) {
                $changes['subjects'][] = [$this->subject((int) $subjectId), $picked === '' ? null : Staff::findOrFail((int) $picked)];
            }
        }

        try {
            $assign->saveSheet($this->schoolClass(), $this->sectionModel(), $changes);
        } catch (DomainRefusal|RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $label = $this->label();
        $this->load($assign);
        $this->toast(__('Teachers of :section saved.', ['section' => $label]));
    }

    /**
     * Open a section - unless picks not saved would be lost on the way; then
     * the page asks first.
     *
     * @param  array{class: ?int, section: ?int}  $to
     */
    private function go(array $to, TeacherAssignmentService $assign): void
    {
        if ($to['class'] === $this->loadedClass && $to['section'] === $this->loadedSection) {
            return;
        }

        if ($this->unsaved() > 0) {
            $this->leaveTo = $to;

            return;
        }

        $this->class = $to['class'];
        $this->section = $to['section'];
        $this->load($assign);
    }

    /** The pickers read back from what is saved for the section open. */
    private function load(TeacherAssignmentService $assign): void
    {
        $this->askClassTeacher = null;
        $this->leaveTo = null;
        $this->resetErrorBag();

        $class = $this->class ? SchoolClass::find($this->class) : null;
        $here = $class && $this->section !== null
            ? $assign->overview()->first(fn ($r) => $r['class']->id === $class->id && $r['key'] === (int) $this->section)
            : null;
        $sheet = $here ? $assign->sheet($class, $here['section']) : null;

        $this->savedClassTeacher = (string) ($sheet['class_teacher']?->id ?? '');
        $this->savedTeacherOf = $sheet
            ? $sheet['subjects']->mapWithKeys(fn ($row) => [$row['subject']->id => (string) ($row['teacher']?->id ?? '')])->all()
            : [];
        $this->classTeacher = $this->savedClassTeacher;
        $this->teacherOf = $this->savedTeacherOf;
        $this->loadedClass = $this->class;
        $this->loadedSection = $this->section;
    }

    /** A section is open and the pickers are its own. */
    private function sheetOpen(): bool
    {
        return $this->class !== null && $this->section !== null
            && $this->class === $this->loadedClass && $this->section === $this->loadedSection;
    }

    private function schoolClass(): SchoolClass
    {
        return SchoolClass::findOrFail($this->class);
    }

    /** The section open - one of this class's live sections, or none for a class without them. */
    private function sectionModel(): ?Section
    {
        if (! $this->section) {
            abort_unless($this->schoolClass()->sections()->wherePivot('is_active', true)->doesntExist(), 404);

            return null;
        }

        return $this->schoolClass()->sections()->wherePivot('is_active', true)->whereKey($this->section)->firstOrFail();
    }

    /** A subject of this class taught in the open section, never another. */
    private function subject(int $id): Subject
    {
        $subject = $this->schoolClass()->subjects()->wherePivot('is_active', true)->whereKey($id)->firstOrFail();
        $section = $this->sectionModel();

        abort_if($section !== null && ! app(AcademicStructureService::class)->teaches((int) $this->class, $section->id, $subject->id), 404);

        return $subject;
    }

    private function label(): string
    {
        $class = $this->schoolClass();
        $section = $this->sectionModel();

        return $section ? $class->name.' '.$section->name : $class->name;
    }

    #[Layout('components.layouts.app')]
    public function render(TeacherAssignmentService $assign, TimetableSetupService $setup)
    {
        $overview = $assign->overview();
        $class = $this->class ? SchoolClass::find($this->class) : null;
        $sections = $overview->filter(fn ($r) => $r['class']->id === $this->class)->values();
        $here = $this->section === null ? null : $sections->firstWhere('key', (int) $this->section);
        $sheet = $class && $here ? $assign->sheet($class, $here['section']) : null;

        return view('livewire.academics.class-teachers', [
            'overview' => $overview,
            // The classes the overview carries (the running ones), and the
            // chosen class's sections.
            'classes' => array_intersect_key(
                app(ClassSectionOptions::class)->classes(),
                $overview->mapWithKeys(fn ($r) => [$r['class']->id => true])->all(),
            ),
            'sectionOptions' => app(ClassSectionOptions::class)->sections($this->class),
            'sections' => $sections,
            'here' => $here,
            'sheet' => $sheet,
            'teachers' => $setup->teachingStaff(),
            'classTeacherOf' => $assign->classTeacherOf(),
            'classTeacherLimit' => $this->classTeacherLimit(),
            'asking' => $this->asking($assign),
            'canEditLimit' => Gate::allows('academics.teachers:edit'),
            'readOnly' => $this->readOnly(),
            'unsaved' => $sheet ? $this->unsaved() : 0,
            'leaving' => $this->leaveTo !== null,
            'done' => $overview->filter(fn ($r) => $r['missing'] === 0 && $r['class_teacher'])->count(),
            'guide' => $this->guideSteps(),
        ]);
    }

    /**
     * What the "this one too?" box names: the teacher, the sections they
     * already have, and this one.
     *
     * @return array{name: string, elsewhere: string, here: string}|null
     */
    private function asking(TeacherAssignmentService $assign): ?array
    {
        $staff = $this->askClassTeacher ? Staff::find($this->askClassTeacher) : null;

        if ($staff === null || ! $this->class) {
            return null;
        }

        return [
            'name' => $staff->fullName(),
            'elsewhere' => $assign->classTeacherElsewhere($staff, $this->schoolClass(), $this->sectionModel())->implode(', '),
            'here' => $this->label(),
        ];
    }

    /**
     * The "Show me how" walk-through, in the order a first-timer does it, with
     * every button on the page. Each balloon names a real thing on the page
     * (`data-guide`); one whose thing is not on screen - "Copy to the other
     * sections" in a class with one section, "Next section" once every
     * section is done - is skipped. Somebody who can only look is not told
     * about the buttons that change things.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        $canEdit = ! $this->readOnly();

        return [
            [
                'title' => __('Who teaches whom'),
                'body' => $canEdit
                    ? __('Here you choose the class teacher and the subject teachers for every section. Pick from the lists, then press Save.')
                    : __('Here you see the class teacher and the subject teachers of every section.'),
            ],
            [
                'target' => '[data-guide="pick"]',
                'title' => __('Pick Class and Section'),
                'body' => __('Choose the class and the section you want to see. Its teachers open on the right.'),
            ],
            [
                'target' => '[data-guide="sections"]',
                'title' => __('Every section'),
                'body' => __('Tap a section here to open it. The number beside it says how many teachers are still to choose; a tick means it is done.'),
            ],
            [
                'target' => '[data-guide="class-teacher"]',
                'title' => __('The class teacher'),
                'body' => $canEdit
                    ? __('Choose one teacher to look after this section. The class teacher takes its attendance.')
                    : __('The teacher who looks after this section. The class teacher takes its attendance.'),
            ],
            [
                'target' => '[data-guide="subjects"]',
                'title' => __('A teacher for each subject'),
                'body' => $canEdit
                    ? __('Choose a teacher for every subject. Teachers who already teach that subject are shown first in the list.')
                    : __('Who teaches each subject in this section, and how many periods it has in a week.'),
            ],
            ...($canEdit ? [
                [
                    'target' => '[data-guide="arrange"]',
                    'title' => __('Arrange the subjects'),
                    'body' => __('Drag a subject up or down to the place you want. The order is saved by itself, for every section of this class, on this page only.'),
                ],
                [
                    'target' => '[data-guide="save"]',
                    'title' => __('Save'),
                    'body' => __('Press Save to keep the class teacher and every subject teacher of this section in one go. Nothing is kept until you press it.'),
                ],
                [
                    'target' => '[data-guide="spread-one"]',
                    'title' => __('Same for every section'),
                    'body' => __('Press Same for every section beside a subject to give that teacher the subject in every section of this class.'),
                ],
                [
                    'target' => '[data-guide="copy"]',
                    'title' => __('Same for other sections'),
                    'body' => __('Press Copy to the other sections to give every section of this class the same subject teachers.'),
                ],
            ] : []),
            [
                'target' => '[data-guide="next"]',
                'title' => __('Next section'),
                'body' => __('Press Next section to jump to the next section that still needs a teacher.'),
            ],
        ];
    }
}
