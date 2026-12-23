<?php

namespace App\Services\Chatbot;

use App\Models\ChatbotAiCall;
use App\Models\ChatbotQueryReject;
use App\Models\ChatLog;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Chatbot\Saved\SavedQueries;
use App\Support\Imports\Sheet;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Reports -> Chatbot usage: who asks the chatbot how much, and how often it
 * could answer them (owner, 2026-10-05).
 *
 * One query per question: chat_logs grouped by person for the range, the AI
 * calls grouped by person the same way, joined to the person and their role -
 * never a query per row. The screen, its drawer and the spreadsheet all read
 * from here, so a figure means the same in each.
 *
 * The range is India days: "1 to 5 October" is 1 October 00:00 IST up to
 * 6 October 00:00 IST, compared against created_at, which is stored on the
 * same clock - IST, the app's timezone (no UTC anywhere, owner 2026-11-17).
 *
 * Outcomes are counted into four columns. "clarify" - the chatbot asked back
 * which student or class was meant - goes with "suggested" under
 * "Did you mean": both are the chatbot asking the person to choose.
 */
class ChatbotUsageReportService
{
    /** The timezone the school's days are counted in. */
    public const TIMEZONE = 'Asia/Kolkata';

    /** The columns the table can be sorted by, each to its SQL expression. */
    public const SORTS = [
        'name' => 'users.name',
        'questions' => 'c.questions',
        'answered' => 'c.answered',
        'suggested' => 'c.suggested',
        'unanswered' => 'c.unanswered',
        'denied' => 'c.denied',
        'helpful' => 'c.helpful_up',
        'unhelpful' => 'c.helpful_down',
        'ai_calls' => 'ai_calls',
        'last_used' => 'c.last_used',
    ];

    /** How many of a person's questions the drawer lists. */
    public const RECENT = 20;

    /**
     * What a count on the screen can be opened as: the questions behind it
     * ("questions" is every outcome), the votes, or the AI calls.
     */
    public const LISTS = ['questions', 'answered', 'suggested', 'unanswered', 'denied', 'helpful', 'unhelpful', 'ai_calls'];

    /** How many lines a list in the drawer shows a page. */
    public const LIST_PAGE = 25;

    /**
     * The matched_key a saved query's reply is logged with
     * (Saved\SavedQueries::replay), so "answered without Claude from a saved
     * query" can be counted from chat_logs.
     */
    public const SAVED_QUERY_KEY = SavedQueries::KEY_PREFIX;

    /** How many reject reasons the breakdown lists; the rest are one line. */
    public const TOP_REASONS = 8;

    /** @var array<string, string> matched key => its label, for this request */
    private array $labels = [];

    public function __construct(
        private readonly HelpLibrary $library,
        private readonly HelpAnswers $help,
        private readonly IntentCatalogue $intents,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * One row per person who asked at least one question in the range.
     *
     * @param  array{from: string, to: string, role_id?: ?int, search?: ?string, sort?: ?string, dir?: ?string}  $filters
     */
    public function query(array $filters): QueryBuilder
    {
        [$start, $end] = $this->bounds($filters);

        $sort = self::SORTS[$filters['sort'] ?? ''] ?? self::SORTS['questions'];
        $dir = ($filters['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        $query = $this->people($filters)
            ->joinSub($this->questionsByPerson($start, $end), 'c', 'c.user_id', '=', 'users.id')
            ->leftJoinSub($this->aiCallsByPerson($start, $end), 'ai', 'ai.user_id', '=', 'users.id')
            ->select([
                'users.id as user_id',
                'users.name',
                'roles.name as role_name',
                'c.questions', 'c.answered', 'c.suggested', 'c.unanswered', 'c.denied',
                'c.helpful_up', 'c.helpful_down', 'c.last_used',
            ])
            ->selectRaw('COALESCE(ai.calls, 0) as ai_calls')
            ->selectRaw('COALESCE(ai.tokens_in, 0) as tokens_in')
            ->selectRaw('COALESCE(ai.tokens_out, 0) as tokens_out')
            ->orderBy($sort, $dir);

        // A tie is broken the same way every time, so a page never repeats a row.
        if ($sort !== 'users.name') {
            $query->orderBy('users.name');
        }

        return $query->orderBy('users.id');
    }

    /**
     * The figures over the whole range, for the tiles above the table - every
     * person the filters let in, not the page on screen.
     *
     * @param  array{from: string, to: string, role_id?: ?int, search?: ?string}  $filters
     * @return array{questions: int, people: int, answered: int, answered_percent: int, suggested: int, unanswered: int, denied: int, helpful_up: int, helpful_down: int, ai_calls: int, tokens_in: int, tokens_out: int}
     */
    public function summary(array $filters): array
    {
        [$start, $end] = $this->bounds($filters);

        $questions = $this->people($filters)
            ->joinSub($this->questionsByPerson($start, $end), 'c', 'c.user_id', '=', 'users.id')
            ->selectRaw('COUNT(*) as people, COALESCE(SUM(c.questions), 0) as questions, COALESCE(SUM(c.answered), 0) as answered')
            ->selectRaw('COALESCE(SUM(c.suggested), 0) as suggested, COALESCE(SUM(c.unanswered), 0) as unanswered, COALESCE(SUM(c.denied), 0) as denied')
            ->selectRaw('COALESCE(SUM(c.helpful_up), 0) as helpful_up, COALESCE(SUM(c.helpful_down), 0) as helpful_down')
            ->first();

        $ai = $this->people($filters)
            ->joinSub($this->aiCallsByPerson($start, $end), 'ai', 'ai.user_id', '=', 'users.id')
            ->selectRaw('COALESCE(SUM(ai.calls), 0) as calls, COALESCE(SUM(ai.tokens_in), 0) as tokens_in, COALESCE(SUM(ai.tokens_out), 0) as tokens_out')
            ->first();

        $total = (int) ($questions->questions ?? 0);
        $answered = (int) ($questions->answered ?? 0);

        return [
            'questions' => $total,
            'people' => (int) ($questions->people ?? 0),
            'answered' => $answered,
            'answered_percent' => $total > 0 ? (int) round($answered / $total * 100) : 0,
            'suggested' => (int) ($questions->suggested ?? 0),
            'unanswered' => (int) ($questions->unanswered ?? 0),
            'denied' => (int) ($questions->denied ?? 0),
            'helpful_up' => (int) ($questions->helpful_up ?? 0),
            'helpful_down' => (int) ($questions->helpful_down ?? 0),
            'ai_calls' => (int) ($ai->calls ?? 0),
            'tokens_in' => (int) ($ai->tokens_in ?? 0),
            'tokens_out' => (int) ($ai->tokens_out ?? 0),
        ];
    }

    /**
     * Where the answers came from, why Claude's queries were refused, and the
     * languages questions were asked in (chatbot-rag-plan.md §10) - for the
     * same people and range as the tiles.
     *
     * Saved-query answers are chat_logs rows matched to a saved query (no
     * Claude); Claude's are chatbot_ai_calls by kind - 'answer' (a reply,
     * fixed tools), 'query' (a safe query it wrote) and 'phrases' (Make
     * phrases on Bot training, not a question). A refused query keeps only
     * its reason (chatbot_query_rejects), never its SQL.
     *
     * @param  array{from: string, to: string, role_id?: ?int, search?: ?string}  $filters
     * @return array{saved: int, claude_answer: int, claude_query: int, claude_phrases: int, rejects: list<array{reason: string, count: int}>, rejects_total: int, languages: list<array{language: string, questions: int, claude: int}>}
     */
    public function sources(array $filters): array
    {
        [$start, $end] = $this->bounds($filters);
        $people = $this->personIds($filters);

        $saved = ChatLog::query()
            ->whereIn('user_id', $people)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->where('matched_key', 'like', self::SAVED_QUERY_KEY.'%')
            ->where('outcome', 'answered')
            ->count();

        $kinds = ChatbotAiCall::query()
            ->whereIn('user_id', $this->personIds($filters))
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->groupBy('kind')
            ->selectRaw('kind, COUNT(*) as n')
            ->toBase()
            ->pluck('n', 'kind')
            ->map(fn ($n) => (int) $n)
            ->all();

        $rejects = ChatbotQueryReject::query()
            ->leftJoin('chat_logs', 'chat_logs.id', '=', 'chatbot_query_rejects.chat_log_id')
            ->where('chatbot_query_rejects.created_at', '>=', $start)
            ->where('chatbot_query_rejects.created_at', '<', $end)
            ->when($this->filtersPeople($filters), fn (Builder $q) => $q->whereIn('chat_logs.user_id', $this->personIds($filters)))
            ->groupBy('chatbot_query_rejects.reason')
            ->selectRaw('chatbot_query_rejects.reason as reason, COUNT(*) as n')
            ->orderByDesc('n')
            ->orderBy('reason')
            ->toBase()
            ->get();

        $top = $rejects->take(self::TOP_REASONS)
            ->map(fn ($r) => ['reason' => (string) $r->reason, 'count' => (int) $r->n])
            ->values()
            ->all();
        $rest = (int) $rejects->slice(self::TOP_REASONS)->sum('n');

        if ($rest > 0) {
            $top[] = ['reason' => __('Other reasons'), 'count' => $rest];
        }

        $questions = ChatLog::query()
            ->whereIn('user_id', $this->personIds($filters))
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->groupBy('language')
            ->selectRaw('language, COUNT(*) as n')
            ->toBase()
            ->pluck('n', 'language')
            ->all();

        $claude = ChatbotAiCall::query()
            ->whereIn('user_id', $this->personIds($filters))
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->where('kind', '<>', 'phrases')
            ->groupBy('language')
            ->selectRaw('language, COUNT(*) as n')
            ->toBase()
            ->pluck('n', 'language')
            ->all();

        $languages = [];

        foreach (array_unique(array_merge(array_keys($questions), array_keys($claude))) as $code) {
            $languages[] = [
                'language' => (string) ($code ?: 'en'),
                'questions' => (int) ($questions[$code] ?? 0),
                'claude' => (int) ($claude[$code] ?? 0),
            ];
        }

        usort($languages, fn ($a, $b) => [$b['questions'], $b['claude'], $a['language']] <=> [$a['questions'], $a['claude'], $b['language']]);

        return [
            'saved' => $saved,
            'claude_answer' => $kinds['answer'] ?? 0,
            'claude_query' => $kinds['query'] ?? 0,
            'claude_phrases' => $kinds['phrases'] ?? 0,
            'rejects' => $top,
            'rejects_total' => (int) $rejects->sum('n'),
            'languages' => $languages,
        ];
    }

    /**
     * One person over the range, for the drawer: their row, their questions a
     * day, and their latest questions. Null when they asked nothing in it, or
     * are not somebody the filters let in.
     *
     * @param  array{from: string, to: string, role_id?: ?int, search?: ?string}  $filters
     * @return array{row: array<string, mixed>, days: list<array{date: CarbonImmutable, count: int}>, recent: list<array{text: string, outcome: string, helpful: ?bool, at: CarbonImmutable}>}|null
     */
    public function person(int $userId, array $filters): ?array
    {
        $found = $this->query($filters)->where('users.id', $userId)->first();

        if ($found === null) {
            return null;
        }

        [$start, $end] = $this->bounds($filters);

        // Counted by India day in PHP rather than with CONVERT_TZ, which needs
        // the timezone tables MySQL often ships without. One person's month is
        // a few hundred timestamps at most.
        $days = ChatLog::query()
            ->where('user_id', $userId)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->pluck('created_at')
            ->countBy(fn ($at) => CarbonImmutable::parse($at)->timezone(self::TIMEZONE)->format('Y-m-d'))
            ->sortKeys()
            ->map(fn (int $count, string $day) => ['date' => CarbonImmutable::parse($day, self::TIMEZONE), 'count' => $count])
            ->values()
            ->all();

        $recent = ChatLog::query()
            ->where('user_id', $userId)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::RECENT)
            ->get(['text', 'outcome', 'helpful', 'created_at'])
            ->map(fn (ChatLog $log) => [
                'text' => (string) $log->text,
                'outcome' => (string) $log->outcome,
                'helpful' => $log->helpful,
                'at' => CarbonImmutable::parse($log->created_at)->timezone(self::TIMEZONE),
            ])
            ->all();

        return ['row' => $this->row($found), 'days' => $days, 'recent' => $recent];
    }

    /**
     * A query row read the one way the screen and the spreadsheet share.
     *
     * @return array{user_id: int, name: string, role: string, questions: int, answered: int, suggested: int, unanswered: int, denied: int, helpful_up: int, helpful_down: int, ai_calls: int, tokens_in: int, tokens_out: int, last_used: ?CarbonImmutable}
     */
    public function row(object $row): array
    {
        return [
            'user_id' => (int) $row->user_id,
            'name' => (string) $row->name,
            'role' => (string) ($row->role_name ?? ''),
            'questions' => (int) $row->questions,
            'answered' => (int) $row->answered,
            'suggested' => (int) $row->suggested,
            'unanswered' => (int) $row->unanswered,
            'denied' => (int) $row->denied,
            'helpful_up' => (int) $row->helpful_up,
            'helpful_down' => (int) $row->helpful_down,
            'ai_calls' => (int) $row->ai_calls,
            'tokens_in' => (int) $row->tokens_in,
            'tokens_out' => (int) $row->tokens_out,
            'last_used' => $row->last_used ? CarbonImmutable::parse($row->last_used, self::TIMEZONE) : null,
        ];
    }

    /**
     * Every row for the filters, as a spreadsheet.
     *
     * @param  array{from: string, to: string, role_id?: ?int, search?: ?string, sort?: ?string, dir?: ?string}  $filters
     */
    public function download(array $filters, string $fileName): StreamedResponse
    {
        return Sheet::download($fileName, __('Chatbot usage'), $this->headings(), $this->rows($filters), letterhead: true);
    }

    /** @return list<string> */
    public function headings(): array
    {
        return [
            __('Person'), __('Role'), __('Questions'), __('Answered'), __('Did you mean'),
            __('Not answered'), __('Not in role'), __('Helpful'), __('Not helpful'),
            __('AI calls'), __('Tokens in'), __('Tokens out'), __('Last used'),
        ];
    }

    /**
     * @param  array{from: string, to: string, role_id?: ?int, search?: ?string, sort?: ?string, dir?: ?string}  $filters
     * @return Generator<int, list<string|int|null>>
     */
    public function rows(array $filters): Generator
    {
        foreach ($this->query($filters)->cursor() as $found) {
            $row = $this->row($found);

            yield [
                $row['name'], $row['role'], $row['questions'], $row['answered'], $row['suggested'],
                $row['unanswered'], $row['denied'], $row['helpful_up'], $row['helpful_down'],
                $row['ai_calls'], $row['tokens_in'], $row['tokens_out'],
                $row['last_used']?->format('d/m/Y H:i'),
            ];
        }
    }

    /**
     * The questions behind a count, newest first: every person the filters let
     * in, or one. $kind is one of LISTS other than ai_calls.
     *
     * @param  array{from: string, to: string, role_id?: ?int, search?: ?string}  $filters
     * @return Builder<ChatLog>
     */
    public function questionList(array $filters, string $kind, ?int $userId = null): Builder
    {
        [$start, $end] = $this->bounds($filters);

        $query = ChatLog::query()
            ->join('users', 'users.id', '=', 'chat_logs.user_id')
            ->whereIn('chat_logs.user_id', $this->personIds($filters))
            ->where('chat_logs.created_at', '>=', $start)
            ->where('chat_logs.created_at', '<', $end)
            ->when($userId, fn (Builder $q, int $id) => $q->where('chat_logs.user_id', $id))
            ->select([
                'chat_logs.id', 'chat_logs.user_id', 'chat_logs.text', 'chat_logs.outcome',
                'chat_logs.matched_key', 'chat_logs.helpful', 'chat_logs.created_at', 'users.name as person',
            ])
            ->orderByDesc('chat_logs.created_at')
            ->orderByDesc('chat_logs.id');

        match ($kind) {
            'answered', 'unanswered', 'denied' => $query->where('chat_logs.outcome', $kind),
            // As the table counts it: an ask-back sits with "Did you mean".
            'suggested' => $query->whereIn('chat_logs.outcome', ['suggested', 'clarify']),
            'helpful' => $query->where('chat_logs.helpful', true),
            'unhelpful' => $query->where('chat_logs.helpful', false),
            default => null,
        };

        return $query;
    }

    /**
     * A question-list line read for the drawer. Never an answer: none is kept.
     *
     * @return array{id: int, person: string, text: string, outcome: string, matched: ?string, helpful: ?bool, at: CarbonImmutable}
     */
    public function questionLine(ChatLog $log): array
    {
        $key = $log->matched_key ? (string) $log->matched_key : null;

        return [
            'id' => (int) $log->id,
            'person' => (string) $log->getAttribute('person'),
            'text' => (string) $log->text,
            'outcome' => (string) $log->outcome,
            'matched' => $key !== null ? $this->answerLabel($key) : null,
            'helpful' => $log->helpful,
            'at' => CarbonImmutable::parse($log->created_at)->timezone(self::TIMEZONE),
        ];
    }

    /**
     * Remove one question: soft-deleted and kept (commit 804b181). It leaves
     * every count here and the Bot training queue. The log line says how
     * many and where, never the question's text.
     */
    public function removeQuestion(int $logId): void
    {
        DB::transaction(function () use ($logId) {
            $log = ChatLog::query()->lockForUpdate()->findOrFail($logId);
            $log->delete();

            $this->activity->log(
                'chatbot.question_removed',
                'Removed 1 chatbot question on Chatbot usage',
                subjectLabel: 'Chatbot question #'.$log->id,
            );
        });
    }

    /**
     * Remove every question in a list - exactly the rows questionList() shows
     * for the same filters, kind and person - in one transaction, a chunk of
     * ids at a time. Returns how many went.
     *
     * @param  array{from: string, to: string, role_id?: ?int, search?: ?string}  $filters
     */
    public function removeList(array $filters, string $kind, ?int $userId, string $description): int
    {
        return DB::transaction(function () use ($filters, $kind, $userId, $description) {
            $ids = $this->questionList($filters, $kind, $userId)->pluck('chat_logs.id')->all();

            foreach (array_chunk($ids, 500) as $chunk) {
                ChatLog::query()->whereKey($chunk)->delete();
            }

            if ($ids !== []) {
                $this->activity->log(
                    'chatbot.questions_removed',
                    sprintf('Removed %d chatbot questions on Chatbot usage: %s', count($ids), $description),
                    subjectLabel: mb_substr($description, 0, 160),
                );
            }

            return count($ids);
        });
    }

    /**
     * The AI calls behind a count, newest first. The question's shape, never
     * its text, and never a key: chatbot_ai_calls holds none to show.
     *
     * @param  array{from: string, to: string, role_id?: ?int, search?: ?string}  $filters
     * @return Builder<ChatbotAiCall>
     */
    public function aiCallList(array $filters, ?int $userId = null): Builder
    {
        [$start, $end] = $this->bounds($filters);

        return ChatbotAiCall::query()
            ->join('users', 'users.id', '=', 'chatbot_ai_calls.user_id')
            ->whereIn('chatbot_ai_calls.user_id', $this->personIds($filters))
            ->where('chatbot_ai_calls.created_at', '>=', $start)
            ->where('chatbot_ai_calls.created_at', '<', $end)
            ->when($userId, fn (Builder $q, int $id) => $q->where('chatbot_ai_calls.user_id', $id))
            ->select([
                'chatbot_ai_calls.id', 'chatbot_ai_calls.provider', 'chatbot_ai_calls.shape', 'chatbot_ai_calls.answer_key',
                'chatbot_ai_calls.ok', 'chatbot_ai_calls.error', 'chatbot_ai_calls.input_tokens', 'chatbot_ai_calls.output_tokens',
                'chatbot_ai_calls.created_at', 'users.name as person',
            ])
            ->orderByDesc('chatbot_ai_calls.created_at')
            ->orderByDesc('chatbot_ai_calls.id');
    }

    /** @return array{id: int, person: string, provider: string, shape: string, answer: ?string, ok: bool, error: ?string, tokens_in: int, tokens_out: int, at: CarbonImmutable} */
    public function aiCallLine(ChatbotAiCall $call): array
    {
        $key = $call->answer_key ? (string) $call->answer_key : null;

        return [
            'id' => (int) $call->id,
            'person' => (string) $call->getAttribute('person'),
            'provider' => (string) $call->getAttribute('provider'),
            'shape' => (string) $call->shape,
            'answer' => $key !== null ? $this->answerLabel($key) : null,
            'ok' => (bool) $call->ok,
            'error' => $call->error ? (string) $call->error : null,
            'tokens_in' => (int) $call->input_tokens,
            'tokens_out' => (int) $call->output_tokens,
            'at' => CarbonImmutable::parse($call->created_at)->timezone(self::TIMEZONE),
        ];
    }

    /**
     * What a matched key is called on screen, as the chatbot names it: an
     * intent's label, a menu entry's path, or a help article's title.
     */
    public function answerLabel(string $key): string
    {
        if (isset($this->labels[$key])) {
            return $this->labels[$key];
        }

        try {
            $label = match (true) {
                str_starts_with($key, 'intent:') => $this->intents->label($key),
                str_starts_with($key, 'menu:') => $this->help->menuEntry($key)['path'] ?? $key,
                default => $this->library->find($key)['title'] ?? $key,
            };
        } catch (Throwable) {
            $label = $key;
        }

        return $this->labels[$key] = (string) $label;
    }

    /** @param  array{role_id?: ?int, search?: ?string}  $filters */
    private function filtersPeople(array $filters): bool
    {
        return ($filters['role_id'] ?? null) !== null || trim((string) ($filters['search'] ?? '')) !== '';
    }

    /**
     * The ids of the people the filters let in, as a subquery.
     *
     * @param  array{role_id?: ?int, search?: ?string}  $filters
     */
    private function personIds(array $filters): QueryBuilder
    {
        return $this->people($filters)->select('users.id');
    }

    /**
     * The range on the school's clock: from the start of the first India day up to
     * (not including) the start of the day after the last. Dates given the
     * wrong way round are read the right way round.
     *
     * @param  array{from: string, to: string}  $filters
     * @return array{0: string, 1: string}
     */
    public function bounds(array $filters): array
    {
        [$from, $to] = $filters['from'] <= $filters['to']
            ? [$filters['from'], $filters['to']]
            : [$filters['to'], $filters['from']];

        $start = CarbonImmutable::parse($from, self::TIMEZONE)->startOfDay();
        $end = CarbonImmutable::parse($to, self::TIMEZONE)->startOfDay()->addDay();

        return [$start->format('Y-m-d H:i:s.v'), $end->format('Y-m-d H:i:s.v')];
    }

    /**
     * The people the filters let in, with their role - the base every query
     * here joins its counts onto. A user row has no school of its own; the
     * school comes from chat_logs' and chatbot_ai_calls' own scope.
     *
     * @param  array{role_id?: ?int, search?: ?string}  $filters
     */
    private function people(array $filters): QueryBuilder
    {
        $search = trim((string) ($filters['search'] ?? ''));

        return User::query()
            ->leftJoin('roles', 'roles.id', '=', 'users.role_id')
            ->when($filters['role_id'] ?? null, fn (Builder $q, int $role) => $q->where('users.role_id', $role))
            ->when($search !== '', fn (Builder $q) => $q->where('users.name', 'like', '%'.addcslashes($search, '%_\\').'%'))
            ->toBase();
    }

    /**
     * chat_logs for the range, one row per person. The school's global scope
     * applies (ChatLog is BelongsToSchool), so another school's questions are
     * never counted.
     *
     * @return Builder<ChatLog>
     */
    private function questionsByPerson(string $start, string $end): Builder
    {
        return ChatLog::query()
            ->whereNotNull('user_id')
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->groupBy('user_id')
            ->select('user_id')
            ->selectRaw('COUNT(*) as questions')
            ->selectRaw("SUM(outcome = 'answered') as answered")
            ->selectRaw("SUM(outcome IN ('suggested', 'clarify')) as suggested")
            ->selectRaw("SUM(outcome = 'unanswered') as unanswered")
            ->selectRaw("SUM(outcome = 'denied') as denied")
            ->selectRaw('SUM(helpful = 1) as helpful_up')
            ->selectRaw('SUM(helpful = 0) as helpful_down')
            ->selectRaw('MAX(created_at) as last_used');
    }

    /**
     * chatbot_ai_calls for the range, one row per person - its own grouped
     * query, joined beside the questions, so neither count multiplies the
     * other.
     *
     * @return Builder<ChatbotAiCall>
     */
    private function aiCallsByPerson(string $start, string $end): Builder
    {
        return ChatbotAiCall::query()
            ->whereNotNull('user_id')
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->groupBy('user_id')
            ->select('user_id')
            ->selectRaw('COUNT(*) as calls')
            ->selectRaw('SUM(input_tokens) as tokens_in')
            ->selectRaw('SUM(output_tokens) as tokens_out');
    }
}
