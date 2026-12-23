<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Holiday;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\User;
use App\Support\Attendance\AttendanceStatus;
use App\Support\Context\SchoolContext;
use App\Support\Imports\ImportParts;
use App\Support\Imports\NotImported;
use App\Support\Imports\Sheet;
use Carbon\CarbonImmutable;
use DateInterval;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Staff attendance kept outside the ERP (a biometric export, the register
 * typed into Excel) brought in from a sheet (owner, 2026-11-09: "staff
 * attendance ... excel se import kar sake").
 *
 * One row is one staff member on one day:
 *   Employee Code | Staff Name | Date | Status | In Time | Out Time | Remark
 *
 * Nothing is guessed. A row comes in only when its employee code is one
 * member of staff here, the name on the row is theirs, the day can be marked
 * for staff (in this session, not a future day, not a Sunday or a staff
 * holiday - AttendanceService::markingRefusal, the screen's own rule), they
 * were on the roll that day, and the status is one the staff register knows.
 * A person twice on one day, and a day already marked (unless the page says
 * to replace it), are left out. Every row left out carries the reason in
 * plain words, so the office can fix the sheet and upload it again.
 *
 * The rows are written through AttendanceService::markStaffDay() - the one
 * door for a single person's day - in one transaction, marked by the person
 * importing, with the sheet's In / Out times (HH:MM, as the register stores
 * them; a blank time keeps the one the day already has). No AttendanceMarked event: that announces a
 * register being taken today (absent alerts to parents and staff), and an
 * import is history.
 */
class StaffAttendanceImportService
{
    public const SHEET = 'Staff Attendance';

    /** The headings of the sheet, in the order the sample has them. */
    public const HEADINGS = ['Employee Code', 'Staff Name', 'Date', 'Status', 'In Time', 'Out Time', 'Remark'];

    public const REMARK_MAX = 120;

    /** The sheet's headings, compared without case, spacing or punctuation. */
    private const COLUMNS = [
        'code' => ['employee code', 'emp code', 'employee no', 'employee id', 'staff code', 'code'],
        'name' => ['staff name', 'employee name', 'name'],
        'date' => ['date', 'attendance date', 'day'],
        'status' => ['status', 'attendance', 'mark'],
        'in' => ['in time', 'check in', 'check in time', 'time in', 'in'],
        'out' => ['out time', 'check out', 'check out time', 'time out', 'out'],
        'remark' => ['remark', 'remarks', 'note', 'reason'],
    ];

    /** Without these a row cannot be read at all. */
    private const REQUIRED = ['code', 'name', 'date', 'status'];

    /** The words a status may be typed as, beside its code. */
    private const WORDS = [
        AttendanceStatus::PRESENT => ['present'],
        AttendanceStatus::ABSENT => ['absent'],
        AttendanceStatus::LATE => ['late', 'late coming'],
        AttendanceStatus::HALF_DAY => ['half day', 'halfday', 'half'],
        AttendanceStatus::LEAVE => ['leave', 'on leave'],
        AttendanceStatus::ON_DUTY => ['on duty', 'onduty', 'duty'],
    ];

    /** Staff statuses that mean the person is on the roll (as AttendanceService). */
    private const ON_ROLL = ['ACTIVE', 'ON_LEAVE'];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly AttendanceService $attendance,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * The rows of the sheet, in sheet order. The "Staff Attendance" sheet of
     * a workbook - or its first sheet, when it has none by that name.
     * $onProgress($rowsRead, null) after each row (the total is not known
     * until the end).
     *
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     * @return array{headings: list<string>, rows: list<array<string, mixed>>}
     */
    public function read(string $file, ?callable $onProgress = null): array
    {
        if (! is_file($file)) {
            throw new DomainRefusal(__('The file is no longer there. Upload it again.'));
        }

        $isCsv = str_ends_with(strtolower($file), '.csv');
        $read = $this->readSheet($file, $isCsv ? null : self::SHEET, $onProgress);

        if ($read === null && ! $isCsv) {
            $read = $this->readSheet($file, null, $onProgress);
        }

        if ($read === null) {
            throw new DomainRefusal(__('The file is empty. Fill the "Staff Attendance" sheet and upload it again.'));
        }

        return $read;
    }

    /**
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     * @return array{headings: list<string>, rows: list<array<string, mixed>>}|null
     */
    private function readSheet(string $file, ?string $sheetName, ?callable $onProgress = null): ?array
    {
        $columns = null;
        $headings = [];
        $rows = [];

        foreach (Sheet::rows($file, $sheetName) as $number => $cells) {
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
                'cells' => array_map(fn ($cell) => $this->shown($cell), array_pad($cells, count($headings), null)),
                'code' => Sheet::text($at('code')),
                'name' => Sheet::text($at('name')),
                'date' => Sheet::date($at('date')),
                'date_text' => $this->shown($at('date')),
                'status_text' => Sheet::text($at('status')),
                'in' => $this->time($at('in')),
                'in_text' => $this->shown($at('in')),
                'out' => $this->time($at('out')),
                'out_text' => $this->shown($at('out')),
                'remark' => Sheet::text($at('remark')),
            ];

            $onProgress !== null && $onProgress(count($rows), null);
        }

        return $columns === null ? null : ['headings' => $headings, 'rows' => $rows];
    }

    /**
     * Check every row and, when $commit, write the ones that pass - all in
     * one transaction. A dry run ($commit false) writes nothing.
     * $onProgress($done, $total, $phase) as it goes: "check" per row of the
     * sheet, "save" per row written (only with $commit).
     *
     * @param  array{headings: list<string>, rows: list<array<string, mixed>>}  $sheet
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     * @param  bool  $log  false for a part of an import run in parts: the page logs the whole import once (logImported())
     * @return array{imported: list<array<string, mixed>>, rejected: list<array<string, mixed>>}
     */
    public function import(array $sheet, bool $commit, ?User $by = null, bool $replace = false, ?callable $onProgress = null, bool $log = true): array
    {
        $session = $this->context->session();

        if ($session === null) {
            throw new DomainRefusal(__('There is no current session yet. Start one on Sessions first.'));
        }

        if ($session->isClosed()) {
            throw new DomainRefusal(__('The :session session is closed, so its attendance cannot be changed.', ['session' => $session->name]));
        }

        $rows = $sheet['rows'];
        $staff = $this->staffByCode($rows);
        $marked = $this->marksOn($staff->flatten(1), $rows);

        $imported = [];
        $rejected = [];
        /** @var array<string, int> $seen staff id|date => the line it was first on */
        $seen = [];
        /** @var array<string, ?string> $refusals date => why it cannot be marked */
        $refusals = [];
        $total = count($rows);

        $onProgress !== null && $onProgress(0, $total, 'check');

        foreach (array_values($rows) as $i => $row) {
            $onProgress !== null && $i > 0 && $onProgress($i, $total, 'check');

            $reason = null;
            $person = null;

            if ($row['code'] === null) {
                $reason = __('Employee Code is empty.');
            } else {
                $found = $staff->get($this->key($row['code']), collect());

                if ($found->isEmpty()) {
                    $reason = __('Employee Code :code is not in the ERP.', ['code' => $row['code']]);
                } elseif ($found->count() > 1) {
                    $reason = __('Employee Code :code belongs to more than one staff member. Fix the codes on the Staff page first.', ['code' => $row['code']]);
                } else {
                    $person = $found->first();
                }
            }

            if ($reason === null && $row['name'] === null) {
                $reason = __('Staff Name is empty.');
            }

            if ($reason === null && ! $this->sameName($person->fullName(), (string) $row['name'])) {
                $reason = __('Name does not match: Employee Code :code is :name in the ERP.', ['code' => $row['code'], 'name' => $person->fullName()]);
            }

            if ($reason === null && $row['date'] === null) {
                $reason = $row['date_text'] === null
                    ? __('Date is empty.')
                    : __('":value" is not a date. Type the date as DD-MM-YYYY, for example 09-11-2026.', ['value' => $row['date_text']]);
            }

            $day = $row['date'] !== null ? CarbonImmutable::parse($row['date']) : null;

            if ($reason === null) {
                $refusals[$row['date']] ??= $this->attendance->markingRefusal($day, Holiday::APPLIES_STAFF);
                $reason = $refusals[$row['date']];
            }

            if ($reason === null) {
                $reason = $this->offRollReason($person, $day);
            }

            $status = $row['status_text'] !== null ? $this->status($row['status_text']) : null;

            if ($reason === null && $status === null) {
                $reason = $row['status_text'] === null
                    ? __('Status is empty.')
                    : __('Status ":value" is not one we know. Use :codes.', ['value' => $row['status_text'], 'codes' => implode(', ', AttendanceStatus::forStaff())]);
            }

            if ($reason === null && $row['in_text'] !== null && $row['in'] === null) {
                $reason = __('In Time ":value" is not a time. Type it like 09:05 or 9:05 AM.', ['value' => $row['in_text']]);
            }

            if ($reason === null && $row['out_text'] !== null && $row['out'] === null) {
                $reason = __('Out Time ":value" is not a time. Type it like 15:30 or 3:30 PM.', ['value' => $row['out_text']]);
            }

            if ($reason === null && $row['in'] !== null && $row['out'] !== null && $row['out'] < $row['in']) {
                $reason = __('Out Time is before In Time.');
            }

            if ($reason === null && $row['remark'] !== null && mb_strlen($row['remark']) > self::REMARK_MAX) {
                $reason = __('Remark is longer than :max letters.', ['max' => self::REMARK_MAX]);
            }

            // Only a row that would come in claims the person's day, so a
            // second row is "repeated" only next to one that is imported.
            $pair = $person !== null && $row['date'] !== null ? $person->id.'|'.$row['date'] : null;

            if ($reason === null && $pair !== null && isset($seen[$pair])) {
                $reason = __('Repeated row: line :line already has this person on this day.', ['line' => $seen[$pair]]);
            }

            $before = $person !== null && $row['date'] !== null ? ($marked[$person->id.'|'.$row['date']] ?? null) : null;

            if ($reason === null && $before !== null && ! $replace) {
                $reason = __('This day is already marked :status. Tick "Replace days already marked" to change it.', ['status' => AttendanceStatus::label($before)]);
            }

            if ($reason !== null) {
                $rejected[] = [
                    'row' => $row['row'],
                    'code' => $row['code'],
                    'name' => $row['name'],
                    'date' => $row['date_text'],
                    'cells' => $row['cells'],
                    'reason' => $reason,
                ];

                continue;
            }

            $seen[(string) $pair] = $row['row'];

            $imported[] = [
                'row' => $row['row'],
                'staff' => $person,
                'code' => (string) $person->employee_code,
                'erp_name' => $person->fullName(),
                'date' => (string) $row['date'],
                'status' => (string) $status,
                'in' => $row['in'],
                'out' => $row['out'],
                'remark' => $row['remark'],
                'was' => $before,
            ];
        }

        $onProgress !== null && $onProgress($total, $total, 'check');

        if ($commit && $imported !== []) {
            $this->write($imported, $by, $onProgress, $log);
        }

        return [
            'imported' => array_map(function (array $r) {
                unset($r['staff']);

                return $r;
            }, $imported),
            'rejected' => $rejected,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     */
    private function write(array $rows, ?User $by, ?callable $onProgress = null, bool $log = true): void
    {
        $total = count($rows);
        $onProgress !== null && $onProgress(0, $total, 'save');

        DB::transaction(function () use ($rows, $by, $onProgress, $total, $log) {
            foreach ($rows as $i => $row) {
                // A time left blank on the sheet keeps the time the day has.
                $this->attendance->markStaffDay(
                    $row['staff'],
                    CarbonImmutable::parse($row['date']),
                    $row['status'],
                    $row['remark'],
                    $by?->getKey(),
                    $row['in'],
                    $row['out'],
                    StaffAttendance::SOURCE_IMPORT,
                );

                $onProgress !== null && $onProgress($i + 1, $total, 'save');
            }

            if ($log) {
                $this->logImported(count($rows), count(array_filter($rows, fn (array $r) => $r['was'] !== null)));
            }
        });
    }

    /** The activity log line of an import: $rows days in, $replaced of them over a mark already there. */
    public function logImported(int $rows, int $replaced): void
    {
        $this->activity->log('attendance.staff.imported', sprintf(
            'Staff attendance imported from Excel: %d %s (%d new, %d replaced)',
            $rows, $rows === 1 ? 'day' : 'days', $rows - $replaced, $replaced,
        ));
    }

    /**
     * The sheet's rows in parts for an import run in parts (owner,
     * 2026-11-14): about $size rows each, one person's day always in one
     * part, so a repeated row is still caught as a repeat.
     *
     * @param  list<array<string, mixed>>  $rows  from read()
     * @return list<list<array<string, mixed>>>
     */
    public function parts(array $rows, int $size = ImportParts::SIZE): array
    {
        return ImportParts::of($rows, fn (array $row) => $row['code'] === null || $row['date'] === null
            ? 'row-'.$row['row']
            : $this->key((string) $row['code']).'|'.$row['date'], $size);
    }

    /**
     * The staff the sheet names, by their code evened out. Removed staff are
     * left out by the model.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return Collection<string, Collection<int, Staff>>
     */
    private function staffByCode(array $rows): Collection
    {
        $codes = collect($rows)->pluck('code')->filter()->map(fn ($c) => trim((string) $c))->unique()->values();

        if ($codes->isEmpty()) {
            return collect();
        }

        return $codes->chunk(500)
            ->flatMap(fn (Collection $chunk) => Staff::query()->whereIn('employee_code', $chunk->all())->get())
            ->unique('id')
            ->groupBy(fn (Staff $s) => $this->key((string) $s->employee_code));
    }

    /**
     * The days already marked for these people: "staff id|Y-m-d" => status.
     *
     * @param  Collection<int, Staff>  $staff
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, string>
     */
    private function marksOn(Collection $staff, array $rows): array
    {
        $dates = collect($rows)->pluck('date')->filter();

        if ($staff->isEmpty() || $dates->isEmpty()) {
            return [];
        }

        $marks = [];

        StaffAttendance::query()
            ->whereIn('staff_id', $staff->pluck('id')->all())
            ->whereDate('date', '>=', $dates->min())
            ->whereDate('date', '<=', $dates->max())
            ->get(['staff_id', 'date', 'status'])
            ->each(function (StaffAttendance $m) use (&$marks) {
                $marks[$m->staff_id.'|'.$m->date->toDateString()] = (string) $m->status;
            });

        return $marks;
    }

    /** Why the person was not on the staff roll that day, or null when they were. */
    private function offRollReason(Staff $person, CarbonImmutable $day): ?string
    {
        if ($person->joined_on !== null && CarbonImmutable::parse($person->joined_on)->startOfDay()->gt($day)) {
            return __(':name joined on :date, after this day.', ['name' => $person->fullName(), 'date' => CarbonImmutable::parse($person->joined_on)->format('d/m/Y')]);
        }

        $onRoll = in_array($person->status, self::ON_ROLL, true)
            || ($person->left_on !== null && CarbonImmutable::parse($person->left_on)->startOfDay()->gte($day));

        return $onRoll ? null : __(':name had left the school by this day.', ['name' => $person->fullName()]);
    }

    /** A status code from its code or its word ("p", "Present", "Half day"), or null. */
    public function status(string $text): ?string
    {
        $typed = $this->key($text);
        $squashed = str_replace(' ', '', $typed);

        foreach (AttendanceStatus::forStaff() as $code) {
            $words = [mb_strtolower($code), ...(self::WORDS[$code] ?? []), $this->key(AttendanceStatus::label($code))];

            foreach ($words as $word) {
                if ($typed === $word || $squashed === str_replace(' ', '', $word)) {
                    return $code;
                }
            }
        }

        return null;
    }

    /**
     * A time as "HH:MM" (24 hours), or null when blank or not a time.
     * "9:05", "09:05", "15:30", "9:05 AM", "3:30 pm", "9.05" - and Excel's
     * own time cells.
     */
    public function time(mixed $cell): ?string
    {
        if ($cell instanceof DateTimeInterface) {
            return $cell->format('H:i');
        }

        if ($cell instanceof DateInterval) {
            return $cell->d === 0 && $cell->h < 24 ? sprintf('%02d:%02d', $cell->h, $cell->i) : null;
        }

        // A time cell whose format was lost: a fraction of a day.
        if ((is_float($cell) || is_int($cell)) && $cell >= 0 && $cell < 1) {
            $minutes = (int) round($cell * 24 * 60);

            return $minutes < 24 * 60 ? sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60) : null;
        }

        $text = mb_strtolower((string) Sheet::text($cell));

        if (! preg_match('/^(\d{1,2})[:.](\d{2})(?::\d{2})?\s*(am|pm|a\.m\.|p\.m\.)?$/', $text, $m)) {
            return null;
        }

        [$hour, $minute] = [(int) $m[1], (int) $m[2]];
        $half = isset($m[3]) ? str_replace('.', '', $m[3]) : null;

        if ($minute > 59) {
            return null;
        }

        if ($half !== null) {
            if ($hour < 1 || $hour > 12) {
                return null;
            }

            $hour = ($hour % 12) + ($half === 'pm' ? 12 : 0);
        } elseif ($hour > 23) {
            return null;
        }

        return sprintf('%02d:%02d', $hour, $minute);
    }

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
                if (in_array($position, $columns, true)) {
                    continue;
                }

                if (in_array($this->key((string) preg_replace('/\s*\*+$/u', '', $heading)), $names, true)) {
                    $columns[$key] = $position;

                    break;
                }
            }
        }

        $missing = array_diff(self::REQUIRED, array_keys($columns));

        if ($missing !== []) {
            $names = ['code' => 'Employee Code', 'name' => 'Staff Name', 'date' => 'Date', 'status' => 'Status'];

            throw new DomainRefusal(__('The sheet has no :columns column. Keep the first row of the sample file as it is.', [
                'columns' => implode(', ', array_map(fn ($key) => '"'.$names[$key].'"', $missing)),
            ]));
        }

        return $columns;
    }

    /**
     * The same person: every word of the shorter name is in the longer one
     * ("Anita" is "Anita Rao"; "Anita Rao" is not "Sunita Rao").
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

    /** A cell as the office typed it, for the report: a date cell as dd-mm-yyyy, a time cell as HH:MM. */
    private function shown(mixed $cell): ?string
    {
        if ($cell instanceof DateTimeInterface) {
            return $cell->format('H:i:s') === '00:00:00' ? $cell->format('d-m-Y') : ($cell->format('Y') < 1901 ? $cell->format('H:i') : $cell->format('d-m-Y H:i'));
        }

        if ($cell instanceof DateInterval) {
            return sprintf('%02d:%02d', $cell->h, $cell->i);
        }

        return Sheet::text($cell);
    }

    /** Lower case, letters and digits, single spaces. */
    private function key(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($text)));
    }

    // --------------------------------------------------------------- report

    /**
     * @param  array{imported: list<array<string, mixed>>, rejected: list<array<string, mixed>>}  $result
     * @return array{rows_in: int, rows_out: int, new: int, replaced: int, staff: int, days: int}
     */
    public static function totals(array $result): array
    {
        $in = collect($result['imported']);
        $replaced = $in->filter(fn (array $r) => $r['was'] !== null)->count();

        return [
            'rows_in' => $in->count(),
            'rows_out' => count($result['rejected']),
            'new' => $in->count() - $replaced,
            'replaced' => $replaced,
            'staff' => $in->pluck('code')->unique()->count(),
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

    /**
     * The workbook of what came in and what did not (the row as typed, and why).
     *
     * @param  list<string>  $headings  the sheet's own headings
     * @param  array{imported: list<array<string, mixed>>, rejected: list<array<string, mixed>>}  $result
     */
    public static function report(string $target, array $headings, array $result): void
    {
        $imported = array_map(fn (array $r) => [
            $r['row'], $r['code'], $r['erp_name'], CarbonImmutable::parse($r['date'])->format('d-m-Y'),
            $r['status'], $r['in'], $r['out'], $r['remark'],
            $r['was'] !== null ? __('Replaced :status', ['status' => $r['was']]) : __('New'),
        ], $result['imported']);

        $rejected = array_map(fn (array $r) => [$r['row'], ...$r['cells'], $r['reason']], $result['rejected']);

        $columns = array_map(fn ($h, $i) => $h !== '' ? $h : __('Column :number', ['number' => $i + 1]), $headings, array_keys($headings));

        Sheet::writeBook($target, [
            [
                'name' => 'Imported',
                'headings' => [__('Row'), __('Employee Code'), __('Staff Name (ERP)'), __('Date'), __('Status'), __('In Time'), __('Out Time'), __('Remark'), __('Day')],
                'rows' => $imported,
                'widths' => [3 => 28, 8 => 40],
            ],
            [
                'name' => 'Not imported',
                'headings' => [__('Row'), ...$columns, __('Reason')],
                'rows' => $rejected,
                'widths' => [count($columns) + 2 => 90],
            ],
        ]);
    }
}
