<?php

namespace App\Services\Chatbot\Ai;

use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Services\Chatbot\Access;
use App\Services\Chatbot\AttendanceIntents;
use App\Services\Chatbot\Data\Ask;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\Chatbot\HelpAnswers;
use App\Services\Chatbot\IntentCatalogue;
use App\Services\Chatbot\KnowledgeIndex;
use App\Services\Chatbot\Normalizer;
use App\Services\Chatbot\ParentIntents;
use App\Services\Chatbot\Phrases;
use App\Services\Chatbot\ReportIntent;
use App\Services\Chatbot\SlotParser;
use App\Services\Chatbot\Slots;
use App\Services\Chatbot\StudentFinder;
use App\Services\Chatbot\StudentIntents;
use App\Support\Chatbot\ChatReply;
use Carbon\CarbonImmutable;

/**
 * The tools Claude may call to answer a question (App\Services\Chatbot\
 * AiAnswerer), and the code that runs them.
 *
 * Claude never reads the database. Each tool is one of the engine's own
 * answers - AttendanceIntents, StudentIntents, ReportIntent, ParentIntents,
 * HelpAnswers - run as the person asking, so a teacher's tool sees only
 * their classes and a parent's only their own children, exactly as the rule
 * engine's answers do. A tool the person's role may not use is not offered
 * at all, and is refused if it is asked for anyway.
 *
 * Aadhaar never goes to Claude (owner, 2026-10-23): it is not one of the
 * fields student_details can ask for.
 *
 * Inputs are relative where they can be ("today", "this_month"), so a kept
 * reply (ChatbotAiAnswer::tool_calls) run again tomorrow reads tomorrow.
 *
 * Rows never go to Claude (owner, 2026-11-28; chatbot-rag-plan.md §5 wall
 * 5): a data tool's own reply is shown to the person as it is, and Claude
 * reads only "OK: answer shown to the person (N lines).", NOT ALLOWED or
 * NEEDS MORE DETAIL (run()['claude']). find_student gives Claude ids with
 * class, section and roll only - never a name. search_help reads the help
 * guide, not school data, so Claude still reads its text.
 */
final class AnswerTools
{
    /** The record fields Claude may ask for - SlotParser::FIELDS without aadhaar, plus the class. */
    private const FIELDS = [
        'class', 'rollno', 'admissionno', 'father', 'mother', 'guardian', 'phone', 'address',
        'admissiondate', 'dob', 'gender', 'bloodgroup', 'category', 'religion', 'house',
    ];

    /** Tools that only look something up for the next call - not kept in a reply. */
    private const LOOKUPS = ['find_student'];

    /** Tools that read no school data - a reply built only from these keeps its text. */
    private const NO_DATA = ['search_help'];

    public function __construct(
        private readonly Access $access,
        private readonly IntentCatalogue $intents,
        private readonly AttendanceIntents $attendance,
        private readonly StudentIntents $students,
        private readonly ReportIntent $report,
        private readonly StudentFinder $finder,
        private readonly HelpAnswers $help,
        private readonly KnowledgeIndex $index,
        private readonly Normalizer $normalizer,
        private readonly DataTopics $data,
        private readonly QueryTool $query,
    ) {}

    /**
     * The tool definitions this person may use, in a fixed order (the
     * request is cached by prefix).
     *
     * @return list<array<string, mixed>>
     */
    public function definitions(User $user, bool $isParent): array
    {
        $out = [];

        foreach ($this->catalogue() as $name => $tool) {
            if ($this->allows($user, $isParent, $name)) {
                $out[] = [
                    'name' => $name,
                    'description' => $tool['description'],
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => (object) $tool['properties'],
                        'required' => $tool['required'] ?? [],
                        'additionalProperties' => false,
                    ],
                ];
            }
        }

        // Every module topic's questions (fees, exams, library...), each
        // already filtered to this person's role and audience.
        $out = [...$out, ...$this->data->tools($user, $isParent)];

        // Last, so the cached prefix of the other tools does not move.
        if ($this->query->offered($user, $isParent)) {
            $out[] = $this->query->definition();
        }

        return $out;
    }

    /** The datasets text for the system prompt; '' when query_data is not offered. */
    public function menuText(User $user, bool $isParent): string
    {
        return $this->query->menuText($user, $isParent);
    }

    /** Whether this person's role may use this tool. */
    public function allows(User $user, bool $isParent, string $name): bool
    {
        if ($name === QueryTool::NAME) {
            return $this->query->offered($user, $isParent);
        }

        $tool = $this->catalogue()[$name] ?? null;

        if ($tool === null && $this->data->exists($name)) {
            return $this->data->allows($user, $isParent, $name);
        }

        if ($tool === null || $tool['parent'] !== null && $tool['parent'] !== $isParent) {
            return false;
        }

        return match (true) {
            isset($tool['intents']) => array_filter($tool['intents'], fn (string $i) => $this->intents->allows($user, 'intent:'.$i)) !== [],
            isset($tool['parentKey']) => $this->access->allows($user, app(ParentIntents::class)->ability($tool['parentKey'])),
            default => true,
        };
    }

    public function isLookup(string $name): bool
    {
        return in_array($name, self::LOOKUPS, true);
    }

    public function readsData(string $name): bool
    {
        return ! in_array($name, self::NO_DATA, true);
    }

    /**
     * Run one tool for this person. `reply` is the engine's own answer, shown
     * to the person as it is (now, and when a kept reply is run again);
     * `text` is that answer as plain lines; `claude` is all Claude reads -
     * never the rows. query_data adds `refused` and `query` (QueryTool::run).
     *
     * @param  array<string, mixed>  $input
     * @return array{reply: ?ChatReply, text: string, claude: string, ok: bool, refused?: bool, query?: ?array<string, mixed>}
     */
    public function run(User $user, bool $isParent, string $name, array $input): array
    {
        if (! $this->allows($user, $isParent, $name)) {
            $text = 'NOT ALLOWED: this person\'s role may not use '.$name.'.';

            return ['reply' => null, 'text' => $text, 'claude' => $text, 'ok' => false];
        }

        $language = Phrases::ENGLISH;

        if ($name === QueryTool::NAME) {
            return $this->query->run($user, $isParent, $input);
        }

        if ($name === 'find_student') {
            return $this->findStudent($user, $input);
        }

        if ($name === 'search_help') {
            return $this->searchHelp($user, (string) ($input['query'] ?? ''));
        }

        $slots = $this->slots($input);

        if ($slots === null) {
            $text = 'ERROR: that class_id or section_id is not one of this school\'s.';

            return ['reply' => null, 'text' => $text, 'claude' => $text, 'ok' => false];
        }

        $reply = match ($name) {
            'absent_students' => $this->attendance->absentees($user, $slots, $language),
            'section_attendance' => $this->attendance->sectionDay($user, $slots, $language),
            'student_count' => $this->students->count($user, $slots, $language),
            'attendance_report' => $this->report->answer($user, $slots, match ($input['kind'] ?? 'month') {
                'defaulters' => ['below'],
                'year' => ['year'],
                'summary' => ['summary'],
                default => [],
            }, $language),
            'student_details', 'student_attendance' => $this->forStudent($user, $name, $slots, $input, $language),
            'my_children_attendance' => app(ParentIntents::class)->answer($user, 'intent:parent_attendance', $slots, $language),
            'my_children_fees' => app(ParentIntents::class)->answer($user, 'intent:parent_fees', $slots, $language),
            'my_children_homework' => app(ParentIntents::class)->answer($user, 'intent:parent_homework', $slots, $language),
            'school_notices' => app(ParentIntents::class)->answer($user, 'intent:parent_notices', $slots, $language),
            default => $this->data->exists($name) ? $this->data->answer(new Ask($user, $isParent, $name, $slots, $input)) : null,
        };

        if ($reply === null) {
            return ['reply' => null, 'text' => 'ERROR: unknown tool.', 'claude' => 'ERROR: unknown tool.', 'ok' => false];
        }

        return ['reply' => $reply, 'text' => $this->describe($reply), 'claude' => $this->forClaude($reply), 'ok' => $reply->outcome === ChatReply::ANSWERED];
    }

    /**
     * What Claude reads of a data tool's reply: its outcome, never its data.
     * The reply itself goes to the person.
     */
    public function forClaude(ChatReply $reply): string
    {
        $lines = count(array_filter(preg_split('/\R/u', $reply->text) ?: [], fn (string $l) => trim($l) !== '')) + count($reply->steps);

        return match ($reply->outcome) {
            ChatReply::DENIED => 'NOT ALLOWED: this is not part of this person\'s role. The person was told so; do not guess the data.',
            ChatReply::CLARIFY => 'NEEDS MORE DETAIL: '.$reply->text,
            default => 'OK: answer shown to the person ('.$lines.' '.($lines === 1 ? 'line' : 'lines').').',
        };
    }

    /**
     * The school's classes and sections with their ids - only their names,
     * for the system prompt, so Claude can fill class_id / section_id.
     */
    public function classList(): string
    {
        $lines = [];

        foreach (SchoolClass::query()->with('sections')->orderBy('sequence')->get() as $class) {
            $sections = $class->sections->map(fn (Section $s) => $s->name.' (section_id '.$s->id.')')->implode(', ');
            $lines[] = '- '.$class->name.' (code '.$class->code.', class_id '.$class->id.')'.($sections !== '' ? ': '.$sections : '');
        }

        return $lines === [] ? '(no classes yet)' : implode("\n", $lines);
    }

    /** A ChatReply as Claude reads it: plain lines, its steps numbered, its links named. */
    public function describe(ChatReply $reply): string
    {
        $lines = [];

        if ($reply->outcome === ChatReply::DENIED) {
            $lines[] = 'NOT ALLOWED for this person (say so plainly; do not guess the data):';
        } elseif ($reply->outcome === ChatReply::CLARIFY) {
            $lines[] = 'NEEDS MORE DETAIL:';
        }

        $lines[] = $reply->text;

        foreach (array_values($reply->steps) as $i => $step) {
            $lines[] = ($i + 1).'. '.$step['text'];
        }

        foreach ($reply->tips as $tip) {
            $lines[] = 'Tip: '.$tip;
        }

        foreach ($reply->links as $link) {
            $lines[] = '[Button shown to the person: '.$link['label'].']';
        }

        return trim(implode("\n", $lines));
    }

    // ------------------------------------------------------------ tools

    /**
     * @return array<string, array{description: string, properties: array<string, mixed>, required?: list<string>, parent: ?bool, intents?: list<string>, parentKey?: string}>
     */
    private function catalogue(): array
    {
        $class = ['type' => 'integer', 'description' => 'class_id from the class list'];
        $section = ['type' => 'integer', 'description' => 'section_id from the class list; leave out for the whole class'];
        $date = ['type' => 'string', 'description' => '"today", "yesterday" or a date as YYYY-MM-DD. Use the words when the person says today or yesterday.'];
        $month = ['type' => 'string', 'description' => '"this_month", "last_month" or YYYY-MM. Use the words when the person says this month or last month.'];
        $child = ['type' => 'string', 'description' => 'the child\'s first name, when the person has more than one child and names one'];

        return [
            'absent_students' => [
                'description' => 'Who was absent (and on leave or late) on a day, in the classes this person can see. Optionally one class or section.',
                'properties' => ['class_id' => $class, 'section_id' => $section, 'date' => $date],
                'parent' => false,
                'intents' => ['absentees_today'],
            ],
            'section_attendance' => [
                'description' => 'One class or section\'s attendance on a day: present, absent, leave, late counts.',
                'properties' => ['class_id' => $class, 'section_id' => $section, 'date' => $date],
                'required' => ['class_id'],
                'parent' => false,
                'intents' => ['section_attendance'],
            ],
            'student_count' => [
                'description' => 'How many active students there are - the whole school, one class or one section, optionally only girls or only boys.',
                'properties' => ['class_id' => $class, 'section_id' => $section, 'gender' => ['type' => 'string', 'enum' => ['M', 'F'], 'description' => 'M for boys, F for girls']],
                'parent' => false,
                'intents' => ['student_count'],
            ],
            'find_student' => [
                'description' => 'Find students by name in the classes this person can see. Returns student_id values for student_details and student_attendance. Always use it before those two.',
                'properties' => ['name' => ['type' => 'string', 'description' => 'first name, or first and last name'], 'class_id' => $class, 'section_id' => $section],
                'required' => ['name'],
                'parent' => false,
                'intents' => ['student_info', 'student_attendance'],
            ],
            'student_details' => [
                'description' => 'One student\'s record: class, roll number, admission number, parents, phone, address, dates of birth and admission, gender, blood group, category, religion, house.',
                'properties' => [
                    'student_id' => ['type' => 'integer', 'description' => 'from find_student'],
                    'fields' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => self::FIELDS], 'description' => 'what to show; leave empty for class, roll number, admission number and father'],
                ],
                'required' => ['student_id'],
                'parent' => false,
                'intents' => ['student_info'],
            ],
            'student_attendance' => [
                'description' => 'One student\'s attendance for a month (default this month), or for one day.',
                'properties' => ['student_id' => ['type' => 'integer', 'description' => 'from find_student'], 'month' => $month, 'date' => $date],
                'required' => ['student_id'],
                'parent' => false,
                'intents' => ['student_attendance'],
            ],
            'attendance_report' => [
                'description' => 'A link to the student attendance report: a month for a section, the students below a percentage (defaulters), the year month by month, or the school summary.',
                'properties' => [
                    'kind' => ['type' => 'string', 'enum' => ['month', 'defaulters', 'year', 'summary']],
                    'class_id' => $class, 'section_id' => $section, 'month' => $month,
                    'below' => ['type' => 'integer', 'description' => 'the percentage line for defaulters, default 75'],
                ],
                'required' => ['kind'],
                'parent' => false,
                'intents' => ['open_report'],
            ],
            'my_children_attendance' => [
                'description' => 'The attendance of this parent\'s own children for a month (default this month).',
                'properties' => ['child_name' => $child, 'month' => $month],
                'parent' => true,
                'parentKey' => 'intent:parent_attendance',
            ],
            'my_children_fees' => [
                'description' => 'The fees due for this parent\'s own children.',
                'properties' => ['child_name' => $child],
                'parent' => true,
                'parentKey' => 'intent:parent_fees',
            ],
            'my_children_homework' => [
                'description' => 'The current homework of this parent\'s own children.',
                'properties' => ['child_name' => $child],
                'parent' => true,
                'parentKey' => 'intent:parent_homework',
            ],
            'school_notices' => [
                'description' => 'The school notices meant for this parent.',
                'properties' => [],
                'parent' => true,
                'parentKey' => 'intent:parent_notices',
            ],
            'search_help' => [
                'description' => 'Search the school ERP\'s help guide: how to do something, where a screen is, steps. Only the parts this person may use come back.',
                'properties' => ['query' => ['type' => 'string', 'description' => 'a few English keywords, e.g. "mark attendance" or "collect fees"']],
                'required' => ['query'],
                'parent' => null,
            ],
        ];
    }

    /** @param  array<string, mixed>  $input */
    private function forStudent(User $user, string $name, Slots $slots, array $input, string $language): ChatReply
    {
        $student = $this->finder->allowed($user, (int) ($input['student_id'] ?? 0));

        if ($student === null) {
            return new ChatReply(ChatReply::DENIED, $language, Phrases::get('denied', $language));
        }

        if ($name === 'student_attendance') {
            return $this->attendance->student($user, $student, $slots, $language);
        }

        $fields = array_values(array_intersect(
            array_map('strval', is_array($input['fields'] ?? null) ? $input['fields'] : []),
            self::FIELDS,
        ));

        return $this->students->info($user, $student, $fields, $language);
    }

    /**
     * The student a name means, for the student tools. Claude gets the id
     * with class, section and roll only - never the name. Two or more: the
     * person is asked to pick (the names are in that reply, shown to them
     * only), and Claude is told so.
     *
     * @param  array<string, mixed>  $input
     * @return array{reply: ?ChatReply, text: string, claude: string, ok: bool}
     */
    private function findStudent(User $user, array $input): array
    {
        $words = array_values(array_filter(preg_split('/\s+/u', trim((string) ($input['name'] ?? ''))) ?: []));
        $found = $this->finder->find($user, $words, $this->int($input, 'class_id'), $this->int($input, 'section_id'));

        if ($found['students']->isEmpty()) {
            $text = 'No student by that name in the classes this person can see.';

            return ['reply' => null, 'text' => $text, 'claude' => $text, 'ok' => true];
        }

        if ($found['students']->count() > 1) {
            $intent = $this->intents->allows($user, 'intent:student_info') ? 'intent:student_info' : 'intent:student_attendance';
            $reply = new ChatReply(
                ChatReply::CLARIFY,
                Phrases::ENGLISH,
                Phrases::get('which_student', Phrases::ENGLISH, ['name' => implode(' ', $found['matched'] ?: $words)]),
                suggestions: $found['students']->take(8)->map(fn ($s) => [
                    'key' => $intent.'?'.http_build_query(['student' => $s->id]),
                    'label' => $this->finder->label($s),
                ])->values()->all(),
                matchedKey: $intent,
            );

            return ['reply' => $reply, 'text' => $this->describe($reply), 'claude' => 'MORE THAN ONE: the person was asked to pick.', 'ok' => true];
        }

        $student = $found['students']->first();
        $enrollment = $this->finder->enrollment($student);
        $line = 'student_id '.$student->id.': class '.($enrollment?->schoolClass?->name ?? '-')
            .', section '.($enrollment?->section?->name ?? '-')
            .($enrollment?->roll_no ? ', roll '.$enrollment->roll_no : '');

        return ['reply' => null, 'text' => $line, 'claude' => $line, 'ok' => true];
    }

    /** @return array{reply: ?ChatReply, text: string, claude: string, ok: bool} */
    private function searchHelp(User $user, string $query): array
    {
        $words = $this->normalizer->words(mb_substr($query, 0, 200));
        $high = (float) config('chatbot.thresholds.high', 0.6);
        $low = (float) config('chatbot.thresholds.low', 0.2);
        $first = null;
        $parts = [];

        foreach ($this->index->rank($words, null, $high) as $r) {
            if ($r['score'] < $low || ! in_array($r['type'], ['help', 'menu'], true) || ! $this->help->allows($user, $r['key'])) {
                continue;
            }

            $reply = $this->help->answer($user, $r['key'], Phrases::ENGLISH);

            if ($reply === null) {
                continue;
            }

            $first ??= $reply;
            $parts[] = $this->describe($reply);

            if (count($parts) === 3) {
                break;
            }
        }

        if ($parts === []) {
            $text = 'Nothing in the help guide matches that for this person.';

            return ['reply' => null, 'text' => $text, 'claude' => $text, 'ok' => true];
        }

        $text = implode("\n\n---\n\n", $parts);

        return ['reply' => $first, 'text' => $text, 'claude' => $text, 'ok' => true];
    }

    /**
     * The tool's class, section, day and month as the engine's Slots. Null
     * when a class or section id is not the school's.
     *
     * @param  array<string, mixed>  $input
     */
    private function slots(array $input): ?Slots
    {
        $slots = new Slots;
        $classId = $this->int($input, 'class_id');
        $sectionId = $this->int($input, 'section_id');

        if ($classId !== null) {
            $slots->class = SchoolClass::query()->with('sections')->find($classId);

            if ($slots->class === null) {
                return null;
            }
        }

        if ($sectionId !== null) {
            $slots->section = $slots->class?->sections->firstWhere('id', $sectionId) ?? Section::query()->find($sectionId);

            if ($slots->section === null || $slots->class === null) {
                return null;
            }
        }

        $slots->date = $this->date($input['date'] ?? null);
        $slots->month = $this->month($input['month'] ?? null);

        if (isset($input['gender']) && in_array($input['gender'], ['M', 'F'], true)) {
            $slots->gender = $input['gender'];
        }

        if (isset($input['below']) && is_numeric($input['below'])) {
            $slots->below = (int) $input['below'];
        }

        if (isset($input['child_name']) && is_string($input['child_name']) && trim($input['child_name']) !== '') {
            $slots->nameWords = array_values(array_filter(preg_split('/\s+/u', trim($input['child_name'])) ?: []));
        }

        return $slots;
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        $today = CarbonImmutable::today();

        return match (true) {
            $value === 'today' => $today,
            $value === 'yesterday' => $today->subDay(),
            is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 => CarbonImmutable::parse($value),
            default => null,
        };
    }

    /** @return array{0: int, 1: int}|null */
    private function month(mixed $value): ?array
    {
        $today = CarbonImmutable::today();

        return match (true) {
            $value === 'this_month' => [$today->year, $today->month],
            $value === 'last_month' => [$today->subMonthNoOverflow()->year, $today->subMonthNoOverflow()->month],
            is_string($value) && preg_match('/^(\d{4})-(\d{2})$/', $value, $m) === 1 && (int) $m[2] >= 1 && (int) $m[2] <= 12 => [(int) $m[1], (int) $m[2]],
            default => null,
        };
    }

    /** @param  array<string, mixed>  $input */
    private function int(array $input, string $key): ?int
    {
        return isset($input[$key]) && is_numeric($input[$key]) ? (int) $input[$key] : null;
    }
}
