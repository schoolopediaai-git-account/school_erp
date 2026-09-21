<?php

namespace App\Livewire\Timetable;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Room;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Subject;
use App\Services\TimetableSetupService;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * One class at a time: how many periods each subject gets in a week (and
 * how they are placed), then each section's class teacher, home room and
 * subject teachers. What the generator will build the routine from.
 *
 * Every change saves as it is made, like attendance: a setup this size is
 * done over an afternoon, and a Save button forgotten at the end loses it.
 */
class TimetableSetup extends Component
{
    use InteractsWithToasts;

    #[Url(as: 'class')]
    public ?int $classId = null;

    /** The section a phone is showing teachers for (0: a class without sections). */
    #[Url(as: 'section')]
    public ?int $sectionKey = null;

    /** Which section the table shows: null for all of them side by side. */
    #[Url(as: 'sec')]
    public ?int $sectionFilter = null;

    /** The pickers, as the table binds them: section => subject => staff id. */
    public array $teacherOf = [];

    /** section => staff id, and section => room id. */
    public array $classTeacherOf = [];

    public array $homeRoomOf = [];

    /** Offer every teacher, not only those who teach the subject. */
    public bool $allTeachers = false;

    public function mount(TimetableSetupService $setup): void
    {
        abort_unless(auth()->check(), 403);

        if (! $this->classId || ! SchoolClass::whereKey($this->classId)->exists()) {
            // Open on the first class that still needs something, else the first.
            $overview = $setup->overview();
            $this->classId = ($overview->firstWhere(fn ($r) => $r['status'] !== 'ready') ?? $overview->first())['class']->id ?? null;
        }
    }

    public function updatedClassId(): void
    {
        $this->sectionKey = null;
        $this->sectionFilter = null;
    }

    public function updatedSectionFilter(): void
    {
        if ($this->sectionFilter) {
            $this->sectionKey = $this->sectionFilter;
        }
    }

    // The three pickers write straight through as they are chosen.

    public function updatedTeacherOf($value, string $key, TimetableSetupService $setup): void
    {
        [$sectionKey, $subjectId] = array_map('intval', explode('.', $key));

        $this->setTeacher($sectionKey, $subjectId, (string) $value, $setup);
    }

    public function updatedClassTeacherOf($value, string $key, TimetableSetupService $setup): void
    {
        $this->setClassTeacher((int) $key, (string) $value, $setup);
    }

    public function updatedHomeRoomOf($value, string $key, TimetableSetupService $setup): void
    {
        $this->setHomeRoom((int) $key, (string) $value, $setup);
    }

    // ----------------------------------------------------------------- loads

    public function stepPeriods(int $subjectId, int $by, TimetableSetupService $setup): void
    {
        $row = $this->subjectRow($setup, $subjectId);

        if ($row) {
            $this->saveLoad($setup, $row['subject'], ['periods_per_week' => max(0, $row['periods'] + $by)] + $this->loadValues($row));
        }
    }

    public function setRule(int $subjectId, string $field, string $value, TimetableSetupService $setup): void
    {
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

    private function subjectRow(TimetableSetupService $setup, int $subjectId): ?array
    {
        return $setup->timetableSubjects($this->schoolClass())->first(fn ($r) => $r['subject']->id === $subjectId);
    }

    // -------------------------------------------------------------- teachers

    public function setTeacher(int $sectionKey, int $subjectId, string $staffId, TimetableSetupService $setup): void
    {
        $subject = Subject::findOrFail($subjectId);
        $staff = $staffId === '' ? null : Staff::findOrFail((int) $staffId);

        $this->attempt(
            fn () => $setup->setSubjectTeacher($this->schoolClass(), $this->section($sectionKey), $subject, $staff),
            $staff ? __(':name teaches :subject.', ['name' => $staff->fullName(), 'subject' => $subject->name]) : __(':subject has no teacher now.', ['subject' => $subject->name]),
        );
    }

    public function setClassTeacher(int $sectionKey, string $staffId, TimetableSetupService $setup): void
    {
        $staff = $staffId === '' ? null : Staff::findOrFail((int) $staffId);

        $this->attempt(
            fn () => $setup->setClassTeacher($this->schoolClass(), $this->section($sectionKey), $staff),
            $staff ? __(':name is the class teacher.', ['name' => $staff->fullName()]) : __('Class teacher cleared.'),
        );
    }

    public function setHomeRoom(int $sectionKey, string $roomId, TimetableSetupService $setup): void
    {
        $section = $this->section($sectionKey);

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
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast($done);
    }

    private function schoolClass(): SchoolClass
    {
        return SchoolClass::findOrFail($this->classId);
    }

    private function section(int $key): ?Section
    {
        return $key ? Section::findOrFail($key) : null;
    }

    #[Layout('components.layouts.app')]
    public function render(TimetableSetupService $setup)
    {
        $overview = $setup->overview();
        $class = $this->classId ? SchoolClass::find($this->classId) : null;
        $plan = $class ? $setup->classPlan($class) : null;

        if ($plan && ! $plan['sections']->contains('key', $this->sectionKey)) {
            $this->sectionKey = $plan['sections']->first()['key'] ?? null;
        }

        if ($plan && $this->sectionFilter && ! $plan['sections']->contains('key', $this->sectionFilter)) {
            $this->sectionFilter = null;
        }

        // What the pickers show, read back from what is saved.
        if ($plan) {
            $this->teacherOf = $plan['sections']->mapWithKeys(fn ($row) => [$row['key'] => collect($row['teachers'])
                ->map(fn ($staff) => (string) ($staff?->id ?? ''))->all()])->all();
            $this->classTeacherOf = $plan['sections']->mapWithKeys(fn ($row) => [$row['key'] => (string) ($row['class_teacher']?->id ?? '')])->all();
            $this->homeRoomOf = $plan['sections']->mapWithKeys(fn ($row) => [$row['key'] => (string) ($row['room_id'] ?? '')])->all();
        }

        // Each teacher's week, for the "· 28/32" beside a name.
        $loads = $setup->teacherLoads()->keyBy(fn ($r) => $r['staff']->id);
        $teachers = $loads->map(fn ($r) => $r['staff']);

        // Rooms not already somebody's home, plus each section's own.
        $taken = DB::table('school_class_section')->whereNotNull('room_id')->pluck('room_id')->map(fn ($id) => (int) $id)->all();
        $classrooms = Room::query()->where('is_active', true)->ordered()->get();

        return view('livewire.timetable.setup', [
            'overview' => $overview,
            'plan' => $plan,
            'loads' => $loads,
            'teachers' => $teachers,
            'classrooms' => $classrooms,
            'taken' => $taken,
            'roomKinds' => Room::kinds(),
            'preferences' => TimetableSetupService::preferences(),
            'counts' => [
                'ready' => $overview->where('status', 'ready')->count(),
                'incomplete' => $overview->where('status', 'incomplete')->count(),
                'over' => $overview->where('status', 'over')->count(),
                'empty' => $overview->where('status', 'empty')->count(),
            ],
        ]);
    }
}
