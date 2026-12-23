<?php

namespace App\Support\Demo;

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Holiday;
use App\Models\StudentAttendance;
use App\Services\AttendanceService;
use App\Support\Attendance\AttendanceStatus as Status;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Student attendance for every school day of the session so far, for every
 * student on the roll (demo data only).
 *
 * Bulk-inserted, not saved section by section through
 * AttendanceService::saveSection(): that call pushes every mark to the
 * parents' phones (AttendancePushService) and fires the absent alert - half a
 * year of back-dated "your child was absent" messages is exactly what a demo
 * must not send. The rows are shaped exactly as saveSection() writes them,
 * and the calendar question (Sunday, holiday, outside the session) is still
 * asked of AttendanceService.
 *
 * Insert-or-ignore on the (student, date) key: a day somebody already marked
 * keeps its mark, and a second run adds nothing.
 */
final class DemoAttendance
{
    public const KEY = 'attendance_id_ranges';

    public function __construct(private readonly AttendanceService $attendance) {}

    /** @return array{created: int, skipped: int, note: string} */
    public function fill(AcademicSession $session, int $userId, DemoManifest $manifest): array
    {
        $today = CarbonImmutable::today();
        $last = CarbonImmutable::parse($session->ends_on)->min($today);
        $days = [];

        for ($day = CarbonImmutable::parse($session->starts_on); $day->lte($last); $day = $day->addDay()) {
            if ($this->attendance->closedReason($day, Holiday::APPLIES_STUDENTS) === null) {
                $days[] = $day;
            }
        }

        $enrollments = Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where('status', 'ACTIVE')
            ->whereNotNull('school_class_id')
            ->with('student:id,admission_date')
            ->get();

        if ($days === [] || $enrollments->isEmpty()) {
            return ['created' => 0, 'skipped' => 0, 'note' => 'no school days or nobody on the roll'];
        }

        $before = (int) DB::table('student_attendances')->max('id');
        $now = now();
        $created = 0;
        $possible = 0;
        $buffer = [];

        foreach ($enrollments as $enrollment) {
            $sid = (int) $enrollment->student_id;
            // Same student, same register, every run.
            mt_srand(crc32('attendance-'.$sid));
            $target = $this->targetPercent($sid);
            $joined = $enrollment->student?->admission_date
                ? CarbonImmutable::parse($enrollment->student->admission_date)->startOfDay()
                : null;

            foreach ($days as $day) {
                if ($joined !== null && $day->lt($joined)) {
                    continue;
                }

                $possible++;
                $buffer[] = [
                    'school_id' => $enrollment->school_id,
                    'academic_session_id' => $enrollment->academic_session_id,
                    'student_id' => $sid,
                    'enrollment_id' => $enrollment->id,
                    'school_class_id' => $enrollment->school_class_id,
                    'section_id' => $enrollment->section_id,
                    'date' => $day->toDateString(),
                    'status' => $this->status($target),
                    'remark' => null,
                    'marked_by' => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                if (count($buffer) >= 1000) {
                    $created += $this->flush($buffer);
                    $buffer = [];
                }
            }
        }

        $created += $this->flush($buffer);
        $after = (int) DB::table('student_attendances')->max('id');

        if ($created > 0) {
            $manifest->add(self::KEY, [[$before + 1, $after]]);
        }

        return [
            'created' => $created,
            'skipped' => $possible - $created,
            'note' => count($days).' school days, '.$enrollments->count().' students',
        ];
    }

    /** Take away only the rows this command inserted. */
    public function remove(DemoManifest $manifest, int $userId): int
    {
        $removed = 0;

        foreach ($manifest->get(self::KEY) as $range) {
            [$from, $to] = array_map('intval', (array) $range);
            $removed += StudentAttendance::query()
                ->whereBetween('id', [$from, $to])
                ->where('marked_by', $userId)
                ->whereNull('remark')
                ->delete();
        }

        $manifest->forget(self::KEY);

        return $removed;
    }

    /**
     * How often a student is in: about 85% of the roll 90-98%, 10% 75-89%
     * and 5% below 75%, so every band of the class-wise report has people.
     */
    private function targetPercent(int $studentId): int
    {
        $band = crc32('attendance-band-'.$studentId) % 100;

        return match (true) {
            $band < 85 => mt_rand(90, 98),
            $band < 95 => mt_rand(75, 89),
            default => mt_rand(58, 74),
        };
    }

    /** One day's mark: mostly present, some late; away is absent, leave or a half day. */
    private function status(int $target): string
    {
        if (mt_rand(1, 1000) <= $target * 10) {
            return mt_rand(1, 100) <= 4 ? Status::LATE : Status::PRESENT;
        }

        $roll = mt_rand(1, 100);

        return match (true) {
            $roll <= 60 => Status::ABSENT,
            $roll <= 85 => Status::LEAVE,
            default => Status::HALF_DAY,
        };
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function flush(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        return DB::transaction(fn () => StudentAttendance::query()->insertOrIgnore($rows));
    }
}
