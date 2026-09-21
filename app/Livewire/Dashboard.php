<?php

namespace App\Livewire;

use App\Models\Enrollment;
use App\Models\Student;
use App\Services\AttendanceService;
use App\Services\LeaveService;
use App\Services\NoticeService;
use App\Support\Context\SchoolContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Dashboard.
 *
 * The component stays thin (ADR-002): properties, an action, render(). When the
 * real modules land, the figures below come from their services - never from a
 * query builder in here.
 *
 * Enrolment, attendance, the to-do panel and the notice board are live. The
 * fee figures and the admissions / receipts lists are still sample content,
 * and the screen says so; their dates are worked out from today so the
 * preview never looks a month stale.
 */
class Dashboard extends Component
{
    /** Range filter lives in the URL so back button and bookmarks work. */
    #[Url]
    public string $range = 'today';

    /** @var list<string> */
    public array $ranges = ['today', 'week', 'month'];

    /**
     * The day the class-by-class graph reads, Y-m-d, in the URL. Empty means
     * today, so the dashboard's own address stays clean. Only the graph moves
     * with it: the tiles and "still to mark" are about today.
     */
    #[Url(as: 'day')]
    public string $day = '';

    public function mount(): void
    {
        // Every component authorises in mount(). There is no ability catalogue
        // yet (M01-09), so for now authentication is the only gate.
        abort_unless(auth()->check(), 403);

        if (! in_array($this->range, $this->ranges, true)) {
            $this->range = 'today';
        }

        $this->settleDay();
    }

    public function updatedDay(): void
    {
        $this->settleDay();
    }

    /** Back to today, from a past day on the graph. */
    public function today(): void
    {
        $this->day = '';
    }

    /** A day that is not a date, or has not come yet, reads as today. */
    private function chartDay(): Carbon
    {
        if ($this->day === '') {
            return Carbon::today();
        }

        try {
            $day = Carbon::createFromFormat('Y-m-d', $this->day)->startOfDay();
        } catch (\Throwable) {
            return Carbon::today();
        }

        return $day->isFuture() ? Carbon::today() : $day;
    }

    private function settleDay(): void
    {
        $day = $this->chartDay();
        $this->day = $day->isToday() ? '' : $day->toDateString();
    }

    public function setRange(string $range): void
    {
        if (in_array($range, $this->ranges, true)) {
            $this->range = $range;
        }
    }

    #[Layout('components.layouts.app')]
    public function render(NoticeService $notices)
    {
        $today = Carbon::today();
        $attendance = app(AttendanceService::class);
        $sheet = $attendance->daySheet($today);
        $chartDay = $this->chartDay();

        return view('livewire.dashboard', [
            'greeting' => $this->greeting(),
            'today' => $today,
            'stats' => $this->stats($attendance, $today),
            // The graph reads the day picked above it; today's sheet is reused.
            'chartDay' => $chartDay,
            'chartClosed' => $attendance->closedReason($chartDay),
            'closedDays' => $attendance->pickerHolidays(),
            'sessionStart' => app(SchoolContext::class)->session()?->starts_on?->toDateString(),
            'attendance' => $this->attendanceByClass($chartDay->isToday() ? $sheet : $attendance->daySheet($chartDay), $chartDay),
            'fees' => $this->feeSummary(),
            'sections' => $this->sectionsToMark($sheet),
            'pendingSections' => $sheet->filter(fn ($row) => $row['marked'] < $row['total'])->count(),
            'schoolOpen' => $attendance->closedReason($today) === null,
            'admissions' => $this->recentAdmissions($today),
            // Real: the notice board, filtered to what this person may see.
            // Both come from NoticeService, which is also what the board
            // screen and the API read - the audience rule is answered once.
            'events' => $notices->upcomingFor(auth()->user()),
            'receipts' => $this->recentReceipts(),
            // Real data, unlike the rest of this screen: the user's own list.
            // Anything the principal or the office handed them, dated or not,
            // comes first; then today's items and anything already late.
            'todos' => auth()->user()->todos()->open()
                ->with('assigner.staff')
                ->where(fn ($q) => $q->whereNotNull('assigned_by')->orWhereDate('due_on', '<=', $today))
                ->orderByRaw('assigned_by is null')
                ->inDueOrder()
                ->limit(4)
                ->get(),
            'openTodos' => auth()->user()->todos()->open()->count(),
            'notices' => $notices->forUser(auth()->user()),
        ]);
    }

    private function greeting(): string
    {
        $hour = now()->hour;

        return match (true) {
            $hour < 12 => __('Good morning'),
            $hour < 17 => __('Good afternoon'),
            default => __('Good evening'),
        };
    }

    /**
     * The four headline tiles, every one read from the school's own records
     * (owner, 2026-09-14), each a link to the page behind its figure for a
     * person allowed to open it. Attendance follows the range filter;
     * enrolment and leave are a standing position, not a period total.
     *
     * Fees collected and dues come back here once the Fees module has records
     * to read - until then a figure would only be made up.
     *
     * @return list<array<string, mixed>>
     */
    private function stats(AttendanceService $attendance, Carbon $today): array
    {
        $session = app(SchoolContext::class)->session();
        $enrolled = Enrollment::query()
            ->where('academic_session_id', $session?->id)
            ->where('status', 'ACTIVE')
            ->count();
        $admitted = $session
            ? Student::query()->whereBetween('admission_date', [$session->starts_on, $session->ends_on])->count()
            : 0;

        return [
            [
                'label' => __('Students enrolled'),
                'value' => number_format($enrolled),
                'meta' => __(':n admitted this session', ['n' => number_format($admitted)]),
                'icon' => 'students',
                'accent' => 'amber',
                'progress' => null,
                'href' => $this->linkIf('students.view', 'students.index'),
            ],
            $this->attendanceTile($attendance, $today),
            $this->staffAttendanceTile($attendance, $today),
            $this->leaveTile(),
        ];
    }

    /** The page's address, for someone allowed to open it; otherwise no link. */
    private function linkIf(string $ability, string $route): ?string
    {
        return auth()->user()?->can($ability) ? route($route) : null;
    }

    /**
     * The dates a range covers: today, the last six working days, or this
     * month's working days so far.
     *
     * @return list<CarbonInterface>
     */
    private function rangeDates(AttendanceService $attendance, Carbon $today): array
    {
        return match ($this->range) {
            'today' => [$today],
            'week' => $attendance->recentWorkingDays($today, 6),
            default => array_values(array_map(
                fn ($d) => $d['date'],
                array_filter($attendance->monthDays($today->year, $today->month), fn ($d) => ! $d['closed'] && ! $d['future']),
            )),
        };
    }

    /**
     * One attendance tile from daily totals - students' or staff's. Today is
     * today's marks; week and month are the average over the days marked.
     *
     * @param  list<array{marked: int, present: int, absent: int, percent: ?float}>  $days
     * @return array{value: string, meta: string, progress: ?int}
     */
    private function attendanceFigures(array $days): array
    {
        $totals = collect($days)->filter(fn ($d) => $d['marked'] > 0);
        $marked = $totals->sum('marked');
        $percent = $marked > 0 ? round($totals->sum(fn ($d) => $d['percent'] * $d['marked']) / $marked, 1) : null;

        $meta = match (true) {
            $percent === null => $this->range === 'today' ? __('Not marked yet today') : __('Nothing marked in this period'),
            $this->range === 'today' => __(':present present · :absent absent', [
                'present' => number_format($totals->sum('present')),
                'absent' => number_format($totals->sum('absent')),
            ]),
            default => trans_choice('{1}Average over 1 working day|[2,*]Average over :count working days', $totals->count(), ['count' => $totals->count()]),
        };

        return [
            'value' => $percent !== null ? number_format($percent, 1).'%' : '—',
            'meta' => $meta,
            'progress' => $percent !== null ? (int) round($percent) : null,
        ];
    }

    /**
     * Staff attendance for the range, from the staff register. Today opens
     * the register to mark; a week or a month opens the staff report.
     *
     * @return array<string, mixed>
     */
    private function staffAttendanceTile(AttendanceService $attendance, Carbon $today): array
    {
        return [
            'label' => $this->range === 'today' ? __('Staff attendance today') : __('Staff attendance'),
            ...$this->attendanceFigures($attendance->staffDailyTotals($this->rangeDates($attendance, $today))),
            'icon' => 'staff',
            'accent' => 'stone',
            'href' => $this->range === 'today'
                ? $this->linkIf('attendance.staff.mark', 'attendance.staff')
                : ($this->linkIf('reports.attendance.staff', 'reports.attendance.staff') ?? $this->linkIf('attendance.staff.mark', 'attendance.staff')),
        ];
    }

    /**
     * Leave applications waiting for a decision this session - the same
     * numbers the Leave page puts on top (LeaveService::summary).
     *
     * @return array<string, mixed>
     */
    private function leaveTile(): array
    {
        $leave = app(LeaveService::class)->summary();
        $days = rtrim(rtrim(number_format($leave['waiting_days'], 1), '0'), '.');

        return [
            'label' => __('Leave requests'),
            'value' => number_format($leave['waiting']),
            'meta' => $leave['waiting']
                ? trans_choice('{1}1 waiting · :days days asked|[2,*]:count waiting · :days days asked', $leave['waiting'], ['count' => $leave['waiting'], 'days' => $days])
                : trans_choice('{0}Nothing waiting · nobody away today|{1}Nothing waiting · 1 away today|[2,*]Nothing waiting · :count away today', $leave['away_today'], ['count' => $leave['away_today']]),
            'status' => $leave['waiting'] ? 'warn' : null,
            'icon' => 'leave',
            'accent' => 'ink',
            'progress' => null,
            'href' => $this->linkIf('leave.manage', 'staff.leave'),
        ];
    }

    /**
     * The attendance tile for the chosen range. Today is today's marks; week
     * and month are the average over the working days that were marked.
     *
     * @return array<string, mixed>
     */
    private function attendanceTile(AttendanceService $attendance, Carbon $today): array
    {
        return [
            'label' => $this->range === 'today' ? __('Attendance today') : __('Average attendance'),
            ...$this->attendanceFigures($attendance->schoolDailyTotals($this->rangeDates($attendance, $today))),
            'icon' => 'attendance',
            'accent' => 'copper',
            // Today opens the register to mark; a week or a month, the report.
            'href' => $this->range === 'today'
                ? $this->linkIf('attendance.mark', 'attendance.index')
                : ($this->linkIf('reports.attendance.students', 'reports.attendance.students') ?? $this->linkIf('attendance.mark', 'attendance.index')),
        ];
    }

    /**
     * Today's attendance class by class, from the day sheet the page already
     * holds (owner, 2026-09-14: the dashboard graph shows the current day). A
     * class split into sections weighs each section by how many it marked; a
     * class nobody marked comes back with a null percent.
     *
     * Each bar opens that class on today's register, for someone allowed to
     * mark: a class with one register opens it straight away, a split class
     * opens with its sections to pick from.
     *
     * @return list<array{code: string, name: string, total: int, marked: int, present: int, percent: ?float, url: ?string}>
     */
    private function attendanceByClass(Collection $sheet, Carbon $today): array
    {
        $canMark = (bool) auth()->user()?->can('attendance.mark');

        return $sheet
            ->groupBy(fn ($row) => $row['class']->id)
            ->map(function (Collection $rows) use ($today, $canMark) {
                $class = $rows->first()['class'];
                $marked = $rows->sum('marked');
                $attended = $rows->sum(fn ($row) => ($row['percent'] ?? 0) * $row['marked'] / 100);
                $params = ['date' => $today->toDateString(), 'class' => $class->id];

                if ($rows->count() === 1) {
                    // 0 is the register of a class that is not split.
                    $params['section'] = $rows->first()['section']?->id ?? 0;
                }

                return [
                    'code' => $class->code,
                    'name' => $class->name,
                    'total' => $rows->sum('total'),
                    'marked' => $marked,
                    'present' => (int) round($attended),
                    'percent' => $marked > 0 ? round($attended / $marked * 100, 1) : null,
                    'url' => $canMark ? route('attendance.index', $params) : null,
                ];
            })
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function feeSummary(): array
    {
        return [
            'collected' => '₹18.4 lakh',
            'billed' => '₹25.6 lakh',
            'percent' => 72,
            'rows' => [
                ['label' => __('Collected'), 'amount' => '₹18,45,600', 'percent' => 72, 'overdue' => false],
                ['label' => __('Due, not yet late'), 'amount' => '₹5,03,700', 'percent' => 20, 'overdue' => false],
                ['label' => __('Overdue 30+ days'), 'amount' => '₹2,10,700', 'percent' => 8, 'overdue' => true],
            ],
        ];
    }

    /**
     * Today's sections, the ones still to mark first. Five at most; the day
     * sheet behind the link has the rest.
     *
     * @return list<array{section: string, detail: string, marked: ?string, url: string}>
     */
    private function sectionsToMark(Collection $sheet): array
    {
        return $sheet
            ->sortBy(fn ($row) => $row['marked'] >= $row['total'] ? 1 : 0)
            ->take(5)
            ->map(fn ($row) => [
                'section' => $row['class']->code.($row['section'] ? ' / '.$row['section']->name : ''),
                'detail' => trans_choice('{1}1 on the roll|[2,*]:count on the roll', $row['total'], ['count' => $row['total']]),
                'marked' => $row['marked'] >= $row['total'] && $row['updated_at']
                    ? Carbon::parse($row['updated_at'])->format('H:i')
                    : null,
                'url' => route('attendance.index', ['class' => $row['class']->id, 'section' => $row['section']?->id ?? 0]),
            ])
            ->values()
            ->all();
    }

    /** @return list<array{name: string, class: string, date: string}> */
    private function recentAdmissions(Carbon $today): array
    {
        return collect([
            ['Ishaan Bandyopadhyay', 'III / A', 0],
            ['Kavya Deshmukh', 'XII / Commerce', 1],
            ['Saanvi Krishnamurthy', 'X / A', 2],
            ['Diya Nair', 'V / B', 4],
            ['Anaya Patel', 'VII / B', 6],
        ])->map(fn ($row) => [
            'name' => $row[0],
            'class' => $row[1],
            'date' => $row[2] === 0 ? __('Today') : $today->copy()->subDays($row[2])->translatedFormat('j M'),
        ])->all();
    }

    /** @return list<array<string, string>> */
    private function recentReceipts(): array
    {
        return [
            ['receipt' => 'RCP/26/01842', 'student' => 'Vihaan Reddy', 'class' => 'VIII / A', 'amount' => '₹12,500', 'mode' => 'UPI', 'time' => '11:42'],
            ['receipt' => 'RCP/26/01841', 'student' => 'Mohammed Ayaan Qureshi', 'class' => 'IX / A', 'amount' => '₹14,200', 'mode' => 'Cash', 'time' => '11:15'],
            ['receipt' => 'RCP/26/01840', 'student' => 'Anaya Patel', 'class' => 'VII / B', 'amount' => '₹11,800', 'mode' => 'Cheque', 'time' => '10:58'],
            ['receipt' => 'RCP/26/01839', 'student' => 'Diya Nair', 'class' => 'V / B', 'amount' => '₹9,600', 'mode' => 'UPI', 'time' => '10:21'],
            ['receipt' => 'RCP/26/01838', 'student' => 'Saanvi Krishnamurthy', 'class' => 'X / A', 'amount' => '₹15,400', 'mode' => 'Card', 'time' => '09:47'],
        ];
    }
}
