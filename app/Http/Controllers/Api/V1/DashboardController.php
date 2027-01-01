<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\AppointmentResource;
use App\Http\Resources\NoticeResource;
use App\Models\ChildLeaveRequest;
use App\Models\LeaveRequest;
use App\Models\Student;
use App\Models\Timetable;
use App\Models\Todo;
use App\Models\User;
use App\Services\Accounts\DashboardMoneyService;
use App\Services\AppointmentService;
use App\Services\AttendanceService;
use App\Services\ChildLeaveService;
use App\Services\FeeReliefApprovalService;
use App\Services\Inventory\StoreWaitingService;
use App\Services\LeaveService;
use App\Services\NoticeService;
use App\Services\RecentAdmissionsService;
use App\Services\TimetableService;
use App\Support\Access\TeachingScope;
use App\Support\Auth\SignInScreen;
use App\Support\Context\SchoolContext;
use App\Support\Dashboard\DashboardCompany;
use App\Support\Dashboard\DashboardSections;
use App\Support\Dashboard\Greeting;
use App\Support\Staff\StaffPhotoUrl;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Insidedigit\ErpLicence\License;

/**
 * The app's home: what this person has to do today.
 *
 * It is one request rather than six because it is the screen a teacher opens
 * on a staircase between periods, and six round trips on a school's Wi-Fi is
 * the difference between a dashboard and a spinner.
 *
 * **Nothing is decided here.** Which classes are theirs is TeachingScope's
 * answer, whether the school is open is AttendanceService's, who may read a
 * notice is NoticeService's - the same methods the dashboard screen calls, so
 * the phone and the screen cannot disagree (ADR-002, G-3).
 *
 * Every block is gated twice: by its dashboard section (`dashboard.*`, ticked
 * per role on Settings -> Permissions) and by the ability that owns the
 * screen behind it. A block the token cannot have is **absent**, not empty:
 * the app draws what it is given rather than deciding what to hide
 * (MOBILE_APP.md §4). `sections` lists the sections that are on, for the
 * blocks with no data of their own.
 */
class DashboardController extends Controller
{
    public function index(
        Request $request,
        AttendanceService $attendance,
        NoticeService $notices,
        TimetableService $timetable,
        LeaveService $leave,
    ): JsonResponse {
        $user = $request->user();
        $today = Carbon::today();
        $staff = $user->staff;

        $data = [
            'greeting' => Greeting::forNow(),
            'me' => [
                'name' => $user->name,
                'first_name' => $staff?->first_name ?? strtok($user->name, ' '),
                'role' => $user->role?->code,
                'post' => $staff?->postLabel(),
                'employee_code' => $staff?->employee_code,
                'staff_id' => $staff?->id,
                'is_teaching' => (bool) $staff?->is_teaching,
                // Null rather than a broken image when the office never
                // uploaded one. The app falls back to the initial.
                'photo_url' => $staff?->photo ? route('api.profile.photo') : null,
            ],
            'today' => [
                'date' => $today->toDateString(),
                'label' => $today->translatedFormat('l, d/m/Y'),
                // The server's own sentence: "Sunday - the weekly holiday".
                'closed' => $attendance->closedReason($today),
            ],
            'school' => [
                'name' => app(SchoolContext::class)->school()?->name,
                'session' => app(SchoolContext::class)->session()?->name,
                // The top bar's logo: the same versioned address as
                // GET /sign-in, null when none is uploaded.
                'logo_url' => app(SignInScreen::class)->school()['logo_url'],
            ],
            // The app's "licence ending" banner (Support\License).
            'license' => app(License::class)->current()->forApp(),
        ];

        // Which sections this person's home carries (Settings -> Permissions,
        // a section at a time) - the same answer the web dashboard reads. The
        // list goes out as it is, so the app can hide the blocks that carry no
        // data of their own (the welcome card, quick services); every block
        // below is additionally absent when its section is off.
        $sections = DashboardSections::visible($user);
        $shows = fn (string $section) => in_array($section, $sections, true);
        // `dashboard.figures` was split into a section per figure on
        // 2026-10-03. App builds from before then look for the old name, so
        // it is still listed - derived - while any figure is on.
        $listed = $sections;
        $firstFigure = array_key_first(array_intersect($sections, DashboardSections::FIGURES));
        if ($firstFigure !== null) {
            array_splice($listed, $firstFigure, 0, ['dashboard.figures']);
        }
        $data['sections'] = $listed;

        $toMark = $shows('dashboard.to-mark');
        $roll = $shows('dashboard.figure-students') && $this->can($user, 'students.view');
        $registers = ($shows('dashboard.figure-attendance') || $toMark) && $this->can($user, 'attendance.mark');

        // The day sheet is read once and used by both blocks below it.
        $sheet = $roll || $registers ? $attendance->daySheet($today, $user) : collect();

        if ($roll) {
            $data['roll'] = $this->roll($user, $sheet);
        }

        // The register's figures belong to "Key figures", its list of
        // sections to "Attendance still to mark": with only the figures on,
        // the block comes without its list.
        if ($registers) {
            $data['attendance'] = $this->attendance($sheet, $toMark);
        }

        // ------------------------------------------------------- the office
        // The blocks below are the desk's rather than a teacher's: the staff
        // register, who was admitted this session, and the applications
        // waiting for a decision. Each carries the ability that owns its own
        // screen, so a clerk who may mark the staff register but not decide
        // leave gets the first and not the second.
        if ($shows('dashboard.figure-staff-attendance') && $this->can($user, 'attendance.staff.mark')) {
            $data['staff'] = $this->staff($attendance, $today);
        }

        // Each block below: its section on (which already includes the data
        // ability - DashboardSections), and nothing worked out otherwise.
        if ($shows('dashboard.admissions')) {
            $data['admissions'] = $this->admissions($user);
        }

        // Staff leave is only for the people given Approve leave (owner,
        // 2026-12-13). DashboardSections already asks for it as the section's
        // data ability; said again here so the block can never come without it.
        if ($shows('dashboard.leave') && $this->can($user, 'leave.approve')) {
            $data['leave'] = $this->leave($leave, $user);
        }

        // Parents' leave notes waiting for this person's answer - the same
        // count as the PENDING tab of GET /child-leave (ChildLeaveService).
        // DashboardSections never lists the section on a parent's login.
        if ($shows('dashboard.leave-notes')) {
            $data['leave_notes'] = [
                'waiting' => app(ChildLeaveService::class)->counts($user)[ChildLeaveRequest::PENDING],
            ];
        }

        // Waive off approvals (owner, 2026-12-23): its own tick - the
        // principal and the accountant by default, not the director. The
        // count is the session's; `can_approve` says whether this token may
        // decide them (super admin, or fees.relief.approve on the token).
        if ($shows(DashboardSections::RELIEF)) {
            $data['relief_approvals'] = [
                'waiting' => app(FeeReliefApprovalService::class)->waitingCount(),
                'can_approve' => (bool) $user->role?->isSuperAdmin() || $this->can($user, FeeReliefApprovalService::ABILITY),
            ];
        }

        if ($shows('dashboard.periods')) {
            $data['periods'] = $this->periods($timetable, $user, $today);
        }

        if ($shows('dashboard.notices')) {
            $data['notices'] = NoticeResource::collection($notices->forUser($user, limit: 3))->resolve();
        }

        if ($shows('dashboard.events')) {
            $data['events'] = NoticeResource::collection($notices->upcomingFor($user, limit: 3))->resolve();
        }

        if ($shows('dashboard.todos')) {
            $data['todos'] = $this->todos($user, $today);
        }

        // Parents' appointments (appointments-plan.md §7): the desk's day and
        // the waiting count; a parent's next confirmed one. AppointmentService
        // decides, as it does for the Appointments page.
        if ($shows('dashboard.appointments')) {
            $appointments = app(AppointmentService::class);
            $counts = $appointments->counts($user);

            $data['appointments'] = [
                'waiting' => $counts['waiting'],
                'today_count' => $counts['today'],
                'today' => AppointmentResource::collection($appointments->today($user))->resolve($request),
            ];
        }

        // Store: waiting for you (owner, 2026-12-13) - the web card's own
        // figures (StoreWaitingService), each part only when the token may
        // act on it: `orders` with inventory.approve + inventory.entry,
        // `approvals` with inventory.approve, `requests` with inventory.entry.
        if ($shows('dashboard.store-waiting')) {
            $data['store_waiting'] = app(StoreWaitingService::class)->summary(fn (string $ability) => $this->can($user, $ability));
        }

        if ($shows('dashboard.child-appointments')) {
            $next = app(AppointmentService::class)->nextForParent($user);
            $data['child_appointment'] = $next ? (new AppointmentResource($next))->resolve($request) : null;
        }

        // Collection and expenses, from the books - the web dashboard's own
        // figures (DashboardMoneyService), so phone and screen agree.
        // The Company filter (multi-company plan §6): `?company=<id>` reads
        // one accounts company the user may open, none (or `all`) all of
        // theirs added up. `companies` lists the choice - only while there
        // is more than one - and `company` says which one this is (null: all).
        if (DashboardSections::any($sections, DashboardSections::BOOKS_CARDS)) {
            $pick = DashboardCompany::normalise($user, (string) $request->query('company', ''));
            $options = DashboardCompany::options($user);
            $money = $this->money($shows, DashboardCompany::companyIds($user, $pick));

            if ($money !== null) {
                $data['money'] = $money + [
                    'company' => $pick !== '' ? (int) $pick : null,
                    'companies' => array_map(
                        fn (int|string $id, string $name) => ['id' => (int) $id, 'name' => $name],
                        array_keys($options), array_values($options),
                    ),
                ];
            }
        }

        return response()->json(['data' => $data]);
    }

    /**
     * What this token may do - Sanctum's own answer, not the role's.
     *
     * The token was minted with exactly the role's abilities, so the two
     * normally agree; where they do not, a deliberately narrower token is
     * narrower here too, which is the whole point of having one.
     */
    private function can(User $user, string $ability): bool
    {
        return $user->tokenCan($ability);
    }

    /**
     * The money block: one field (or a few) per money section, present only
     * when that section is on - and nothing is read for a section that is
     * off. `as_of`, `month` and `empty` always come. Amounts are two-decimal
     * strings, as every money field of this API.
     *
     * @param  list<int>  $companyIds  the accounts companies to add up (DashboardCompany)
     * @return array<string, mixed>|null null when the user may open no company
     */
    private function money(\Closure $shows, array $companyIds): ?array
    {
        // section => [the part DashboardMoneyService reads, the fields it fills]
        $cards = [
            'dashboard.money-fee-today' => [DashboardMoneyService::TODAY, ['fee_today']],
            'dashboard.money-fee-month' => [DashboardMoneyService::MONTH, ['fee_month']],
            'dashboard.money-other-income' => [DashboardMoneyService::MONTH, ['other_income_month']],
            'dashboard.money-expenses' => [DashboardMoneyService::MONTH, ['expense_month']],
            'dashboard.money-surplus' => [DashboardMoneyService::MONTH, ['income_month', 'expense_month', 'surplus_month']],
            'dashboard.money-cash-bank' => [DashboardMoneyService::MONEY, ['cash', 'bank', 'cash_bank']],
            'dashboard.money-chart' => [DashboardMoneyService::TREND, ['trend']],
            'dashboard.money-approvals' => [DashboardMoneyService::PENDING, ['pending']],
            'dashboard.money-vendors' => [DashboardMoneyService::VENDORS, ['vendors']],
        ];
        $on = array_filter($cards, fn (string $section) => $shows($section), ARRAY_FILTER_USE_KEY);

        $m = DashboardCompany::money(
            array_values(array_unique(array_column($on, 0))),
            CarbonImmutable::today(),
            $companyIds,
        );
        if ($m === null) {
            return null;
        }

        $block = ['as_of' => $m['as_of'], 'month' => $m['month'], 'empty' => $m['empty']];
        foreach ($on as [, $fields]) {
            foreach ($fields as $field) {
                $block[$field] = $m[$field];
            }
        }

        return $block;
    }

    /**
     * How many children this person answers for, and in how many registers.
     * A teacher gets their own classes; the office gets the school.
     *
     * @param  Collection<int, array<string, mixed>>  $sheet
     * @return array<string, mixed>
     */
    private function roll(User $user, Collection $sheet): array
    {
        // AttendanceService's own count, because the calendar quotes the same
        // denominator - "40 of 78 marked" - and two of them would drift.
        $students = app(AttendanceService::class)->rollSize($user);

        return [
            'students' => $students,
            'sections' => $sheet->count(),
            'classes' => $sheet->pluck('class.id')->unique()->count(),
        ];
    }

    /**
     * Today's registers: how many are still to mark, and each one with its
     * roll and what has been entered so far. The sections still to mark come
     * first, because that is the reason the screen is open.
     *
     * @param  Collection<int, array<string, mixed>>  $sheet
     * @return array<string, mixed>
     */
    private function attendance(Collection $sheet, bool $withSections = true): array
    {
        $marked = $sheet->sum('marked');
        $attended = $sheet->sum(fn (array $row) => ($row['percent'] ?? 0) * $row['marked'] / 100);

        return [
            'pending' => $sheet->filter(fn (array $row) => $row['marked'] < $row['total'])->count(),
            'marked' => $marked,
            'total' => $sheet->sum('total'),
            'percent' => $marked > 0 ? round($attended / $marked * 100, 1) : null,
            // Empty when "Attendance still to mark" is off for this person.
            'sections' => ! $withSections ? [] : $sheet
                ->sortBy(fn (array $row) => $row['marked'] >= $row['total'] ? 1 : 0)
                ->values()
                ->map(fn (array $row) => [
                    'class_id' => $row['class']->id,
                    'class' => $row['class']->code,
                    'class_name' => $row['class']->name,
                    // Null where the class is not split into sections.
                    'section_id' => $row['section']?->id,
                    'section' => $row['section']?->name,
                    'total' => $row['total'],
                    'marked' => $row['marked'],
                    'percent' => $row['percent'],
                    'marked_at' => $row['marked'] >= $row['total'] && $row['updated_at']
                        ? Carbon::parse($row['updated_at'])->format('H:i')
                        : null,
                ])
                ->all(),
        ];
    }

    /**
     * The staff register today: how many were marked, how many are still to
     * mark, and how the day stands. The office opens this before the first
     * bell, so "still to mark" is the figure that matters, not the average.
     *
     * The roll and the marks are AttendanceService's - the same roster
     * `/attendance/staff` serves and the same totals the dashboard screen
     * puts in its tile. Nothing is counted twice.
     *
     * @return array<string, mixed>
     */
    private function staff(AttendanceService $attendance, Carbon $today): array
    {
        $roster = $attendance->staffRoster($today);
        $marked = $roster->filter(fn (array $row) => $row['mark'] !== null)->count();
        $totals = $attendance->staffDailyTotals([CarbonImmutable::parse($today)])[0] ?? [];

        return [
            'total' => $roster->count(),
            'marked' => $marked,
            'pending' => $roster->count() - $marked,
            'present' => $totals['present'] ?? 0,
            'absent' => $totals['absent'] ?? 0,
            // Approved leave for the day, whether or not the register has
            // been taken: the office wants to know who is away, now.
            'on_leave' => $roster->filter(fn (array $row) => $row['leave'] !== null)->count(),
            // Null, never zero, before anything is marked.
            'percent' => $totals['percent'] ?? null,
        ];
    }

    /**
     * Admissions: how many children this session has taken, how many this
     * month, and the last few, newest first. The office desk's own block -
     * a teacher never carries students.all and never sees it.
     *
     * @return array<string, mixed>
     */
    private function admissions(User $user): array
    {
        $summary = app(RecentAdmissionsService::class)->summary($user);

        return [
            'session' => $summary['session'],
            'this_month' => $summary['this_month'],
            'recent' => $summary['recent']
                ->map(fn (Student $student) => [
                    'id' => $student->id,
                    'name' => $student->fullName(),
                    'admission_no' => $student->admission_no,
                    'class' => $student->currentEnrollment?->schoolClass?->code,
                    'section' => $student->currentEnrollment?->section?->name,
                    'admitted_on' => $student->admission_date?->toDateString(),
                    // The server's own words, so the phone never formats a date.
                    'admitted_label' => RecentAdmissionsService::label($student),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Leave waiting for a decision - the same figures the Leave screen puts
     * on top (LeaveService::summary), and the four oldest applications under
     * them, because a queue is read from its head.
     *
     * @return array<string, mixed>
     */
    private function leave(LeaveService $leave, User $user): array
    {
        $summary = $leave->summary();

        return [
            'waiting' => $summary['waiting'],
            'waiting_days' => $summary['waiting_days'],
            'away_today' => $summary['away_today'],
            'list' => $leave->requests(LeaveRequest::PENDING)
                ->take(4)
                ->map(fn (LeaveRequest $request) => [
                    'id' => $request->id,
                    'staff' => $request->staff?->fullName(),
                    'staff_photo_url' => StaffPhotoUrl::for($request->staff, $user),
                    'type' => $request->leaveType?->name,
                    // "3 - 5 October", written by the model, not here.
                    'dates' => $request->dateLabel(),
                    'days' => (float) $request->days,
                    'reason' => $request->reason,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Today's periods from the published routine, in clock order.
     *
     * A school with nothing published is `published: false` and an empty
     * list, not a refusal: the rest of the dashboard is still worth drawing.
     * `/timetable/mine` is the screen that refuses, because there the
     * timetable is the whole page.
     *
     * @return array<string, mixed>
     */
    private function periods(TimetableService $timetable, User $user, Carbon $today): array
    {
        $published = $timetable->current();
        $staff = $user->staff;

        if (! $published instanceof Timetable || ! $staff) {
            return ['published' => false, 'list' => []];
        }

        $day = $timetable->teacherGrid($published, $staff)[$today->dayOfWeekIso] ?? [];
        ksort($day);

        return [
            'published' => true,
            'timetable' => $published->name,
            'list' => collect($day)->map(fn ($entry, $period) => array_filter([
                'period' => $period,
                'starts_at' => substr((string) $entry->starts_at, 0, 5),
                'ends_at' => substr((string) $entry->ends_at, 0, 5),
                'subject' => $entry->subject?->name,
                'subject_code' => $entry->subject?->code,
                'class' => $entry->schoolClass?->code,
                'section' => $entry->section?->name,
                'room' => $entry->room?->name,
            ], fn ($value) => $value !== null))->values()->all(),
        ];
    }

    /**
     * Their own open list, the same order the dashboard panel uses: whatever
     * the office or the principal handed them first, then today's and
     * anything already late.
     *
     * @return array<string, mixed>
     */
    private function todos(User $user, Carbon $today): array
    {
        return [
            'open' => $user->todos()->open()->count(),
            'list' => $user->todos()->open()
                ->with('assigner')
                ->where(fn ($q) => $q->whereNotNull('assigned_by')->orWhereDate('due_on', '<=', $today))
                ->orderByRaw('assigned_by is null')
                ->inDueOrder()
                ->limit(4)
                ->get()
                ->map(fn (Todo $todo) => [
                    'id' => $todo->id,
                    'title' => $todo->title,
                    'note' => $todo->note,
                    'due_on' => $todo->due_on?->toDateString(),
                    'due_at' => $todo->time(),
                    'overdue' => $todo->isOverdue(),
                    'assigned_by' => $todo->assigner?->name,
                ])
                ->all(),
        ];
    }
}
