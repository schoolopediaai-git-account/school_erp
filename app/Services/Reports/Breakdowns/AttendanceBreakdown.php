<?php

namespace App\Services\Reports\Breakdowns;

use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\User;
use App\Services\BoardProfileService;
use App\Services\IncompleteDataService;
use App\Support\Attendance\AttendanceStatus as Status;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Attendance: the roll split by each student's attendance between two
 * dates - 90% and above, from the eligibility line to 89%, below it, or no
 * attendance marked at all.
 *
 * The arithmetic is the student attendance report's (AttendanceService::
 * studentTotals / registerRow): the days the student was actually marked,
 * each worth AttendanceStatus::weight() - present, late and preparation
 * leave a full day, half day a half, absent and leave nothing - and the
 * percentage is attended / marked, rounded to one decimal before it is
 * banded (AttendanceStatus::percent). A day nobody marked is a missing
 * register page, not an absence, so it is not counted.
 *
 * Only this session's marks count (StudentAttendance is session-scoped),
 * whichever class the student was marked in.
 *
 * The eligibility line is the board profile's "attendance needed"
 * (BoardProfileService::resultDefaults()['min_attendance']) when the school
 * has set one; otherwise AttendanceStatus::THRESHOLD - 75%, the usual board
 * line. The "good" line is AttendanceStatus::GOOD (90%), as on the
 * attendance reports.
 */
final class AttendanceBreakdown implements Breakdown
{
    public const GOOD = 'good';

    public const OK = 'ok';

    public const LOW = 'low';

    public const NONE = 'none';

    private ?int $threshold = null;

    public function __construct(
        private readonly IncompleteDataService $incomplete,
        private readonly SchoolContext $context,
        private readonly BoardProfileService $boards,
    ) {}

    public function key(): string
    {
        return 'attendance';
    }

    public function label(): string
    {
        return __('Attendance');
    }

    public function filters(): array
    {
        return [
            'from' => ['label' => __('From'), 'type' => 'date'],
            'to' => ['label' => __('To'), 'type' => 'date'],
        ];
    }

    /** This session's first day to today (or the session's last day, if that is sooner). */
    public function defaults(): array
    {
        [$start, $end] = $this->sessionBounds();
        $today = CarbonImmutable::today();
        $to = $today->gt($end) ? $end : ($today->lt($start) ? $start : $today);

        return ['from' => $start->toDateString(), 'to' => $to->toDateString()];
    }

    public function values(array $filters): array
    {
        $line = $this->threshold();
        $good = $this->goodLine();

        $values = [self::GOOD => __(':percent% and above', ['percent' => $good])];

        if ($line < $good) {
            $values[self::OK] = __(':from% to :to%', ['from' => $line, 'to' => $good - 1]);
        }

        return $values + [
            self::LOW => __('Below :percent%', ['percent' => $line]),
            self::NONE => __('No attendance marked'),
        ];
    }

    public function mutedValues(): array
    {
        return [self::NONE];
    }

    public function counts(?User $for, array $filters, ?int $classId, ?int $sectionId, string $by): array
    {
        $group = $by === 'section' ? 'enrollments.section_id' : 'enrollments.school_class_id';
        $band = $this->bandSql();
        $counts = [];

        $rows = $this->withTotals($this->incomplete->roll($for, $classId, $sectionId), $filters)
            ->toBase()
            ->selectRaw("{$group} as grp, {$band} as val, count(*) as students")
            ->groupBy('grp', 'val')
            ->get();

        foreach ($rows as $row) {
            $counts[(int) $row->grp][(string) $row->val] = (int) $row->students;
        }

        return $counts;
    }

    public function students(?User $for, array $filters, string $value, ?int $classId, ?int $sectionId): Builder
    {
        $query = $this->withTotals($this->incomplete->roll($for, $classId, $sectionId), $filters);

        if (array_key_exists($value, $this->values($filters))) {
            $query->whereRaw("{$this->bandSql()} = ?", [$value]);
        } else {
            $query->whereRaw('1 = 0');
        }

        return Breakdowns::inListOrder($query);
    }

    public function listColumns(array $filters, iterable $students): array
    {
        $ids = [];
        foreach ($students as $student) {
            $ids[] = (int) $student->id;
        }

        $totals = $this->totals($filters)
            ->whereIn('student_id', $ids === [] ? [0] : $ids)
            ->get()
            ->keyBy('student_id');

        $columns = [__('Days present') => [], __('Days marked') => [], __('Attendance %') => []];

        foreach ($ids as $id) {
            $row = $totals->get($id);
            $marked = (int) ($row->marked ?? 0);
            $attended = (float) ($row->attended ?? 0);
            $percent = Status::percent($attended, $marked);

            $columns[__('Days present')][$id] = $marked > 0 ? $this->number($attended) : '—';
            $columns[__('Days marked')][$id] = (string) $marked;
            $columns[__('Attendance %')][$id] = $percent === null ? '—' : $this->number($percent).'%';
        }

        return $columns;
    }

    /**
     * The from and to dates actually used: inside this session, from never
     * after to.
     *
     * @param  array<string, string|null>  $filters
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function range(array $filters): array
    {
        [$start, $end] = $this->sessionBounds();
        $defaults = $this->defaults();

        $from = CarbonImmutable::parse(Breakdowns::isDate((string) ($filters['from'] ?? '')) ? $filters['from'] : $defaults['from']);
        $to = CarbonImmutable::parse(Breakdowns::isDate((string) ($filters['to'] ?? '')) ? $filters['to'] : $defaults['to']);

        $clamp = fn (CarbonImmutable $d) => $d->lt($start) ? $start : ($d->gt($end) ? $end : $d);
        $from = $clamp($from);
        $to = $clamp($to);

        return $from->gt($to) ? [$to, $from] : [$from, $to];
    }

    /** The eligibility line in whole percent: the board profile's, else 75. */
    public function threshold(): int
    {
        if ($this->threshold === null) {
            $line = $this->boards->resultDefaults()['min_attendance'] ?? null;
            $this->threshold = is_int($line) && $line >= 1 && $line <= 100 ? $line : Status::THRESHOLD;
        }

        return $this->threshold;
    }

    /** "Good" starts at 90% - or at the eligibility line, if a school sets it higher. */
    private function goodLine(): int
    {
        return max(Status::GOOD, $this->threshold());
    }

    /**
     * The roll with each student's marked days and attended days in the
     * range, as `att.marked` and `att.attended` (null with nothing marked).
     *
     * @param  Builder<Student>  $roll
     * @param  array<string, string|null>  $filters
     * @return Builder<Student>
     */
    private function withTotals(Builder $roll, array $filters): Builder
    {
        return $roll->leftJoinSub($this->totals($filters), 'att', 'att.student_id', '=', 'students.id');
    }

    /**
     * One row per student marked in the range: days marked, days attended.
     *
     * @param  array<string, string|null>  $filters
     * @return Builder<StudentAttendance>
     */
    private function totals(array $filters): Builder
    {
        [$from, $to] = $this->range($filters);

        return StudentAttendance::query()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw("student_id, count(*) as marked, {$this->attendedSql()} as attended")
            ->groupBy('student_id');
    }

    /** SUM of each mark's weight, from AttendanceStatus::weight() - one rule, never retyped. */
    private function attendedSql(): string
    {
        $cases = '';

        foreach (Status::forStudents() as $code) {
            $weight = Status::weight($code);

            // Codes are the class's own constants (P, LV ...); checked anyway.
            if ($weight > 0 && preg_match('/^[A-Z]{1,4}$/', $code)) {
                $cases .= " WHEN '{$code}' THEN ".number_format($weight, 1, '.', '');
            }
        }

        return "COALESCE(SUM(CASE status{$cases} ELSE 0 END), 0)";
    }

    /** The band of `att`, in SQL: the same rounding as AttendanceStatus::percent(). */
    private function bandSql(): string
    {
        $good = $this->goodLine();
        $line = $this->threshold();
        $percent = 'ROUND(att.attended * 100 / att.marked, 1)';

        return 'CASE'
            ." WHEN att.marked IS NULL OR att.marked = 0 THEN '".self::NONE."'"
            ." WHEN {$percent} >= {$good} THEN '".self::GOOD."'"
            .($line < $good ? " WHEN {$percent} >= {$line} THEN '".self::OK."'" : '')
            ." ELSE '".self::LOW."' END";
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function sessionBounds(): array
    {
        $session = $this->context->session();
        $start = $session?->starts_on ? CarbonImmutable::parse($session->starts_on)->startOfDay() : CarbonImmutable::today()->startOfYear();
        $end = $session?->ends_on ? CarbonImmutable::parse($session->ends_on)->startOfDay() : CarbonImmutable::today()->endOfYear()->startOfDay();

        return [$start, $end];
    }

    /** 41 or 41.5 - no trailing .0. */
    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
    }
}
