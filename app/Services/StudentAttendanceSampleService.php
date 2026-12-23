<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Holiday;
use App\Models\User;
use App\Support\Access\TeachingScope;
use App\Support\Attendance\AttendanceStatus;
use App\Support\Imports\Sheet;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The sample file for Student attendance -> Import from Excel (owner,
 * 2026-11-09: "sample file download ka vi dena taki user ko pata chale kis
 * format main keya data rakhna hai").
 *
 * Three sheets:
 *   - Student Attendance: the headings the import reads, and four example
 *     rows on recent school days for students SAMPLE-1 to SAMPLE-4 that
 *     nobody is, so a sample uploaded by mistake is left out at Check.
 *   - How to fill: one short line per column, and what each status code means.
 *   - Student list: every student enrolled this session that the person may
 *     mark (a teacher: only their own classes), to copy from.
 */
class StudentAttendanceSampleService
{
    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly TeachingScope $scope,
    ) {}

    public function download(AcademicSession $session, User $user): StreamedResponse
    {
        $name = sprintf('student-attendance-sample-%s.xlsx', preg_replace('/[^A-Za-z0-9-]+/', '-', (string) $session->name));

        return response()->streamDownload(fn () => $this->write('php://output', $session, $user), $name, [
            'Content-Type' => Sheet::MIME,
        ]);
    }

    public function write(string $target, AcademicSession $session, User $user): void
    {
        $students = $this->students($session, $user);

        Sheet::writeBook($target, [
            [
                'name' => StudentAttendanceImportService::SHEET,
                'headings' => StudentAttendanceImportService::HEADINGS,
                'rows' => $this->examples($session, $students),
                'widths' => [1 => 16, 2 => 28, 3 => 14, 4 => 10, 5 => 14, 6 => 12, 7 => 36],
            ],
            [
                'name' => 'How to fill',
                'headings' => [__('How to fill the Student Attendance sheet')],
                'rows' => array_map(fn (string $line) => [$line], $this->howTo($session)),
                'widths' => [1 => 120],
            ],
            [
                'name' => 'Student list',
                'headings' => ['Admission No', 'Student Name', 'Class', 'Section'],
                'rows' => array_map(fn (array $s) => [$s['admission_no'], $s['name'], $s['class'], $s['section']], $students),
                'widths' => [1 => 16, 2 => 30, 3 => 16, 4 => 10],
            ],
        ]);
    }

    /** @return list<string> */
    private function howTo(AcademicSession $session): array
    {
        $codes = array_map(
            fn (string $code) => '      '.$code.' = '.AttendanceStatus::label($code),
            AttendanceStatus::forStudents(),
        );

        return [
            __('Type on the "Student Attendance" sheet only. Do not change its first row (the headings).'),
            __('One row = one student on one day.'),
            __('The SAMPLE-1 to SAMPLE-4 rows are only examples. They belong to no student. Delete them and type your own rows.'),
            __('Admission No: the student\'s admission number. Copy it from the "Student list" sheet. Must be filled.'),
            __('Student Name: the student\'s name, as in the ERP. Must be filled.'),
            __('Class: the student\'s class, for example :class. You may leave it empty. If you fill it, it must be the student\'s class.', ['class' => 'VI']),
            __('Section: the student\'s section, for example A. You may leave it empty. If you fill it, it must be the student\'s section.'),
            __('Date: the day, as DD-MM-YYYY, for example :date. It must be in this session (:session), not after today, and not a Sunday or a holiday.', [
                'date' => now()->format('d-m-Y'),
                'session' => $session->name,
            ]),
            __('Status: one of these letters (or the word after it):'),
            ...$codes,
            __('Remark: a short note, for example "Fever". You may leave it empty. Up to :max letters.', ['max' => StudentAttendanceImportService::REMARK_MAX]),
            __('The same student on the same day must be on one row only.'),
            __('A day already marked in the ERP is not changed, unless you tick "Replace days already marked" on the import page.'),
            __('Then go to Student attendance -> Import from Excel, upload this file and press Check. Nothing is saved until you press Import.'),
        ];
    }

    /**
     * Four example rows, for students SAMPLE-1 to SAMPLE-4 that nobody is:
     * a sample uploaded unchanged is left out at Check ("not in the ERP")
     * and never marks a real child (as the fee payments template does). The
     * class and section are the first real student's, so they look familiar.
     *
     * @param  list<array{admission_no: string, name: string, class: ?string, section: ?string}>  $students
     * @return list<list<string|null>>
     */
    private function examples(AcademicSession $session, array $students): array
    {
        $days = $this->recentDays($session);
        $last = $days[1] ?? $days[0];
        $before = $days[0];
        $class = $students[0]['class'] ?? 'VI';
        $section = $students[0]['section'] ?? 'A';

        $marks = [
            [$last, AttendanceStatus::PRESENT, null],
            [$last, AttendanceStatus::ABSENT, __('Fever')],
            [$last, AttendanceStatus::LATE, __('Came at 9:30')],
            [$before, AttendanceStatus::label(AttendanceStatus::PRESENT), null],
        ];

        $rows = [];

        foreach ($marks as $i => [$day, $status, $remark]) {
            $n = $i + 1;
            $rows[] = ['SAMPLE-'.$n, 'Sample Student '.$n, $class, $section, $day, $status, $remark];
        }

        return $rows;
    }

    /**
     * The last two school days up to today (or the session's end), as
     * DD-MM-YYYY text - the session's first day when it has not started.
     *
     * @return list<string>
     */
    private function recentDays(AcademicSession $session): array
    {
        $today = CarbonImmutable::today();
        $starts = CarbonImmutable::parse($session->starts_on);
        $ends = CarbonImmutable::parse($session->ends_on);
        $upTo = $today->gt($ends) ? $ends : $today;

        if ($upTo->lt($starts)) {
            return [$starts->format('d-m-Y')];
        }

        $days = array_values(array_filter(
            $this->attendance->recentWorkingDays(Carbon::parse($upTo), 2, Holiday::APPLIES_STUDENTS),
            fn ($d) => ! CarbonImmutable::parse($d)->lt($starts),
        ));

        return $days === [] ? [$upTo->format('d-m-Y')] : array_map(fn ($d) => CarbonImmutable::parse($d)->format('d-m-Y'), $days);
    }

    /**
     * This session's students the person may mark, by class, section, name.
     *
     * @return list<array{admission_no: string, name: string, class: ?string, section: ?string}>
     */
    private function students(AcademicSession $session, User $user): array
    {
        return $this->scope->onEnrollments(Enrollment::query(), $user, (int) $session->id)
            ->where('academic_session_id', $session->id)
            ->where('status', 'ACTIVE')
            ->with(['student', 'schoolClass', 'section'])
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null)
            ->sortBy(fn (Enrollment $e) => [(int) ($e->schoolClass?->sequence ?? 0), (string) ($e->section?->name ?? ''), mb_strtolower($e->student->fullName())])
            ->map(fn (Enrollment $e) => [
                'admission_no' => (string) $e->student->admission_no,
                'name' => $e->student->fullName(),
                'class' => $e->schoolClass?->name,
                'section' => $e->section?->name,
            ])
            ->values()
            ->all();
    }
}
