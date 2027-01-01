<?php

namespace App\Livewire\Attendance;

use App\Livewire\Attendance\Concerns\PicksADay;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Enrollment;
use App\Models\Holiday;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Services\AttendanceService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\TeachingScope;
use App\Support\Attendance\AttendanceStatus;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\Gate;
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

    /** A new class always starts with no section chosen. */
    public function updatedClassId(): void
    {
        $this->sectionId = null;
    }

    /**
     * Classes with somebody on the roll this session, in school order - of
     * them only the ones this person may open (a parent opens none).
     *
     * @return array<int, string>
     */
    private function classOptions(): array
    {
        // Classes with someone on the roll (owner, 2026-11-24), as daySheet counts.
        $enrolled = Enrollment::query()
            ->onRoll(app(SchoolContext::class)->sessionId())
            ->distinct()
            ->pluck('school_class_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_intersect_key(app(ClassSectionOptions::class)->classes(auth()->user()), array_flip($enrolled));
    }

    /**
     * The chosen class's sections that have students, keyed by id. 0 stands
     * for students with no section, in a class that is not split.
     *
     * @return array<int, string>
     */
    private function sectionOptions(): array
    {
        $ids = app(TeachingScope::class)->onEnrollments(Enrollment::query(), auth()->user())
            ->onRoll(app(SchoolContext::class)->sessionId())
            ->where('school_class_id', $this->classId)
            ->distinct()
            ->pluck('section_id');

        // The class's own running sections this person teaches - of them only
        // the ones with students.
        $options = collect(app(ClassSectionOptions::class)->sections($this->classId, auth()->user()))
            ->only($ids->filter()->map(fn ($id) => (int) $id)->all())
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
    #[Can('attendance.mark:edit')]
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
            'present' => $counts[AttendanceStatus::PRESENT] + $counts[AttendanceStatus::LATE] + $counts[AttendanceStatus::PREP_LEAVE],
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

        // A teacher marks only the classes they teach; any other is the sheet.
        if (! app(TeachingScope::class)->allowsSection(auth()->user(), $class->id, $section?->id)) {
            return [null, null];
        }

        return [$class, $section];
    }

    #[Layout('components.layouts.app')]
    public function render(AttendanceService $attendance)
    {
        [$class, $section] = $this->openSection();
        $day = $this->day();
        $refusal = $attendance->markingRefusal($day, Holiday::APPLIES_STUDENTS);
        // No section open: null. Open: whether it can be marked - not on a
        // closed day, and not without the page's Edit.
        $marking = $class === null ? null : ! $refusal && Gate::allows('attendance.mark:edit');

        return view('livewire.attendance.student-attendance', [
            'day' => $day,
            'refusal' => $refusal,
            'holiday' => $attendance->holidayOn($day, Holiday::APPLIES_STUDENTS),
            'closedDays' => $attendance->pickerHolidays(Holiday::APPLIES_STUDENTS),
            'classOptions' => $this->classOptions(),
            'sectionOptions' => $this->classId ? $this->sectionOptions() : [],
            'class' => $class,
            'section' => $section,
            'sheet' => $class ? collect() : $attendance->daySheet($day, auth()->user()),
            'roster' => $class ? $attendance->sectionRoster($class, $section, $day) : collect(),
            'label' => $class ? $attendance->label($class, $section) : null,
            'codes' => AttendanceStatus::forStudents(),
            'guideId' => match ($marking) {
                null => 'student-attendance',
                true => 'student-attendance-mark',
                false => 'student-attendance-view',
            },
            'guide' => $this->guideSteps($marking),
        ]);
    }

    /**
     * The "Show me how" walk-through. Before a section is open it shows how
     * to get to one, and the holiday buttons; with a register open, how to
     * mark it - or, when it is read-only, how to read it. Each balloon names
     * a real thing on the page (`data-guide`); one that is not on screen is
     * skipped, and a button somebody's role does not have is left out.
     *
     * @param  ?bool  $marking  null: no section open; true: the register can be marked
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(?bool $marking): array
    {
        if ($marking === null) {
            return [
                [
                    'title' => __('Student attendance'),
                    'body' => Gate::allows('attendance.mark:edit')
                        ? __('Each day, mark who came to school. Everybody starts as Present, so you only change the students who are not in.')
                        : __('See who came to school, class by class and day by day.'),
                ],
                [
                    'target' => '[data-guide="day"]',
                    'title' => __('Pick the day'),
                    'body' => __('Today is picked for you. Type a date, or use Prev, Next and Today, to see another day. Sundays and holidays are shaded in the calendar.'),
                ],
                ...(Gate::allows('settings.holidays:add') ? [
                    [
                        'target' => '[data-guide="declare-holiday"]',
                        'title' => __('Declare holiday'),
                        'body' => __('School holiday for rain or an election? Press Declare holiday to give the whole school the day off. Nobody is marked on it.'),
                    ],
                    [
                        'target' => '[data-guide="holiday-form"]',
                        'title' => __('Give a reason'),
                        'body' => __('Type the reason and press Make it a holiday. Every class and the staff get the day off. Cancel closes this box.'),
                    ],
                ] : []),
                ...(Gate::allows('settings.holidays:delete') ? [[
                    'target' => '[data-guide="not-holiday"]',
                    'title' => __('Not a holiday'),
                    'body' => __('Press Not a holiday to make the day a working day again, so it can be marked.'),
                ]] : []),
                [
                    'target' => '[data-guide="pick"]',
                    'title' => __('Pick Class and Section'),
                    'body' => __('Choose the class, then the section. Its list of students opens below.'),
                ],
                [
                    'target' => '[data-guide="day-list"]',
                    'title' => __('Or pick from the list'),
                    'body' => __('Every section is listed here with how far it has got. Tap a row to open it.'),
                ],
            ];
        }

        $find = [
            [
                'target' => '[data-guide="find"]',
                'title' => __('Find a student'),
                'body' => __('Type a name or a number to find one student quickly.'),
            ],
            [
                'target' => '[data-guide="not-present"]',
                'title' => __('Not present'),
                'body' => __('Press Not present to see only the students who are not marked present. Press it again to see everybody.'),
            ],
        ];

        if ($marking === false) {
            return [
                [
                    'title' => __('The register'),
                    'body' => __('This shows who was present on this day. It cannot be changed here.'),
                ],
                ...$find,
                [
                    'target' => '[data-guide="register"]',
                    'title' => __('One row a student'),
                    'body' => __('Each row is one student with their mark for the day. A red edge means absent.'),
                ],
                [
                    'target' => '[data-guide="back"]',
                    'title' => __('Another section'),
                    'body' => __('Press All sections to go back and open another one.'),
                ],
            ];
        }

        return [
            [
                'title' => __('Mark the register'),
                'body' => __('Everybody starts as Present. Change only the students who are not in school.'),
            ],
            ...$find,
            [
                'target' => '[data-guide="all-present"]',
                'title' => __('All present'),
                'body' => __('Press All present to mark the whole class present in one tap.'),
            ],
            [
                'target' => '[data-guide="all-prep"]',
                'title' => __('All preparation leave'),
                'body' => __('Before a board exam, press All preparation leave to put the whole class on study leave.'),
            ],
            [
                'target' => '[data-guide="all-absent"]',
                'title' => __('All absent'),
                'body' => __('Press All absent to mark the whole class absent, then tap the few who came.'),
            ],
            [
                'target' => '[data-guide="register"]',
                'title' => __('Tap who is absent'),
                'body' => __('Tap a name to switch it between Present and Absent. A reason box opens for anyone not present.'),
            ],
            [
                'target' => '[data-guide="status"]',
                'title' => __('Other marks'),
                'body' => __('These buttons give one student a mark, like P for present, A for absent and L for late. The letter shows which mark is on.'),
            ],
            [
                'target' => '[data-guide="save-bar"]',
                'title' => __('It saves by itself'),
                'body' => __('Every change saves a moment after you tap. If everybody is present, press Everyone present — save. If saving fails, press Retry.'),
            ],
            [
                'target' => '[data-guide="back"]',
                'title' => __('Next section'),
                'body' => __('Press All sections to go back and mark the next one.'),
            ],
        ];
    }
}
