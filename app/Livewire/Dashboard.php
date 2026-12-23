<?php

namespace App\Livewire;

use App\Models\Appointment;
use App\Models\ChildLeaveRequest;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\FeeReceipt;
use App\Models\FeeReliefRequest;
use App\Models\FrontDesk\Complaint;
use App\Models\Holiday;
use App\Models\Library\Library;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\User;
use App\Services\Accounts\DashboardMoneyService;
use App\Services\AppointmentService;
use App\Services\AttendanceService;
use App\Services\ChildLeaveService;
use App\Services\EnquiryService;
use App\Services\FeeHeadWiseCollectionService;
use App\Services\FeeOverviewService;
use App\Services\FeeReliefApprovalService;
use App\Services\FeeReportService;
use App\Services\Inventory\StockListService;
use App\Services\Inventory\StoreWaitingService;
use App\Services\LeaveService;
use App\Services\Library\LibraryDashboardService;
use App\Services\Library\LibraryOverdueService;
use App\Services\NoticeService;
use App\Services\Payroll\PayrollReportService;
use App\Services\RecentAdmissionsService;
use App\Support\Access\Abilities;
use App\Support\Access\ComplaintScope;
use App\Support\Access\LibraryScope;
use App\Support\Access\ParentScope;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Dashboard\DashboardCompany;
use App\Support\Dashboard\DashboardSections;
use App\Support\Dashboard\Greeting;
use App\Support\Fees\Money;
use App\Support\License\LicenseModules;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Insidedigit\ErpLicence\License;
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
 * Every card reads the school's own records: enrolment, attendance, fees,
 * receipts, collection and expenses, admissions, the to-do panel and the
 * notice board.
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

    /**
     * The Company filter (multi-company plan §6): one accounts company the
     * user may open, or '' for all of them added up. Only offered while the
     * user may open more than one (DashboardCompany).
     */
    #[Url(as: 'company', except: '')]
    public string $company = '';

    public function mount(): void
    {
        // Every component authorises in mount(). There is no ability catalogue
        // yet (M01-09), so for now authentication is the only gate.
        abort_unless(auth()->check(), 403);

        if (! in_array($this->range, $this->ranges, true)) {
            $this->range = 'today';
        }

        $this->settleDay();
        $this->company = DashboardCompany::normalise(auth()->user(), $this->company);
    }

    public function updatedCompany(): void
    {
        $this->company = DashboardCompany::normalise(auth()->user(), $this->company);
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
        // A parent's dashboard is their children, not the school's figures.
        if (app(ParentScope::class)->isParent(auth()->user()) && ! app(TeachingScope::class)->seesEverything(auth()->user())) {
            return $this->familyDashboard();
        }

        $user = auth()->user();
        $today = Carbon::today();
        $attendance = app(AttendanceService::class);
        // Which sections this person sees (Settings -> Permissions, a section
        // at a time). A hidden section's figures are never worked out at all -
        // no fee or chart query runs for a panel nobody will draw.
        $visible = DashboardSections::visible($user);
        $shows = fn (string $section) => in_array($section, $visible, true);
        $chartDay = $this->chartDay();
        // A teacher's dashboard counts the classes they teach (TeachingScope).
        // The welcome line, the graph and "still to mark" share today's sheet.
        // The welcome line speaks of attendance only for someone whose
        // dashboard is about attendance - not the accountant's.
        $attendanceLine = $shows('dashboard.welcome') && ($shows('dashboard.to-mark') || $shows('dashboard.figure-attendance'));
        $needsSheet = $attendanceLine || $shows('dashboard.to-mark')
            || ($shows('dashboard.attendance-chart') && $chartDay->isToday());
        $sheet = $needsSheet ? $attendance->daySheet($today, $user) : collect();
        $board = $shows('dashboard.notices') ? $notices->forUser($user) : collect();

        // The Company filter: which companies' money the figures below add up.
        $companyOptions = DashboardCompany::options($user);
        $this->companyIds = DashboardCompany::companyIds($user, $this->company);
        $this->companyStudents = false;

        return view('livewire.dashboard', [
            'visible' => $visible,
            'companyOptions' => $companyOptions,
            'greeting' => $this->greeting(),
            'post' => $shows('dashboard.welcome') ? $this->post($user) : [],
            'today' => $today,
            'attendanceLine' => $attendanceLine,
            // The range filter moves the attendance tiles only.
            'rangeShown' => $shows('dashboard.figure-attendance') || $shows('dashboard.figure-staff-attendance'),
            // One tile per figure section; a tile switched off is not worked out.
            'stats' => [
                ...(DashboardSections::any($visible, [...DashboardSections::FIGURES, ...DashboardSections::LATER_FIGURES]) ? $this->stats($attendance, $today, $shows) : []),
                // Waive off approvals (owner, 2026-12-07): its own tick since
                // 2026-12-23 (dashboard.relief-approvals); the counter's sent card.
                ...$this->reliefTiles($user, $shows),
                // Complaints given to this person and still open (owner, 2026-12-12).
                ...$this->complaintTiles($user),
                // Parent meetings this person was named to meet (owner, 2026-12-12).
                ...$this->meetingTiles($user),
            ],
            // The graph reads the day picked above it; today's sheet is reused.
            'chartDay' => $chartDay,
            'chartClosed' => $shows('dashboard.attendance-chart') ? $attendance->closedReason($chartDay, Holiday::APPLIES_STUDENTS) : null,
            'closedDays' => $shows('dashboard.attendance-chart') ? $attendance->pickerHolidays(Holiday::APPLIES_STUDENTS) : [],
            'sessionStart' => app(SchoolContext::class)->session()?->starts_on?->toDateString(),
            'attendance' => $shows('dashboard.attendance-chart')
                ? $this->attendanceByClass($chartDay->isToday() ? $sheet : $attendance->daySheet($chartDay, $user), $chartDay)
                : [],
            'fees' => $shows('dashboard.fees') ? $this->feeSummary() : null,
            'sections' => $shows('dashboard.to-mark') ? $this->sectionsToMark($sheet) : [],
            'pendingSections' => $sheet->filter(fn ($row) => $row['marked'] < $row['total'])->count(),
            'schoolOpen' => $attendance->closedReason($today, Holiday::APPLIES_STUDENTS) === null,
            'admissions' => $shows('dashboard.admissions') ? $this->recentAdmissions() : [],
            // Real: the notice board, filtered to what this person may see.
            // Both come from NoticeService, which is also what the board
            // screen and the API read - the audience rule is answered once.
            'events' => $shows('dashboard.events') ? $notices->upcomingFor($user) : collect(),
            'receipts' => $shows('dashboard.receipts') ? $this->recentReceipts() : [],
            // Collection and expenses, from the books (DashboardMoneyService):
            // the same figures the Income & Expenditure report reads.
            'money' => DashboardSections::any($visible, DashboardSections::BOOKS_CARDS) ? $this->money($shows) : null,
            // "This month's salary": the latest sheet, read from the payroll
            // reports' service - null when none was ever built.
            'payroll' => $shows('dashboard.payroll') ? app(PayrollReportService::class)->latestMonth() : null,
            // The library (L-16): the person's own libraries, from
            // LibraryDashboardService - not worked out when the section is off.
            'library' => $shows('dashboard.library') ? $this->library() : null,
            // Low stock (inventory-module.md §6, M19-29): the count and the
            // lowest few, from the Stock page's own service.
            'lowStock' => $shows('dashboard.inventory') ? app(StockListService::class)->lowStock(5) : null,
            // Store: waiting for you (owner, 2026-12-13): orders to pass,
            // write-offs and counts (inventory.approve), items asked for
            // (inventory.entry) - each part only for whoever may act on it.
            'storeWaiting' => $shows('dashboard.store-waiting')
                ? app(StoreWaitingService::class)->summary(fn (string $ability) => Abilities::allows($user, $ability))
                : null,
            // Parent appointments (appointments-plan.md §7): today's confirmed,
            // by time, and how many wait for an answer - the Appointments
            // page's own numbers, from AppointmentService.
            'appointments' => $shows('dashboard.appointments') ? $this->appointments($user) : null,
            // Real data, unlike the rest of this screen: the user's own list.
            // Anything the principal or the office handed them, dated or not,
            // comes first; then today's items and anything already late.
            'todos' => $shows('dashboard.todos')
                ? $user->todos()->open()
                    ->with('assigner.staff')
                    ->where(fn ($q) => $q->whereNotNull('assigned_by')->orWhereDate('due_on', '<=', $today))
                    ->orderByRaw('assigned_by is null')
                    ->inDueOrder()
                    ->limit(4)
                    ->get()
                : collect(),
            'openTodos' => $shows('dashboard.todos') ? $user->todos()->open()->count() : 0,
            'notices' => $board,
            // The documents' signed, short-lived addresses, for the chips.
            'noticeFiles' => $board->filter(fn ($n) => $n->hasAttachment())
                ->mapWithKeys(fn ($n) => [$n->id => $notices->attachmentUrl($n)])
                ->all(),
        ]);
    }

    /**
     * A parent's dashboard: each of their children with their class, whether
     * they were marked today, and this month's attendance. Only their own
     * children, from the same records the school's screens read (ParentScope).
     */
    private function familyDashboard()
    {
        $user = auth()->user();
        $today = Carbon::today();
        $visible = DashboardSections::visible($user);

        if (! in_array('dashboard.children', $visible, true)) {
            // The children section is switched off for this login: nothing of
            // theirs is read at all.
            return view('livewire.dashboard-family', [
                'visible' => $visible,
                'greeting' => $this->greeting(),
                'today' => $today,
                'children' => collect(),
            ]);
        }

        $children = app(ParentScope::class)->onStudents(Student::query(), $user)
            ->with(['photo', 'currentEnrollment.schoolClass', 'currentEnrollment.section'])
            ->orderBy('first_name')
            ->get();

        $marks = StudentAttendance::query()
            ->whereIn('student_id', $children->modelKeys())
            ->where('date', $today->toDateString())
            ->pluck('status', 'student_id');

        $month = app(AttendanceService::class)
            ->studentTotals($today->copy()->startOfMonth(), $today, null, null, $user)
            ->keyBy(fn (array $row) => $row['student']->id);

        return view('livewire.dashboard-family', [
            'visible' => $visible,
            'greeting' => $this->greeting(),
            'today' => $today,
            'children' => $children->map(fn (Student $child) => [
                'student' => $child,
                'today' => $marks->get($child->id),
                'month' => $month->get($child->id)['percent'] ?? null,
                'href' => $user->can('students.view') ? route('students.index', ['student' => $child->id]) : null,
            ]),
        ]);
    }

    /**
     * Under the greeting: who this person is at the school - their
     * designation (else their role), and the sections they are class teacher
     * of this session, "Class VI A, Class VII B".
     *
     * @return array{designation: ?string, classes: ?string}
     */
    private function post(User $user): array
    {
        $staff = $user->staff;

        $classes = $staff === null ? collect() : ClassTeacher::query()
            ->where('staff_id', $staff->id)
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->with(['schoolClass', 'section'])
            ->get()
            ->sortBy(fn (ClassTeacher $row) => [$row->schoolClass?->sequence ?? 0, $row->section?->name ?? ''])
            ->map(fn (ClassTeacher $row) => trim(($row->schoolClass?->name ?? '').' '.($row->section?->name ?? '')))
            ->filter()
            ->unique();

        return [
            'designation' => $staff?->lookupLabel('designation_code') ?: $user->role?->name,
            'classes' => $classes->isEmpty() ? null : $classes->implode(', '),
        ];
    }

    /** The same line the app's dashboard opens with (Support\Dashboard\Greeting). */
    private function greeting(): string
    {
        return Greeting::forNow();
    }

    /**
     * The four headline tiles, every one read from the school's own records
     * (owner, 2026-09-14), each a link to the page behind its figure for a
     * person allowed to open it. Attendance follows the range filter;
     * enrolment and leave are a standing position, not a period total.
     *
     * Each tile is a section of its own (DashboardSections::FIGURES), ticked
     * per role; a tile switched off is not worked out at all.
     *
     * @return list<array<string, mixed>>
     */
    /**
     * Who the enrolled figure counts, for the tile's note: each student type
     * found among them with its count, in the school's own order (Head-wise
     * collection's types - RTE, then the admission types), e.g.
     * "RTE 137 · Regular 814 · Dummy 90 - no LWTC or TC". A school with other
     * types shows its own.
     *
     * @param  Collection<int, Student>  $students
     */
    private function enrolledNote(Collection $students): string
    {
        $service = app(FeeHeadWiseCollectionService::class);
        $counts = $students->countBy(fn (Student $student) => $service->typeOf($student));
        $parts = [];

        foreach ($service->types() as $key => $label) {
            if (($counts[$key] ?? 0) > 0) {
                $parts[] = trim($label).' '.number_format($counts[$key]);
            }
        }

        return $parts === []
            ? __('No LWTC or TC')
            : __(':types - no LWTC or TC', ['types' => implode(' · ', $parts)]);
    }

    private function stats(AttendanceService $attendance, Carbon $today, \Closure $shows): array
    {
        $tiles = [];

        if ($shows('dashboard.figure-students')) {
            $session = app(SchoolContext::class)->session();
            $scope = app(TeachingScope::class);
            // Studying here now: the one roll rule (Enrollment::onRoll), the
            // same count attendance, the app and Class/Section master show.
            // No session, nobody on the roll (onRoll(null) would read every session).
            $students = $session === null ? collect() : Student::query()
                ->whereIn('id', $scope->onEnrollments(Enrollment::query()->onRoll($session->id), auth()->user(), $session->id)
                    ->select('student_id'))
                ->get(['id', 'status_id', 'admission_type_id', 'is_rte', 'concession_type_id']);
            $enrolled = $students->count();
            $admitted = $session
                ? $scope->onStudents(Student::query(), auth()->user(), $session->id)->whereBetween('admission_date', [$session->starts_on, $session->ends_on])->count()
                : 0;

            $tiles[] = [
                'section' => 'dashboard.figure-students',
                'label' => __('Students enrolled'),
                'value' => number_format($enrolled),
                'meta' => new HtmlString(e($this->enrolledNote($students)).'<br>'.e(__(':n admitted this session', ['n' => number_format($admitted)]))),
                'icon' => 'students',
                'accent' => 'amber',
                'progress' => null,
                'href' => $this->linkIf('students.view', 'students.index'),
            ];
        }

        if ($shows('dashboard.figure-attendance')) {
            $tiles[] = ['section' => 'dashboard.figure-attendance', ...$this->attendanceTile($attendance, $today)];
        }

        if ($shows('dashboard.figure-staff-attendance')) {
            $tiles[] = ['section' => 'dashboard.figure-staff-attendance', ...$this->staffAttendanceTile($attendance, $today)];
        }

        if ($shows('dashboard.figure-leave')) {
            $tiles[] = ['section' => 'dashboard.figure-leave', ...$this->leaveTile()];
        }

        if ($shows('dashboard.leave-notes')) {
            $tiles[] = ['section' => 'dashboard.leave-notes', ...$this->leaveNotesTile()];
        }

        if ($shows('dashboard.figure-enquiries')) {
            $tiles[] = ['section' => 'dashboard.figure-enquiries', ...$this->enquiryTile()];
        }

        return $tiles;
    }

    /**
     * The complaints given to this person on Front desk -> Complaints that
     * are still open or being worked on (owner, 2026-12-12). Shown only while
     * there is one; the desk opens its page filtered to them, anybody else
     * the page of the complaints given to them (ComplaintScope).
     *
     * @return list<array<string, mixed>>
     */
    private function complaintTiles(User $user): array
    {
        $staffId = $user->staff?->id;

        if ($staffId === null || LicenseModules::isOff('frontdesk.complaints', app(License::class)->current()->disabledModules())) {
            return [];
        }

        $open = Complaint::query()
            ->where('assigned_staff_id', $staffId)
            ->whereIn('status', Complaint::ACTIVE)
            ->count();

        if ($open === 0) {
            return [];
        }

        return [[
            'section' => 'frontdesk.complaints-mine',
            'label' => __('Complaints given to you'),
            'value' => number_format($open),
            'meta' => trans_choice('{1}1 still open|[2,*]:count still open', $open, ['count' => number_format($open)]),
            'status' => 'warn',
            'icon' => 'lists',
            'accent' => 'amber',
            'progress' => null,
            'href' => Abilities::allows($user, ComplaintScope::DESK)
                ? route('frontdesk.complaints', ['assigned' => (string) $staffId])
                : route('frontdesk.complaints.mine'),
        ]];
    }

    /**
     * The parent meetings this person was named to meet under "Who will
     * meet" on Front desk -> Appointments, still to come (owner, 2026-12-12).
     * Shown only while there is one: how many, and the next one.
     *
     * @return list<array<string, mixed>>
     */
    private function meetingTiles(User $user): array
    {
        if (LicenseModules::isOff('frontdesk.appointments', app(License::class)->current()->disabledModules())) {
            return [];
        }

        $meetings = app(AppointmentService::class)->meetingsFor($user, 50);

        if ($meetings->isEmpty()) {
            return [];
        }

        $next = $meetings->first();

        return [[
            'section' => 'frontdesk.meetings-mine',
            'label' => __('Parent meetings for you'),
            'value' => number_format($meetings->count()),
            'meta' => __('Next: :name’s parent, :when', [
                'name' => $next->student?->fullName() ?? __('a student'),
                'when' => trim($next->day()->format('d/m/Y').', '.$next->timeLabel(), ', '),
            ]),
            'status' => $next->day()->isToday() ? 'warn' : null,
            'icon' => 'timetable',
            'accent' => 'amber',
            'progress' => null,
            'href' => $user->can('frontdesk.appointments') ? route('frontdesk.appointments', ['appointment' => $next->id]) : null,
        ]];
    }

    /**
     * Waive off above the counter limit (owner, 2026-12-07).
     *
     * "Waive off approvals" - how many wait - is its own tick since
     * 2026-12-23 (dashboard.relief-approvals: the principal and the
     * accountant by default, not the director). An approver (super admin,
     * fees.relief.approve) reads "waiting for your approval" and gets a click
     * to approve; anybody else reads "waiting for approval", linked only when
     * they may open the approvals page.
     *
     * Somebody at the counter who can waive or give a concession and cannot
     * approve also gets what they sent this session and how much was approved.
     *
     * @return list<array<string, mixed>>
     */
    private function reliefTiles(User $user, \Closure $shows): array
    {
        $service = app(FeeReliefApprovalService::class);
        $href = route('fees.relief-requests');
        $approver = FeeReliefApprovalService::isApprover($user);
        $tiles = [];

        if ($shows(DashboardSections::RELIEF)) {
            $waiting = $service->waitingCount();
            $opens = $approver || Gate::allows('fees.collect');

            $tiles[] = [
                'section' => DashboardSections::RELIEF,
                'label' => __('Waive off approvals'),
                'value' => number_format($waiting),
                'meta' => match (true) {
                    $waiting === 0 => __('Nothing waiting'),
                    $approver => trans_choice('{1}1 waiting for your approval|[2,*]:count waiting for your approval', $waiting, ['count' => number_format($waiting)]),
                    default => trans_choice('{1}1 waiting for approval|[2,*]:count waiting for approval', $waiting, ['count' => number_format($waiting)]),
                },
                'status' => $waiting ? 'warn' : null,
                'icon' => 'fees',
                'accent' => 'amber',
                'progress' => null,
                'href' => ! $opens ? null : ($waiting ? route('fees.relief-requests', ['status' => FeeReliefRequest::PENDING]) : $href),
            ];
        }

        if ($approver || ! Gate::allows('fees.collect') || ! Gate::any(['fees.waive', 'fees.concession'])) {
            return $tiles;
        }

        $f = $service->askerFigures($user);

        return [...$tiles, [
            'section' => 'fees.relief-requests',
            'label' => __('Waive off sent to the principal'),
            'value' => Money::rupees($f['sent_amount'], false),
            'meta' => new HtmlString(
                e(__('Approved :amount (:n)', ['amount' => Money::rupees($f['approved_amount']), 'n' => $f['approved']])).'<br>'
                .e(__('Waiting :amount (:n) · Refused :r', ['amount' => Money::rupees($f['waiting_amount']), 'n' => $f['waiting'], 'r' => $f['refused']]))
            ),
            'status' => $f['waiting'] ? 'warn' : null,
            'icon' => 'fees',
            'accent' => 'copper',
            'progress' => null,
            'href' => $href,
        ]];
    }

    /**
     * The appointments section: today's confirmed meetings in time order and
     * the waiting count. Every link opens the Appointments page - only for
     * somebody allowed on it.
     *
     * @return array{today: Collection<int, Appointment>, waiting: int, href: ?string}
     */
    private function appointments(User $user): array
    {
        $service = app(AppointmentService::class);
        $mayOpen = $user->can('frontdesk.appointments');

        return [
            'today' => $service->today($user),
            'waiting' => (int) ($service->counts($user)['waiting'] ?? 0),
            'href' => $mayOpen ? route('frontdesk.appointments') : null,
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
     * Parents' leave notes waiting for this person's answer - the same count
     * as the Waiting tab of Leave notes (ChildLeaveService), so a class
     * teacher counts their own sections and a head every section. Staff
     * leave is the tile before it, not this one.
     *
     * @return array<string, mixed>
     */
    private function leaveNotesTile(): array
    {
        $user = auth()->user();
        $waiting = $user instanceof User ? app(ChildLeaveService::class)->counts($user)[ChildLeaveRequest::PENDING] : 0;

        return [
            'label' => __('Leave notes from parents'),
            'value' => number_format($waiting),
            'meta' => $waiting
                ? trans_choice('{1}1 waiting for your answer|[2,*]:count waiting for your answer', $waiting, ['count' => number_format($waiting)])
                : __('Nothing waiting'),
            'status' => $waiting ? 'warn' : null,
            'icon' => 'leave',
            'accent' => 'stone',
            'progress' => null,
            'href' => $this->linkIf('attendance.child-leave', 'attendance.child-leave'),
        ];
    }

    /**
     * Admission enquiries to call today (front-desk-module.md §4.6, M23-25):
     * the same numbers as the strip on the Enquiries page; a click opens
     * that list, today's first, or the missed ones when none are today.
     *
     * @return array<string, mixed>
     */
    private function enquiryTile(): array
    {
        $due = app(EnquiryService::class)->due();

        return [
            'label' => __('Follow ups today'),
            'value' => number_format($due['today']),
            'meta' => $due['late'] > 0
                ? trans_choice('{1}1 missed before|[2,*]:count missed before', $due['late'], ['count' => $due['late']])
                : __('Nobody missed'),
            'status' => $due['late'] > 0 ? 'warn' : null,
            'icon' => 'students',
            'accent' => 'copper',
            'progress' => null,
            'href' => auth()->user()?->can('admissions.enquiries')
                ? route('admissions.enquiries', ['due' => $due['today'] > 0 || $due['late'] === 0 ? 'today' : 'late'])
                : null,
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
            ...$this->attendanceFigures($attendance->schoolDailyTotals($this->rangeDates($attendance, $today), auth()->user())),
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

    /**
     * Fee collection this session (owner, 2026-11-24: the figures must add
     * up): billed, collected and owed all from FeeOverviewService::rollFigures
     * - the students on the roll, every bill line of theirs including one-off
     * lines - so they are one population and one line set, the same as "Who
     * pays what". Fee dues lists more on purpose (a student who left and still
     * owes), so its total can be higher than the card's "owed".
     *
     * Each row's share is of the amount billed, so a concession or a waiver
     * (billed, never collected, no longer owed) leaves the rows short of 100.
     *
     * @return array<string, mixed>
     */
    private function feeSummary(): array
    {
        $session = app(SchoolContext::class)->session();

        if ($session === null) {
            return $this->feePanel(0.0, 0.0, 0.0, 0.0, 0);
        }

        // Only the chosen companies' students (DashboardCompany); null = all.
        $f = app(FeeOverviewService::class)->rollFigures($session, $this->companyStudentIds(), Carbon::today());

        return $this->feePanel($f['billed'], $f['collected'], $f['owed'], $f['late'], $f['late_students']);
    }

    /** @return array<string, mixed> */
    private function feePanel(float $billed, float $collected, float $owed, float $late, int $lateStudents): array
    {
        $share = fn (float $amount) => $billed > 0 ? (int) min(100, max(0, round($amount / $billed * 100))) : 0;
        $notLate = max(0.0, round($owed - $late, 2));

        return [
            'collected' => Money::compact($collected),
            'billed' => Money::compact($billed),
            'percent' => $share($collected),
            'empty' => $billed <= 0 && $collected <= 0,
            'late_students' => $lateStudents,
            'href' => $this->linkIf('fees.dues', 'fees.dues'),
            'rows' => [
                ['label' => __('Collected'), 'amount' => Money::rupees($collected, false), 'percent' => $share($collected), 'overdue' => false],
                ['label' => __('Owed, under 30 days late'), 'amount' => Money::rupees($notLate, false), 'percent' => $share($notLate), 'overdue' => false],
                ['label' => __('Overdue 30+ days'), 'amount' => Money::rupees($late, false), 'percent' => $share($late), 'overdue' => true],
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

    /**
     * Who was admitted this session, newest first (RecentAdmissionsService -
     * the app's home reads the same), with the session and month counts.
     *
     * @return array{session: int, thisMonth: int, rows: list<array<string, mixed>>}
     */
    private function recentAdmissions(): array
    {
        $summary = app(RecentAdmissionsService::class)->summary(auth()->user());

        return [
            'session' => $summary['session'],
            'thisMonth' => $summary['this_month'],
            'rows' => $summary['recent']->map(fn (Student $student) => [
                'student' => $student,
                'name' => $student->fullName(),
                'class' => collect([$student->currentEnrollment?->schoolClass?->code, $student->currentEnrollment?->section?->name])->filter()->implode(' / '),
                'date' => RecentAdmissionsService::label($student),
                'url' => auth()->user()->can('students.view') ? route('students.edit', $student) : null,
            ])->values()->all(),
        ];
    }

    /**
     * The five latest receipts issued this session (FeeReportService), each
     * with its student's class and section. A receipt made today shows its
     * time; an older one its date.
     *
     * @return list<array<string, string>>
     */
    private function recentReceipts(): array
    {
        $students = $this->companyStudentIds();

        return ($students === null ? app(FeeReportService::class)->latestReceipts(5) : DashboardCompany::latestReceipts($students, 5))
            ->map(function (FeeReceipt $receipt) {
                $enrollment = $receipt->student?->currentEnrollment;
                $class = $enrollment?->schoolClass?->code ?? $enrollment?->schoolClass?->name;
                $made = $receipt->created_at?->copy()->timezone('Asia/Kolkata');

                return [
                    'receipt' => (string) $receipt->receipt_no,
                    'student' => $receipt->student?->fullName() ?? '—',
                    'class' => $class ? $class.($enrollment->section ? ' / '.$enrollment->section->name : '') : '—',
                    'amount' => Money::rupees((float) $receipt->total_amount, false),
                    'mode' => $receipt->mode?->name ?? '—',
                    'time' => $receipt->receipt_date?->isToday() && $made !== null
                        ? $made->format('H:i')
                        : ($receipt->receipt_date?->format('d/m/Y') ?? '—'),
                ];
            })
            ->values()
            ->all();
    }

    /** @var list<int> the companies the figures add up, this render (DashboardCompany::companyIds) */
    private array $companyIds = [];

    /** @var list<int>|null|false the students of those companies; null = every student; false = not read yet */
    private array|null|false $companyStudents = false;

    /** @return list<int>|null */
    private function companyStudentIds(): ?array
    {
        if ($this->companyStudents === false) {
            // Somebody who may open no company still sees the school's fees:
            // company access is about the books, not the fee counter.
            $this->companyStudents = $this->companyIds === [] ? null : DashboardCompany::studentIds($this->companyIds);
        }

        return $this->companyStudents;
    }

    /**
     * "Collection and expenses": the figures from DashboardMoneyService, each
     * tile a link to the accounts page behind it for someone allowed to open
     * that page. Pending vouchers and vendor bills are asked for only for a
     * person who acts on them.
     *
     * @return array<string, mixed>|null
     */
    private function money(\Closure $shows): ?array
    {
        $parts = array_keys(array_filter([
            DashboardMoneyService::TODAY => $shows('dashboard.money-fee-today'),
            DashboardMoneyService::MONTH => $shows('dashboard.money-fee-month') || $shows('dashboard.money-other-income')
                || $shows('dashboard.money-expenses') || $shows('dashboard.money-surplus'),
            DashboardMoneyService::TREND => $shows('dashboard.money-chart'),
            DashboardMoneyService::MONEY => $shows('dashboard.money-cash-bank'),
            DashboardMoneyService::PENDING => $shows('dashboard.money-approvals'),
            DashboardMoneyService::VENDORS => $shows('dashboard.money-vendors'),
        ]));
        // Each chosen company's books, added up (DashboardCompany).
        $m = DashboardCompany::money($parts, CarbonImmutable::today(), $this->companyIds);
        if ($m === null) {
            return null;
        }

        $today = $m['as_of'];
        $month = ['from' => $m['month_from'], 'to' => $today];
        $income = $this->linkWith('accounts.report.income', 'accounts.reports', ['report' => 'income', ...$month]);
        $rupees = fn (?string $amount) => Money::rupees((float) $amount, false);
        $surplus = (float) $m['surplus_month'];

        // Each card: its section, and what it draws when that section is on.
        $tiles = array_values(array_filter([
            $shows('dashboard.money-fee-today') ? ['section' => 'dashboard.money-fee-today', 'label' => __('Fee collected today'), 'value' => $rupees($m['fee_today']), 'meta' => __('Fee receipts in the books today'), 'icon' => 'fees', 'accent' => 'amber', 'href' => $this->linkWith('accounts.view', 'accounts.daybook', ['from' => $today, 'to' => $today])] : null,
            $shows('dashboard.money-fee-month') ? ['section' => 'dashboard.money-fee-month', 'label' => __('Fee collected this month'), 'value' => $rupees($m['fee_month']), 'meta' => __('Fee income, :month', ['month' => $m['month']]), 'icon' => 'fees', 'accent' => 'copper', 'href' => $income] : null,
            $shows('dashboard.money-other-income') ? ['section' => 'dashboard.money-other-income', 'label' => __('Other income this month'), 'value' => $rupees($m['other_income_month']), 'meta' => __('Fines, sales, interest, donations'), 'icon' => 'accounts', 'accent' => 'stone', 'href' => $income] : null,
            $shows('dashboard.money-expenses') ? ['section' => 'dashboard.money-expenses', 'label' => __('Expenses this month'), 'value' => $rupees($m['expense_month']), 'meta' => __('Everything spent, :month', ['month' => $m['month']]), 'icon' => 'accounts', 'accent' => 'ink', 'href' => $this->linkWith('accounts.reports', 'accounts.reports', ['report' => 'expense', ...$month])] : null,
            $shows('dashboard.money-surplus') ? [
                'section' => 'dashboard.money-surplus',
                'label' => __('Surplus this month'),
                'value' => Money::rupees($surplus, false),
                'meta' => $surplus < 0 ? __('Spent more than it earned') : __('Income less expenses'),
                'status' => $surplus < 0 ? 'warn' : null,
                'icon' => 'accounts', 'accent' => 'amber', 'href' => $income,
            ] : null,
            $shows('dashboard.money-cash-bank') ? [
                'section' => 'dashboard.money-cash-bank',
                'label' => __('Cash + bank now'),
                'value' => $rupees($m['cash_bank']),
                'meta' => __('Cash :cash · Bank :bank', ['cash' => $rupees($m['cash']), 'bank' => $rupees($m['bank'])]),
                // The Gateway of Accounts: Cash-in-Hand and every bank, Dr / Cr.
                'icon' => 'accounts', 'accent' => 'copper', 'href' => $this->linkIf('accounts.gateway', 'accounts.gateway'),
            ] : null,
        ]));

        return [
            'month' => $m['month'],
            'empty' => $m['empty'],
            'tiles' => $tiles,
            'chart' => $m['trend'] === null ? null : [
                'categories' => array_column($m['trend'], 'label'),
                'ids' => array_column($m['trend'], 'month'),
                'series' => [
                    ['name' => __('Income'), 'data' => array_map('floatval', array_column($m['trend'], 'income')), 'color' => 'copper'],
                    ['name' => __('Expense'), 'data' => array_map('floatval', array_column($m['trend'], 'expense')), 'color' => 'amber'],
                ],
                'unit' => 'money',
            ],
            'pending' => $m['pending'] === null ? null : [
                'count' => $m['pending'],
                'href' => $this->linkWith('accounts.daybook', 'accounts.daybook', ['status' => 'pending', 'from' => CarbonImmutable::parse($today)->subYear()->toDateString(), 'to' => $today]),
            ],
            'vendors' => $m['vendors'] === null ? null : [
                'due' => $rupees($m['vendors']['due']),
                'overdue' => $rupees($m['vendors']['overdue']),
                'has_overdue' => bccomp($m['vendors']['overdue'], '0', 2) > 0,
                'href' => $this->linkIf('accounts.vendors', 'accounts.vendors'),
            ],
        ];
    }

    /**
     * The library section (LIBRARY_PLAN.md §10). A librarian - or anybody
     * with one library - sees the current library in full: today's figures,
     * the month's lending, due back today, the top books and classes and the
     * quick buttons. Whoever sees every library and has more than one (the
     * admin, the principal) gets a compact box per library instead.
     *
     * @return array<string, mixed>
     */
    private function library(): array
    {
        $scope = app(LibraryScope::class);
        $libraries = $scope->libraries();
        $user = auth()->user();

        if ($libraries->isEmpty()) {
            return ['none' => true, 'setup' => $this->linkIf('library.setup', 'library.setup')];
        }

        $service = app(LibraryDashboardService::class);
        $lateHref = fn (Library $library) => $user?->can('library.overdue')
            ? route('library.overdue', ['band' => LibraryOverdueService::BAND_ALERT, 'library' => $library->id])
            : null;

        if ($scope->seesAll() && $libraries->count() > 1) {
            $figures = $service->figuresFor($libraries);

            return [
                'compact' => true,
                'boxes' => $libraries->map(fn (Library $library) => [
                    'name' => $library->name,
                    'figures' => $figures[$library->id],
                    'late_href' => $lateHref($library),
                    'list_href' => $user?->can('library.overdue') ? route('library.overdue', ['library' => $library->id]) : null,
                ])->values()->all(),
            ];
        }

        $library = $scope->current() ?? $libraries->first();
        $overdue = app(LibraryOverdueService::class);
        $due = $overdue->dueToday($library);

        return [
            'compact' => false,
            'name' => $library->name,
            'several' => $libraries->count() > 1,
            'figures' => $service->figures($library),
            'late_href' => $lateHref($library),
            'month' => $service->month($library),
            'month_label' => Carbon::today()->translatedFormat('F Y'),
            'due_count' => (clone $due)->count(),
            'due' => $due->limit(6)->get()->map(fn ($issue) => [
                'name' => $issue->member?->name() ?: '—',
                'class' => $overdue->classOf($issue),
                'book' => $issue->copy?->book?->title ?? '—',
                'accession_no' => $issue->copy?->accession_no,
            ])->all(),
            'top_books' => $service->topBooks($library),
            'top_classes' => $service->topClasses($library),
            'buttons' => array_values(array_filter([
                $user?->can('library.counter') ? ['label' => __('Give / take back books'), 'href' => route('library.counter'), 'primary' => true] : null,
                $user?->can('library.books:add') ? ['label' => __('Add book'), 'href' => route('library.books'), 'primary' => false] : null,
                $user?->can('library.books:add') ? ['label' => __('Import'), 'href' => route('library.import'), 'primary' => false] : null,
            ])),
        ];
    }

    /**
     * linkIf() with the page's filters in its address.
     *
     * @param  array<string, string>  $params
     */
    private function linkWith(string $ability, string $route, array $params): ?string
    {
        return auth()->user()?->can($ability) ? route($route, $params) : null;
    }
}
