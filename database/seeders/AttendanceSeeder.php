<?php

namespace Database\Seeders;

use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\StaffAttendance;
use App\Services\AttendanceService;
use App\Support\Attendance\AttendanceStatus as Status;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Attendance for every working day of the session so far, for every section
 * and the staff, so the month report, the year summary, the dashboard chart
 * and the percentages have something to show on a fresh install.
 *
 * Today is left unmarked on purpose: the day sheet and the dashboard's
 * "still to mark" list then open on real work, not a finished day.
 * Written through AttendanceService, like every other attendance row.
 */
class AttendanceSeeder extends Seeder
{
    public function run(): void
    {
        $context = app(SchoolContext::class);

        $session = $context->session();

        if ($session === null) {
            return;
        }

        $attendance = app(AttendanceService::class);
        mt_srand(2026);

        // From the first day of the session to yesterday; markingRefusal()
        // leaves out Sundays, holidays and anything outside the session.
        $days = [];

        for ($day = CarbonImmutable::parse($session->starts_on); $day->lt(today()); $day = $day->addDay()) {
            if ($attendance->markingRefusal($day) === null) {
                $days[] = $day;
            }
        }

        // Fills gaps rather than starting over: a student already marked on a
        // day keeps that mark, so this can run again after new admissions.
        foreach ($days as $day) {
            foreach ($attendance->daySheet($day) as $row) {
                if ($row['marked'] >= $row['total']) {
                    continue;
                }

                $roster = $attendance->sectionRoster($row['class'], $row['section'], $day);

                $marks = $roster->mapWithKeys(fn ($r) => [
                    $r['enrollment']->student_id => $r['mark']
                        ? ['status' => $r['mark']->status, 'remark' => $r['mark']->remark]
                        : ['status' => $this->pick(Status::forStudents(), $this->presentChance($r['enrollment']->student_id))],
                ])->all();

                $attendance->saveSection(
                    SchoolClass::find($row['class']->id),
                    $row['section'] ? Section::find($row['section']->id) : null,
                    $day,
                    $marks,
                );
            }

            if (StaffAttendance::query()->whereDate('date', $day)->exists()) {
                continue;
            }

            $staff = $attendance->staffRoster($day)->mapWithKeys(fn ($r) => [
                $r['staff']->id => [
                    'status' => $status = $this->pick(Status::forStaff()),
                    'check_in' => in_array($status, ['P', 'OD', 'H'], true) ? sprintf('08:%02d', mt_rand(10, 29)) : ($status === 'L' ? sprintf('09:%02d', mt_rand(5, 40)) : null),
                    'check_out' => in_array($status, ['P', 'L', 'OD'], true) ? sprintf('15:%02d', mt_rand(0, 45)) : null,
                ],
            ])->all();

            $attendance->saveStaff($day, $staff);
        }
    }

    /**
     * Most students are in most days; one in eleven is often away, so the
     * below-75% views have somebody to show.
     */
    private function presentChance(int $studentId): int
    {
        return $studentId % 11 === 0 ? 62 : 91;
    }

    /** Mostly present, the way a real register reads. */
    private function pick(array $allowed, int $present = 90): string
    {
        $roll = mt_rand(1, 100);
        $away = 100 - $present;

        $code = match (true) {
            $roll <= $present => 'P',
            $roll <= $present + (int) ceil($away * 0.5) => 'A',
            $roll <= $present + (int) ceil($away * 0.7) => 'L',
            $roll <= $present + (int) ceil($away * 0.8) => 'H',
            default => 'LV',
        };

        return in_array($code, $allowed, true) ? $code : 'P';
    }
}
