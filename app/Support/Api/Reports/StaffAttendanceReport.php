<?php

namespace App\Support\Api\Reports;

use App\Models\Holiday;
use App\Models\Staff;
use App\Services\AttendanceService;
use App\Support\Attendance\AttendanceStatus as Status;
use App\Support\Content\Words;
use App\Support\Context\SessionDay;
use App\Support\Lookups\LookupCatalogue;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Staff attendance, view only: Reports -> Staff attendance on the web
 * (Livewire\Reports\StaffAttendanceReports). Every mark is AttendanceService's:
 * a day is staffRoster() (the staff on the roll that day with their mark or
 * approved leave), a month is staffRegister() (the register the web's month
 * report reads). Nothing is written here.
 */
final class StaffAttendanceReport extends ReportBuilder
{
    #[Words]
    public const VIEWS = ['day' => 'Day', 'month' => 'Month'];

    public function key(): string
    {
        return 'staff-attendance';
    }

    public function title(): string
    {
        return __('Staff attendance');
    }

    public function group(): string
    {
        return __('Staff');
    }

    public function build(Request $request): array
    {
        $views = array_map(fn (string $label) => __($label), self::VIEWS);
        // The month, as the web report opens.
        $view = (string) $this->choice($request, 'view', $views, 'month');

        $departments = app(LookupCatalogue::class)->options('department');
        $department = $this->choice($request, 'department', $departments);
        $departmentId = $department !== null ? app(LookupCatalogue::class)->id('department', $department) : null;

        $filters = [$this->filter('view', __('View'), 'select', $view, true, $views)];

        return $view === 'day'
            ? $this->dayReport($request, $filters, $departments, $department, $departmentId)
            : $this->monthReport($request, $filters, $departments, $department, $departmentId);
    }

    /**
     * @param  list<array<string, mixed>>  $filters
     * @param  array<string, string>  $departments
     */
    private function dayReport(Request $request, array $filters, array $departments, ?string $department, ?int $departmentId): array
    {
        $attendance = app(AttendanceService::class);
        $date = $this->date($request, 'date') ?? SessionDay::date();
        $day = CarbonImmutable::parse($date);

        $roster = $attendance->staffRoster($day)
            ->filter(fn (array $one) => $departmentId === null || (int) $one['staff']->department_id === $departmentId)
            ->values();

        $all = $roster->map(function (array $one) {
            /** @var Staff $staff */
            $staff = $one['staff'];
            $code = $one['mark']?->status;

            return [
                'staff' => $staff->fullName(),
                'designation' => $staff->lookupLabel('designation_code'),
                'department' => $staff->lookupLabel('department_code'),
                'status' => match (true) {
                    $code !== null => $this->status(Status::label($code), $this->tone($code)),
                    $one['leave'] !== null => $this->status(__('On approved leave (not marked)'), 'neutral'),
                    default => $this->status(__('Not marked'), 'neutral'),
                },
                'code' => $code,
            ];
        })->all();

        $count = fn (array $codes) => count(array_filter($all, fn (array $row) => in_array($row['code'], $codes, true)));
        $closed = $attendance->closedReason($day, Holiday::APPLIES_STAFF);

        [$rows, $meta] = $this->slice($all, $this->page($request));

        return $this->respond(
            $this->day($date).($closed !== null ? ' · '.$closed : ''),
            [
                ...$filters,
                $this->filter('date', __('Date'), 'date', $date, true, null, 'view'),
                $this->filter('department', __('Department'), 'select', $department, false, $departments),
            ],
            [
                $this->stat(__('On the roll'), count($all), 'number'),
                $this->stat(__('Present'), $count([Status::PRESENT, Status::LATE, Status::ON_DUTY]), 'number'),
                $this->stat(__('Absent'), $count([Status::ABSENT]), 'number'),
                $this->stat(__('Half day'), $count([Status::HALF_DAY]), 'number'),
                $this->stat(__('Leave'), $count([Status::LEAVE]), 'number'),
                $this->stat(__('Not marked'), $count([null]), 'number'),
            ],
            [
                $this->column('staff', __('Staff'), 'text', true),
                $this->column('designation', __('Designation')),
                $this->column('department', __('Department')),
                $this->column('status', __('Status'), 'status'),
            ],
            array_map(fn (array $row) => array_diff_key($row, ['code' => true]), $rows),
            null,
            __('No staff on the roll on this day.'),
            $meta,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $filters
     * @param  array<string, string>  $departments
     */
    private function monthReport(Request $request, array $filters, array $departments, ?string $department, ?int $departmentId): array
    {
        $month = $this->month($request, 'month') ?? SessionDay::today()->format('Y-m');
        [$year, $number] = array_map('intval', explode('-', $month));

        $register = app(AttendanceService::class)->staffRegister($year, $number);
        $staff = Staff::query()->whereIn('id', array_column($register['rows'], 'id'))->get()->keyBy('id');

        // One person's days of the month (a staff row's drill): the register's own row.
        $staffId = $this->id($request, 'staff_id');
        $person = $staffId !== null ? collect($register['rows'])->firstWhere('id', $staffId) : null;
        if ($person !== null) {
            return $this->personMonth($request, $filters, $departments, $department, $month, $register['days'], $person, $staff->get($staffId));
        }

        $people = array_values(array_filter(
            $register['rows'],
            fn (array $row) => $departmentId === null || (int) $staff->get($row['id'])?->department_id === $departmentId,
        ));

        $marked = array_sum(array_column($people, 'marked'));
        $attended = array_sum(array_column($people, 'attended'));
        $workingDays = count(array_filter($register['days'], fn (array $d) => ! $d['closed'] && ! $d['future']));

        $all = array_map(function (array $row) use ($staff) {
            $counts = $row['counts'];

            return [
                'id' => (int) $row['id'],
                'staff' => $row['name'],
                'designation' => $staff->get($row['id'])?->lookupLabel('designation_code'),
                // Late and on duty are days attended (AttendanceStatus::weight).
                'present' => ($counts[Status::PRESENT] ?? 0) + ($counts[Status::LATE] ?? 0) + ($counts[Status::ON_DUTY] ?? 0),
                'absent' => $counts[Status::ABSENT] ?? 0,
                'leave' => $counts[Status::LEAVE] ?? 0,
                'half_day' => $counts[Status::HALF_DAY] ?? 0,
                'percent' => $row['percent'],
            ];
        }, $people);

        [$rows, $meta] = $this->slice($all, $this->page($request));
        // A person opens their own days of the month.
        $rows = array_map(fn (array $row) => array_diff_key($row, ['id' => true])
            + ['drill' => $this->drill($row['staff'], ['staff_id' => $row['id']])], $rows);

        return $this->respond(
            Carbon::createFromFormat('!Y-m', $month)?->format('F Y') ?? $month,
            [
                ...$filters,
                $this->filter('month', __('Month'), 'month', $month, true, null, 'view'),
                $this->filter('department', __('Department'), 'select', $department, false, $departments),
            ],
            [
                $this->stat(__('Average attendance'), $marked > 0 ? round($attended / $marked * 100, 1) : null, 'percent'),
                $this->stat(__('Working days'), $workingDays, 'number'),
                $this->stat(__('Absences'), array_sum(array_column($all, 'absent')), 'number'),
                $this->stat(__('Below :percent%', ['percent' => Status::THRESHOLD]), count(array_filter($people, fn (array $r) => Status::isLow($r['percent']))), 'number'),
            ],
            [
                $this->column('staff', __('Staff'), 'text', true),
                $this->column('designation', __('Designation')),
                $this->column('present', __('Present'), 'number'),
                $this->column('absent', __('Absent'), 'number'),
                $this->column('leave', __('Leave'), 'number'),
                $this->column('half_day', __('Half day'), 'number'),
                $this->column('percent', __('Attendance'), 'percent'),
            ],
            $rows,
            [
                'present' => array_sum(array_column($all, 'present')),
                'absent' => array_sum(array_column($all, 'absent')),
                'leave' => array_sum(array_column($all, 'leave')),
                'half_day' => array_sum(array_column($all, 'half_day')),
                'percent' => $marked > 0 ? round($attended / $marked * 100, 1) : null,
            ],
            __('No staff on the roll in this month.'),
            $meta,
        );
    }

    /**
     * One person's month, a row a day: the register's mark, or why the day
     * was closed (Sunday, a holiday), or not marked. The figures are the
     * same register row the month list counted.
     *
     * @param  list<array<string, mixed>>  $filters
     * @param  array<string, string>  $departments
     * @param  list<array{date: CarbonImmutable, closed: ?string, future: bool}>  $days
     * @param  array<string, mixed>  $person  AttendanceService::staffRegister() row
     */
    private function personMonth(Request $request, array $filters, array $departments, ?string $department, string $month, array $days, array $person, ?Staff $staff): array
    {
        $counts = $person['counts'];
        $marks = $person['marks'];

        $all = array_map(function (array $day) use ($marks) {
            $date = $day['date']->toDateString();
            $code = $marks[$date] ?? null;

            return [
                'day' => $day['date']->format('D j M'),
                'date' => $date,
                'status' => match (true) {
                    $code !== null => $this->status(Status::label($code), $this->tone($code)),
                    $day['closed'] !== null => $this->status((string) $day['closed'], 'neutral'),
                    $day['future'] => $this->status(__('Not yet'), 'neutral'),
                    default => $this->status(__('Not marked'), 'neutral'),
                },
            ];
        }, $days);

        [$rows, $meta] = $this->slice($all, $this->page($request));
        $name = (string) $person['name'];

        return $this->respond(
            $name.' · '.(Carbon::createFromFormat('!Y-m', $month)?->format('F Y') ?? $month),
            [
                ...$filters,
                $this->filter('month', __('Month'), 'month', $month, true, null, 'view'),
                $this->filter('department', __('Department'), 'select', $department, false, $departments),
                $this->filter('staff_id', __('Staff'), 'select', (int) $person['id'], false, [(int) $person['id'] => $name]),
            ],
            [
                $this->stat(__('Present'), ($counts[Status::PRESENT] ?? 0) + ($counts[Status::LATE] ?? 0) + ($counts[Status::ON_DUTY] ?? 0), 'number'),
                $this->stat(__('Absent'), $counts[Status::ABSENT] ?? 0, 'number'),
                $this->stat(__('Leave'), $counts[Status::LEAVE] ?? 0, 'number'),
                $this->stat(__('Half day'), $counts[Status::HALF_DAY] ?? 0, 'number'),
                $this->stat(__('Attendance'), $person['percent'], 'percent'),
            ],
            [
                $this->column('day', __('Day'), 'text', true),
                $this->column('date', __('Date'), 'date'),
                $this->column('status', __('Status'), 'status'),
            ],
            $rows,
            null,
            $staff !== null ? __('No days in this month.') : __('No staff on the roll in this month.'),
            $meta,
        );
    }

    private function tone(string $code): string
    {
        return match ($code) {
            Status::PRESENT, Status::ON_DUTY => 'good',
            Status::ABSENT => 'bad',
            Status::LATE, Status::HALF_DAY => 'warn',
            default => 'neutral',
        };
    }
}
