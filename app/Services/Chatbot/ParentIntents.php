<?php

namespace App\Services\Chatbot;

use App\Models\Holiday;
use App\Models\Homework;
use App\Models\Notice;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\FeeCalculationService;
use App\Services\HomeworkService;
use App\Services\NoticeService;
use App\Support\Access\ParentScope;
use App\Support\Attendance\AttendanceStatus as Status;
use App\Support\Chatbot\ChatReply;
use App\Support\Fees\Money;
use App\Support\License\LicenseModules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Insidedigit\ErpLicence\License;

/**
 * The parent's answers: their own children's attendance, fees, homework, and
 * the notices meant for them.
 *
 * A parent never sees a class as a whole, so every answer here starts from
 * ParentScope::childIds() - never TeachingScope, which is staff's - and is
 * one block per child, named with the child's class. A second family's child
 * cannot reach a reply: the children are read through ParentScope first, and
 * every figure after that is read for those ids alone.
 *
 * Read-only, and only through what the parent's own screens already read:
 * AttendanceService::studentMonth (the app's attendance calendar),
 * FeeCalculationService::quote (the app's Fees page - read-only, so asking
 * never posts a late fee), HomeworkService::query (the Homework page) and
 * NoticeService::forUser (the dashboard's notice board). The bot never shows
 * a parent anything those screens would not.
 *
 * The frame text is this class's own PHRASES, in English, so the
 * parent's sentences are corrected here without touching Phrases.php.
 */
final class ParentIntents
{
    public const KEYS = ['intent:parent_attendance', 'intent:parent_fees', 'intent:parent_homework', 'intent:parent_notices'];

    /**
     * The ability each answer needs - the one the parent's own screen rides.
     * The app's child attendance and Fees pages are both behind
     * `students.view` (ReadsOneStudent), Homework behind `homework.view`, the
     * notice board behind `notices.view`. All four are parent defaults
     * (Abilities::DEFAULTS['parent']), and unticking one on Settings ->
     * Permissions takes the answer away with the page.
     */
    private const ABILITIES = [
        'intent:parent_attendance' => 'students.view',
        'intent:parent_fees' => 'students.view',
        'intent:parent_homework' => 'homework.view',
        'intent:parent_notices' => 'notices.view',
    ];

    /**
     * A module the licence switched off is off for the parent too, whatever
     * their role holds - the same module ability ReadsOneStudent checks for
     * the app's child pages.
     */
    private const MODULES = [
        'intent:parent_attendance' => 'attendance.mark',
        'intent:parent_fees' => 'fees.collect',
    ];

    /** How many homeworks and notices one answer lists - a chat line, not the page. */
    private const LIST_MAX = 5;

    /** "This week's homework": set in the last seven days, today included. */
    private const HOMEWORK_DAYS = 7;

    /** @var array<string, array{en: string}> */
    public const PHRASES = [
        'no_children' => [
            'en' => 'No child is linked to your login yet. Please ask the school office.',
        ],
        'module_off' => [
            'en' => 'This is not part of the school’s licence.',
        ],
        'child' => [
            'en' => ':name (:class)',
        ],
        'no_class' => [
            'en' => 'no class this session',
        ],
        // attendance
        'att_month' => [
            'en' => ':month: present :present, absent :absent, late :late, leave :leave, half day :half — :percent% of :marked days marked.',
        ],
        'att_month_none' => [
            'en' => ':month: no attendance has been marked yet.',
        ],
        'att_today' => [
            'en' => 'Today: :status.',
        ],
        'att_today_none' => [
            'en' => 'Today: not marked yet.',
        ],
        'att_today_closed' => [
            'en' => 'Today the school is closed — :reason.',
        ],
        // fees
        'fees_clear' => [
            'en' => 'Nothing is due — every fee of this session is paid.',
        ],
        'fees_due_now' => [
            'en' => 'Due now: :amount.',
        ],
        'fees_overdue' => [
            'en' => 'Due now: :amount, of which :late is late.',
        ],
        'fees_nothing_now' => [
            'en' => 'Nothing is due today.',
        ],
        'fees_total' => [
            'en' => 'Total outstanding this session: :amount.',
        ],
        'fees_next' => [
            'en' => 'Next: :label, :amount, due on :date.',
        ],
        'fees_advance' => [
            'en' => 'Paid in advance: :amount.',
        ],
        'fees_where' => [
            'en' => 'Fees are paid at the school’s fee counter. The Fees page on the school app shows every instalment and receipt.',
        ],
        // homework
        'hw_none' => [
            'en' => 'No homework was set in the last 7 days.',
        ],
        'hw_line' => [
            'en' => '• :date — :subject: :title',
        ],
        'hw_due' => [
            'en' => ' (due :date)',
        ],
        'hw_no_subject' => [
            'en' => 'General',
        ],
        // notices
        'notices_none' => [
            'en' => 'There is no notice for you right now.',
        ],
        'notices_head' => [
            'en' => 'The latest notices for you:',
        ],
        'notice_line' => [
            'en' => '• :date — :title',
        ],
        // links
        'open_record' => [
            'en' => 'Open :name’s record',
        ],
        'open_homework' => [
            'en' => 'Open homework',
        ],
        'open_notices' => [
            'en' => 'Open notices',
        ],
    ];

    public function __construct(
        private readonly ParentScope $parents,
        private readonly AttendanceService $attendance,
        private readonly FeeCalculationService $fees,
        private readonly HomeworkService $homework,
        private readonly NoticeService $notices,
        private readonly Access $access,
    ) {}

    /**
     * The quick-button label and the trigger words of each intent. The words
     * are matched after the Normalizer.
     *
     * @return array<string, array{en: string, words: list<string>}>
     */
    public static function catalogue(): array
    {
        return [
            'intent:parent_attendance' => [
                'en' => 'My child’s attendance',
                'words' => ['attendance', 'present', 'absent', 'hajiri', 'haziri', 'hazri', 'haajri', 'upasthiti', 'school gaya', 'school aaya', 'chhutti', 'leave'],
            ],
            'intent:parent_fees' => [
                'en' => 'Fees due',
                'words' => ['fees', 'fee', 'fees baki', 'fees baaki', 'due', 'dues', 'baki', 'baaki', 'outstanding', 'balance', 'kisht', 'instalment', 'installment', 'payment', 'paisa', 'jama'],
            ],
            'intent:parent_homework' => [
                'en' => 'Homework',
                'words' => ['homework', 'home work', 'gruhkarya', 'grihkarya', 'kaam', 'assignment', 'worksheet', 'class work'],
            ],
            'intent:parent_notices' => [
                'en' => 'Notices',
                'words' => ['notice', 'notices', 'suchna', 'soochna', 'circular', 'announcement', 'event', 'khabar'],
            ],
        ];
    }

    public function ability(string $key): string
    {
        return self::ABILITIES[$key] ?? 'chatbot.use';
    }

    /**
     * The answer to one of KEYS, for a parent's login; null for any other key.
     *
     * Refused (DENIED) for a login that is not a parent's, and for a parent
     * whose role does not hold the intent's ability - the engine checks both
     * too, but this class does not trust its caller with another family's
     * children.
     */
    public function answer(User $user, string $key, Slots $slots, string $language): ?ChatReply
    {
        if (! in_array($key, self::KEYS, true)) {
            return null;
        }

        $language = Phrases::ENGLISH;

        if (! $this->parents->isParent($user)) {
            return new ChatReply(ChatReply::DENIED, $language, Phrases::get('parent_only', $language), matchedKey: $key);
        }

        if (! $this->access->allows($user, $this->ability($key))) {
            return new ChatReply(ChatReply::DENIED, $language, Phrases::get('denied', $language), matchedKey: $key);
        }

        if (isset(self::MODULES[$key]) && LicenseModules::isOff(self::MODULES[$key], app(License::class)->current()->disabledModules())) {
            return new ChatReply(ChatReply::DENIED, $language, self::say('module_off', $language), matchedKey: $key);
        }

        if ($key === 'intent:parent_notices') {
            return $this->notices($user, $language);
        }

        $children = $this->children($user);

        if ($children->isEmpty()) {
            return new ChatReply(ChatReply::ANSWERED, $language, self::say('no_children', $language), matchedKey: $key);
        }

        $chosen = $this->choose($children, $slots);

        return match ($key) {
            'intent:parent_attendance' => $this->attendanceReply($user, $chosen, $slots, $language),
            'intent:parent_fees' => $this->feesReply($user, $chosen, $language),
            default => $this->homeworkReply($user, $chosen, $language),
        };
    }

    // ------------------------------------------------------------ answers

    /** @param  Collection<int, Student>  $children */
    private function attendanceReply(User $user, Collection $children, Slots $slots, string $language): ChatReply
    {
        $today = CarbonImmutable::today();
        [$year, $month] = $slots->month ?? [$today->year, $today->month];
        $thisMonth = $year === $today->year && $month === $today->month;
        $monthLabel = Phrases::month($year, $month, $language);

        $closedToday = $thisMonth ? $this->attendance->closedReason($today, Holiday::APPLIES_STUDENTS) : null;
        $marksToday = $thisMonth
            ? StudentAttendance::query()->whereIn('student_id', $children->modelKeys())->whereDate('date', $today)->pluck('status', 'student_id')
            : collect();

        $blocks = [];

        foreach ($children as $child) {
            $sheet = $this->attendance->studentMonth($child, $year, $month);
            $c = $sheet['counts'];
            $lines = [$this->childLine($child, $language)];

            $lines[] = $sheet['marked'] === 0
                ? self::say('att_month_none', $language, ['month' => $monthLabel])
                : self::say('att_month', $language, [
                    'month' => $monthLabel,
                    'present' => $c[Status::PRESENT] ?? 0, 'absent' => $c[Status::ABSENT] ?? 0,
                    'late' => $c[Status::LATE] ?? 0, 'leave' => ($c[Status::LEAVE] ?? 0) + ($c[Status::PREP_LEAVE] ?? 0),
                    'half' => $c[Status::HALF_DAY] ?? 0,
                    'percent' => $sheet['percent'] ?? 0, 'marked' => $sheet['marked'],
                ]);

            if ($thisMonth) {
                $status = $marksToday->get($child->id);
                $lines[] = match (true) {
                    $status !== null => self::say('att_today', $language, ['status' => Status::label((string) $status)]),
                    $closedToday !== null => self::say('att_today_closed', $language, ['reason' => $closedToday]),
                    default => self::say('att_today_none', $language),
                };
            }

            $blocks[] = implode("\n", $lines);
        }

        return $this->reply('intent:parent_attendance', $language, $blocks, $this->recordLinks($user, $children, $language));
    }

    /** @param  Collection<int, Student>  $children */
    private function feesReply(User $user, Collection $children, string $language): ChatReply
    {
        $today = CarbonImmutable::today();
        $blocks = [];

        foreach ($children as $child) {
            // Read-only: quote() works the late fee out to today without
            // posting it, so asking the bot never moves money.
            $quote = $this->fees->quote($child);
            $lines = [$this->childLine($child, $language)];

            if ($quote['total'] <= 0.004) {
                $lines[] = self::say('fees_clear', $language);
            } else {
                $now = collect($quote['lines'])
                    ->filter(fn (array $l) => $l['due_date'] === null || ! CarbonImmutable::parse($l['due_date'])->isAfter($today))
                    ->sum('balance');

                $lines[] = match (true) {
                    $now <= 0.004 => self::say('fees_nothing_now', $language),
                    $quote['overdue'] > 0.004 => self::say('fees_overdue', $language, ['amount' => Money::rupees((float) $now), 'late' => Money::rupees($quote['overdue'])]),
                    default => self::say('fees_due_now', $language, ['amount' => Money::rupees((float) $now)]),
                };

                $lines[] = self::say('fees_total', $language, ['amount' => Money::rupees($quote['total'])]);

                $next = collect($quote['lines'])->first(fn (array $l) => $l['due_date'] !== null && CarbonImmutable::parse($l['due_date'])->isAfter($today));

                if ($next !== null) {
                    $lines[] = self::say('fees_next', $language, [
                        'label' => trim(($next['head'] ?? '').' · '.($next['label'] ?? ''), ' ·'),
                        'amount' => Money::rupees((float) $next['balance']),
                        'date' => CarbonImmutable::parse($next['due_date'])->format('d/m/Y'),
                    ]);
                }
            }

            if ($quote['advance'] > 0.004) {
                $lines[] = self::say('fees_advance', $language, ['amount' => Money::rupees($quote['advance'])]);
            }

            $blocks[] = implode("\n", $lines);
        }

        $blocks[] = self::say('fees_where', $language);

        // The web has no fees page for a parent - the app's Fees page is it.
        return $this->reply('intent:parent_fees', $language, $blocks, []);
    }

    /** @param  Collection<int, Student>  $children */
    private function homeworkReply(User $user, Collection $children, string $language): ChatReply
    {
        $since = CarbonImmutable::today()->subDays(self::HOMEWORK_DAYS - 1);
        $blocks = [];

        foreach ($children as $child) {
            $lines = [$this->childLine($child, $language)];

            // HomeworkService decides what a parent sees: their child's
            // section this session, nothing else.
            $list = $this->homework->query($user, ['student_id' => $child->id])
                ->whereDate('assigned_on', '>=', $since->toDateString())
                ->limit(self::LIST_MAX)
                ->get();

            if ($list->isEmpty()) {
                $lines[] = self::say('hw_none', $language);
            }

            foreach ($list as $hw) {
                /** @var Homework $hw */
                $line = self::say('hw_line', $language, [
                    'date' => $hw->assigned_on?->format('d/m/Y') ?? '—',
                    'subject' => $hw->subject?->name ?? self::say('hw_no_subject', $language),
                    'title' => $hw->title,
                ]);

                if ($hw->due_on !== null) {
                    $line .= self::say('hw_due', $language, ['date' => $hw->due_on->format('d/m/Y')]);
                }

                $lines[] = $line;
            }

            $blocks[] = implode("\n", $lines);
        }

        $links = $this->access->allows($user, 'homework.view')
            ? [['label' => self::say('open_homework', $language), 'url' => route('homework.index')]]
            : [];

        return $this->reply('intent:parent_homework', $language, $blocks, $links);
    }

    /**
     * Notices are the family's, not one child's: those addressed to this
     * parent's role or to one of their children (NoticeService decides).
     */
    private function notices(User $user, string $language): ChatReply
    {
        $list = $this->notices->forUser($user, self::LIST_MAX);

        if ($list->isEmpty()) {
            $text = self::say('notices_none', $language);
        } else {
            $lines = [self::say('notices_head', $language)];

            foreach ($list as $notice) {
                /** @var Notice $notice */
                $lines[] = self::say('notice_line', $language, [
                    'date' => ($notice->publish_on ?? $notice->published_at)?->format('d/m/Y') ?? '—',
                    'title' => $notice->title,
                ]);
            }

            $text = implode("\n", $lines);
        }

        $links = $this->access->allows($user, 'notices.view')
            ? [['label' => self::say('open_notices', $language), 'url' => route('notices.index')]]
            : [];

        return new ChatReply(ChatReply::ANSWERED, $language, $text, links: $links, matchedKey: 'intent:parent_notices');
    }

    // ------------------------------------------------------------ internals

    /** @return Collection<int, Student> this parent's children, and no one else's */
    private function children(User $user): Collection
    {
        return $this->parents->onStudents(Student::query(), $user)
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section'])
            ->orderBy('first_name')
            ->get();
    }

    /**
     * One child when the question named one ("Riya ki attendance"), else all.
     * Only this family's children are ever matched, so a name never reaches
     * outside it. A word that is none of their names - a word the parser did
     * not know, or another family's child - answers for all of them: the
     * answer is still only theirs.
     *
     * @param  Collection<int, Student>  $children
     * @return Collection<int, Student>
     */
    private function choose(Collection $children, Slots $slots): Collection
    {
        if ($slots->studentId !== null) {
            $one = $children->where('id', $slots->studentId)->values();

            return $one->isNotEmpty() ? $one : $children;
        }

        $words = array_map(fn (string $w) => mb_strtolower($w), [...$slots->nameWords, ...$slots->maybeNameWords]);

        if ($words === []) {
            return $children;
        }

        $named = $children->filter(fn (Student $s) => in_array(mb_strtolower((string) $s->first_name), $words, true))->values();

        return $named->isNotEmpty() ? $named : $children;
    }

    private function childLine(Student $child, string $language): string
    {
        $enrollment = $child->currentEnrollment;

        return self::say('child', $language, [
            'name' => $child->fullName(),
            'class' => $enrollment?->schoolClass ? $enrollment->classLabel() : self::say('no_class', $language),
        ]);
    }

    /**
     * Each child's record on the Students page - what the dashboard card's
     * "Open record" opens.
     *
     * @param  Collection<int, Student>  $children
     * @return list<array{label: string, url: string}>
     */
    private function recordLinks(User $user, Collection $children, string $language): array
    {
        if (! $this->access->allows($user, 'students.view')) {
            return [];
        }

        return $children->map(fn (Student $child) => [
            'label' => self::say('open_record', $language, ['name' => (string) $child->first_name]),
            'url' => route('students.index', ['student' => $child->id]),
        ])->values()->all();
    }

    /**
     * @param  list<string>  $blocks
     * @param  list<array{label: string, url: string}>  $links
     */
    private function reply(string $key, string $language, array $blocks, array $links): ChatReply
    {
        return new ChatReply(ChatReply::ANSWERED, $language, implode("\n\n", $blocks), links: $links, matchedKey: $key);
    }

    /** @param  array<string, string|int|float>  $values */
    public static function say(string $key, string $language, array $values = []): string
    {
        $row = self::PHRASES[$key] ?? null;

        if ($row === null) {
            return $key;
        }

        $template = $row['en'];

        // Longest placeholder first, so :name never eats :names.
        uksort($values, fn ($a, $b) => strlen((string) $b) <=> strlen((string) $a));

        foreach ($values as $name => $value) {
            $template = str_replace(':'.$name, (string) $value, $template);
        }

        return $template;
    }
}
