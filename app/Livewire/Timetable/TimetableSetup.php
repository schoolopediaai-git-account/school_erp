<?php

namespace App\Livewire\Timetable;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Room;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Subject;
use App\Services\TeacherAssignmentService;
use App\Services\TimetableSetupService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * One class at a time, on one screen somebody who has never set up a
 * timetable can follow: a row per subject with its periods a week and who
 * teaches it in the section picked; above them the section's class teacher
 * and classroom. The rarer rules (room, time of day, double periods, most in
 * one day) show only under "More options". A guide across the top says where
 * the whole school stands: bell timing, each class, make the timetable.
 *
 * Teachers are chosen here too (owner, 2026-10-27), through the same
 * TeacherAssignmentService as Academics -> Class teachers, and only by
 * somebody who may edit that page (academics.teachers:edit) - choosing a
 * subject teacher decides who sees that subject's marks.
 *
 * Every change saves as it is made, like attendance: a setup this size is
 * done over an afternoon, and a Save button forgotten at the end loses it.
 */
class TimetableSetup extends Component
{
    use InteractsWithToasts;

    #[Url(as: 'class')]
    public ?int $classId = null;

    /** The section whose teachers are showing (0: a class without sections). */
    #[Url(as: 'section')]
    public ?int $sectionKey = null;

    /** 'todo' (every class not done yet), or '' for every class - which classes the rail lists. */
    #[Url(as: 'status', except: '')]
    public string $status = '';

    /** The classroom pickers, as the page binds them: section => room id. */
    public array $homeRoomOf = [];

    /** The open section's class teacher picker: '' or a staff id. */
    public string $classTeacher = '';

    /** @var array<int|string, string> the open section's subject teachers: subject id => staff id or '' */
    public array $teacherOf = [];

    /**
     * A teacher picked as class teacher who already looks after another
     * section: the page asks before giving them this one too.
     */
    #[Locked]
    public ?int $askClassTeacher = null;

    /** "More options": room, time of day, double periods and most in one day as columns. */
    public bool $advanced = false;

    public function mount(TimetableSetupService $setup): void
    {
        abort_unless(Gate::allows('timetable.setup'), 403);

        // Old links (incomplete / over / empty) all mean "still to do" now.
        $this->status = in_array($this->status, ['todo', 'incomplete', 'over', 'empty'], true) ? 'todo' : '';

        if (! $this->classId || ! SchoolClass::whereKey($this->classId)->exists()) {
            // Open on the first class that still needs something, else the first.
            $overview = $setup->overview();
            $opening = $overview->firstWhere(fn ($r) => $r['status'] !== 'ready');
            $this->classId = ($opening ?? $overview->first())['class']->id ?? null;
        }
    }

    public function updatedClassId(): void
    {
        $this->sectionKey = null;
        $this->askClassTeacher = null;
    }

    public function updatedSectionKey(): void
    {
        $this->askClassTeacher = null;
    }

    /**
     * The next class that still needs something, after the one on screen -
     * or, round the list, before it. Stays put when every class is done.
     */
    public function nextClass(TimetableSetupService $setup): void
    {
        $overview = $setup->overview()->values();
        $at = $overview->search(fn ($r) => $r['class']->id === $this->classId);
        $after = $at === false ? $overview : $overview->slice($at + 1)->concat($overview->take($at));
        $next = $after->first(fn ($r) => $r['status'] !== 'ready' && $r['class']->id !== $this->classId);

        if ($next) {
            $this->classId = $next['class']->id;
            $this->updatedClassId();
        }
    }

    // The classroom picker writes straight through as it is chosen.

    public function updatedHomeRoomOf($value, string $key, TimetableSetupService $setup): void
    {
        $this->setHomeRoom((int) $key, (string) $value, $setup);
    }

    // ----------------------------------------------------------------- loads

    public function stepPeriods(int $subjectId, int $by, TimetableSetupService $setup): void
    {
        if ($this->denies('timetable.setup:edit')) {
            return;
        }

        $row = $this->subjectRow($setup, $subjectId);

        if ($row) {
            $this->saveLoad($setup, $row['subject'], ['periods_per_week' => max(0, $row['periods'] + $by)] + $this->loadValues($row));
        }
    }

    public function setRule(int $subjectId, string $field, string $value, TimetableSetupService $setup): void
    {
        if ($this->denies('timetable.setup:edit')) {
            return;
        }

        $row = $this->subjectRow($setup, $subjectId);

        if ($row && in_array($field, ['double_periods', 'max_per_day', 'room_kind', 'prefer'], true)) {
            $this->saveLoad($setup, $row['subject'], [$field => $value] + $this->loadValues($row));
        }
    }

    /** @return array<string, mixed> */
    private function loadValues(array $row): array
    {
        return [
            'periods_per_week' => $row['periods'],
            'double_periods' => $row['double'],
            'max_per_day' => $row['max_per_day'],
            'room_kind' => $row['room_kind'],
            'prefer' => $row['prefer'],
        ];
    }

    private function saveLoad(TimetableSetupService $setup, Subject $subject, array $values): void
    {
        try {
            $setup->setLoad($this->schoolClass(), $subject, $values);
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast(__(':subject saved.', ['subject' => $subject->name]));
    }

    /** Every subject's periods and options, as another class has them. */
    public function copyFrom(int $fromClassId, TimetableSetupService $setup): void
    {
        if ($this->denies('timetable.setup:edit')) {
            return;
        }

        $from = SchoolClass::find($fromClassId);

        if ($from === null || $from->id === $this->classId) {
            return;
        }

        try {
            $copied = $setup->copyLoads($from, $this->schoolClass());
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $copied
            ? $this->toast(trans_choice('{1}1 subject copied from :class.|[2,*]:count subjects copied from :class.', $copied, ['count' => $copied, 'class' => $from->name]))
            : $this->toastError(__(':class has none of these subjects.', ['class' => $from->name]));
    }

    /** "Fill periods for me": the week shared evenly between the subjects. */
    public function fillLoads(TimetableSetupService $setup): void
    {
        if ($this->denies('timetable.setup:edit')) {
            return;
        }

        try {
            $filled = $setup->fillLoads($this->schoolClass());
        } catch (DomainRefusal|RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast(trans_choice('{0}No subject got a period. The week is too short.|{1}Periods given to 1 subject. Change any you like.|[2,*]Periods given to :count subjects. Change any you like.', $filled, ['count' => $filled]));
    }

    private function subjectRow(TimetableSetupService $setup, int $subjectId): ?array
    {
        return $setup->timetableSubjects($this->schoolClass())->first(fn ($r) => $r['subject']->id === $subjectId);
    }

    // -------------------------------------------------------------- teachers

    public function updatedTeacherOf(string $value, string $subjectId, TimetableSetupService $setup, TeacherAssignmentService $assign): void
    {
        if ($this->teachersRefused()) {
            return;
        }

        $row = $this->subjectRow($setup, (int) $subjectId);

        if ($row === null) {
            return;
        }

        $subject = $row['subject'];
        $staff = $value === '' ? null : Staff::findOrFail((int) $value);

        $this->attempt(
            fn () => $assign->setSubjectTeacher($this->schoolClass(), $this->openSection(), $subject, $staff),
            $staff
                ? __(':name teaches :subject.', ['name' => $staff->fullName(), 'subject' => $subject->name])
                : __(':subject has no teacher now.', ['subject' => $subject->name]),
        );
    }

    public function updatedClassTeacher(string $value, TeacherAssignmentService $assign): void
    {
        if ($this->teachersRefused()) {
            return;
        }

        $staff = $value === '' ? null : Staff::findOrFail((int) $value);

        // Already class teacher elsewhere, and the school allows one more:
        // ask first. At the limit, the service says why not.
        if ($staff !== null) {
            $elsewhere = $assign->classTeacherElsewhere($staff, $this->schoolClass(), $this->openSection());

            if ($elsewhere->isNotEmpty() && $elsewhere->count() < $this->classTeacherLimit()) {
                $this->askClassTeacher = $staff->id;

                return;
            }
        }

        $this->giveClassTeacher($staff, $assign);
    }

    /** The yes to "already class teacher of ... - this one too?". */
    public function confirmClassTeacher(TeacherAssignmentService $assign): void
    {
        $id = $this->askClassTeacher;
        $this->askClassTeacher = null;

        if ($id === null || $this->teachersRefused()) {
            return;
        }

        $this->giveClassTeacher(Staff::findOrFail($id), $assign);
    }

    public function cancelClassTeacher(): void
    {
        $this->askClassTeacher = null;
    }

    private function giveClassTeacher(?Staff $staff, TeacherAssignmentService $assign): void
    {
        $this->attempt(
            fn () => $assign->setClassTeacher($this->schoolClass(), $this->openSection(), $staff),
            $staff
                ? __(':name is the class teacher of :section.', ['name' => $staff->fullName(), 'section' => $this->openLabel()])
                : __('Class teacher cleared.'),
        );
    }

    /** Teachers are picked here only by somebody who may edit Class teachers, in an open session. */
    public function canPickTeachers(): bool
    {
        return Gate::allows('academics.teachers:edit')
            && ! app(SchoolContext::class)->session()?->isClosed();
    }

    private function teachersRefused(): bool
    {
        if ($this->denies('academics.teachers:edit')) {
            return true;
        }

        if (! $this->canPickTeachers()) {
            $this->toastError(__('This session is closed; its teachers are not changed.'));

            return true;
        }

        return false;
    }

    private function classTeacherLimit(): int
    {
        return app(SchoolContext::class)->school()?->classTeacherLimit() ?? School::DEFAULT_CLASS_TEACHER_LIMIT;
    }

    // ---------------------------------------------------------------- rooms

    public function setHomeRoom(int $sectionKey, string $roomId, TimetableSetupService $setup): void
    {
        if ($this->denies('timetable.setup:edit')) {
            return;
        }

        $section = $this->sectionOf($sectionKey);

        if ($section === null) {
            return;
        }

        $room = $roomId === '' ? null : Room::findOrFail((int) $roomId);

        $this->attempt(
            fn () => $setup->setHomeRoom($this->schoolClass(), $section, $room),
            $room ? __(':room is home to section :section.', ['room' => $room->name, 'section' => $section->name]) : __('Home room cleared.'),
        );
    }

    private function attempt(callable $change, string $done): void
    {
        try {
            $change();
        } catch (DomainRefusal|RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast($done);
    }

    private function schoolClass(): SchoolClass
    {
        return SchoolClass::findOrFail($this->classId);
    }

    /** One of this class's live sections - never another class's - or none for a class without sections. */
    private function sectionOf(int $key): ?Section
    {
        $sections = $this->schoolClass()->sections()->wherePivot('is_active', true);

        if (! $key) {
            abort_unless($sections->doesntExist(), 404);

            return null;
        }

        return $sections->whereKey($key)->firstOrFail();
    }

    private function openSection(): ?Section
    {
        return $this->sectionOf((int) $this->sectionKey);
    }

    /** "Class VI A", or "Class VI" for a class without sections. */
    private function openLabel(): string
    {
        $section = $this->openSection();

        return $this->schoolClass()->name.($section ? ' '.$section->name : '');
    }

    #[Layout('components.layouts.app')]
    public function render(TimetableSetupService $setup, TeacherAssignmentService $assign)
    {
        $overview = $setup->overview();
        $class = $this->classId ? SchoolClass::find($this->classId) : null;
        $plan = $class ? $setup->classPlan($class) : null;

        if ($plan && ! $plan['sections']->contains('key', $this->sectionKey)) {
            $this->sectionKey = $plan['sections']->first()['key'] ?? null;
        }

        // What the pickers show, read back from what is saved.
        $open = $plan ? ($plan['sections']->firstWhere('key', $this->sectionKey) ?? $plan['sections']->first()) : null;

        if ($plan) {
            $this->homeRoomOf = $plan['sections']->mapWithKeys(fn ($row) => [$row['key'] => (string) ($row['room_id'] ?? '')])->all();
        }

        if ($open) {
            $this->classTeacher = (string) ($open['class_teacher']?->id ?? '');
            $this->teacherOf = collect($open['teachers'])->map(fn (?Staff $staff) => (string) ($staff?->id ?? ''))->all();
        }

        $canPickTeachers = $this->canPickTeachers();

        // Each teacher's week, for the "28 of 32 periods" under a name.
        $loads = $setup->teacherLoads()->keyBy(fn ($r) => $r['staff']->id);

        // Rooms not already somebody's home, plus each section's own.
        $taken = DB::table('school_class_section')->whereNotNull('room_id')
            ->where('academic_session_id', SchoolClass::sectionSessionId())->pluck('room_id')->map(fn ($id) => (int) $id)->all();
        $classrooms = Room::query()->where('is_active', true)->ordered()->get();

        // The rail, narrowed by the filter - but the class on screen stays in
        // it, or fixing a class's last gap would pull it from under you.
        $rail = $this->status === ''
            ? $overview
            : $overview->filter(fn ($r) => $r['status'] !== 'ready' || $r['class']->id === $this->classId)->values();

        $ready = $overview->where('status', 'ready')->count();

        return view('livewire.timetable.setup', [
            'overview' => $overview,
            'rail' => $rail,
            // The guide across the top: a bell timing, every class, make it.
            'hasBell' => $setup->defaultSchedule() !== null,
            'otherClasses' => $overview->reject(fn ($r) => $r['class']->id === $this->classId || $r['planned'] === 0)
                ->mapWithKeys(fn ($r) => [$r['class']->id => $r['class']->name])->all(),
            'plan' => $plan,
            'open' => $open,
            'loads' => $loads,
            'classrooms' => $classrooms,
            'taken' => $taken,
            'roomKinds' => Room::kinds(),
            'preferences' => TimetableSetupService::preferences(),
            'canPickTeachers' => $canPickTeachers,
            'teachers' => $canPickTeachers ? $setup->teachingStaff() : collect(),
            'classTeacherOf' => $canPickTeachers ? $assign->classTeacherOf() : [],
            'asking' => $this->asking($assign),
            'counts' => [
                'ready' => $ready,
                'todo' => $overview->count() - $ready,
            ],
            'guide' => $this->guideSteps($canPickTeachers),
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

        if ($staff === null || ! $this->classId) {
            return null;
        }

        return [
            'name' => $staff->fullName(),
            'elsewhere' => $assign->classTeacherElsewhere($staff, $this->schoolClass(), $this->openSection())->implode(', '),
            'here' => $this->openLabel(),
        ];
    }

    /**
     * The "Show me how" walk-through, in the order the setup is done. Each
     * balloon names a real thing on the page (`data-guide`); the class's own
     * parts are only there once a class is open, the Quick start box only
     * when the class has subjects, and the teacher cell only once a subject
     * has periods, so they are skipped before that. Somebody who may only
     * look is not told about the buttons that change things.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(bool $canPickTeachers): array
    {
        $canEdit = Gate::allows('timetable.setup:edit');

        return [
            [
                'target' => '[data-guide="steps"]',
                'title' => __('Three steps'),
                'body' => __('First set the bell timing. Then fill in each class. Then press Make the timetable. A green tick means a step is done.'),
            ],
            ...(Gate::allows('timetable.teachers') ? [[
                'target' => '[data-guide="teacher-load"]',
                'title' => __('Teacher load'),
                'body' => __('Press Teacher load to see how many periods each teacher has in a week.'),
            ]] : []),
            [
                'target' => '[data-guide="classes"]',
                'title' => __('Pick a class'),
                'body' => __('Choose a class from this list. Each class says if it is done or what it still needs. Press To do to see only the classes that are not done.'),
            ],
            [
                'target' => '[data-guide="week"]',
                'title' => __('Periods in a week'),
                'body' => __('This shows how many periods the class has in a week, how many are given out, and how many are free.'),
            ],
            ...($canEdit ? [[
                'target' => '[data-guide="quick-start"]',
                'title' => __('Quick start'),
                'body' => __('Press Fill periods for me to share the week evenly between the subjects. Or pick a class and press Copy to use its periods. Then change only what is different.'),
            ]] : []),
            [
                'target' => '[data-guide="head"]',
                'title' => __('Class teacher and classroom'),
                'body' => $canPickTeachers
                    ? __('Choose the class teacher of this section, and the room it sits in.')
                    : __('The class teacher of this section and the room it sits in.'),
            ],
            [
                'target' => '[data-guide="periods"]',
                'title' => __('Periods for each subject'),
                'body' => $canEdit
                    ? __('Press + or − to set how many periods a week each subject gets. It saves by itself.')
                    : __('How many periods a week each subject gets.'),
            ],
            [
                'target' => '[data-guide="teacher"]',
                'title' => __('A teacher for each subject'),
                'body' => $canPickTeachers
                    ? __('Choose who teaches each subject in this section. Under the name: how many periods that teacher has in a week.')
                    : __('Who teaches each subject in this section. Under the name: how many periods that teacher has in a week.'),
            ],
            [
                'target' => '[data-guide="more"]',
                'title' => __('More options'),
                'body' => __('Tick this to see the room, the time of day, double periods and the most periods in one day for each subject.'),
            ],
            [
                'target' => '[data-guide="next"]',
                'title' => __('Next class'),
                'body' => __('This bar says what the class still needs. When it is done, press Next class. When every class is done, press Make the timetable.'),
            ],
        ];
    }
}
