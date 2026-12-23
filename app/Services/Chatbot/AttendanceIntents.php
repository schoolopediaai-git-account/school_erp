<?php

namespace App\Services\Chatbot;

use App\Models\Enrollment;
use App\Models\Holiday;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\User;
use App\Services\AttendanceService;
use App\Support\Access\TeachingScope;
use App\Support\Attendance\AttendanceStatus as Status;
use App\Support\Chatbot\ChatReply;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The attendance answers: who is absent, a section's day, a student's month.
 *
 * Read-only, and only through what the screens already use - AttendanceService
 * for the calendar (Sunday, holidays, the session's edges) and the day sheet,
 * TeachingScope for whose rows may be read. Counts and names only, never a
 * whole register (plan §7: tool results stay small).
 */
final class AttendanceIntents
{
    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly TeachingScope $scope,
        private readonly SchoolContext $context,
        private readonly ClassScope $classes,
        private readonly StudentFinder $finder,
        private readonly Access $access,
    ) {}

    public function absentees(User $user, Slots $slots, string $language): ChatReply
    {
        $date = $slots->date ?? CarbonImmutable::today();

        if ($slots->class && ! $this->classes->allows($user, $slots->class, $slots->section)) {
            return $this->deny($user, $language);
        }

        if ($refusal = $this->closed($date, $language, 'intent:absentees_today')) {
            return $refusal;
        }

        $sessionId = $this->context->sessionId();
        $rolls = $this->rolls($user, $slots);

        $marks = $this->narrow(StudentAttendance::query()->whereDate('date', $date), $user, $slots)
            ->with(['student:id,first_name,middle_name,last_name'])
            ->get();

        $label = $this->sectionLabel($slots);
        $day = $date->format('d/m/Y');

        if ($marks->isEmpty()) {
            $text = $label !== null
                ? Phrases::get('not_marked', $language, ['section' => $label, 'date' => $day])
                : Phrases::get('not_marked_any', $language, ['date' => $day]);

            return $this->reply($user, $text, 'intent:absentees_today', $language, $slots, $date);
        }

        $markedKeys = $marks->map(fn ($m) => $m->school_class_id.'-'.($m->section_id ?? 0))->unique()->all();
        $pending = $rolls->reject(fn ($r) => in_array($r['key'], $markedKeys, true))->pluck('label')->all();

        $enrollments = Enrollment::query()
            ->where('academic_session_id', $sessionId)
            ->whereIn('student_id', $marks->pluck('student_id'))
            ->with(['schoolClass', 'section'])
            ->get()
            ->keyBy('student_id');

        $describe = function (StudentAttendance $m) use ($enrollments, $label) {
            $e = $enrollments->get($m->student_id);
            $bits = array_filter([$label === null ? $e?->classLabel() : null, $e?->roll_no ? 'roll '.$e->roll_no : null]);

            return ($m->student?->fullName() ?? '—').($bits ? ' ('.implode(', ', $bits).')' : '');
        };

        $absent = $marks->where('status', Status::ABSENT)
            ->sortBy(fn ($m) => [$enrollments->get($m->student_id)?->schoolClass?->sequence, $enrollments->get($m->student_id)?->section?->name, (int) $enrollments->get($m->student_id)?->roll_no])
            ->values();
        $leave = $marks->where('status', Status::LEAVE)->values();
        $lines = [];

        if ($absent->isEmpty()) {
            $lines[] = $label !== null
                ? Phrases::get('no_absent', $language, ['section' => $label, 'date' => $day])
                : Phrases::get('no_absent_any', $language, ['date' => $day]);
        } else {
            $lines[] = $label !== null
                ? Phrases::get('absent_list', $language, ['section' => $label, 'date' => $day, 'count' => $absent->count(), 'total' => $marks->count()])
                : Phrases::get('absent_list_any', $language, ['date' => $day, 'count' => $absent->count()]);

            $max = (int) config('chatbot.max_names', 30);

            foreach ($absent->take($max) as $m) {
                $lines[] = '• '.$describe($m);
            }

            if ($absent->count() > $max) {
                $lines[] = Phrases::get('more', $language, ['count' => $absent->count() - $max]);
            }
        }

        if ($leave->isNotEmpty()) {
            $lines[] = Phrases::get('on_leave', $language, ['names' => $leave->take(10)->map($describe)->implode(', ')]);
        }

        if ($pending !== []) {
            $lines[] = Phrases::get('pending_sections', $language, ['sections' => implode(', ', array_slice($pending, 0, 20))]);
        }

        return $this->reply($user, implode("\n", $lines), 'intent:absentees_today', $language, $slots, $date);
    }

    public function sectionDay(User $user, Slots $slots, string $language): ChatReply
    {
        $date = $slots->date ?? CarbonImmutable::today();

        if ($slots->class && ! $this->classes->allows($user, $slots->class, $slots->section)) {
            return $this->deny($user, $language);
        }

        if ($refusal = $this->closed($date, $language, 'intent:section_attendance')) {
            return $refusal;
        }

        $day = $date->format('d/m/Y');

        $rows = $this->attendance->daySheet($date, $user)
            ->filter(fn (array $row) => ! $slots->class || $row['class']->id === $slots->class->id)
            ->filter(fn (array $row) => ! $slots->section || $row['section']?->id === $slots->section->id)
            ->values();

        if ($rows->isEmpty()) {
            return $this->reply($user, Phrases::get('not_marked_any', $language, ['date' => $day]), 'intent:section_attendance', $language, $slots, $date);
        }

        $lines = [];
        $pending = [];

        foreach ($rows->take(40) as $row) {
            $label = $this->attendance->label($row['class'], $row['section']);

            if ($row['marked'] === 0) {
                $pending[] = $label;

                continue;
            }

            $c = $row['counts'];
            $lines[] = Phrases::get('section_day', $language, [
                'section' => $label, 'date' => $day,
                'present' => $c[Status::PRESENT] ?? 0, 'absent' => $c[Status::ABSENT] ?? 0,
                'late' => $c[Status::LATE] ?? 0, 'leave' => $c[Status::LEAVE] ?? 0, 'half' => $c[Status::HALF_DAY] ?? 0,
                'percent' => $row['percent'] ?? 0, 'marked' => $row['marked'], 'total' => $row['total'],
            ]);
        }

        if ($lines === [] && count($pending) === 1) {
            $lines[] = Phrases::get('not_marked', $language, ['section' => $pending[0], 'date' => $day]);
        } elseif ($pending !== []) {
            $lines[] = Phrases::get('pending_sections', $language, ['sections' => implode(', ', array_slice($pending, 0, 20))]);
        }

        return $this->reply($user, implode("\n", $lines), 'intent:section_attendance', $language, $slots, $date);
    }

    /** One student's month - or one day, when a day was named. Scope already checked by the caller. */
    public function student(User $user, Student $student, Slots $slots, string $language): ChatReply
    {
        $today = CarbonImmutable::today();
        $name = $this->finder->label($student);
        $enrollment = $this->finder->enrollment($student);

        if ($slots->date !== null && $slots->month === null) {
            $mark = StudentAttendance::query()->where('student_id', $student->id)->whereDate('date', $slots->date)->value('status');
            $day = $slots->date->format('d/m/Y');

            if ($mark === null) {
                $closed = $this->attendance->closedReason($slots->date, Holiday::APPLIES_STUDENTS);
                $text = $closed
                    ? Phrases::get('closed_day', $language, ['date' => $day, 'reason' => $closed])
                    : Phrases::get('student_month_none', $language, ['student' => $name, 'month' => $day]);
            } else {
                $text = $name.' — '.$day.': '.Status::label((string) $mark);
            }

            return $this->reply($user, $text, 'intent:student_attendance', $language, null, null);
        }

        [$year, $month] = $slots->month ?? [$today->year, $today->month];
        $from = CarbonImmutable::create($year, $month, 1);
        $to = $from->endOfMonth()->min($today);
        $monthLabel = Phrases::month($year, $month, $language);

        $counts = StudentAttendance::query()
            ->where('student_id', $student->id)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('status, count(*) as n')
            ->groupBy('status')
            ->pluck('n', 'status')
            ->map(fn ($n) => (int) $n)
            ->all();

        $marked = array_sum($counts);
        $links = [];

        if ($enrollment && $this->access->allows($user, 'reports.attendance.students')) {
            $links[] = [
                'label' => Phrases::get('open_report', $language),
                'url' => route('reports.attendance.students', [
                    'report' => 'month',
                    'for' => $enrollment->school_class_id.'-'.($enrollment->section_id ?? 0),
                    'month' => sprintf('%04d-%02d', $year, $month),
                ]),
            ];
        }

        if ($marked === 0) {
            return $this->reply($user, Phrases::get('student_month_none', $language, ['student' => $name, 'month' => $monthLabel]), 'intent:student_attendance', $language, null, null, $links);
        }

        $attended = 0.0;

        foreach ($counts as $code => $n) {
            $attended += $n * Status::weight((string) $code);
        }

        $text = Phrases::get('student_month', $language, [
            'student' => $name, 'month' => $monthLabel,
            'attended' => rtrim(rtrim(number_format($attended, 1), '0'), '.'),
            'marked' => $marked,
            'percent' => Status::percent($attended, $marked) ?? 0,
            'absent' => $counts[Status::ABSENT] ?? 0, 'late' => $counts[Status::LATE] ?? 0,
            'leave' => $counts[Status::LEAVE] ?? 0, 'half' => $counts[Status::HALF_DAY] ?? 0,
        ]);

        return $this->reply($user, $text, 'intent:student_attendance', $language, null, null, $links);
    }

    // ------------------------------------------------------------ internals

    private function closed(CarbonImmutable $date, string $language, string $key): ?ChatReply
    {
        $day = $date->format('d/m/Y');

        if ($date->isAfter(CarbonImmutable::today())) {
            return new ChatReply(ChatReply::ANSWERED, $language, Phrases::get('future_day', $language, ['date' => $day]), matchedKey: $key);
        }

        $reason = $this->attendance->closedReason($date);

        return $reason
            ? new ChatReply(ChatReply::ANSWERED, $language, Phrases::get('closed_day', $language, ['date' => $day, 'reason' => $reason]), matchedKey: $key)
            : null;
    }

    private function deny(User $user, string $language): ChatReply
    {
        return new ChatReply(ChatReply::DENIED, $language, $this->classes->denial($user, $language));
    }

    /**
     * @template TQuery of Builder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    private function narrow(Builder $query, User $user, Slots $slots): Builder
    {
        $this->scope->onEnrollments($query, $user, $this->context->sessionId());

        if ($slots->class) {
            $query->where('school_class_id', $slots->class->id);
        }

        if ($slots->section) {
            $query->where('section_id', $slots->section->id);
        }

        return $query;
    }

    /** @return Collection<int, array{key: string, label: string}> the sections on the roll the question covers */
    private function rolls(User $user, Slots $slots)
    {
        $rows = $this->narrow(
            Enrollment::query()->onRoll($this->context->sessionId()), // on the roll (owner, 2026-11-24)
            $user,
            $slots,
        )->select('school_class_id', 'section_id')->distinct()->get();

        $classes = SchoolClass::query()->whereIn('id', $rows->pluck('school_class_id'))->get()->keyBy('id');
        $sections = Section::query()->whereIn('id', $rows->pluck('section_id')->filter())->get()->keyBy('id');

        return $rows
            ->filter(fn ($r) => $classes->has($r->school_class_id))
            ->sortBy(fn ($r) => [$classes[$r->school_class_id]->sequence, $sections->get($r->section_id)?->name])
            ->map(fn ($r) => [
                'key' => $r->school_class_id.'-'.($r->section_id ?? 0),
                'label' => $this->attendance->label($classes[$r->school_class_id], $r->section_id ? $sections->get($r->section_id) : null),
            ])
            ->values();
    }

    private function sectionLabel(Slots $slots): ?string
    {
        if (! $slots->class) {
            return null;
        }

        return $slots->section ? $this->attendance->label($slots->class, $slots->section) : $slots->class->code;
    }

    /**
     * A day's answer links to the marking screen on that day and section -
     * for somebody who marks.
     *
     * @param  list<array{label: string, url: string}>  $links
     */
    private function reply(User $user, string $text, string $key, string $language, ?Slots $slots, ?CarbonImmutable $date, array $links = []): ChatReply
    {
        if ($links === [] && $slots !== null && $this->access->allows($user, 'attendance.mark')) {
            $links[] = ['label' => Phrases::get('open_attendance', $language), 'url' => route('attendance.index', array_filter([
                'class' => $slots->class?->id,
                'section' => $slots->section?->id,
                'date' => $date?->toDateString(),
            ]))];
        }

        return new ChatReply(ChatReply::ANSWERED, $language, $text, links: $links, matchedKey: $key);
    }
}
