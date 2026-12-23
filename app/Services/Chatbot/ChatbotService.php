<?php

namespace App\Services\Chatbot;

use App\Jobs\LearnChatbotQuestion;
use App\Models\ChatbotSetting;
use App\Models\ChatLog;
use App\Models\KbQuestion;
use App\Models\Student;
use App\Models\User;
use App\Services\Chatbot\Data\Ask;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\Chatbot\Saved\SavedQueries;
use App\Support\Access\Abilities;
use App\Support\Access\ParentScope;
use App\Support\Chatbot\ChatReply;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The chatbot, without AI (docs/design/chatbot-no-ai.md): keyword, synonym
 * and fuzzy matching, data patterns with slots, and answers that are either
 * a help doc or a template filled from the database under the asking
 * person's own permissions.
 *
 * The one door (ADR-002): the chat drawer, quick buttons and /api/v1 all
 * call this class and nothing else.
 *
 * Permission comes before search, never after: an article or a data answer
 * the person may not have is not answered, not suggested, and - when it is
 * the clear best match - answered with "not in your role" and nothing more.
 * The engine is read-only; the only rows it writes are chat_logs, the kb_*
 * learning tables, chatbot_ai_calls and the activity log entry for a
 * sensitive value shown.
 *
 * AI-assisted learning (AiTrainer): when the rules cannot answer, an AI
 * (Claude or OpenRouter) may be asked which answer a question means. It classifies
 * only - the answer is still this engine's, for this person.
 *
 * Claude answers (owner, 2026-10-23), when the super admin switches it on:
 * every new question goes to Claude first (AiAnswerer), which reads the
 * school's data only through the engine's own answers run as this person
 * (Ai\AnswerTools) - never Aadhaar. A reply marked 👍 is kept for the
 * role (AiAnswers) and answers the same question next time without Claude,
 * and is offered while typing. Without Claude, or when it fails, the rules
 * below answer as before.
 *
 * Parents (owner, 2026-10-16) get the assistant too, when their role has
 * `chatbot.use`. A parent's question goes only to ParentIntents (their own
 * children, nothing else), the help articles written for parents and the
 * menu - never to a staff data answer, even where the parent role holds the
 * same ability (parents have Students to read their own child's record, not
 * to count the school). A staff question from a parent gets "parent_only".
 *
 * Safe queries and languages (owner, 2026-11-28; chatbot-rag-plan.md §3,
 * §8): a query Claude wrote over the datasets is kept per role
 * (Saved\SavedQueries) and, once 👍, answers its pattern and phrasings again
 * without Claude - staff only. A question in English goes: saved query ->
 * kept Claude reply -> Claude -> the rules ("Did you mean", with close saved
 * queries first). A question in another language skips the rules (English
 * only): saved query with a phrasing in that language -> Claude -> "please
 * ask in English", with the school's copy of that sentence under it.
 */
class ChatbotService
{
    private const INTENT_SCORE = 0.95;

    /** How many related answers a sure answer carries. */
    private const RELATED = 3;

    /** How many search-as-you-type suggestions at most. */
    private const AUTOCOMPLETE = 5;

    /**
     * The quick buttons of a page that has its own. Each is [abilities - any
     * one is enough, the question].
     *
     * @var array<string, list<array{0: list<string>, 1: string}>>
     */
    private const PAGE_QUICK = [
        'students' => [
            [['students.view:add'], 'How do I add a new student?'],
            [['students.view'], 'How many students are there?'],
            [['students.view'], 'How do I find a student?'],
            [['students.export'], 'How do I export students to Excel?'],
            [['students.photos:edit'], 'How do I add photographs?'],
        ],
        'marking' => [
            [['attendance.mark', 'reports.attendance.students'], 'Who is absent today?'],
            [['attendance.mark'], 'How do I mark attendance?'],
            [['attendance.mark', 'reports.attendance.students'], 'Today’s attendance'],
            [['reports.attendance.students'], 'This month’s attendance report'],
        ],
        'reports' => [
            [['reports.attendance.students'], 'This month’s attendance report'],
            [['reports.attendance.students'], 'Students below 75% this month'],
            [['reports.attendance.students'], 'How do I see the year month by month?'],
            [['reports.attendance.students'], 'How do I download the attendance as a spreadsheet?'],
        ],
    ];

    /**
     * Which role set (ROLE_QUICK) a role's code gets on a page without its
     * own. A role the school made itself, or one not listed, gets 'general'.
     */
    private const ROLE_SETS = [
        'super_admin' => 'head',
        'admin' => 'head',
        'principal' => 'head',
        'vice_principal' => 'head',
        'coordinator' => 'teaching',
        'head_of_department' => 'teaching',
        'teacher' => 'teaching',
        'class_teacher' => 'teaching',
        'accountant' => 'money',
        'clerk' => 'office',
        'receptionist' => 'office',
        'librarian' => 'library',
    ];

    /**
     * The everyday questions of each kind of role.
     *
     * @var array<string, list<array{0: list<string>, 1: string}>>
     */
    private const ROLE_QUICK = [
        'head' => [
            [['attendance.mark', 'reports.attendance.students'], 'Who is absent today?'],
            [['fees.dues'], 'How do I see the fee dues?'],
            [['students.view'], 'How many students are there?'],
            [['reports.attendance.students'], 'This month’s attendance report'],
            [['students.view:add'], 'How do I add a new student?'],
        ],
        'teaching' => [
            [['attendance.mark'], 'How do I mark attendance?'],
            [['attendance.mark', 'reports.attendance.students'], 'Who is absent today?'],
            [['homework.view:add'], 'How do I give homework?'],
            [['exam.marks.enter'], 'How do I enter marks?'],
            [['timetable.view'], 'Where is my timetable?'],
        ],
        'money' => [
            [['fees.collect'], 'How do I collect fees?'],
            [['fees.dues'], 'How do I see the fee dues?'],
            [['fees.dues'], 'How do I see the day’s fee collection?'],
            [['fees.collect'], 'How do I cancel a wrong receipt?'],
        ],
        'office' => [
            [['students.view:add'], 'How do I add a new student?'],
            [['admissions.applications'], 'How do I check an admission application?'],
            [['students.view'], 'How do I find a student?'],
            [['students.tc'], 'How do I print a TC?'],
            [['admissions.enquiries'], 'How do I add an enquiry?'],
        ],
        'library' => [
            [['library.counter'], 'How do I give a book?'],
            [['library.counter'], 'How do I take a book back?'],
            [['library.books:add'], 'How do I add a book?'],
            [['library.overdue', 'library.class-late'], 'How do I see the late books?'],
        ],
        'general' => [
            [['attendance.mark', 'reports.attendance.students'], 'Who is absent today?'],
            [['students.view:add'], 'How do I add a new student?'],
            [['attendance.mark'], 'Where is student attendance?'],
            [['students.view'], 'How many students are there?'],
            [['reports.attendance.students'], 'This month’s attendance report'],
        ],
    ];

    /** The question being answered, for a module topic reached by a learned or picked key. */
    private string $question = '';

    /** Whether Claude was already asked for this question (a follow-up asks it first). */
    private bool $claudeTried = false;

    public function __construct(
        private readonly QuestionShape $shape,
        private readonly KnowledgeIndex $index,
        private readonly HelpAnswers $help,
        private readonly IntentCatalogue $intents,
        private readonly AttendanceIntents $attendance,
        private readonly StudentIntents $students,
        private readonly ReportIntent $report,
        private readonly StudentFinder $finder,
        private readonly ParentScope $parents,
        private readonly SchoolContext $context,
        private readonly TrainingService $training,
        private readonly AiTrainer $trainer,
        private readonly AiAnswers $aiAnswers,
        private readonly AiAnswerer $answerer,
        private readonly DataTopics $data,
        private readonly Conversation $conversation,
        private readonly SavedQueries $saved,
    ) {}

    private function savedQueries(): SavedQueries
    {
        return $this->saved;
    }

    /**
     * A question not in English (owner, 2026-11-28). The rule engine reads
     * English only, so: a saved query with a phrasing in this language, then
     * Claude (on, within the daily limit), else "please ask in English" -
     * with the school's own copy of that sentence in the language asked
     * under it, and the saved queries that come close as choices.
     */
    private function askNotEnglish(User $user, string $text, string $asked, Slots $slots, bool $followUp, bool $isParent, ChatbotSetting $settings, ?string $routeName): ChatReply
    {
        if (! $followUp && ! $isParent && ($saved = $this->savedQueryReply($user, $text, $asked, $routeName)) !== null) {
            return $this->remembered($text, $saved, $slots);
        }

        if (! $this->claudeTried && $settings->answersWithAi() && ($answer = $this->answerer->answer($user, $isParent, $text, $this->conversation->transcript())) !== null) {
            return $this->remembered($text, $this->claudeAnswered($user, $text, $asked, $answer, $followUp, $routeName), $slots);
        }

        $message = Phrases::get('english_only', Phrases::ENGLISH);

        if (Phrases::hasCopy('english_only', $asked)) {
            $message .= "\n\n".Phrases::get('english_only', $asked);
        }

        $close = $isParent ? [] : $this->savedQueries()->suggestions($user, $text, $asked, (int) config('chatbot.suggestions', 3));

        $reply = new ChatReply(
            ChatReply::CLARIFY,
            Phrases::ENGLISH,
            $message,
            suggestions: array_map(fn (array $s) => ['key' => $s['key'], 'label' => $s['label']], $close),
            matchedKey: 'english_only',
        );

        return $this->logged($user, $text, '', $asked, $reply, null, $routeName);
    }

    /** A saved query this question matches, run again for this person - logged - or null. */
    private function savedQueryReply(User $user, string $text, string $asked, ?string $routeName): ?ChatReply
    {
        $match = $this->savedQueries()->match($user, $text, $asked);
        $reply = $match !== null ? $this->savedQueries()->replay($user, $match) : null;

        if ($match === null || $reply === null) {
            return null;
        }

        $out = $this->logged($user, $text, mb_substr((string) ($match->phrasing->normalized ?? $match->query->pattern), 0, 500), $asked, $reply, $match->score, $routeName);
        $this->noteQuery($user, ['id' => $match->query->id, 'slots' => $match->slots, 'english' => (string) $match->query->english_question, 'language' => $asked], $out);

        return $out;
    }

    /**
     * Claude answered: logged, and kept for the role - a safe query as a
     * saved query (with its phrasings), any other reply as before
     * (AiAnswers), and remembered as the query the next question may follow.
     *
     * A follow-up's query is kept too, under its whole English question
     * (plan §9.3) - never under the follow-up's own words; when it followed
     * a saved query, the step waits for the asker's 👍 to be learnt (§9.4).
     * A follow-up's other replies are never kept: they mean something only
     * in this chat.
     *
     * @param  array{reply: ChatReply, calls: list<array{name: string, input: array<string, mixed>}>, readData: bool, query?: ?array<string, mixed>}  $answer
     * @param  array<string, mixed>|null  $last  the last query this question followed
     */
    private function claudeAnswered(User $user, string $text, string $asked, array $answer, bool $followUp, ?string $routeName, ?array $last = null): ChatReply
    {
        $out = $this->logged($user, $text, $this->aiAnswers->normalized($text), $asked, $answer['reply'], null, $routeName);
        $query = $answer['query'] ?? null;

        if ($query !== null) {
            $row = $this->savedQueries()->keep($user, $out->logId, $text, $query, followUp: $followUp);

            if ($row !== null && $last !== null && $out->logId !== null) {
                $this->savedQueries()->noteFollowUp($out->logId, $last, $text, $asked, $row);
            }

            $english = trim((string) ($query['english'] ?? ''));

            $this->noteQuery($user, [
                'id' => $row?->id,
                'sql' => (string) ($query['sql'] ?? ''),
                'datasets' => (array) ($query['datasets'] ?? []),
                'summary' => (array) ($query['summary'] ?? []),
                'slots' => (array) ($query['slots'] ?? []),
                'english' => $english !== '' ? $english : $text,
                'language' => (string) ($query['language'] ?? $asked),
            ], $out);
        } elseif (! $followUp) {
            $this->aiAnswers->keep($user, $out->logId, $text, $answer);
        }

        return $out;
    }

    /**
     * Whether this question follows the last data query (Conversation): by
     * its words (§9.2), or a pointer at the students of the last table
     * ("his attendance?", §9.5).
     *
     * @param  list<array{raw: string, word: ?string, known: bool}>  $tokens
     * @param  array<int, string>  $used
     */
    private function followsQuery(string $text, array $tokens, array $used, Slots $slots): bool
    {
        $last = $this->conversation->lastQuery();

        if ($last === null) {
            return false;
        }

        if (($last['students'] ?? []) !== [] && $this->conversation->pointsAtStudent($text, $tokens)) {
            return true;
        }

        return $this->conversation->isQueryFollowUp($text, $tokens, $used, $slots);
    }

    /**
     * A follow-up of the last data query (plan §9.3), or null to answer it
     * the usual way: a student of the last table (§9.5); the same query with
     * only a slot changed; a learnt follow-up; Claude with the last query.
     *
     * @param  list<array{raw: string, word: ?string, known: bool}>  $tokens
     * @param  array<int, string>  $used
     */
    private function followQuery(User $user, string $text, string $asked, array $tokens, array $used, Slots $slots, ChatbotSetting $settings, ?string $routeName): ?ChatReply
    {
        $last = $this->conversation->lastQuery();

        if ($last === null) {
            return null;
        }

        if (($last['students'] ?? []) !== [] && $this->conversation->pointsAtStudent($text, $tokens)) {
            return $this->aboutTableStudent($user, $text, $tokens, $used, $slots, $last, $routeName);
        }

        // A question that names a student is about that student, not a follow-up.
        $names = $this->conversation->realNameWords($slots->nameWords);

        if ($names !== [] && $this->finder->find($user, $names)['students']->isNotEmpty()) {
            return null;
        }

        $follow = $this->savedQueries()->followUpSlots($last, $text, $this->conversation->sectionLetter($tokens, $slots));

        // 1. Only a slot changed, and the last query reads it: run it again.
        if ($this->conversation->onlySlots($tokens, $used, $slots)
            && ($again = $this->savedQueries()->rerun($user, $last, $follow['slots'], $follow['new'], $asked)) !== null) {
            $out = $this->logged($user, $text, $this->aiAnswers->normalized($text), $asked, $again['reply'], 1.0, $routeName);
            $this->noteQuery($user, [...$again['run'], 'slots' => $again['slots'], 'language' => $asked], $out);

            return $this->remembered($text, $out, $slots);
        }

        // 2. The same two steps someone of this role taught with 👍.
        if (($learnt = $this->savedQueries()->learntFollowUp($user, $last, $text, $asked, $follow['slots'])) !== null) {
            $out = $this->logged($user, $text, $this->aiAnswers->normalized($text), $asked, $learnt['reply'], 1.0, $routeName);
            $this->noteQuery($user, ['id' => $learnt['query']->id, 'slots' => $learnt['slots'], 'english' => (string) $learnt['query']->english_question, 'language' => $asked], $out);

            return $this->remembered($text, $out, $slots);
        }

        // 3. Claude, told the last query's English question, SQL, slots and
        // row count - never a row.
        $context = $this->savedQueries()->forClaude($user, $last);

        if ($context === null || ! $settings->answersWithAi()) {
            return null;
        }

        $this->claudeTried = true;
        $answer = $this->answerer->answer($user, false, $text, $this->conversation->transcript(), $context);

        return $answer !== null
            ? $this->remembered($text, $this->claudeAnswered($user, $text, $asked, $answer, true, $routeName, $last), $slots)
            : null;
    }

    /**
     * "His attendance?" / "uski fees?" after a table of students (§9.5): one
     * student - that one; more - the person picks, their names as choices.
     * Each student is checked against the person's scope again, here and on
     * the pick (withStudent). Null when the question names someone else, or
     * the rules cannot read what it asks.
     *
     * @param  list<array{raw: string, word: ?string, known: bool}>  $tokens
     * @param  array<int, string>  $used
     * @param  array<string, mixed>  $last
     */
    private function aboutTableStudent(User $user, string $text, array $tokens, array $used, Slots $slots, array $last, ?string $routeName): ?ChatReply
    {
        $slots->nameWords = $this->conversation->realNameWords($slots->nameWords);
        $slots->maybeNameWords = $this->conversation->realNameWords($slots->maybeNameWords);

        if ($slots->nameWords !== [] || $slots->studentId !== null) {
            return null;
        }

        $language = Phrases::ENGLISH;
        $students = array_values(array_filter(array_map(
            fn ($id) => $this->finder->allowed($user, (int) $id),
            (array) ($last['students'] ?? []),
        )));

        if ($students === []) {
            $denied = new ChatReply(ChatReply::DENIED, $language, Phrases::get('denied', $language));

            return $this->remembered($text, $this->logged($user, $text, '', Normalizer::language($text), $denied, null, $routeName), $slots);
        }

        $words = $this->words($tokens, $used);
        $allWords = array_values(array_filter(array_column($tokens, 'word'), fn ($w) => $w !== null));
        $slots->studentId = $students[0]->id;

        [$reply, $score] = $this->route($user, $slots, $words, $allWords, $routeName, $language, $text);

        if (! in_array($reply->outcome, [ChatReply::ANSWERED, ChatReply::CLARIFY, ChatReply::DENIED], true) || ! is_string($reply->matchedKey)) {
            return null;
        }

        if (count($students) > 1) {
            $base = explode('?', $reply->matchedKey, 2)[0];
            $params = array_filter([
                'month' => $slots->month ? sprintf('%04d-%02d', $slots->month[0], $slots->month[1]) : null,
                'date' => $slots->date?->toDateString(),
                'fields' => $slots->fields !== [] ? implode(',', $slots->fields) : null,
            ]);

            $reply = new ChatReply(
                ChatReply::CLARIFY,
                $language,
                Phrases::get('which_table_student', $language),
                suggestions: array_map(fn (Student $s) => [
                    'key' => $base.'?'.http_build_query(['student' => $s->id] + $params),
                    'label' => $this->finder->label($s),
                ], $students),
                matchedKey: $base,
            );
            $score = 1.0;
        }

        return $this->remembered($text, $this->logged($user, $text, '', Normalizer::language($text), $reply, $score, $routeName), $slots);
    }

    /**
     * Remember a reply that came from a data query, for the next question
     * (Conversation::noteQuery): the query, its slots, its English question
     * and row count, and the students in its table as ids - never the rows.
     *
     * @param  array<string, mixed>  $query
     */
    private function noteQuery(User $user, array $query, ChatReply $reply): void
    {
        if ($reply->table === null || $reply->outcome !== ChatReply::ANSWERED) {
            return;
        }

        $this->conversation->noteQuery([
            ...$query,
            'count' => (int) ($reply->table['total'] ?? 0),
            'students' => $this->tableStudents($user, $reply->table),
        ]);
    }

    /**
     * The students a small table is about, as ids: its student_id column, or
     * each name found as exactly one student this person may see. None for
     * a table of more than eight rows - "his" means nobody there.
     *
     * @param  array<string, mixed>  $table
     * @return list<int>
     */
    private function tableStudents(User $user, array $table): array
    {
        $rows = (array) ($table['rows'] ?? []);

        if ($rows === [] || count($rows) > 8) {
            return [];
        }

        $columns = array_map('strval', (array) ($table['columns'] ?? []));
        $idColumn = array_search('student_id', $columns, true);
        $ids = [];

        if ($idColumn !== false) {
            foreach ($rows as $row) {
                $id = (string) ($row[$idColumn] ?? '');

                if (ctype_digit($id)) {
                    $ids[] = (int) $id;
                }
            }

            return array_values(array_unique($ids));
        }

        $nameColumn = null;

        foreach (['student', 'name', 'student_name'] as $name) {
            if (($at = array_search($name, $columns, true)) !== false) {
                $nameColumn = $at;

                break;
            }
        }

        if ($nameColumn === null) {
            return [];
        }

        foreach ($rows as $row) {
            $words = array_values(array_filter(preg_split('/\s+/u', mb_strtolower(trim((string) ($row[$nameColumn] ?? '')))) ?: [], fn (string $w) => $w !== ''));
            $found = $words !== [] ? $this->finder->find($user, $words)['students'] : collect();

            if ($found->count() === 1) {
                $ids[] = (int) $found->first()->id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Staff and parents with `chatbot.use`. A student's login, or one with no
     * role, never gets the assistant.
     */
    public function canUse(?User $user): bool
    {
        if ($user === null || $user->role === null || $user->role->scope === 'student') {
            return false;
        }

        // The school switches the assistant on or off for a role on Settings
        // -> Permissions (parents have it by default); the drawer and /api/v1
        // both ask here.
        return Abilities::allows($user, 'chatbot.use');
    }

    /**
     * Whether this login is answered as a parent: a parent's role, or a login
     * ParentScope reads as a parent's. Either is enough - a parent role whose
     * guardian link is missing must still never reach a staff answer.
     */
    public function isParent(User $user): bool
    {
        return $user->role?->scope === 'parent' || $this->parents->isParent($user);
    }

    public function ask(User $user, string $text, ?string $routeName = null): ChatReply
    {
        $text = trim(mb_substr($text, 0, 500));
        $language = Phrases::ENGLISH;

        // The language the question is in - logged with it. The rule engine
        // reads English only; with Claude a question may come in any
        // language (owner, 2026-11-28).
        $asked = Normalizer::language($text);

        if (! $this->canUse($user)) {
            $reply = new ChatReply(ChatReply::DENIED, $language, Phrases::get('not_staff', $language));

            return $this->logged($user, $text, '', $asked, $reply, null, $routeName);
        }

        // "Hello", "kaise ho", "धन्यवाद" (plan §17.4): a friendly line in the
        // language asked, before any saved query or Claude. Logged as
        // answered under 'smalltalk' (no knowledge-base key, so a 👍 keeps
        // nothing), and the chat's last question is left as it was, so a
        // "thanks" between two questions does not break a follow-up.
        if (($small = app(SmallTalk::class)->read($text)) !== null) {
            $reply = new ChatReply(
                ChatReply::ANSWERED,
                $small['language'],
                app(SmallTalk::class)->reply($small['kind'], $small['language'], $this->isParent($user)),
                matchedKey: 'smalltalk',
            );

            return $this->logged($user, $text, '', $small['language'], $reply, null, $routeName);
        }

        $this->question = $text;
        [$tokens, $slots, $used] = $this->shape->read($text);

        // A follow-up ("and his attendance?", "what about last month?") leans
        // on this chat so far (Conversation), so it is never answered from,
        // or kept as, a reply saved for another chat.
        $followUp = $this->conversation->isFollowUp($tokens, $used, $slots);
        $isParent = $this->isParent($user);
        $settings = ChatbotSetting::current();
        $this->claudeTried = false;

        // A follow-up of the last data query ("girls kitni hain?" after
        // "total number of students?", plan §9): the last query again with
        // the new slot, a learnt follow-up, or Claude with the last query's
        // SQL - every wall again, under this person. Like any follow-up, it
        // is never answered from, or kept as, a reply saved for another chat.
        if (! $isParent && $this->followsQuery($text, $tokens, $used, $slots)) {
            $followUp = true;

            if (($reply = $this->followQuery($user, $text, $asked, $tokens, $used, $slots, $settings, $routeName)) !== null) {
                return $reply;
            }
        }

        if ($asked !== Phrases::ENGLISH) {
            return $this->askNotEnglish($user, $text, $asked, $slots, $followUp, $isParent, $settings, $routeName);
        }

        $words = $this->words($tokens, $used);
        $allWords = array_values(array_filter(array_column($tokens, 'word'), fn ($w) => $w !== null));

        // A safe query Claude wrote for this role and someone marked 👍,
        // matched by its pattern or one of its phrasings: run again for this
        // person, under their own scope, without Claude.
        if (! $followUp && ($fromQuery = $this->savedQueryReply($user, $text, $asked, $routeName)) !== null) {
            return $this->remembered($text, $fromQuery, $slots);
        }

        // A reply Claude gave this role before and someone marked 👍: again,
        // without Claude - data replies run their tools again for this person.
        $saved = $followUp ? null : $this->aiAnswers->saved($user, $text);

        if ($saved !== null && ($reply = $this->aiAnswers->replay($user, $isParent, $saved)) !== null) {
            return $this->remembered($text, $this->logged($user, $text, $saved->normalized, $asked, $reply, 1.0, $routeName), $slots);
        }

        if (! $this->claudeTried && $settings->answersWithAi() && ($answer = $this->answerer->answer($user, $isParent, $text, $this->conversation->transcript())) !== null) {
            return $this->remembered($text, $this->claudeAnswered($user, $text, $asked, $answer, $followUp, $routeName), $slots);
        }

        // "His fees": the student the last answer was about.
        $this->conversation->applyPointer($tokens, $slots);

        // "And 6 B?" / "What about Rohan?": the last question again, with
        // what this one names on top.
        $ellipsis = $this->conversation->ellipsis($tokens, $used, $slots);
        $params = $ellipsis['params'] ?? [];
        $again = $ellipsis !== null ? $this->answerKey($user, $ellipsis['key'], $slots, $allWords, $language, $params) : null;

        $learned = $again ?? $this->learned($user, $tokens, $used, $slots, $allWords, $language);

        [$reply, $score, $nameWords] = $learned !== null
            ? [$learned, 1.0, $slots->nameWords]
            : $this->route($user, $slots, $words, $allWords, $routeName, $language, $text);

        // Not answered by the rules: an AI may say which answer it means
        // (AiTrainer decides whether a call is allowed at all). It runs as a
        // queued job, after this reply - a free model can take half a minute.
        // Where the queue is sync (tests, a host set up that way) the job has
        // already learned by the next line, so this asker gets the answer too;
        // otherwise the reply says it is being learned. The answer itself
        // always comes from this engine, under this person's permissions.
        // Not for a parent: the AI classifies into staff answers only, and a
        // parent's question is not one to teach the school's bot from.
        if ($learned === null && in_array($reply->outcome, [ChatReply::UNANSWERED, ChatReply::SUGGESTED], true)
            && ! $isParent && $settings->isReady() && ! $settings->answersWithAi()) {
            LearnChatbotQuestion::dispatch($user->id, $text, $language);

            $taught = $this->learned($user, $tokens, $used, $slots, $allWords, $language, orDenied: true);

            if ($taught !== null) {
                [$reply, $score, $nameWords] = [$taught, 1.0, $slots->nameWords];
            } elseif ($reply->outcome === ChatReply::UNANSWERED) {
                $reply = new ChatReply(ChatReply::UNANSWERED, $language, Phrases::get('unanswered_learning', $language));
            }
        }

        // Not sure, or not known: saved queries that come close are offered
        // first among the "Did you mean" choices.
        if ($learned === null && ! $isParent && in_array($reply->outcome, [ChatReply::UNANSWERED, ChatReply::SUGGESTED], true)
            && ($close = $this->savedQueries()->suggestions($user, $text, $asked, (int) config('chatbot.suggestions', 3))) !== []) {
            $choices = array_map(fn (array $s) => ['key' => $s['key'], 'label' => $s['label']], $close);
            $seen = array_column($choices, 'key');

            foreach ($reply->outcome === ChatReply::SUGGESTED ? $reply->suggestions : [] as $s) {
                if (! in_array($s['key'], $seen, true)) {
                    $choices[] = $s;
                }
            }

            $reply = new ChatReply(
                ChatReply::SUGGESTED,
                $language,
                Phrases::get('suggested', $language),
                suggestions: array_slice($choices, 0, max(3, (int) config('chatbot.suggestions', 3))),
                matchedKey: $reply->matchedKey ?? $choices[0]['key'],
            );
        }

        // A word the engine respelt ("atendance" -> "attendance") is shown
        // back, as a search engine does: "Showing results for ...".
        if (in_array($reply->outcome, [ChatReply::ANSWERED, ChatReply::SUGGESTED], true) && ($corrected = $this->correctedText($tokens)) !== null) {
            $reply = $this->copy($reply, correctedTo: $corrected);
        }

        $out = $this->logged($user, $text, $this->shape->fromTokens($tokens, $used, $nameWords), $language, $reply, $score, $routeName);

        // Answered for sure: into the knowledge base, so the pack carries it.
        // Not a follow-up: "and last month?" is no way of asking on its own.
        if ($again === null && $out->outcome === ChatReply::ANSWERED && $score !== null && $score >= (float) config('chatbot.thresholds.high', 0.6)) {
            $this->training->rememberAnswered(ChatLog::query()->findOrFail($out->logId), $user);
        }

        return $this->remembered($text, $out, $slots, $params);
    }

    /**
     * Keep what this reply was about for the next question, and hand it on.
     *
     * @param  array<string, string>  $params
     */
    private function remembered(string $text, ChatReply $reply, Slots $slots, array $params = []): ChatReply
    {
        $this->conversation->remember($text, $reply, $slots, $params);

        return $reply;
    }

    /** A new chat: what the old one was about no longer counts. */
    public function forgetConversation(): void
    {
        $this->conversation->clear();
    }

    public function pick(User $user, int $logId, string $key): ChatReply
    {
        $log = ChatLog::query()->where('user_id', $user->id)->findOrFail($logId);
        $language = Phrases::ENGLISH;

        if (! $this->canUse($user)) {
            return new ChatReply(ChatReply::DENIED, $language, Phrases::get('not_staff', $language), logId: $log->id);
        }

        // A saved query offered as "Did you mean": run for this person, with
        // the slots the choice carries. 👍 on it then teaches the question
        // asked as a new phrasing (SavedQueries::vote).
        if (str_starts_with($key, SavedQueries::KEY_PREFIX)) {
            $match = $this->savedQueries()->byKey($user, $key, Normalizer::language((string) $log->text));
            $reply = ($match !== null ? $this->savedQueries()->replay($user, $match) : null)
                ?? new ChatReply(ChatReply::DENIED, $language, Phrases::get('denied', $language), matchedKey: explode('?', $key, 2)[0]);

            $log->forceFill(['picked_key' => mb_substr($key, 0, 160)])->save();
            [, $pickSlots] = $this->shape->read((string) $log->text);

            if ($match !== null) {
                $this->noteQuery($user, ['id' => $match->query->id, 'slots' => $match->slots, 'english' => (string) $match->query->english_question, 'language' => $match->language], $reply);
            }

            $this->conversation->remember((string) $log->text, $reply, $pickSlots);

            return $this->withLog($reply, (int) $log->id);
        }

        [$base, $params] = $this->splitKey($key);
        $this->question = (string) $log->text;
        [$tokens, $slots] = $this->shape->read((string) $log->text);
        $allWords = array_values(array_filter(array_column($tokens, 'word'), fn ($w) => $w !== null));

        if (isset($params['student'])) {
            $slots->studentId = (int) $params['student'];
            $slots->nameWords = [];
        }

        if (isset($params['month']) && preg_match('/^(\d{4})-(\d{2})$/', $params['month'], $m)) {
            $slots->month = [(int) $m[1], (int) $m[2]];
        }

        if (isset($params['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $params['date'])) {
            $slots->date = CarbonImmutable::parse($params['date']);
        }

        if (isset($params['fields'])) {
            $slots->fields = array_values(array_intersect(explode(',', $params['fields']), [...SlotParser::FIELDS, 'class']));
        }

        $reply = $this->answerKey($user, $base, $slots, $allWords, $language, $params)
            ?? new ChatReply(ChatReply::DENIED, $language, Phrases::get('denied', $language));

        $log->forceFill(['picked_key' => mb_substr($key, 0, 160)])->save();
        $this->conversation->remember((string) $log->text, $reply, $slots, array_diff_key($params, ['student' => 1]));

        // Learning: a "did you mean" choice is a vote that this way of asking
        // means that answer. A "which Rahul?" choice is not - it names one
        // child, not a way of asking.
        if ($params === [] && $reply->outcome === ChatReply::ANSWERED && in_array($log->outcome, [ChatReply::SUGGESTED, ChatReply::UNANSWERED], true)) {
            $this->training->confirm($log, $base, $user);
        }

        return $this->withLog($reply, (int) $log->id);
    }

    /**
     * One answer opened by its key - a related answer under a reply, or a
     * search-as-you-type suggestion. Nothing is learned from it: the person
     * chose a result, they did not ask a new way. Checked against the
     * person's permissions like any question.
     */
    public function open(User $user, string $key): ChatReply
    {
        $language = Phrases::ENGLISH;
        $base = explode('?', $key, 2)[0];
        $reply = null;

        // A kept Claude reply offered while typing: its own question, again.
        if (str_starts_with($base, AiAnswers::KEY_PREFIX)) {
            $row = $this->canUse($user) ? $this->aiAnswers->byKey($user, $base) : null;
            $reply = $row ? $this->aiAnswers->replay($user, $this->isParent($user), $row) : null;
            $reply ??= new ChatReply(ChatReply::DENIED, $language, Phrases::get('denied', $language), matchedKey: $base);

            return $this->logged($user, $row ? $this->aiAnswers->label($row->question) : $base, $row->normalized ?? '', $language, $reply, null, null);
        }

        // A saved query offered while typing: run for this person, with the
        // slots the typed words carried.
        if (str_starts_with($base, SavedQueries::KEY_PREFIX)) {
            $match = $this->canUse($user) ? $this->savedQueries()->byKey($user, $key) : null;
            $reply = $match !== null ? $this->savedQueries()->replay($user, $match) : null;
            $reply ??= new ChatReply(ChatReply::DENIED, $language, Phrases::get('denied', $language), matchedKey: $base);
            $label = $match !== null ? $this->savedQueries()->labelFor($match) : $base;

            return $this->logged($user, mb_substr($label, 0, 500), $match->query->pattern ?? '', $language, $reply, null, null);
        }

        if ($this->canUse($user) && $this->allows($user, $base)) {
            $reply = $this->answerKey($user, $base, new Slots, [], $language);
        }

        $reply ??= new ChatReply(ChatReply::DENIED, $language, Phrases::get('denied', $language), matchedKey: $base);

        return $this->logged($user, mb_substr($this->label($base, $language), 0, 500), '', $language, $reply, null, null);
    }

    /**
     * Search as you type: up to five answers for what is in the box so far,
     * the last word read as half-typed unless a space follows it. Only
     * answers the person may open, and only written ones (help, menu) - a
     * data answer needs its own words.
     *
     * @return list<array{key: string, label: string}>
     */
    public function autocomplete(User $user, string $text): array
    {
        $text = mb_substr($text, 0, 300);

        if (mb_strlen(trim($text)) < 3 || ! $this->canUse($user)) {
            return [];
        }

        // Saved queries of this role with a phrasing in the language typed -
        // the only suggestions for a question not in English, since the
        // rest of the engine reads English only.
        $language = Normalizer::language($text);
        $saved = $this->isParent($user) ? [] : $this->savedQueries()->suggestions($user, $text, $language, self::AUTOCOMPLETE);

        if ($language !== Phrases::ENGLISH) {
            return array_values(array_map(fn (array $s) => ['key' => $s['key'], 'label' => $s['label']], $saved));
        }

        $finished = $text;
        $prefix = '';

        if (! preg_match('/\s$/u', $text) && preg_match('/^(.*?)(\p{L}+)$/us', $text, $m)) {
            [$finished, $prefix] = [$m[1], $m[2]];
        }

        $low = (float) config('chatbot.thresholds.low', 0.2);
        $words = app(Normalizer::class)->words($finished);
        $out = [];

        // Questions Claude answered for this role and someone marked 👍
        // come first - the way a search engine offers what people asked.
        foreach ($this->aiAnswers->suggestions($user, $words, $prefix, self::AUTOCOMPLETE) as $s) {
            $out[mb_strtolower($s['label'])] = $s;
        }

        foreach ($saved as $s) {
            $out[mb_strtolower($s['label'])] ??= ['key' => $s['key'], 'label' => $s['label']];
        }

        foreach ($this->index->complete($words, $prefix, (float) config('chatbot.thresholds.high', 0.6)) as $r) {
            if (count($out) >= self::AUTOCOMPLETE) {
                break;
            }

            if ($r['score'] < $low || ! in_array($r['type'], ['help', 'menu'], true) || ! $this->allows($user, $r['key'])) {
                continue;
            }

            $label = $this->label($r['key'], Phrases::ENGLISH);
            $out[mb_strtolower($label)] ??= ['key' => $r['key'], 'label' => $label];
        }

        return array_values(array_slice($out, 0, self::AUTOCOMPLETE));
    }

    public function feedback(User $user, int $logId, bool $helpful): void
    {
        $log = ChatLog::query()->where('user_id', $user->id)->whereKey($logId)->firstOrFail();
        $log->forceFill(['helpful' => $helpful])->save();

        // A reply from Claude, or a kept one: its own knowledge base.
        if ($this->aiAnswers->vote($log, $helpful)) {
            return;
        }

        // 👍 vouches for the pairing in the knowledge base; 👎 withdraws it.
        $helpful
            ? $this->training->rememberAnswered($log, $user)
            : $this->training->forgetAnswered($log, $user);
    }

    /**
     * The quick buttons - only those the person's role allows. `text` goes
     * back through ask().
     *
     * Which set: a parent always gets the parent questions. Staff on a page
     * with a set of its own (Students, attendance marking, the attendance
     * reports) get that page's; anywhere else, their role's (ROLE_QUICK) -
     * the everyday work of a teacher, an accountant, the office. Each button
     * still needs its ability, so a school that takes a page away from a role
     * takes the button with it.
     *
     * @return list<array{label: string, text: string}>
     */
    public function quickQuestions(User $user, ?string $routeName): array
    {
        if (! $this->canUse($user)) {
            return [];
        }

        $access = app(Access::class);

        if ($this->isParent($user)) {
            $parent = $this->parentIntents();
            $out = [];

            foreach (ParentIntents::KEYS as $key) {
                if ($access->allows($user, $parent->ability($key))) {
                    $label = $this->intents->label($key);
                    $out[] = ['label' => $label, 'text' => $label];
                }
            }

            return $out;
        }

        $route = (string) $routeName;

        $set = match (true) {
            str_starts_with($route, 'students.') || $route === 'parents.index' => self::PAGE_QUICK['students'],
            str_starts_with($route, 'attendance.') => self::PAGE_QUICK['marking'],
            str_starts_with($route, 'reports.attendance.') => self::PAGE_QUICK['reports'],
            default => self::ROLE_QUICK[self::ROLE_SETS[(string) $user->role?->code] ?? 'general'],
        };

        $out = [];

        foreach ($set as [$abilities, $question]) {
            if ($access->allowsAny($user, $abilities)) {
                $out[] = ['label' => $question, 'text' => $question];
            }
        }

        return array_slice($out, 0, 5);
    }

    // ------------------------------------------------------------ routing

    /**
     * @param  list<string>  $words  canonical words, slot words left out
     * @param  list<string>  $allWords  every canonical word
     * @param  string  $text  the question as typed - a parent's quick button is matched on it
     * @return array{0: ChatReply, 1: ?float, 2: list<string>}
     */
    private function route(User $user, Slots $slots, array $words, array $allWords, ?string $routeName, string $language, string $text = ''): array
    {
        $high = (float) config('chatbot.thresholds.high', 0.6);
        $low = (float) config('chatbot.thresholds.low', 0.3);

        $ranked = $this->index->rank($words, $routeName, $high);
        $allowed = array_values(array_filter($ranked, fn (array $r) => $this->allows($user, $r['key'])));
        $bestAllowed = $allowed[0] ?? null;

        if ($this->isParent($user)) {
            return $this->routeParent($user, $text, $slots, $allWords, $ranked, $allowed, $language);
        }

        // 1. A data question: a module topic's (fees, exams, library...) when
        // it is the more specific reading, else one of the built-in intents.
        $intent = $this->detect($allWords, $slots);
        $topic = $this->topicReply($user, false, $slots, $allWords, $text, $intent !== null, $bestAllowed !== null && $bestAllowed['score'] >= $high);

        if ($topic !== null) {
            return [$topic, self::INTENT_SCORE, $slots->nameWords];
        }

        if ($intent !== null) {
            if ($intent === 'bulk') {
                return [$this->students->bulkRefusal($language), self::INTENT_SCORE, []];
            }

            $key = 'intent:'.$intent;

            if (! $this->intents->allows($user, $key)) {
                return [new ChatReply(ChatReply::DENIED, $language, Phrases::get('denied', $language), matchedKey: $key), self::INTENT_SCORE, []];
            }

            $reply = $this->runIntent($user, $intent, $slots, $allWords, $language, $bestAllowed !== null && $bestAllowed['score'] >= $high);

            if ($reply !== null) {
                return [$reply, self::INTENT_SCORE, $slots->nameWords];
            }
        }

        // 2. A written answer, with the next best ones under it.
        if ($bestAllowed !== null && $bestAllowed['score'] >= $high) {
            $reply = $this->help->answer($user, $bestAllowed['key'], $language);

            if ($reply !== null) {
                return [$this->copy($reply, related: $this->related($allowed, $bestAllowed['key'], $low)), $bestAllowed['score'], []];
            }
        }

        $best = $ranked[0] ?? null;

        if ($best !== null && $best['score'] >= $high && ($bestAllowed === null || $best['score'] > $bestAllowed['score'] + 0.1)) {
            return [new ChatReply(ChatReply::DENIED, $language, Phrases::get('denied', $language)), $best['score'], []];
        }

        if ($bestAllowed !== null && $bestAllowed['score'] >= $low) {
            // "How do I ...": the guides first, a data answer after them.
            if (in_array('how', $allWords, true) && ! in_array('count', $allWords, true)) {
                usort($allowed, fn (array $a, array $b) => str_starts_with($a['key'], 'intent:') <=> str_starts_with($b['key'], 'intent:'));
                $bestAllowed = $allowed[0];
            }

            $choices = array_slice($allowed, 0, (int) config('chatbot.suggestions', 3));

            return [new ChatReply(
                ChatReply::SUGGESTED,
                $language,
                Phrases::get('suggested', $language),
                suggestions: array_map(fn (array $r) => ['key' => $r['key'], 'label' => $this->label($r['key'], $language)], $choices),
                matchedKey: $bestAllowed['key'],
            ), $bestAllowed['score'], []];
        }

        return [new ChatReply(ChatReply::UNANSWERED, $language, Phrases::get('unanswered', $language)), $bestAllowed['score'] ?? null, []];
    }

    /**
     * A parent's question. Only three kinds of answer exist for a parent:
     * ParentIntents (their own children), a help article (HelpAnswers shows a
     * parent only the parent ones) and a menu entry - each still under its
     * ability. A staff data question - counting the school, a class's
     * absentees, another child's record - is never run, whatever abilities
     * the parent role holds: it is answered "parent_only".
     *
     * @param  list<string>  $allWords
     * @param  list<array{key: string, score: float}>  $ranked
     * @param  list<array{key: string, score: float}>  $allowed  already through allows(), so no staff intent
     * @return array{0: ChatReply, 1: ?float, 2: list<string>}
     */
    private function routeParent(User $user, string $text, Slots $slots, array $allWords, array $ranked, array $allowed, string $language): array
    {
        $high = (float) config('chatbot.thresholds.high', 0.6);
        $low = (float) config('chatbot.thresholds.low', 0.3);
        $bestAllowed = $allowed[0] ?? null;
        $strongArticle = $bestAllowed !== null && $bestAllowed['score'] >= $high;
        $howTo = in_array('how', $allWords, true);

        // 1. One of the parent questions - unless it is a "how do I" that a
        // parent article answers well ("homework kaise dekhein"). A module
        // topic's parent question (results, timetable, library...) first when
        // it is the more specific reading.
        $key = $this->parentIntentFor($text, $allWords);
        $topic = $this->topicReply($user, true, $slots, $allWords, $text, $key !== null, $strongArticle);

        if ($topic !== null) {
            return [$topic, self::INTENT_SCORE, []];
        }

        if ($key !== null && ! ($howTo && $strongArticle)) {
            if (! app(Access::class)->allows($user, $this->parentIntents()->ability($key))) {
                return [new ChatReply(ChatReply::DENIED, $language, Phrases::get('denied', $language), matchedKey: $key), self::INTENT_SCORE, []];
            }

            $reply = $this->parentIntents()->answer($user, $key, $slots, $language);

            if ($reply !== null) {
                return [$reply, self::INTENT_SCORE, []];
            }
        }

        // 2. A written answer for parents, or where a screen is.
        if ($strongArticle) {
            $reply = $this->help->answer($user, $bestAllowed['key'], $language);

            if ($reply !== null) {
                return [$this->copy($reply, related: $this->related($allowed, $bestAllowed['key'], $low)), $bestAllowed['score'], []];
            }
        }

        // 3. A staff question: say plainly what the assistant does for a
        // parent - never "not in your role", which hints the data exists.
        $best = $ranked[0] ?? null;
        $staffData = $this->detect($allWords, clone $slots) !== null || $this->data->detect(false, $allWords, $text) !== null;
        $staffMatch = $best !== null && $best['score'] >= $high && ($bestAllowed === null || $best['score'] > $bestAllowed['score'] + 0.1);

        if ($staffData || $staffMatch) {
            return [new ChatReply(ChatReply::DENIED, $language, Phrases::get('parent_only', $language)), $staffMatch ? $best['score'] : self::INTENT_SCORE, []];
        }

        if ($bestAllowed !== null && $bestAllowed['score'] >= $low) {
            $choices = array_slice($allowed, 0, (int) config('chatbot.suggestions', 3));

            return [new ChatReply(
                ChatReply::SUGGESTED,
                $language,
                Phrases::get('suggested', $language),
                suggestions: array_map(fn (array $r) => ['key' => $r['key'], 'label' => $this->label($r['key'], $language)], $choices),
                matchedKey: $bestAllowed['key'],
            ), $bestAllowed['score'], []];
        }

        return [new ChatReply(ChatReply::UNANSWERED, $language, Phrases::get('unanswered', $language)), $bestAllowed['score'] ?? null, []];
    }

    /**
     * Which parent question this is: the exact text of a quick button, or
     * the ParentIntents key whose trigger words the question holds most of -
     * matched against the words as typed (romanised) and as canonical words,
     * so "hajiri", "हाजिरी" and "attendance" all count.
     *
     * @param  list<string>  $allWords  canonical words
     */
    private function parentIntentFor(string $text, array $allWords): ?string
    {
        $catalogue = ParentIntents::catalogue();
        $plain = fn (string $t) => trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', mb_strtolower($t))));
        $typed = $plain($text);
        $roman = ' '.$plain(app(Normalizer::class)->roman($text)).' ';
        $best = null;
        $bestCount = 0;

        foreach (ParentIntents::KEYS as $key) {
            $entry = $catalogue[$key] ?? $catalogue[substr($key, 7)] ?? null;

            if ($entry === null) {
                continue;
            }

            if ($typed !== '' && $typed === $plain((string) $entry['en'])) {
                return $key;
            }

            $count = 0;

            foreach ($entry['words'] as $word) {
                $word = $plain((string) $word);

                if ($word !== '' && (str_contains($roman, ' '.$word.' ') || in_array($word, $allWords, true))) {
                    $count++;
                }
            }

            if ($count > $bestCount) {
                [$best, $bestCount] = [$key, $count];
            }
        }

        return $best;
    }

    /**
     * A module topic's answer (Data/Topics), when the question is one of
     * theirs: never a "how do I" (the help articles answer those), and when a
     * built-in intent or a strong article also fits, only a question naming
     * two or more of the topic's word groups wins over it. Understood but
     * outside the role: "not part of your role".
     *
     * @param  list<string>  $allWords
     */
    private function topicReply(User $user, bool $isParent, Slots $slots, array $allWords, string $text, bool $otherFits, bool $articleIsStrong): ?ChatReply
    {
        if (in_array('how', $allWords, true) && ! in_array('count', $allWords, true)) {
            return null;
        }

        $found = $this->data->detect($isParent, $allWords, $text);

        if ($found === null || ($found['groups'] < 2 && ($otherFits || $articleIsStrong))) {
            return null;
        }

        return $this->data->answer(new Ask($user, $isParent, $found['name'], $slots, [], $allWords, $text));
    }

    /**
     * Which data question this is, from its words and slots - or null for a
     * "how do I" question, which the help articles answer.
     *
     * @param  list<string>  $words
     */
    private function detect(array $words, Slots $slots): ?string
    {
        $has = fn (string $w) => in_array($w, $words, true);
        $named = $slots->nameWords !== [] || $slots->studentId !== null;

        if ($has('how') && ! $has('count')) {
            return null;
        }

        // "Female gender wale students kitne hain": a count of girls, not
        // the gender field of a student - the word "gender" is only the topic.
        if ($slots->gender !== null && $has('count') && ! $named) {
            return 'student_count';
        }

        $fields = $slots->fields;

        if ($has('class') && $slots->class === null && $named) {
            $fields[] = 'class';
        }

        // "Admission" alone reads as the action ("new admission"). Said of a
        // named child - "Aadrika ka admission kab hua" - it asks when.
        if ($named && $has('admission') && $fields === []) {
            $fields[] = 'admissiondate';
        }

        $sensitive = array_intersect($fields, ['phone', 'address', 'aadhaar', 'rollno', 'admissionno', 'father', 'mother', 'guardian']);

        if ($has('all') && $sensitive !== [] && ! $has('attendance')) {
            return 'bulk';
        }

        // "Who is 889909", or the number alone: whose admission number it is.
        if ($slots->numbers !== [] && array_diff($words, $slots->numbers, ['who', 'student']) === []) {
            return 'student_info';
        }

        // "Roll number badalna" is a how-to about roll numbers, not a
        // request for one child's - no name and an action word.
        $acting = $has('edit') || $has('add') || $has('remove') || $has('export') || $has('find') || $has('renumber');

        if ($fields !== [] && ! $has('attendance') && ($named || ! $acting)) {
            $slots->fields = array_values(array_unique($fields));

            return 'student_info';
        }

        if (! $has('staff') && ($has('report') || ($has('below') && ($has('attendance') || $has('list') || $has('percent') || $slots->below !== null)))) {
            return 'open_report';
        }

        if ($has('attendance') && $named) {
            return 'student_attendance';
        }

        if ($has('absent')) {
            return 'absentees_today';
        }

        if ($has('attendance') && ($slots->class !== null || $slots->date !== null)) {
            return 'section_attendance';
        }

        if ($has('count') && ($has('student') || $slots->class !== null)) {
            return 'student_count';
        }

        return null;
    }

    /** @param  list<string>  $words */
    /** @param  array<string, string>  $params  a picked choice's key params, for a data topic */
    private function runIntent(User $user, string $intent, Slots $slots, array $words, string $language, bool $articleIsStrong, array $params = []): ?ChatReply
    {
        if ($slots->unknownClass) {
            return new ChatReply(ChatReply::CLARIFY, $language, Phrases::get('unknown_class', $language), matchedKey: 'intent:'.$intent);
        }

        return match ($intent) {
            'absentees_today' => $this->attendance->absentees($user, $slots, $language),
            'section_attendance' => $this->attendance->sectionDay($user, $slots, $language),
            'student_count' => $this->students->count($user, $slots, $language),
            'open_report' => $this->report->answer($user, $slots, $words, $language),
            'student_attendance', 'student_info' => $this->withStudent($user, $intent, $slots, $language, $articleIsStrong),
            default => $this->data->answer(new Ask($user, $this->isParent($user), $intent, $slots, $params, $words, $this->question)),
        };
    }

    /**
     * Resolve the student a question names, inside the person's scope, then
     * answer. Two matches: ask which. None: say so - or, when a help article
     * fits the question clearly, let it answer instead (null).
     */
    private function withStudent(User $user, string $intent, Slots $slots, string $language, bool $articleIsStrong): ?ChatReply
    {
        $key = 'intent:'.$intent;

        if ($slots->studentId !== null) {
            $student = $this->finder->allowed($user, $slots->studentId);

            if ($student === null) {
                return new ChatReply(ChatReply::DENIED, $language, Phrases::get('denied', $language), matchedKey: $key);
            }

            return $this->forStudent($user, $intent, $student, $slots, $language);
        }

        // An admission number typed - "889909 whose admission number is
        // this" - names the student exactly. Asking for the admission number
        // of a number already known means "who is it": the usual details.
        $numbered = $this->finder->byNumber($user, $slots->numbers);

        if ($numbered->count() === 1) {
            if ($intent === 'student_info' && array_diff($slots->fields, ['admissionno']) === []) {
                $slots->fields = [];
            }

            return $this->forStudent($user, $intent, $numbered->first(), $slots, $language);
        }

        if ($slots->nameWords === []) {
            return new ChatReply(ChatReply::CLARIFY, $language, Phrases::get('which_student_none', $language), matchedKey: $key);
        }

        $found = $this->finder->find($user, [...$slots->nameWords, ...$slots->maybeNameWords], $slots->class?->id, $slots->section?->id);
        /** @var Collection<int, Student> $students */
        $students = $found['students'];

        if ($students->isEmpty()) {
            if ($articleIsStrong) {
                return null;
            }

            return new ChatReply(ChatReply::CLARIFY, $language, Phrases::get('student_not_found', $language, [
                'name' => implode(' ', $slots->nameWords),
            ]), matchedKey: $key);
        }

        $slots->nameWords = $found['matched'];

        if ($students->count() > 1) {
            $params = array_filter([
                'month' => $slots->month ? sprintf('%04d-%02d', $slots->month[0], $slots->month[1]) : null,
                'date' => $slots->date?->toDateString(),
                'fields' => $slots->fields !== [] ? implode(',', $slots->fields) : null,
            ]);

            return new ChatReply(
                ChatReply::CLARIFY,
                $language,
                Phrases::get('which_student', $language, ['name' => implode(' ', $found['matched'])]),
                suggestions: $students->take(8)->map(fn (Student $s) => [
                    'key' => $key.'?'.http_build_query(['student' => $s->id] + $params),
                    'label' => $this->finder->label($s),
                ])->values()->all(),
                matchedKey: $key,
            );
        }

        return $this->forStudent($user, $intent, $students->first(), $slots, $language);
    }

    private function forStudent(User $user, string $intent, Student $student, Slots $slots, string $language): ChatReply
    {
        $this->conversation->noteStudent($student->id);

        return $intent === 'student_attendance'
            ? $this->attendance->student($user, $student, $slots, $language)
            : $this->students->info($user, $student, $slots->fields, $language);
    }

    /**
     * Answer one key - an article, a menu entry or an intent - for a picked
     * suggestion or a learned paraphrase. Null when the person may not have it.
     *
     * @param  list<string>  $words
     */
    private function answerKey(User $user, string $key, Slots $slots, array $words, string $language, array $params = []): ?ChatReply
    {
        if (! $this->allows($user, $key)) {
            return null;
        }

        if (in_array($key, ParentIntents::KEYS, true)) {
            return $this->parentIntents()->answer($user, $key, $slots, $language);
        }

        if (str_starts_with($key, 'intent:')) {
            $name = $this->intents->name($key);

            return $this->runIntent($user, $name, $slots, $words, $language, false, $params);
        }

        return $this->help->answer($user, $key, $language);
    }

    /**
     * A way of asking the bot has learned (an approved KbQuestion) answers
     * straight away - still only if the person may have that answer, and a
     * data answer is still worked out fresh from this question's own slots.
     *
     * @param  list<array{raw: string, word: ?string, known: bool, fuzzy: bool}>  $tokens
     * @param  array<int, string>  $used
     * @param  list<string>  $words
     */
    private function learned(User $user, array $tokens, array $used, Slots $slots, array $words, string $language, bool $orDenied = false): ?ChatReply
    {
        // A row an AI taught or a pack brought in is stored with the names
        // that were in the question as {student}: lookupForms() tries each
        // way the name candidates could have been hidden.
        $forms = array_values(array_unique(array_filter([
            $this->shape->fromTokens($tokens, $used, []),
            $this->shape->fromTokens($tokens, $used, $slots->nameWords),
            ...$this->trainer->lookupForms($tokens, $used, $slots),
        ])));

        if ($forms === []) {
            return null;
        }

        $keys = KbQuestion::query()
            ->where('status', KbQuestion::APPROVED)
            ->whereIn('normalized', $forms)
            ->orderByDesc('confirm_count')
            ->pluck('answer_key');

        $denied = null;

        foreach ($keys as $key) {
            $reply = $this->answerKey($user, (string) $key, $slots, $words, $language);

            if ($reply !== null && $reply->outcome !== ChatReply::DENIED) {
                return $reply;
            }

            $denied ??= new ChatReply(ChatReply::DENIED, $language, Phrases::get('denied', $language), matchedKey: (string) $key);
        }

        // Just learned, but outside this person's role: say so rather than "unknown".
        return $orDenied ? $denied : null;
    }

    /**
     * Whether this person may have this answer at all. A parent reaches the
     * parent intents and never a staff one; staff the other way round - a
     * learned row or a crafted key cannot cross over.
     */
    private function allows(User $user, string $key): bool
    {
        $base = explode('?', $key, 2)[0];

        if (in_array($base, ParentIntents::KEYS, true)) {
            return $this->isParent($user) && app(Access::class)->allows($user, $this->parentIntents()->ability($base));
        }

        if (str_starts_with($key, 'intent:')) {
            return $this->intents->allows($user, $key, $this->isParent($user));
        }

        return $this->help->allows($user, $key);
    }

    /**
     * Resolved when first needed, not injected: a staff question never
     * needs it.
     */
    private function parentIntents(): ParentIntents
    {
        return app(ParentIntents::class);
    }

    private function label(string $key, string $language): string
    {
        if (str_starts_with($key, 'intent:')) {
            return $this->intents->label($key);
        }

        if (str_starts_with($key, 'menu:')) {
            $entry = $this->help->menuEntry($key);

            return $entry ? $entry['path'] : $key;
        }

        return app(HelpLibrary::class)->find($key)['title'] ?? $key;
    }

    // ------------------------------------------------------------ plumbing

    /**
     * @param  list<array{raw: string, word: ?string, known: bool, fuzzy: bool}>  $tokens
     * @param  array<int, string>  $used
     * @return list<string>
     */
    private function words(array $tokens, array $used): array
    {
        $words = [];

        foreach ($tokens as $i => $t) {
            if (! isset($used[$i]) && $t['word'] !== null) {
                $words[] = $t['word'];
            }
        }

        return $words;
    }

    /** @return array{0: string, 1: array<string, string>} */
    private function splitKey(string $key): array
    {
        [$base, $query] = array_pad(explode('?', $key, 2), 2, '');
        parse_str($query, $params);

        return [$base, array_map('strval', array_filter($params, 'is_scalar'))];
    }

    private function logged(User $user, string $text, string $normalized, string $language, ChatReply $reply, ?float $score, ?string $routeName): ChatReply
    {
        // Only the question and what it matched - never the answer's text.
        $log = ChatLog::create([
            'school_id' => $this->context->schoolId(),
            'user_id' => $user->id,
            'text' => $text,
            'normalized' => $normalized,
            'language' => $language,
            'outcome' => $reply->outcome,
            'matched_key' => $reply->matchedKey ? mb_substr(explode('?', $reply->matchedKey, 2)[0], 0, 160) : null,
            'score' => $score,
            'route' => $routeName ? mb_substr($routeName, 0, 120) : null,
        ]);

        return $this->withLog($reply, (int) $log->id);
    }

    private function withLog(ChatReply $reply, int $logId): ChatReply
    {
        return $this->copy($reply, logId: $logId);
    }

    /** @param  ?list<array{key: string, label: string}>  $related */
    private function copy(ChatReply $reply, ?int $logId = null, ?array $related = null, ?string $correctedTo = null): ChatReply
    {
        return new ChatReply(
            $reply->outcome,
            $reply->language,
            $reply->text,
            $reply->steps,
            $reply->links,
            $reply->suggestions,
            $reply->matchedKey,
            $logId ?? $reply->logId,
            $reply->tips,
            $related ?? $reply->related,
            $correctedTo ?? $reply->correctedTo,
            table: $reply->table,
        );
    }

    /**
     * The other written answers that match, under a sure one - like the
     * results below a search engine's first hit. Help articles and menu
     * entries only: a data answer needs its own words (a name, a class).
     *
     * @param  list<array{key: string, type: string, score: float}>  $allowed
     * @return list<array{key: string, label: string}>
     */
    private function related(array $allowed, string $answered, float $low): array
    {
        $out = [];

        foreach ($allowed as $r) {
            if ($r['key'] !== $answered && $r['score'] >= $low && in_array($r['type'], ['help', 'menu'], true)) {
                $out[] = ['key' => $r['key'], 'label' => $this->label($r['key'], Phrases::ENGLISH)];
            }

            if (count($out) === self::RELATED) {
                break;
            }
        }

        return $out;
    }

    /**
     * The question with the engine's spelling fixes in it, or null when
     * nothing was respelt.
     *
     * @param  list<array{raw: string, word: ?string, known: bool, fuzzy: bool, corrected?: string}>  $tokens
     */
    private function correctedText(array $tokens): ?string
    {
        if (! in_array(true, array_column($tokens, 'fuzzy'), true)) {
            return null;
        }

        return implode(' ', array_map(function (array $t) {
            if (isset($t['corrected'])) {
                return $t['corrected'];
            }

            // A typed date is one token by now ("dt20260912").
            return preg_match('/^dt(\d{4})(\d{2})(\d{2})$/', $t['raw'], $m) ? $m[3].'/'.$m[2].'/'.$m[1] : $t['raw'];
        }, $tokens));
    }
}
