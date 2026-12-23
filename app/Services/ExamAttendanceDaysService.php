<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamAttendanceDay;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Support\Attendance\AttendanceStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Exam attendance (owner, 2026-10-26): the days each student attended out
 * of the days counted, for an exam - what the report card, the marks
 * register and the result print ("120/134").
 *
 *   - **worked out** from Student attendance between the exam's
 *     attendance_from and attendance_to; blank, the session's first day and
 *     the exam's own last day if it is dated, else today (the session's last
 *     day once it is over);
 *   - **corrected** on Examination -> Exam attendance: a student's typed
 *     figure wins over the register's. Typed back to the register's figure,
 *     or emptied, the correction goes and the register counts again.
 *
 * Every screen and print reads it through totals(), so all show one figure.
 * The one writer of `exam_attendance_days` and of an exam's attendance dates.
 */
class ExamAttendanceDaysService
{
    /** The most days a session can count. */
    public const MAX_DAYS = 366;

    public function __construct(private readonly AttendanceService $attendance) {}

    /**
     * The days counted for an exam, and whether each end is the exam's own.
     *
     * @return array{from: ?Carbon, to: ?Carbon, own_from: bool, own_to: bool}
     */
    public function period(Exam $exam): array
    {
        $session = AcademicSession::query()->find($exam->academic_session_id);
        $sessionEnd = $session?->ends_on && $session->ends_on->isPast() ? $session->ends_on : today();

        return [
            'from' => $exam->attendance_from ?? $session?->starts_on,
            // An exam that still has dates counts up to its last day.
            'to' => $exam->attendance_to ?? $exam->ends_on ?? $sessionEnd,
            'own_from' => $exam->attendance_from !== null,
            'own_to' => $exam->attendance_to !== null,
        ];
    }

    /** Set the days an exam counts; blank leaves that end to the session. */
    public function setPeriod(Exam $exam, ?string $from, ?string $to): Exam
    {
        RolloverService::assertOpen($exam->academic_session_id);

        $session = AcademicSession::query()->findOrFail($exam->academic_session_id);
        $from = $from ? Carbon::parse($from)->startOfDay() : null;
        $to = $to ? Carbon::parse($to)->startOfDay() : null;

        foreach (['attendance_from' => $from, 'attendance_to' => $to] as $field => $day) {
            if ($day && (($session->starts_on && $day->lt($session->starts_on)) || ($session->ends_on && $day->gt($session->ends_on)))) {
                throw DomainRefusal::forField($field, __('Pick a day inside the session, :from to :to.', [
                    'from' => $session->starts_on?->format('d/m/Y'), 'to' => $session->ends_on?->format('d/m/Y'),
                ]));
            }
        }

        if ($from && $to && $from->gt($to)) {
            throw DomainRefusal::forField('attendance_to', __('The last day counted comes before the first.'));
        }

        $exam->update(['attendance_from' => $from, 'attendance_to' => $to]);

        return $exam->fresh();
    }

    /**
     * Each student's figure for an exam in a class (a section, or all of it):
     * student id => attended, out of, the text a report card prints, the
     * percentage, and whether it was corrected by hand.
     *
     * @return Collection<int, array{attended: float, marked: int, text: string, percent: ?float, corrected: bool}>
     */
    public function totals(Exam $exam, int $classId, ?int $sectionId = null): Collection
    {
        $auto = $this->worked($exam, $classId, $sectionId);

        $typed = ExamAttendanceDay::query()
            ->where('exam_id', $exam->id)
            ->where('school_class_id', $classId)
            ->when($sectionId, fn ($q) => $q->where('section_id', $sectionId))
            ->get()
            ->keyBy('student_id');

        return $auto->keys()->merge($typed->keys())->unique()->mapWithKeys(function ($sid) use ($auto, $typed) {
            $own = $typed->get($sid);
            [$attended, $marked] = $own ? [(float) $own->attended, (int) $own->out_of] : [$auto[$sid]['attended'], $auto[$sid]['marked']];

            return [(int) $sid => self::figure($attended, $marked) + ['corrected' => $own !== null]];
        });
    }

    /**
     * The Exam attendance page: a section's students with the register's
     * figure and the one in use.
     *
     * @return Collection<int, array{enrollment: Enrollment, auto: ?array{attended: float, marked: int}, attended: ?float, out_of: ?int, corrected: bool}>
     */
    public function sheet(Exam $exam, SchoolClass $class, ?Section $section): Collection
    {
        $auto = $this->worked($exam, $class->id, $section?->id);
        $typed = ExamAttendanceDay::query()
            ->where('exam_id', $exam->id)
            ->where('school_class_id', $class->id)
            ->get()
            ->keyBy('student_id');

        return $this->roster($exam, $class, $section)->map(function (Enrollment $enrollment) use ($auto, $typed) {
            $sid = (int) $enrollment->student_id;
            $own = $typed->get($sid);
            $register = $auto->get($sid);

            return [
                'enrollment' => $enrollment,
                'auto' => $register,
                'attended' => $own ? (float) $own->attended : ($register['attended'] ?? null),
                'out_of' => $own ? (int) $own->out_of : ($register['marked'] ?? null),
                'corrected' => $own !== null,
            ];
        });
    }

    /**
     * Save the figures typed for a section: student id => [attended, out_of].
     * A figure equal to the register's, or both boxes empty, is no
     * correction. A row with a problem is not saved; the others are.
     *
     * @param  array<int|string, array{attended?: mixed, out_of?: mixed}>  $rows
     * @return array{saved: int, errors: array<int, string>}
     */
    public function save(Exam $exam, SchoolClass $class, ?Section $section, array $rows, User $user): array
    {
        RolloverService::assertOpen($exam->academic_session_id);

        $roster = $this->roster($exam, $class, $section)->keyBy('student_id');
        $auto = $this->worked($exam, $class->id, $section?->id);
        $saved = 0;
        $errors = [];

        DB::transaction(function () use ($exam, $class, $rows, $user, $roster, $auto, &$saved, &$errors) {
            foreach ($rows as $studentId => $row) {
                $sid = (int) $studentId;
                $enrollment = $roster->get($sid);

                if (! $enrollment) {
                    $errors[$sid] = __('This student is not on this list.');

                    continue;
                }

                $attended = trim((string) ($row['attended'] ?? ''));
                $outOf = trim((string) ($row['out_of'] ?? ''));
                $register = $auto->get($sid);
                $where = ['exam_id' => $exam->id, 'student_id' => $sid];

                if ($attended === '' && $outOf === '') {
                    $saved += ExamAttendanceDay::query()->where($where)->delete() > 0 ? 1 : 0;

                    continue;
                }

                if ($problem = self::problem($attended, $outOf)) {
                    $errors[$sid] = $problem;

                    continue;
                }

                // The register's own figure is no correction.
                if ($register && (float) $attended === $register['attended'] && (int) $outOf === $register['marked']) {
                    ExamAttendanceDay::query()->where($where)->delete();
                    $saved++;

                    continue;
                }

                ExamAttendanceDay::query()->updateOrCreate($where, [
                    'school_class_id' => $class->id,
                    'section_id' => $enrollment->section_id,
                    'attended' => (float) $attended,
                    'out_of' => (int) $outOf,
                    'updated_by' => $user->id,
                ]);
                $saved++;
            }
        });

        return ['saved' => $saved, 'errors' => $errors];
    }

    // ------------------------------------------------------------ internal

    /** What is wrong with a typed figure, or null. */
    private static function problem(string $attended, string $outOf): ?string
    {
        if (! ctype_digit($outOf) || (int) $outOf < 1 || (int) $outOf > self::MAX_DAYS) {
            return __('Out of is the days counted - a whole number from 1 to :max.', ['max' => self::MAX_DAYS]);
        }

        // Half days count as half: 120 or 120.5.
        if (! preg_match('/^\d{1,3}(\.[05])?$/', $attended)) {
            return __('Days attended is a number like 120, or 120.5 for a half day.');
        }

        if ((float) $attended > (int) $outOf) {
            return __('Days attended cannot be more than :n.', ['n' => (int) $outOf]);
        }

        return null;
    }

    /** @return array{attended: float, marked: int, text: string, percent: ?float} */
    private static function figure(float $attended, int $marked): array
    {
        return [
            'attended' => $attended,
            'marked' => $marked,
            'text' => MarkEntryService::number($attended).'/'.$marked,
            'percent' => AttendanceStatus::percent($attended, $marked),
        ];
    }

    /**
     * The daily register's figure over the exam's days: student id =>
     * attended, marked.
     *
     * @return Collection<int, array{attended: float, marked: int}>
     */
    private function worked(Exam $exam, int $classId, ?int $sectionId): Collection
    {
        $period = $this->period($exam);

        if (! $period['from'] || ! $period['to'] || $period['from']->gt($period['to'])) {
            return collect();
        }

        return $this->attendance->studentTotals($period['from'], $period['to'], $classId, $sectionId)
            ->filter(fn (array $row) => $row['student'] !== null)
            ->keyBy(fn (array $row) => (int) $row['student']->id)
            ->map(fn (array $row) => ['attended' => (float) $row['attended'], 'marked' => (int) $row['marked']]);
    }

    /**
     * A section's active students in the exam's session, by roll number.
     *
     * @return Collection<int, Enrollment>
     */
    private function roster(Exam $exam, SchoolClass $class, ?Section $section): Collection
    {
        return Enrollment::query()
            ->where('academic_session_id', $exam->academic_session_id)
            ->where('school_class_id', $class->id)
            ->when($section, fn ($q) => $q->where('section_id', $section->id))
            ->where('status', 'ACTIVE')
            ->with('student')
            ->get()
            ->filter(fn (Enrollment $enrollment) => $enrollment->student !== null)
            ->sortBy(fn (Enrollment $enrollment) => [$enrollment->roll_no === null ? 1 : 0, (int) $enrollment->roll_no, $enrollment->student->first_name])
            ->values();
    }
}
