<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\Api\V1\Concerns\ListsScopedClasses;
use App\Http\Controllers\Api\V1\Concerns\ReadsOneStudent;
use App\Http\Controllers\Controller;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Timetable;
use App\Models\TimetableEntry;
use App\Services\TimetableService;
use App\Services\TimetableSetupService;
use App\Support\Access\Abilities;
use App\Support\Access\TeachingScope;
use App\Support\Staff\StaffPhotoUrl;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The routine, read (M04-13).
 *
 * Always the **published** timetable, never a draft: a draft is somebody's
 * unfinished work, and a phone showing it would send a class to a room that
 * is about to change. Which one is published on a given day is
 * TimetableService's answer, not this file's (ADR-011).
 *
 * A period is returned with its clock times rather than only a period number,
 * because two bells run in one school - period 3 is not the same hour in the
 * pre-primary wing as in the main school.
 */
class TimetableController extends Controller
{
    use ListsScopedClasses, ReadsOneStudent;

    /**
     * GET /timetable/classes - the classes, and per class the sections, this
     * person may open a week for: the same list the student list filters by
     * (ListsScopedClasses). A teacher gets the sections they are class
     * teacher of; the office gets the school.
     */
    public function classes(Request $request): JsonResponse
    {
        return response()->json([
            'data' => ['classes' => $this->scopedClasses($request->user())],
        ]);
    }

    /**
     * GET /timetable/section?class=VI&section=A - one class-section's week,
     * only for a class-section this person may open: the rule that builds
     * /timetable/classes (TeachingScope), so a name typed by hand opens no
     * more than the picker offers. A parent reads a child's week from
     * /students/{student}/timetable, a teacher their own from /timetable/mine.
     */
    public function section(Request $request, TimetableService $timetable, TimetableSetupService $setup): JsonResponse
    {
        $published = $this->published($timetable);

        $class = SchoolClass::query()->where('code', $request->query('class'))->firstOrFail();
        $section = $request->filled('section')
            ? Section::query()->where('name', $request->query('section'))->firstOrFail()
            : null;

        if (! app(TeachingScope::class)->allowsSection($request->user(), $class->id, $section?->id)) {
            throw new AuthorizationException(__('This is not a class you teach.'));
        }

        $week = $this->week($timetable->sectionGrid($published, $class, $section), withClass: false);

        return response()->json([
            'data' => [
                'for' => ['class' => $class->code, 'section' => $section?->name],
                'timetable' => $this->stamp($published),
                'days' => $this->days($setup->scheduleFor($class)?->workingDays(), $week),
                'week' => $week,
            ],
        ]);
    }

    /**
     * GET /students/{student}/timetable - the week of the section the child
     * sits in this session: the same grid as /timetable/section, for a parent
     * who may not name a class (ReadsOneStudent).
     */
    public function student(Request $request, Student $student, TimetableService $timetable, TimetableSetupService $setup): JsonResponse
    {
        $this->authorizeStudentRead($request, $student, __('The timetable'), ['timetable.view'], Abilities::CHILD_TIMETABLE);

        $enrollment = $this->currentEnrollment($student);
        $published = $this->published($timetable);

        $week = $this->week($timetable->sectionGrid($published, $enrollment->schoolClass, $enrollment->section), withClass: false);
        $bell = $enrollment->schoolClass ? $setup->scheduleFor($enrollment->schoolClass) : $setup->defaultSchedule();

        return response()->json([
            'data' => [
                'student' => ['id' => $student->id, 'name' => $student->fullName()],
                'for' => ['class' => $enrollment->schoolClass?->code, 'section' => $enrollment->section?->name],
                'timetable' => $this->stamp($published),
                'days' => $this->days($bell?->workingDays(), $week),
                'week' => $week,
            ],
        ]);
    }

    public function teacher(Staff $staff, TimetableService $timetable, TimetableSetupService $setup): JsonResponse
    {
        $published = $this->published($timetable);

        $week = $this->week($timetable->teacherGrid($published, $staff), withClass: true);

        return response()->json([
            'data' => [
                'for' => ['staff_id' => $staff->id, 'name' => $staff->fullName(), 'photo_url' => StaffPhotoUrl::for($staff, auth()->user())],
                'timetable' => $this->stamp($published),
                // A teacher's week crosses classes, so the school's default bell.
                'days' => $this->days($setup->defaultSchedule()?->workingDays(), $week),
                'week' => $week,
            ],
        ]);
    }

    /** The signed-in teacher's own week - what the app opens on. */
    public function mine(Request $request, TimetableService $timetable, TimetableSetupService $setup): JsonResponse
    {
        $staff = $request->user()->staff;

        if (! $staff) {
            throw new AuthorizationException(__('This account is not linked to a staff record.'));
        }

        return $this->teacher($staff, $timetable, $setup);
    }

    private function published(TimetableService $timetable): Timetable
    {
        return $timetable->current()
            ?? throw new DomainRefusal(__('No timetable has been published yet.'));
    }

    /**
     * The weekdays the school works (ISO, 1 = Monday) - the bell's own days,
     * plus any day the routine actually has periods on - so a client draws
     * the school's week rather than assuming Monday to Saturday. Monday to
     * Saturday only when no bell has been set up at all.
     *
     * @param  list<int>|null  $working
     * @param  array<int, mixed>  $week
     * @return list<int>
     */
    private function days(?array $working, array $week): array
    {
        $days = array_unique(array_merge($working ?? range(1, 6), array_keys($week)));
        sort($days);

        return array_values(array_map('intval', $days));
    }

    /** @return array<string, mixed> */
    private function stamp(Timetable $timetable): array
    {
        return [
            'id' => $timetable->id,
            'name' => $timetable->name,
            'effective_from' => $timetable->effective_from?->toDateString(),
            'published_at' => $timetable->published_at?->toIso8601String(),
        ];
    }

    /**
     * [weekday][period] => entry, flattened into something a client can draw
     * without knowing this app's grid.
     *
     * @param  array<int, array<int, TimetableEntry>>  $grid
     * @return array<int, list<array<string, mixed>>>
     */
    private function week(array $grid, bool $withClass): array
    {
        $week = [];

        foreach ($grid as $weekday => $periods) {
            ksort($periods);

            foreach ($periods as $period => $entry) {
                $week[$weekday][] = array_filter([
                    'period' => $period,
                    'starts_at' => substr((string) $entry->starts_at, 0, 5),
                    'ends_at' => substr((string) $entry->ends_at, 0, 5),
                    'subject' => $entry->subject?->name,
                    'subject_code' => $entry->subject?->code,
                    'teacher' => $withClass ? null : $entry->staff?->fullName(),
                    // Left out, like `teacher`, when there is none (StaffPhotoUrl).
                    'teacher_photo_url' => $withClass ? null : StaffPhotoUrl::for($entry->staff, auth()->user()),
                    'class' => $withClass ? $entry->schoolClass?->code : null,
                    'section' => $withClass ? $entry->section?->name : null,
                    'room' => $entry->room?->name,
                ], fn ($value) => $value !== null);
            }
        }

        ksort($week);

        return $week;
    }
}
