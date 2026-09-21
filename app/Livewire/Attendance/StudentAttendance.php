<?php

namespace App\Livewire\Attendance;

use App\Livewire\Attendance\Concerns\PicksADay;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Services\AttendanceService;
use App\Support\Attendance\AttendanceStatus;
use App\Support\Context\SchoolContext;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Student attendance: the day sheet of every section, and the marking grid
 * for one of them.
 *
 * Thin (ADR-002): the marks themselves never sit in this component's state -
 * the grid keeps them in the browser and hands the whole section to save() in
 * one call (ADR-007). Everything about which days and which students is
 * AttendanceService's.
 */
class StudentAttendance extends Component
{
    use InteractsWithToasts, PicksADay;

    #[Url(as: 'date')]
    public string $date = '';

    #[Url(as: 'class')]
    public ?int $classId = null;

    /** 0 stands for "no section" - a class that is not split. */
    #[Url(as: 'section')]
    public ?int $sectionId = null;

    public function mount(): void
    {
        // No ability catalogue yet (M01-09); signed in is the gate for now.
        abort_unless(auth()->check(), 403);

        $this->normaliseDate();
    }

    public function open(int $classId, int $sectionId = 0): void
    {
        $this->classId = $classId;
        $this->sectionId = $sectionId;
    }

    /**
     * A new class starts with no section chosen - unless it has only one,
     * which is chosen for you, because asking would be a pointless tap.
     */
    public function updatedClassId(): void
    {
        $this->sectionId = null;
        $sections = $this->classId ? $this->sectionOptions() : [];

        if (count($sections) === 1) {
            $this->sectionId = (int) array_key_first($sections);
        }
    }

    /**
     * Classes with somebody on the roll this session, in school order.
     *
     * @return array<int, string>
     */
    private function classOptions(): array
    {
        $ids = Enrollment::query()
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->where('status', 'ACTIVE')
            ->distinct()
            ->pluck('school_class_id');

        return SchoolClass::query()->whereIn('id', $ids)->ordered()->pluck('name', 'id')->all();
    }

    /**
     * The chosen class's sections that have students, keyed by id. 0 stands
     * for students with no section, in a class that is not split.
     *
     * @return array<int, string>
     */
    private function sectionOptions(): array
    {
        $ids = Enrollment::query()
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->where('status', 'ACTIVE')
            ->where('school_class_id', $this->classId)
            ->distinct()
            ->pluck('section_id');

        $options = Section::query()->whereIn('id', $ids->filter())->orderBy('name')->pluck('name', 'id')
            ->map(fn ($name) => __('Section :s', ['s' => $name]))
            ->all();

        if ($ids->contains(null)) {
            $options = [0 => __('Whole class')] + $options;
        }

        return $options;
    }

    public function close(): void
    {
        $this->classId = null;
        $this->sectionId = null;
    }

    /**
     * Save the open section. Returns whether it worked, so the grid knows to
     * clear its "unsaved" flag.
     *
     * Called by the grid a moment after every change, not by a button, so
     * it is renderless: the list on screen is already right (the browser
     * holds the marks), and re-rendering it on every autosave would make
     * rows jump under a teacher's thumb. The toast still goes out. Each
     * autosave re-fires AttendanceMarked, so its listeners must be
     * idempotent (they are specified that way - M05-08).
     *
     * @param  array<int|string, string>  $marks  student id => status code
     * @param  array<int|string, array{remark?: ?string}>  $notes
     */
    #[Renderless]
    public function save(array $marks, array $notes = []): bool
    {
        [$class, $section] = $this->openSection();

        if (! $class) {
            return false;
        }

        $payload = [];

        foreach ($marks as $studentId => $status) {
            if (! in_array($status, AttendanceStatus::forStudents(), true)) {
                $this->toastError(__('Something on the sheet is not a status this screen knows. Reload and try again.'));

                return false;
            }

            $payload[(int) $studentId] = [
                'status' => $status,
                'remark' => $notes[$studentId]['remark'] ?? null,
            ];
        }

        try {
            $counts = app(AttendanceService::class)->saveSection($class, $section, $this->day(), $payload, auth()->id());
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return false;
        }

        $this->toast(__(':class saved for :date — :present present, :absent absent.', [
            'class' => app(AttendanceService::class)->label($class, $section),
            'date' => $this->day()->format('d/m/Y'),
            'present' => $counts[AttendanceStatus::PRESENT] + $counts[AttendanceStatus::LATE],
            'absent' => $counts[AttendanceStatus::ABSENT],
        ]));

        return true;
    }

    /** @return array{0: ?SchoolClass, 1: ?Section} */
    private function openSection(): array
    {
        if (! $this->classId) {
            return [null, null];
        }

        // A class with no section picked yet is not a register to show.
        if ($this->sectionId === null) {
            return [null, null];
        }

        $class = SchoolClass::find($this->classId);
        $section = $this->sectionId ? Section::find($this->sectionId) : null;

        // A section id that points nowhere is a stale link: back to the sheet.
        if (! $class || ($this->sectionId && ! $section)) {
            return [null, null];
        }

        return [$class, $section];
    }

    #[Layout('components.layouts.app')]
    public function render(AttendanceService $attendance)
    {
        [$class, $section] = $this->openSection();
        $day = $this->day();

        return view('livewire.attendance.student-attendance', [
            'day' => $day,
            'refusal' => $attendance->markingRefusal($day),
            'holiday' => $attendance->holidayOn($day),
            'closedDays' => $attendance->pickerHolidays(),
            'classOptions' => $this->classOptions(),
            'sectionOptions' => $this->classId ? $this->sectionOptions() : [],
            'class' => $class,
            'section' => $section,
            'sheet' => $class ? collect() : $attendance->daySheet($day),
            'roster' => $class ? $attendance->sectionRoster($class, $section, $day) : collect(),
            'label' => $class ? $attendance->label($class, $section) : null,
            'codes' => AttendanceStatus::forStudents(),
        ]);
    }
}
