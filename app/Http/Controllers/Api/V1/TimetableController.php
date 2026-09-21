<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\Controller;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Timetable;
use App\Models\TimetableEntry;
use App\Services\TimetableService;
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
    public function section(Request $request, TimetableService $timetable): JsonResponse
    {
        $published = $this->published($timetable);

        $class = SchoolClass::query()->where('code', $request->query('class'))->firstOrFail();
        $section = $request->filled('section')
            ? Section::query()->where('name', $request->query('section'))->firstOrFail()
            : null;

        return response()->json([
            'data' => [
                'for' => ['class' => $class->code, 'section' => $section?->name],
                'timetable' => $this->stamp($published),
                'week' => $this->week($timetable->sectionGrid($published, $class, $section), withClass: false),
            ],
        ]);
    }

    public function teacher(Staff $staff, TimetableService $timetable): JsonResponse
    {
        $published = $this->published($timetable);

        return response()->json([
            'data' => [
                'for' => ['staff_id' => $staff->id, 'name' => $staff->fullName()],
                'timetable' => $this->stamp($published),
                'week' => $this->week($timetable->teacherGrid($published, $staff), withClass: true),
            ],
        ]);
    }

    /** The signed-in teacher's own week - what the app opens on. */
    public function mine(Request $request, TimetableService $timetable): JsonResponse
    {
        $staff = $request->user()->staff;

        if (! $staff) {
            throw new AuthorizationException(__('This account is not linked to a staff record.'));
        }

        return $this->teacher($staff, $timetable);
    }

    private function published(TimetableService $timetable): Timetable
    {
        return $timetable->current()
            ?? throw new DomainRefusal(__('No timetable has been published yet.'));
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
