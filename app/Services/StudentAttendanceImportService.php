<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Enrollment;
use App\Models\Holiday;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\User;
use App\Support\Access\TeachingScope;
use App\Support\Attendance\AttendanceStatus;
use App\Support\Context\SchoolContext;
use App\Support\Imports\ImportParts;
use App\Support\Imports\NotImported;
use App\Support\Imports\Sheet;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Student attendance typed in Excel, brought into the register (owner,
 * 2026-11-09: "staff attendance and student attendance excel se import kar
 * sake").
 *
 * One row is one student on one day: Admission No, Student Name, Class,
 * Section, Date, Status, Remark. Nothing is guessed. A row comes in only when
 * its admission number is one student enrolled this session, the name on the
 * row is that student's, the class and section (when typed) are the ones the
 * student is in this session, the date can be marked (in the session, not
 * ahead of today, not a Sunday or a students' holiday - the register's own
 * rule, AttendanceService::markingRefusal), the status is one the register
 * knows, and the person importing may mark that class (a teacher or class
 * teacher: only the sections they are class teacher of - TeachingScope).
 *
 * A day already marked for the student is left alone unless $replace is on.
 * The same student on the same day twice in the sheet: the later row is left
 * out. Every row left out says why in plain words, with its line on the sheet.
 *
 * Writing goes through AttendanceService::markStudentDay (it fills the
 * enrollment, class, section and session), all rows in one transaction. No
 * absence message goes out to parents: this is the register being filled in
 * after the fact, not today's roll call.
 */
class StudentAttendanceImportService
{
    public const SHEET = 'Student Attendance';

    /** The sheet's headings, in the order the sample has them. */
    public const HEADINGS = ['Admission No', 'Student Name', 'Class', 'Section', 'Date', 'Status', 'Remark'];

    public const REMARK_MAX = 120;

    /** The headings, compared without case, spacing or punctuation. */
    private const COLUMNS = [
        'admission_no' => ['admission no', 'admission number', 'adm no', 'admission'],
        'name' => ['student name', 'name', 'student'],
        'class' => ['class', 'class name'],
        'section' => ['section', 'sec'],
        'date' => ['date', 'attendance date', 'day'],
        'status' => ['status', 'attendance', 'mark'],
        'remark' => ['remark', 'remarks', 'reason', 'note'],
    ];

    /** Without these a row cannot be read at all. */
    private const REQUIRED = ['admission_no', 'name', 'date', 'status'];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly AttendanceService $attendance,
        private readonly TeachingScope $scope,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * The rows of the sheet, in sheet order. $onProgress($rowsRead, null)
     * after each row (the total is not known until the end).
     *
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     * @return array{headings: list<string>, rows: list<array<string, mixed>>}
     */
    public function read(string $file, ?string $sheetName = self::SHEET, ?callable $onProgress = null): array
    {
        if (! is_file($file)) {
            throw new DomainRefusal(__('The file could not be found. Upload it again.'));
        }

        $isCsv = str_ends_with(strtolower($file), '.csv');
        $columns = null;
        $headings = [];
        $rows = [];

        foreach (Sheet::rows($file, $isCsv ? null : $sheetName) as $number => $cells) {
            if ($columns === null) {
                if (Sheet::isBlankRow($cells)) {
                    continue;
                }

                $headings = array_map(fn ($cell) => (string) Sheet::text($cell), $cells);
                $columns = $this->columns($headings);

                continue;
            }

            if (Sheet::isBlankRow($cells)) {
                continue;
            }

            $at = fn (string $key) => isset($columns[$key]) ? ($cells[$columns[$key]] ?? null) : null;

            $rows[] = [
                // The line on the sheet, as the office sees it in Excel.
                'row' => $number + 1,
                'cells' => array_map(fn ($cell) => Sheet::text($cell), array_pad($cells, count($headings), null)),
                'admission_no' => Sheet::text($at('admission_no')),
                'name' => Sheet::text($at('name')),
                'class' => Sheet::text($at('class')),
                'section' => Sheet::text($at('section')),
                'date' => Sheet::date($at('date')),
                'date_text' => Sheet::text($at('date')),
                'status_text' => Sheet::text($at('status')),
                'remark' => Sheet::text($at('remark')),
            ];

            $onProgress !== null && $onProgress(count($rows), null);
        }

        if ($columns === null) {
            throw new DomainRefusal($sheetName !== null && ! $isCsv
                ? __('The Excel has no sheet called ":sheet", or it is empty. Use the sample file.', ['sheet' => $sheetName])
                : __('The sheet is empty.'));
        }

        return ['headings' => $headings, 'rows' => $rows];
    }

    /**
     * Check every row and - with $commit - write the good ones.
     * $onProgress($done, $total, $phase) as it goes: "check" per row of the
     * sheet, "save" per row written (only with $commit).
     *
     * @param  array{headings: list<string>, rows: list<array<string, mixed>>}  $sheet  from read()
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     * @param  bool  $log  false for a part of an import run in parts: the page logs the whole import once (logImported())
     * @return array{imported: list<array<string, mixed>>, rejected: list<array<string, mixed>>}
     */
    public function import(array $sheet, bool $commit, User $by, bool $replace = false, ?callable $onProgress = null, bool $log = true): array
    {
        $session = $this->context->session();

        if ($session === null) {
            throw new DomainRefusal(__('There is no current session yet. Start one on Sessions first.'));
        }

        if ($commit && $session->isClosed()) {
            throw new DomainRefusal(__('The :session session is closed, so no attendance can be brought into it.', ['session' => $session->name]));
        }

        $enrollments = $this->enrollments((int) $session->id);
        $statuses = $this->statuses();
        $refusals = [];
        $seen = [];
        $candidates = [];
        $rejected = [];
        $total = count($sheet['rows']);

        $onProgress !== null && $onProgress(0, $total, 'check');

        foreach ($sheet['rows'] as $i => $row) {
            $onProgress !== null && $i > 0 && $onProgress($i, $total, 'check');

            $reason = null;
            $enrollment = null;
            $status = null;

            $no = $row['admission_no'];
            $lookup = $no === null ? null : $this->key($no);

            if ($no === null) {
                $reason = __('Admission No is blank.');
            } elseif (! isset($enrollments[$lookup])) {
                $reason = $this->missing($no);
            } elseif (count($enrollments[$lookup]) > 1) {
                $reason = __('More than one student has Admission No :no. Fix it on the Students page first.', ['no' => $no]);
            } else {
                $enrollment = $enrollments[$lookup][0];
            }

            $student = $enrollment?->student;

            if ($reason === null && $student !== null) {
                $reason = $this->checkStudent($row, $enrollment, $student, $by);
            }

            if ($reason === null) {
                if ($row['date_text'] === null) {
                    $reason = __('Date is blank.');
                } elseif ($row['date'] === null) {
                    $reason = __('":date" is not a date. Type it as DD-MM-YYYY, for example :example.', ['date' => $row['date_text'], 'example' => now()->format('d-m-Y')]);
                } else {
                    $reason = $refusals[$row['date']] ??= ($this->attendance->markingRefusal(Carbon::parse($row['date']), Holiday::APPLIES_STUDENTS) ?? '');
                    $reason = $reason === '' ? null : $reason;
                }
            }

            // Student and day known: a second row for the same pair is a repeat,
            // whatever else is wrong with either of them.
            if ($reason === null) {
                $pair = $student->id.'|'.$row['date'];

                if (isset($seen[$pair])) {
                    $reason = __('Repeated row: line :line already has this student on this day.', ['line' => $seen[$pair]]);
                } else {
                    $seen[$pair] = $row['row'];
                }
            }

            if ($reason === null) {
                $status = $row['status_text'] === null ? null : ($statuses[$this->squash($row['status_text'])] ?? null);

                if ($row['status_text'] === null) {
                    $reason = __('Status is blank. Use one of: :codes.', ['codes' => $this->codesText()]);
                } elseif ($status === null) {
                    $reason = __('Status ":status" is not known. Use one of: :codes.', ['status' => $row['status_text'], 'codes' => $this->codesText()]);
                } elseif ($row['remark'] !== null && mb_strlen($row['remark']) > self::REMARK_MAX) {
                    $reason = __('Remark is too long: keep it under :max letters.', ['max' => self::REMARK_MAX]);
                }
            }

            if ($reason !== null) {
                $rejected[] = $this->rejectedRow($row, $reason, $student);

                continue;
            }

            $candidates[] = ['row' => $row, 'enrollment' => $enrollment, 'status' => $status];
        }

        $onProgress !== null && $onProgress($total, $total, 'check');

        // Days already in the register for these students, in one query.
        $marked = $this->alreadyMarked($candidates);
        $accepted = [];

        foreach ($candidates as $candidate) {
            $row = $candidate['row'];
            $student = $candidate['enrollment']->student;
            $was = $marked[$student->id.'|'.$row['date']] ?? null;

            if ($was !== null && ! $replace) {
                $rejected[] = $this->rejectedRow($row, __('Already marked on :date (:status). Tick "Replace days already marked" to change it.', [
                    'date' => Carbon::parse($row['date'])->format('d/m/Y'),
                    'status' => AttendanceStatus::label($was),
                ]), $student);

                continue;
            }

            $accepted[] = $candidate + ['was' => $was];
        }

        if ($commit && $accepted !== []) {
            $saving = count($accepted);
            $onProgress !== null && $onProgress(0, $saving, 'save');

            DB::transaction(function () use ($accepted, $by, $onProgress, $saving) {
                foreach ($accepted as $i => $a) {
                    $this->attendance->markStudentDay($a['enrollment'], Carbon::parse($a['row']['date']), $a['status'], $a['row']['remark'], $by->id);
                    $onProgress !== null && $onProgress($i + 1, $saving, 'save');
                }
            });

            if ($log) {
                $this->logImported(count($accepted), count(array_filter($accepted, fn (array $a) => $a['was'] !== null)));
            }
        }

        $imported = array_map(fn (array $a) => [
            'row' => $a['row']['row'],
            'student_id' => $a['enrollment']->student_id,
            'admission_no' => (string) $a['enrollment']->student->admission_no,
            'name' => $a['enrollment']->student->fullName(),
            'class' => $this->classLabel($a['enrollment']),
            'date' => $a['row']['date'],
            'status' => $a['status'],
            'remark' => $a['row']['remark'],
            'replaced' => $a['was'] !== null,
        ], $accepted);

        usort($rejected, fn (array $a, array $b) => $a['row'] <=> $b['row']);

        return ['imported' => $imported, 'rejected' => $rejected];
    }

    /** The activity log line of an import: $rows rows in, $replaced of them over a mark already there. */
    public function logImported(int $rows, int $replaced): void
    {
        $this->activity->log('attendance.students.imported', sprintf(
            'Student attendance imported from Excel: %d rows (%d replaced a mark already there)',
            $rows, $replaced,
        ));
    }

    /**
     * The sheet's rows in parts for an import run in parts (owner,
     * 2026-11-14): about $size rows each, one student's day always in one
     * part, so a repeated row is still caught as a repeat.
     *
     * @param  list<array<string, mixed>>  $rows  from read()
     * @return list<list<array<string, mixed>>>
     */
    public function parts(array $rows, int $size = ImportParts::SIZE): array
    {
        return ImportParts::of($rows, fn (array $row) => $row['admission_no'] === null || $row['date'] === null
            ? 'row-'.$row['row']
            : $this->key((string) $row['admission_no']).'|'.$row['date'], $size);
    }

    /**
     * The counts of an import() result, for the screen.
     *
     * @param  array{imported: list<array<string, mixed>>, rejected: list<array<string, mixed>>}  $result
     * @return array{rows_in: int, rows_out: int, new: int, replaced: int, students: int, days: int}
     */
    public static function totals(array $result): array
    {
        $in = collect($result['imported']);

        return [
            'rows_in' => $in->count(),
            'rows_out' => count($result['rejected']),
            'new' => $in->where('replaced', false)->count(),
            'replaced' => $in->where('replaced', true)->count(),
            'students' => $in->pluck('student_id')->unique()->count(),
            'days' => $in->pluck('date')->unique()->count(),
        ];
    }

    /**
     * The rows left out as the "not imported" workbook (NotImported): the
     * sheet's own columns in its own order, the rows as typed, and a "Why
     * not imported" column - to fix and upload again on the same page.
     * Returns the kept file's id.
     *
     * @param  list<string>  $headings  the sheet's own headings
     * @param  array{rejected: list<array<string, mixed>>}  $result
     */
    public static function notImported(array $headings, array $result): string
    {
        $rejected = $result['rejected'];
        usort($rejected, fn (array $a, array $b) => (int) $a['row'] <=> (int) $b['row']);

        return NotImported::keep(self::SHEET, $headings, array_map(
            fn (array $r) => [(array) $r['cells'], NotImported::reason((int) $r['row'], (string) $r['reason'])],
            $rejected,
        ));
    }

    /** The status codes and what they mean, for the sample and the reasons: "P (Present), A (Absent)...". */
    public static function codesText(): string
    {
        return implode(', ', array_map(fn (string $code) => $code.' ('.AttendanceStatus::label($code).')', AttendanceStatus::forStudents()));
    }

    // ---------------------------------------------------------------- rows

    /** Name, class, section and whether this person may mark the student's class. */
    private function checkStudent(array $row, Enrollment $enrollment, Student $student, User $by): ?string
    {
        if ($row['name'] === null) {
            return __('Student Name is blank.');
        }

        if (! $this->sameName($student->fullName(), $row['name'])) {
            return __('The name does not match: Admission No :no is :name in the ERP.', ['no' => $student->admission_no, 'name' => $student->fullName()]);
        }

        $className = (string) ($enrollment->schoolClass?->name ?? '');
        $classCode = (string) ($enrollment->schoolClass?->code ?? '');
        $sectionName = (string) ($enrollment->section?->name ?? '');

        $classDiffers = $row['class'] !== null && ! in_array($this->bare($row['class'], 'class'), array_filter([
            $this->bare($className, 'class'), $this->bare($classCode, 'class'),
        ]), true);
        $sectionDiffers = $row['section'] !== null && $this->bare($row['section'], 'section') !== $this->bare($sectionName, 'section');

        if ($classDiffers || $sectionDiffers) {
            return __('Class does not match: this student is in :class this session.', ['class' => $this->classLabel($enrollment)]);
        }

        if (! $this->scope->allowsSection($by, (int) $enrollment->school_class_id, $enrollment->section_id !== null ? (int) $enrollment->section_id : null)) {
            return __('Not your class: you can bring in attendance only for the classes you are class teacher of.');
        }

        return null;
    }

    /** Why an admission number has no enrollment this session. */
    private function missing(string $no): string
    {
        $exists = Student::query()->where('admission_no', $no)->exists();

        return $exists
            ? __('Admission No :no is not in any class this session.', ['no' => $no])
            : __('Admission No :no is not in the ERP.', ['no' => $no]);
    }

    /** @return array<string, mixed> */
    private function rejectedRow(array $row, string $reason, ?Student $student): array
    {
        return [
            'row' => $row['row'],
            'cells' => $row['cells'],
            'admission_no' => $row['admission_no'],
            'name' => $student?->fullName() ?? $row['name'],
            'rte' => $student?->isRte() ?? false,
            'date' => $row['date_text'],
            'reason' => $reason,
        ];
    }

    // ----------------------------------------------------------------- data

    /**
     * This session's enrollments by admission number (evened out). A student
     * with two enrollments this session counts once - the active one.
     *
     * @return array<string, list<Enrollment>>
     */
    private function enrollments(int $sessionId): array
    {
        $byStudent = Enrollment::query()
            ->where('academic_session_id', $sessionId)
            ->with(['student', 'schoolClass', 'section'])
            ->orderByRaw("CASE WHEN status = 'ACTIVE' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null && trim((string) $e->student->admission_no) !== '')
            ->unique('student_id');

        $map = [];

        foreach ($byStudent as $enrollment) {
            $map[$this->key((string) $enrollment->student->admission_no)][] = $enrollment;
        }

        return $map;
    }

    /**
     * What is already in the register for the candidate rows: "student|date" => status.
     *
     * @param  list<array{row: array<string, mixed>, enrollment: Enrollment, status: string}>  $candidates
     * @return array<string, string>
     */
    private function alreadyMarked(array $candidates): array
    {
        if ($candidates === []) {
            return [];
        }

        $dates = array_map(fn (array $c) => $c['row']['date'], $candidates);
        $students = array_values(array_unique(array_map(fn (array $c) => (int) $c['enrollment']->student_id, $candidates)));
        $marked = [];

        foreach (array_chunk($students, 500) as $chunk) {
            StudentAttendance::query()
                ->whereIn('student_id', $chunk)
                ->whereBetween('date', [min($dates), max($dates)])
                ->get(['student_id', 'date', 'status'])
                ->each(function (StudentAttendance $a) use (&$marked) {
                    $marked[$a->student_id.'|'.$a->date->toDateString()] = (string) $a->status;
                });
        }

        return $marked;
    }

    /**
     * Every way a status may be typed, squashed: the code ("P", "pl") and the
     * label in English and in the school's language ("Present", "Half day").
     *
     * @return array<string, string> squashed text => code
     */
    private function statuses(): array
    {
        $english = [
            AttendanceStatus::PRESENT => 'Present',
            AttendanceStatus::ABSENT => 'Absent',
            AttendanceStatus::LATE => 'Late',
            AttendanceStatus::HALF_DAY => 'Half day',
            AttendanceStatus::LEAVE => 'Leave',
            AttendanceStatus::PREP_LEAVE => 'Preparation leave',
        ];
        $map = [];

        foreach (AttendanceStatus::forStudents() as $code) {
            $map[$this->squash($code)] = $code;
            $map[$this->squash($english[$code] ?? $code)] ??= $code;
            $map[$this->squash(AttendanceStatus::label($code))] ??= $code;
        }

        return $map;
    }

    private function classLabel(Enrollment $enrollment): string
    {
        $class = $enrollment->schoolClass;

        return $class === null ? '—' : $this->attendance->label($class, $enrollment->section);
    }

    // -------------------------------------------------------------- reading

    /**
     * The heading positions, by the sheet's own headings.
     *
     * @param  list<string>  $headings
     * @return array<string, int>
     */
    private function columns(array $headings): array
    {
        $columns = [];

        foreach (self::COLUMNS as $key => $names) {
            foreach ($headings as $position => $heading) {
                // A required column's heading may carry a "*".
                if (in_array($this->key((string) preg_replace('/\s*\*+$/u', '', $heading)), $names, true)) {
                    $columns[$key] = $position;

                    break;
                }
            }
        }

        $missing = array_diff(self::REQUIRED, array_keys($columns));

        if ($missing !== []) {
            $names = ['admission_no' => 'Admission No', 'name' => 'Student Name', 'date' => 'Date', 'status' => 'Status'];

            throw new DomainRefusal(__('The sheet has no :columns column. Keep the first row of the sample file as it is.', [
                'columns' => implode(', ', array_map(fn ($key) => '"'.$names[$key].'"', $missing)),
            ]));
        }

        return $columns;
    }

    /**
     * The same child: every word of the shorter name is in the longer one
     * ("Kartik" is "Kartik Sharma"; "Bhuvi Mangal" is not "Vaidehi Dhakar").
     */
    private function sameName(string $erp, string $sheet): bool
    {
        $a = preg_split('/\s+/', $this->key($erp), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $b = preg_split('/\s+/', $this->key($sheet), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($a === [] || $b === []) {
            return false;
        }

        [$short, $long] = count($a) <= count($b) ? [$a, $b] : [$b, $a];

        return array_diff($short, $long) === [];
    }

    /** "Class VI" and "VI", "Section A" and "A", read alike. */
    private function bare(string $text, string $word): string
    {
        return (string) preg_replace('/^'.$word.'\s+/', '', $this->key($text));
    }

    /** Lower case, letters and digits, single spaces. */
    private function key(string $text): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text)));
    }

    /** Letters and digits only: "Half-day" is "halfday". */
    private function squash(string $text): string
    {
        return str_replace(' ', '', $this->key($text));
    }
}
