<?php

namespace App\Services\Chatbot\Data\Topics;

use App\Models\LeaveRequest;
use App\Models\Staff as StaffMember;
use App\Models\StaffAttendance;
use App\Services\AttendanceService;
use App\Services\Chatbot\Data\Ask;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\Chatbot\Data\Topic;
use App\Services\LeaveService;
use App\Support\Access\StaffSelfScope;
use App\Support\Attendance\AttendanceStatus as Status;
use App\Support\Chatbot\ChatReply;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;

/**
 * Staff questions: how many staff there are, who is absent or on leave on a
 * day, one member of staff's details, one member of staff's month - and a
 * person's own attendance.
 *
 * Every staff word group carries a staff word (staff, teacher, employee,
 * sir, madam), so "who is absent today" stays the built-in students'
 * answer and "which staff are absent today" comes here. Salary, bank,
 * PAN and Aadhaar are never read here: the details are what the Staff
 * directory shows to anybody who may open it (staff.view).
 */
class Staff extends Topic
{
    /** The words that say the question is about the staff, not the students. */
    public const STAFF_WORDS = ['staff', 'teacher', 'teachers', 'employee', 'employees', 'faculty', 'sir', 'madam', 'maam', 'mam'];

    /** The staff on the roll, as AttendanceService counts them. */
    private const ON_ROLL = ['ACTIVE', 'ON_LEAVE'];

    private const MONTH_WORDS = ['month', 'thismonth', 'lastmonth', 'monthly', 'january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'];

    /**
     * Words that are never a staff member's name - question words the
     * parser could not place, left among the name words.
     */
    private const NOT_NAMES = [
        'staff', 'staffs', 'teacher', 'teachers', 'employee', 'employees', 'faculty', 'sir', 'madam', 'maam', 'mam', 'miss',
        'details', 'detail', 'profile', 'information', 'info', 'designation', 'department', 'joining', 'joined', 'join',
        'phone', 'mobile', 'contact', 'number', 'post', 'qualification', 'attendance', 'present', 'absent', 'late',
        'leave', 'leaves', 'balance', 'left', 'remaining', 'remain', 'available', 'pending', 'waiting', 'approve',
        'approval', 'approvals', 'approved', 'rejected', 'request', 'requests', 'application', 'applications', 'status',
        'month', 'today', 'yesterday', 'mine', 'son', 'daughter', 'notes', 'note', 'when', 'what', 'which', 'who',
    ];

    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly LeaveService $leave,
        private readonly StaffSelfScope $self,
    ) {}

    public function questions(): array
    {
        $staffWords = self::STAFF_WORDS;

        return [
            // Three groups: one person's (or everybody's) month beats the day below.
            'staff_attendance_month' => [
                'label' => 'A staff member\'s attendance this month',
                'audience' => 'staff',
                'abilities' => ['reports.attendance.staff', 'attendance.staff.mark'],
                'words' => [$staffWords, ['attendance', 'present', 'absent', 'leave', 'late'], self::MONTH_WORDS],
                'examples' => ['A teacher attendance this month', 'Staff attendance last month', 'Staff member attendance in August'],
                'description' => 'One staff member\'s attendance in a month (present, absent, leave, late, half day and the percentage), or the whole staff\'s month when no name is given.',
                'properties' => [
                    'name' => DataTopics::PROPERTIES['name'],
                    'month' => DataTopics::PROPERTIES['month'],
                ],
            ],
            'staff_attendance_day' => [
                'label' => 'Which staff are absent or on leave today',
                'audience' => 'staff',
                'abilities' => ['attendance.staff.mark', 'reports.attendance.staff'],
                'words' => [$staffWords, ['absent', 'present', 'attendance', 'leave', 'away', 'late', 'register']],
                'examples' => ['Which staff are absent today', 'Which teachers are on leave today', 'Staff attendance yesterday', 'How many teachers are present today'],
                'description' => 'The staff register for one day: how many are present, absent, late, half day or on leave, with the names of those away. Defaults to today.',
                'properties' => [
                    'date' => DataTopics::PROPERTIES['date'],
                    'name' => DataTopics::PROPERTIES['name'],
                ],
            ],
            'staff_count' => [
                'label' => 'How many staff the school has',
                'audience' => 'staff',
                'abilities' => ['staff.view'],
                'words' => [['count', 'how many', 'number of', 'total', 'strength'], $staffWords],
                'examples' => ['How many staff are there', 'How many teachers do we have', 'Staff count by department'],
                'description' => 'How many staff are on the roll, teaching and non-teaching, and by department.',
                'properties' => [],
            ],
            'staff_details' => [
                'label' => 'A staff member\'s details',
                'audience' => 'staff',
                'abilities' => ['staff.view'],
                'words' => [
                    [...$staffWords, 'designation'],
                    ['details', 'detail', 'profile', 'information', 'info', 'designation', 'department', 'join', 'joined', 'joining', 'phone', 'mobile', 'contact', 'post', 'qualification'],
                ],
                'examples' => ['Details of a teacher', 'Phone number of a staff member', 'When did the teacher join', 'Designation of a staff member'],
                'description' => 'One staff member\'s designation, department, joining date, status and mobile number - by name. Never salary, bank, PAN or Aadhaar.',
                'properties' => [
                    'name' => DataTopics::PROPERTIES['name'],
                ],
                'required' => ['name'],
            ],
            // Phrases, so "my class attendance" stays the class's.
            'staff_my_attendance' => [
                'label' => 'My own attendance this month',
                'audience' => 'staff',
                'abilities' => ['leave.apply'],
                'words' => [['my attendance', 'my own attendance', 'my absences', 'my absent days', 'my present days'], ['attendance', 'absent', 'present']],
                'examples' => ['My attendance this month', 'My attendance last month', 'My absences in August'],
                'description' => 'The asking staff member\'s own attendance in a month - their own record only.',
                'properties' => [
                    'month' => DataTopics::PROPERTIES['month'],
                ],
            ],
        ];
    }

    public function answer(Ask $ask): ChatReply
    {
        return match ($ask->question) {
            'staff_count' => $this->count($ask),
            'staff_attendance_day' => $this->day($ask),
            'staff_attendance_month' => $this->month($ask),
            'staff_details' => $this->details($ask),
            'staff_my_attendance' => $this->mine($ask),
            default => $this->denied($ask),
        };
    }

    // ------------------------------------------------------------ answers

    private function count(Ask $ask): ChatReply
    {
        $staff = StaffMember::query()->whereIn('status', self::ON_ROLL)->get();
        $link = $this->link($ask->user, 'Open Staff directory', 'staff.index', [], 'staff.view');

        if ($staff->isEmpty()) {
            return $this->answered($ask, 'No staff are on the roll yet.', [$link]);
        }

        $teaching = $staff->where('is_teaching', true)->count();
        $lines = [
            sprintf('%d staff are on the roll: %d teaching and %d non-teaching.', $staff->count(), $teaching, $staff->count() - $teaching),
        ];

        $departments = $staff
            ->groupBy(fn (StaffMember $s) => $s->lookupLabel('department_code') ?? 'No department')
            ->map(fn (Collection $people) => $people->count())
            ->sortDesc();

        if ($departments->count() > 1 || $departments->keys()->first() !== 'No department') {
            $lines[] = 'By department: '.$departments->map(fn (int $n, string $name) => $name.' '.$n)->take(10)->implode(', ').'.';
        }

        return $this->answered($ask, implode("\n", $lines), [$link]);
    }

    private function day(Ask $ask): ChatReply
    {
        // A name makes it that person's question; a word that is nobody's
        // name ("absent in school today") leaves it the day's.
        $person = $this->person($ask, lenient: true);

        if ($person instanceof ChatReply) {
            return $person;
        }

        if ($person !== null && $ask->date() === null) {
            return $this->personMonth($ask, $person, $ask->month() ?? [(int) now()->year, (int) now()->month]);
        }

        $date = $ask->date() ?? CarbonImmutable::today();

        if ($person !== null) {
            return $this->personDay($ask, $person, $date);
        }
        $day = $date->format('d/m/Y');
        $links = [
            $this->link($ask->user, 'Open Staff attendance', 'attendance.staff', ['date' => $date->toDateString()], 'attendance.staff.mark'),
            $this->link($ask->user, 'Open Attendance · staff report', 'reports.attendance.staff', ['report' => 'month', 'month' => $date->format('Y-m')], 'reports.attendance.staff'),
        ];

        if ($date->isFuture() && ! $date->isToday()) {
            $away = $this->leave->onLeaveOn($date);

            return $this->answered($ask, $away === []
                ? "Nobody on the staff has approved leave on {$day}."
                : "On approved leave on {$day}: ".$this->leaveNames($away).'.', $links);
        }

        $roster = $this->attendance->staffRoster($date);

        if ($roster->isEmpty()) {
            return $this->answered($ask, 'No staff are on the roll yet.', $links);
        }

        $marked = $roster->filter(fn (array $row) => $row['mark'] !== null);

        if ($marked->isEmpty()) {
            $onLeave = $roster->filter(fn (array $row) => $row['leave'] !== null);
            $text = "The staff register for {$day} is not marked yet.";

            if ($onLeave->isNotEmpty()) {
                $text .= "\nOn approved leave: ".$this->names($onLeave->map(fn (array $row) => $row['staff']->fullName().' ('.($row['leave']->leaveType?->name ?? 'Leave').')')).'.';
            }

            return $this->answered($ask, $text, $links);
        }

        /** @var Collection<string, Collection<int, array{staff: StaffMember, mark: StaffAttendance, leave: mixed}>> $byStatus */
        $byStatus = $marked->groupBy(fn (array $row) => (string) $row['mark']->status);
        $count = fn (string $code) => $byStatus->get($code, collect())->count();

        $lines = [sprintf(
            'Staff on %s: %d of %d marked - present %d, absent %d, late %d, half day %d, leave %d, on duty %d.',
            $day, $marked->count(), $roster->count(),
            $count(Status::PRESENT), $count(Status::ABSENT), $count(Status::LATE), $count(Status::HALF_DAY), $count(Status::LEAVE), $count(Status::ON_DUTY),
        )];

        foreach ([Status::ABSENT => 'Absent', Status::LEAVE => 'On leave', Status::HALF_DAY => 'Half day', Status::LATE => 'Late'] as $code => $label) {
            $people = $byStatus->get($code, collect());

            if ($people->isNotEmpty()) {
                $lines[] = $label.': '.$this->names($people->map(fn (array $row) => $row['staff']->fullName())).'.';
            }
        }

        $unmarked = $roster->count() - $marked->count();

        if ($unmarked > 0) {
            $lines[] = "Not marked yet: {$unmarked}.";
        }

        return $this->answered($ask, implode("\n", $lines), $links);
    }

    private function month(Ask $ask): ChatReply
    {
        [$year, $month] = $ask->month() ?? [(int) now()->year, (int) now()->month];
        $person = $this->person($ask, ['month' => sprintf('%04d-%02d', $year, $month)], lenient: true);

        if ($person instanceof ChatReply) {
            return $person;
        }

        if ($person !== null) {
            return $this->personMonth($ask, $person, [$year, $month]);
        }

        $label = CarbonImmutable::create($year, $month, 1)->format('F Y');
        $rows = collect($this->attendance->staffRegister($year, $month)['rows'])->filter(fn (array $row) => $row['marked'] > 0);
        $links = [$this->link($ask->user, 'Open Attendance · staff report', 'reports.attendance.staff', ['report' => 'month', 'month' => sprintf('%04d-%02d', $year, $month)], 'reports.attendance.staff')];

        if ($rows->isEmpty()) {
            return $this->answered($ask, "No staff attendance is marked for {$label}.", $links);
        }

        $marked = (int) $rows->sum('marked');
        $percent = Status::percent((float) $rows->sum('attended'), $marked);
        $lines = [sprintf('Staff attendance in %s: %d staff, %s%% overall.', $label, $rows->count(), $this->number((float) $percent))];

        $absent = $rows->map(fn (array $row) => ['name' => $row['name'], 'days' => (int) ($row['counts'][Status::ABSENT] ?? 0)])
            ->filter(fn (array $row) => $row['days'] > 0)
            ->sortByDesc('days')
            ->take(5);

        if ($absent->isNotEmpty()) {
            $lines[] = 'Most days absent: '.$absent->map(fn (array $row) => $row['name'].' '.$row['days'])->implode(', ').'.';
        }

        return $this->answered($ask, implode("\n", $lines), $links);
    }

    private function details(Ask $ask): ChatReply
    {
        $person = $this->person($ask);

        if ($person instanceof ChatReply) {
            return $person;
        }

        if ($person === null) {
            return $this->clarify($ask, 'Which member of staff? Please type their name, for example "details of teacher Meena".');
        }

        $lines = [
            $person->fullName().($person->employee_code ? ' ('.$person->employee_code.')' : ''),
            'Post: '.$person->postLabel().'.',
            ($person->is_teaching ? 'Teaching staff' : 'Non-teaching staff').'. Status: '.$person->statusLabel().'.',
        ];

        if ($person->joined_on !== null) {
            $lines[] = 'Joined on '.$person->joined_on->format('d/m/Y').' ('.$this->number($person->serviceYears()).' years).';
        }

        // The mobile number is on the Staff directory for anybody who may open it.
        $lines[] = 'Mobile: '.($person->mobile ? '+91 '.$person->mobile : 'not given').'.';

        return $this->answered($ask, implode("\n", $lines), [
            $this->link($ask->user, 'Open '.$person->fullName(), 'staff.edit', ['staff' => $person->id], 'staff.view'),
        ]);
    }

    private function mine(Ask $ask): ChatReply
    {
        try {
            $me = $this->self->staffOf($ask->user);
        } catch (AuthorizationException) {
            return $this->answered($ask, 'Your login is not linked to a staff record, so there is no attendance of yours to show.');
        }

        return $this->personMonth($ask, $me, $ask->month() ?? [(int) now()->year, (int) now()->month], own: true);
    }

    // ------------------------------------------------------------ helpers

    /** One person's mark on one day, or their approved leave before it is marked. */
    private function personDay(Ask $ask, StaffMember $person, CarbonImmutable $date): ChatReply
    {
        $row = $this->attendance->staffRoster($date)->first(fn (array $r) => (int) $r['staff']->id === (int) $person->id);
        $day = $date->format('d/m/Y');
        $link = $this->link($ask->user, 'Open Staff attendance', 'attendance.staff', ['date' => $date->toDateString()], 'attendance.staff.mark');

        if ($row === null) {
            return $this->answered($ask, $person->fullName()." was not on the staff roll on {$day}.", [$link]);
        }

        if ($row['mark'] !== null) {
            return $this->answered($ask, $person->fullName()." on {$day}: ".Status::label((string) $row['mark']->status).'.', [$link]);
        }

        return $this->answered($ask, $row['leave'] !== null
            ? $person->fullName()." has approved leave on {$day} (".($row['leave']->leaveType?->name ?? 'Leave').'). The register is not marked yet.'
            : $person->fullName()."'s attendance for {$day} is not marked yet.", [$link]);
    }

    /**
     * One person's month, read from the staff register the report shows.
     *
     * @param  array{0: int, 1: int}  $month
     */
    private function personMonth(Ask $ask, StaffMember $person, array $month, bool $own = false): ChatReply
    {
        [$year, $number] = $month;
        $label = CarbonImmutable::create($year, $number, 1)->format('F Y');
        $row = collect($this->attendance->staffRegister($year, $number)['rows'])->firstWhere('id', $person->id);
        $who = $own ? 'Your attendance' : $person->fullName().'\'s attendance';
        $links = $own ? [] : [$this->link($ask->user, 'Open Attendance · staff report', 'reports.attendance.staff', ['report' => 'month', 'month' => sprintf('%04d-%02d', $year, $number)], 'reports.attendance.staff')];

        if ($row === null || $row['marked'] === 0) {
            return $this->answered($ask, "{$who} in {$label}: no days are marked yet.", $links);
        }

        $c = $row['counts'];

        return $this->answered($ask, sprintf(
            '%s in %s: present %d, absent %d, late %d, half day %d, leave %d, on duty %d - %s%% of %d days marked.',
            $who, $label,
            $c[Status::PRESENT] ?? 0, $c[Status::ABSENT] ?? 0, $c[Status::LATE] ?? 0, $c[Status::HALF_DAY] ?? 0, $c[Status::LEAVE] ?? 0, $c[Status::ON_DUTY] ?? 0,
            $this->number((float) $row['percent']), $row['marked'],
        ), $links);
    }

    /**
     * The one member of staff a question names: a picked choice
     * (?staff=<id>), else by first, middle or last name. Null when no name
     * was given - or, when $lenient, when the words are nobody's name; a
     * "Which one?" or "not found" reply otherwise.
     *
     * @param  array<string, scalar>  $keep
     */
    public function person(Ask $ask, array $keep = [], bool $lenient = false): StaffMember|ChatReply|null
    {
        $id = $ask->int('staff') ?? $ask->int('staff_id');

        if ($id !== null) {
            return StaffMember::query()->find($id) ?? $this->clarify($ask, 'That member of staff is not on the records.');
        }

        $words = collect($ask->nameWords())
            ->map(fn (string $w) => mb_strtolower(trim($w)))
            ->filter(fn (string $w) => mb_strlen($w) >= 3 && ! in_array($w, self::NOT_NAMES, true))
            ->unique()
            ->values();

        if ($words->isEmpty()) {
            return null;
        }

        $found = StaffMember::query()
            ->where(function ($q) use ($words) {
                foreach ($words as $word) {
                    $q->orWhere('first_name', $word)->orWhere('middle_name', $word)->orWhere('last_name', $word);
                }
            })
            ->orderBy('first_name')->orderBy('last_name')
            ->limit(50)
            ->get();

        if ($found->isEmpty()) {
            if ($lenient) {
                return null;
            }

            return $this->clarify($ask, 'No member of staff is named "'.$words->implode(' ').'". Please check the name.');
        }

        // The ones matching most of the words typed: "Meena Iyer" is one, "Meena" may be two.
        $score = fn (StaffMember $s) => $words->filter(fn (string $w) => in_array($w, array_map(
            fn ($n) => mb_strtolower((string) $n),
            [$s->first_name, $s->middle_name, $s->last_name],
        ), true))->count();
        $best = $found->max($score);
        $found = $found->filter(fn (StaffMember $s) => $score($s) === $best)->values();

        // Somebody on the roll before somebody who has left.
        $onRoll = $found->filter(fn (StaffMember $s) => in_array($s->status, self::ON_ROLL, true))->values();
        $found = $onRoll->isNotEmpty() ? $onRoll : $found;

        if ($found->count() > 1) {
            return $this->clarify(
                $ask,
                'More than one member of staff is named "'.$words->implode(' ').'". Which one?',
                $found->take(8)->map(fn (StaffMember $s) => [
                    'key' => $ask->key().'?'.http_build_query(['staff' => $s->id] + $keep),
                    'label' => $s->fullName().' · '.$s->postLabel(),
                ])->values()->all(),
            );
        }

        return $found->first();
    }

    /** @param  array<int, LeaveRequest>  $away */
    private function leaveNames(array $away): string
    {
        return $this->names(collect($away)->map(fn ($r) => ($r->staff?->fullName() ?? 'Staff').' ('.($r->leaveType?->name ?? 'Leave').')'));
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
    }
}
