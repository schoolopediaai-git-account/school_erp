<?php

namespace App\Services\Chatbot\Saved;

use App\Models\ChatbotQueryFollowup;
use App\Models\ChatbotQueryPhrasing;
use App\Models\ChatbotQueryReject;
use App\Models\ChatbotSavedQuery;
use App\Models\ChatbotSetting;
use App\Models\ChatLog;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Services\Chatbot\Ai\QueryReply;
use App\Services\Chatbot\AiAnswerer;
use App\Services\Chatbot\KnowledgeIndex;
use App\Services\Chatbot\Normalizer;
use App\Services\Chatbot\Phrases;
use App\Services\Chatbot\Query\DatasetCatalogue;
use App\Services\Chatbot\Query\QueryRunner;
use App\Services\Chatbot\StudentFinder;
use App\Support\Access\ParentScope;
use App\Support\Chatbot\ChatReply;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The safe queries Claude wrote, kept so the same question - in any of its
 * phrasings and languages - is answered again without Claude
 * (docs/design/chatbot-rag-plan.md §6, §7, §8).
 *
 *   - keep(): after Claude ran query_data, the query is kept pending for the
 *     asker's role, with the question and Claude's phrasings that pass
 *     PhrasingChecker. The same SQL (sql_hash) adds phrasings to the row it
 *     already has. Never a follow-up (the caller) and never a question that
 *     names a student.
 *   - vote(): the asker's 👍 approves it; a "Did you mean" pick answered 👍
 *     adds the question asked as a new phrasing.
 *   - match(): exact normalized form, else the close one (≥ 0.85, scored the
 *     KnowledgeIndex way), in the question's own language only, among the
 *     approved queries of the person's role and their phrasings that are on.
 *   - replay(): the question's slots through QueryRunner - the same walls as
 *     a fresh query, under this person's scope - and QueryReply for the
 *     table. Not when the person no longer has a dataset it reads.
 *   - suggestions(): the 0.2-0.85 ones, for "Did you mean" and type-ahead.
 *
 * Staff only for now (owner, 2026-11-28): a parent is never matched.
 */
final class SavedQueries
{
    public const KEY_PREFIX = 'sq:';

    private const CLOSE = 0.85;

    private const LOW = 0.2;

    /** How many phrasings are scored for one question at most. */
    private const SCAN = 3000;

    /** Where a Claude-written follow-up waits for its vote (§9.4), by chat log id. */
    private const FOLLOWUP_CACHE = 'chatbot.followup.';

    /** How long a follow-up waits for its 👍. */
    private const FOLLOWUP_DAYS = 7;

    public function __construct(
        private readonly Pattern $pattern,
        private readonly PhrasingChecker $checker,
        private readonly StudentFinder $finder,
        private readonly ParentScope $parents,
    ) {}

    /** The key saved queries are kept by: the role, as AiAnswers keeps its replies. */
    public function roleKey(User $user): ?string
    {
        return $user->role_id !== null ? (string) $user->role_id : null;
    }

    /** The switch on Bot training (answers_with_queries): off, no saved query answers. */
    public function enabled(): bool
    {
        return ChatbotSetting::current()->answersWithQueries();
    }

    // ------------------------------------------------------------ keep

    /**
     * After Claude: keep as pending (or add phrasings to the row with the
     * same sql_hash), and hand back the row. Never a question naming a
     * student.
     *
     * A follow-up ("girls kitni hain?" after "total number of students?",
     * plan §9.3) is kept under its whole English question only - Claude's
     * `english` - never under the follow-up's own words, which mean
     * something only in this chat: that English question is then the
     * phrasing whose 👍 approves the row.
     *
     * @param  array{sql?: string, hash?: string, datasets?: list<string>, slots?: array<string, mixed>, language?: string, english?: string, summary?: array<string, string>, phrasings?: list<array{language: string, text: string}>}  $query
     */
    public function keep(User $user, ?int $logId, string $question, array $query, bool $followUp = false): ?ChatbotSavedQuery
    {
        $roleKey = $this->roleKey($user);
        $sql = trim((string) ($query['sql'] ?? ''));

        if ($roleKey === null || $logId === null || $sql === '' || $this->isParent($user)) {
            return null;
        }

        $language = $this->code((string) ($query['language'] ?? Normalizer::language($question)));
        $english = trim(mb_substr((string) ($query['english'] ?? ''), 0, 400));
        $english = $english !== '' ? $english : ($language === Phrases::ENGLISH && ! $followUp ? trim(mb_substr($question, 0, 400)) : '');

        if ($english === '') {
            return null;
        }

        if ($followUp) {
            // The whole question stands for the follow-up, in English.
            [$question, $language] = [$english, Phrases::ENGLISH];
        }

        $asked = $this->pattern->question($question);
        $plain = $this->pattern->question($english);

        // A saved pattern never holds a name: "Rohan's attendance" is one
        // child's, not a way of asking.
        if ($plain['pattern'] === '' || $this->namesAStudent($user, $asked['nameWords']) || $this->namesAStudent($user, $plain['nameWords'])) {
            return null;
        }

        $params = $this->pattern->params($sql);
        $need = $this->pattern->placeholdersFor($params);

        // Every slot the SQL reads must be one the pattern reads from a
        // question, and the other way round - else a replay would run with a
        // value from Claude's question, not from the new one.
        if ($plain['placeholders'] !== $need || ! $this->sameSlots($plain['slots'], (array) ($query['slots'] ?? []), $params)) {
            return null;
        }

        $hash = preg_match('/^[0-9a-f]{40}$/', (string) ($query['hash'] ?? '')) === 1 ? (string) $query['hash'] : sha1($sql);
        $languages = ChatbotSetting::current()->phrasingLanguages();

        $phrasings = [];

        if ($asked['placeholders'] === $need) {
            $phrasings[] = ['language' => $language, 'text' => trim(mb_substr($question, 0, 400)), 'source' => ChatbotQueryPhrasing::SOURCE_ASKED, 'chat_log_id' => $logId];
        }

        $phrasings[] = ['language' => Phrases::ENGLISH, 'text' => $english, 'source' => ChatbotQueryPhrasing::SOURCE_CLAUDE];

        foreach ((array) ($query['phrasings'] ?? []) as $p) {
            $code = $this->code((string) ($p['language'] ?? ''));

            if (is_array($p) && in_array($code, $languages, true) && is_string($p['text'] ?? null)) {
                $phrasings[] = ['language' => $code, 'text' => $p['text'], 'source' => ChatbotQueryPhrasing::SOURCE_CLAUDE];
            }
        }

        $summaries = array_filter(
            array_map(fn ($t) => is_string($t) ? trim(mb_substr($t, 0, 400)) : '', (array) ($query['summary'] ?? [])),
            fn (string $t) => $t !== '',
        );

        $attributes = [
            'role_key' => $roleKey,
            'pattern' => $plain['pattern'],
            'english_question' => $english,
            'sql' => $sql,
            'sql_hash' => $hash,
            'params' => $params,
            'datasets' => array_values(array_unique(array_map('strval', (array) ($query['datasets'] ?? [])))),
            'summary_templates' => $summaries,
            'status' => ChatbotSavedQuery::PENDING,
            'created_by_log_id' => $logId,
        ];

        try {
            return $this->store($attributes, $phrasings, $need, $english, $logId);
        } catch (QueryException) {
            // Two people asked the same new question at once: the other one
            // made the row - add to it.
            return $this->store($attributes, $phrasings, $need, $english, $logId);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array{language: string, text: string, source?: string, chat_log_id?: ?int}>  $phrasings
     * @param  list<string>  $need
     */
    private function store(array $attributes, array $phrasings, array $need, string $english, int $logId): ChatbotSavedQuery
    {
        return DB::transaction(function () use ($attributes, $phrasings, $need, $english, $logId) {
            $row = ChatbotSavedQuery::query()
                ->where('role_key', $attributes['role_key'])
                ->where('sql_hash', $attributes['sql_hash'])
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                $row = ChatbotSavedQuery::create($attributes);
            } else {
                // Same SQL asked another way: its summary in a new language
                // is added, the ones it has stay.
                $row->forceFill(['summary_templates' => ($row->summary_templates ?? []) + $attributes['summary_templates']])->save();

                // Asked again while still pending: this asker's 👍 approves it too.
                $first = $phrasings[0] ?? null;

                if ($row->status === ChatbotSavedQuery::PENDING && $first !== null && ($first['source'] ?? null) === ChatbotQueryPhrasing::SOURCE_ASKED) {
                    $asked = $this->pattern->phrasing($first['text']);
                    ChatbotQueryPhrasing::query()
                        ->where('saved_query_id', $row->id)
                        ->where('language', $first['language'])
                        ->where('normalized', $asked['normalized'])
                        ->update(['chat_log_id' => $logId]);
                }
            }

            foreach ($this->checker->filter($phrasings, $need, $english, $row->id) as $p) {
                ChatbotQueryPhrasing::create([
                    'saved_query_id' => $row->id,
                    'phrasing' => $p['text'],
                    'normalized' => $p['normalized'],
                    'language' => $p['language'],
                    'source' => $p['source'],
                    'status' => ChatbotQueryPhrasing::ON,
                    'chat_log_id' => $p['chat_log_id'],
                ]);
            }

            return $row;
        });
    }

    // ------------------------------------------------------------ vote

    /**
     * 👍 on the log row → approved; 👎 → stays pending. Called from
     * AiAnswers::vote. 👍 on a follow-up Claude wrote also keeps the link
     * from the query it followed to this one (plan §9.4).
     */
    public function vote(int $logId, bool $helpful): bool
    {
        $step = Cache::get(self::FOLLOWUP_CACHE.$logId);
        $step = is_array($step) ? $step : null;

        $created = ChatbotSavedQuery::query()->where('created_by_log_id', $logId)->first();
        $asked = $created === null ? ChatbotQueryPhrasing::query()->where('chat_log_id', $logId)->first() : null;
        $row = $created ?? $asked?->savedQuery;

        if ($row === null && $step !== null) {
            $row = ChatbotSavedQuery::query()->find((int) $step['to']);
        }

        if ($row !== null) {
            if ($helpful && $row->status === ChatbotSavedQuery::PENDING) {
                $row->forceFill(['status' => ChatbotSavedQuery::APPROVED])->save();
            }

            // 👎 from a later asker on a query already live: that way of
            // asking does not mean it. Not for a follow-up: its phrasing is
            // the whole English question, and the 👎 may be about the step.
            if (! $helpful && $step === null && $asked !== null && $row->status === ChatbotSavedQuery::APPROVED && $asked->source === ChatbotQueryPhrasing::SOURCE_ASKED) {
                $asked->forceFill(['status' => ChatbotQueryPhrasing::OFF])->save();
            }

            if ($helpful && $step !== null && (int) $step['to'] === $row->id) {
                $this->learnFollowup($step);
                Cache::forget(self::FOLLOWUP_CACHE.$logId);
            }

            return true;
        }

        $log = ChatLog::query()->find($logId);

        if ($log === null) {
            return false;
        }

        // A "Did you mean" choice answered 👍: the question asked is one more
        // way of asking that saved query.
        if (str_starts_with((string) $log->picked_key, self::KEY_PREFIX)) {
            if ($helpful) {
                $this->learn($log);
            }

            return true;
        }

        return str_starts_with((string) $log->matched_key, self::KEY_PREFIX);
    }

    private function learn(ChatLog $log): void
    {
        $id = $this->idOf((string) $log->picked_key);
        $row = $id !== null ? ChatbotSavedQuery::query()->find($id) : null;
        $language = Normalizer::language((string) $log->text);

        if ($row === null || ! in_array($language, ChatbotSetting::current()->phrasingLanguages(), true)) {
            return;
        }

        $need = $this->pattern->placeholdersFor($row->params ?? []);

        DB::transaction(function () use ($row, $log, $language, $need) {
            foreach ($this->checker->filter([[
                'language' => $language,
                'text' => (string) $log->text,
                'source' => ChatbotQueryPhrasing::SOURCE_ASKED,
                'chat_log_id' => (int) $log->id,
            ]], $need, (string) $row->english_question, (int) $row->id) as $p) {
                ChatbotQueryPhrasing::create([
                    'saved_query_id' => $row->id,
                    'phrasing' => $p['text'],
                    'normalized' => $p['normalized'],
                    'language' => $p['language'],
                    'source' => $p['source'],
                    'status' => ChatbotQueryPhrasing::ON,
                    'chat_log_id' => $p['chat_log_id'],
                ]);
            }
        });
    }

    // ------------------------------------------------------------ match

    /** Step 2 of plan §3: exact or close (≥ 0.85) match in the question's language; null when none. */
    public function match(User $user, string $question, string $language): ?SavedMatch
    {
        $read = $this->readable($user, $question);

        if ($read === null) {
            return null;
        }

        $candidates = $this->candidates($user, $language);

        if ($candidates->isEmpty()) {
            return null;
        }

        $exact = $candidates->first(fn (ChatbotQueryPhrasing $p) => $p->normalized === $read['pattern']);

        if ($exact !== null) {
            return new SavedMatch($exact->savedQuery, $exact, $read['slots'], 1.0, $language);
        }

        $sides = $this->checker->polarity($question);
        $best = null;
        $bestScore = 0.0;

        foreach ($this->scored($read['pattern'], $candidates) as [$phrasing, $score]) {
            if ($score < self::CLOSE || $score <= $bestScore) {
                continue;
            }

            // Close is not enough when it needs other slots, or says the
            // opposite ("present" for "absent").
            if ($this->pattern->placeholders($phrasing->normalized) !== $read['placeholders']) {
                continue;
            }

            $theirs = $this->checker->polarity((string) $phrasing->phrasing);

            if (! $this->checker->sameMeaning($sides, $theirs) || ! $this->checker->sameMeaning($theirs, $sides)) {
                continue;
            }

            [$best, $bestScore] = [$phrasing, $score];
        }

        return $best !== null ? new SavedMatch($best->savedQuery, $best, $read['slots'], round($bestScore, 3), $language) : null;
    }

    /**
     * 0.2–0.85 matches for "Did you mean" + type-ahead: one per saved query,
     * best first, each labelled with the phrasing filled from this question.
     *
     * @return list<array{key: string, label: string, score: float}>
     */
    public function suggestions(User $user, string $text, string $language, int $limit): array
    {
        $read = $this->readable($user, $text);

        if ($read === null || $limit < 1) {
            return [];
        }

        $best = [];

        foreach ($this->scored($read['pattern'], $this->candidates($user, $language)) as [$phrasing, $score]) {
            $id = (int) $phrasing->saved_query_id;

            if ($score >= self::LOW && ($best[$id][1] ?? 0.0) < $score) {
                $best[$id] = [$phrasing, $score];
            }
        }

        uasort($best, fn (array $a, array $b) => $b[1] <=> $a[1]);
        $out = [];

        foreach (array_slice($best, 0, $limit, true) as $id => [$phrasing, $score]) {
            $out[] = [
                'key' => $this->key($id, $read['slots']),
                'label' => $this->labelFor(new SavedMatch($phrasing->savedQuery, $phrasing, $read['slots'], $score, $language)),
                'score' => round($score, 3),
            ];
        }

        return $out;
    }

    /**
     * A saved query by its suggestion key ("sq:12?class_id=3&date=today"),
     * for this person's role, approved only. The key's slots are checked for
     * shape here and for scope by QueryRunner.
     */
    public function byKey(User $user, string $key, string $language = Phrases::ENGLISH): ?SavedMatch
    {
        $id = $this->idOf($key);
        $roleKey = $this->roleKey($user);

        if ($id === null || $roleKey === null || $this->isParent($user) || ! $this->enabled()) {
            return null;
        }

        $row = ChatbotSavedQuery::query()
            ->where('role_key', $roleKey)
            ->where('status', ChatbotSavedQuery::APPROVED)
            ->find($id);

        if ($row === null) {
            return null;
        }

        parse_str((string) (explode('?', $key, 2)[1] ?? ''), $params);

        return new SavedMatch($row, null, $this->cleanSlots($params), 1.0, $language);
    }

    // ------------------------------------------------------------ replay

    /** Run it for this person (QueryRunner) and build the reply (QueryReply). Null when the person lost a dataset or the query fails. */
    public function replay(User $user, SavedMatch $match): ?ChatReply
    {
        $row = $match->query;
        $isParent = $this->isParent($user);

        if ($row->status !== ChatbotSavedQuery::APPROVED || $isParent) {
            return null;
        }

        $menu = app(DatasetCatalogue::class)->menu($user, $isParent);

        foreach ($row->datasets ?? [] as $dataset) {
            if (! isset($menu[$dataset])) {
                $this->reject('Saved query #'.$row->id.': '.$dataset.' is not in this person’s menu.');

                return null;
            }
        }

        $key = self::KEY_PREFIX.$row->id;

        // Picked without the class or the day it needs: ask, never guess.
        foreach ($row->params ?? [] as $slot) {
            if ($slot !== null && ! isset($match->slots[$slot])) {
                return new ChatReply(ChatReply::CLARIFY, $match->language, Phrases::get('query_needs_detail', $match->language), matchedKey: $key);
            }
        }

        $result = app(QueryRunner::class)->run($user, $isParent, (string) $row->sql, $match->slots);

        if (! $result->ok) {
            $this->reject('Saved query #'.$row->id.': '.($result->error ?? 'the query failed.'));

            return null;
        }

        $reply = app(QueryReply::class)->build($result, $row->summary_templates ?? [], $match->language, $match->slots);

        $row->forceFill(['uses_count' => $row->uses_count + 1, 'last_used_at' => now()])->saveQuietly();
        $match->phrasing?->forceFill(['uses_count' => $match->phrasing->uses_count + 1])->saveQuietly();

        return new ChatReply(
            $reply->outcome,
            $reply->language,
            $reply->text,
            $reply->steps,
            $reply->links,
            $reply->suggestions,
            $key,
            null,
            $reply->tips,
            $reply->related,
            // Close, not the same words: show what was understood.
            $match->score < 1.0 && $match->phrasing !== null ? $this->labelFor($match) : null,
            table: $reply->table,
        );
    }

    /** A replay refused - the reason only, never the SQL or any data. */
    public function reject(string $reason, ?int $logId = null): void
    {
        ChatbotQueryReject::create(['reason' => mb_substr($reason, 0, 255), 'chat_log_id' => $logId]);
    }

    public function idOf(string $key): ?int
    {
        $base = explode('?', $key, 2)[0];

        return str_starts_with($base, self::KEY_PREFIX) && ctype_digit(substr($base, 3)) ? (int) substr($base, 3) : null;
    }

    // ------------------------------------------------------------ follow-ups (plan §9)

    /**
     * The last query of this chat (Conversation::lastQuery) as it can run
     * now: a saved one read again from its row - for this person's role, and
     * not switched off - or the checked SQL the chat kept for a query that
     * was never saved. Null when it cannot run any more.
     *
     * @param  array<string, mixed>  $last
     * @return array{id: ?int, sql: string, params: array<string, ?string>, summary: array<string, string>, datasets: list<string>, english: string}|null
     */
    public function lastRunnable(User $user, array $last): ?array
    {
        if ($this->isParent($user) || ! $this->enabled()) {
            return null;
        }

        if (isset($last['id'])) {
            $row = ChatbotSavedQuery::query()->where('role_key', $this->roleKey($user))->find((int) $last['id']);

            if ($row === null || $row->status === ChatbotSavedQuery::OFF) {
                return null;
            }

            return [
                'id' => $row->id,
                'sql' => (string) $row->sql,
                'params' => $row->params ?? $this->pattern->params((string) $row->sql),
                'summary' => $row->summary_templates ?? [],
                'datasets' => $row->datasets ?? [],
                'english' => (string) $row->english_question,
            ];
        }

        $sql = trim((string) ($last['sql'] ?? ''));

        if ($sql === '') {
            return null;
        }

        return [
            'id' => null,
            'sql' => $sql,
            'params' => $this->pattern->params($sql),
            'summary' => array_filter((array) ($last['summary'] ?? []), 'is_string'),
            'datasets' => array_values(array_map('strval', (array) ($last['datasets'] ?? []))),
            'english' => (string) ($last['english'] ?? ''),
        ];
    }

    /**
     * What Claude is told about the last query for a follow-up (§9.3 step
     * 3): its English question, its SQL, the slots it ran with and how many
     * rows came - never a row.
     *
     * @param  array<string, mixed>  $last
     * @return array{english: string, sql: string, slots: array<string, mixed>, count: int}|null
     */
    public function forClaude(User $user, array $last): ?array
    {
        $run = $this->lastRunnable($user, $last);

        return $run === null ? null : [
            'english' => $run['english'],
            'sql' => $run['sql'],
            'slots' => array_filter((array) ($last['slots'] ?? []), fn ($v) => $v !== null),
            'count' => (int) ($last['count'] ?? 0),
        ];
    }

    /**
     * A follow-up's slots: the last query's, with what this question says on
     * top (§9.3). "section B" alone is a section of the last class. A class
     * said without a section empties the section; a day replaces a month and
     * the other way round.
     *
     * @param  array<string, mixed>  $last
     * @return array{slots: array<string, int|string>, new: list<string>}
     */
    public function followUpSlots(array $last, string $text, ?string $sectionLetter): array
    {
        $new = $this->pattern->question($text)['slots'];
        $before = array_filter((array) ($last['slots'] ?? []), fn ($v) => $v !== null && $v !== '');

        if ($sectionLetter !== null && ! isset($new['section_id'])) {
            $classId = $new['class_id'] ?? $before['class_id'] ?? null;
            $class = is_numeric($classId) ? SchoolClass::query()->with('sections')->find((int) $classId) : null;
            $section = $class?->sections->first(fn (Section $s) => strtoupper((string) $s->name) === $sectionLetter);

            if ($section !== null) {
                $new['section_id'] = $section->id;
            }
        }

        if (isset($new['class_id']) && ! isset($new['section_id'])) {
            unset($before['section_id']);
        }

        if (isset($new['date'])) {
            unset($before['month'], $before['from'], $before['to']);
        }

        if (isset($new['month'])) {
            unset($before['date'], $before['from'], $before['to']);
        }

        /** @var array<string, int|string> $slots */
        $slots = array_replace($before, array_filter($new, fn ($v) => $v !== null));

        return ['slots' => $slots, 'new' => array_keys(array_filter($new, fn ($v) => $v !== null))];
    }

    /**
     * §9.3 step 1: only a slot changed, and the last query already reads
     * that slot - the same query again, with the new value and the rest
     * kept. No Claude. Every wall runs again under this person (QueryRunner).
     * Null when the last query does not read one of the new slots, or it
     * cannot run.
     *
     * @param  array<string, mixed>  $last
     * @param  array<string, int|string>  $slots  from followUpSlots()
     * @param  list<string>  $new
     * @return array{reply: ChatReply, run: array{id: ?int, sql: string, params: array<string, ?string>, summary: array<string, string>, datasets: list<string>, english: string}, slots: array<string, int|string>}|null
     */
    public function rerun(User $user, array $last, array $slots, array $new, string $language): ?array
    {
        $run = $this->lastRunnable($user, $last);

        if ($run === null || $new === []) {
            return null;
        }

        $reads = array_values(array_unique(array_filter($run['params'])));

        if (array_diff($new, $reads) !== []) {
            return null;
        }

        $slots = array_intersect_key($slots, array_flip($reads));

        foreach ($reads as $slot) {
            if (! isset($slots[$slot])) {
                return null;
            }
        }

        $result = app(QueryRunner::class)->run($user, false, $run['sql'], $slots);

        if (! $result->ok) {
            $this->reject(($run['id'] !== null ? 'Saved query #'.$run['id'] : 'Follow-up').': '.($result->error ?? 'the query failed.'));

            return null;
        }

        $reply = app(QueryReply::class)->build($result, $run['summary'], $language, $slots);

        if ($run['id'] !== null) {
            ChatbotSavedQuery::query()->whereKey($run['id'])->where('status', ChatbotSavedQuery::APPROVED)
                ->update(['uses_count' => DB::raw('uses_count + 1'), 'last_used_at' => now()]);
        }

        return [
            'reply' => new ChatReply(
                $reply->outcome,
                $reply->language,
                $reply->text,
                matchedKey: $run['id'] !== null ? self::KEY_PREFIX.$run['id'] : AiAnswerer::ANSWER_KEY,
                table: $reply->table,
            ),
            'run' => $run,
            'slots' => $slots,
        ];
    }

    /**
     * §9.3 step 2: a learnt follow-up of the last saved query, in the
     * question's language - its linked query runs for this person, with the
     * follow-up's slots on top of the last ones. No Claude.
     *
     * @param  array<string, mixed>  $last
     * @param  array<string, int|string>  $slots  from followUpSlots()
     * @return array{reply: ChatReply, query: ChatbotSavedQuery, slots: array<string, int|string>}|null
     */
    public function learntFollowUp(User $user, array $last, string $text, string $language, array $slots): ?array
    {
        $fromId = isset($last['id']) ? (int) $last['id'] : null;
        $normalized = $this->pattern->question($text)['pattern'];

        if ($fromId === null || $normalized === '' || $this->lastRunnable($user, $last) === null) {
            return null;
        }

        $link = ChatbotQueryFollowup::query()
            ->with('toQuery')
            ->where('from_saved_query_id', $fromId)
            ->where('language', $this->code($language))
            ->where('normalized', $normalized)
            ->where('status', ChatbotQueryFollowup::ON)
            ->first();

        $to = $link?->toQuery;

        if ($link === null || $to === null || $to->role_key !== $this->roleKey($user) || $to->status !== ChatbotSavedQuery::APPROVED) {
            return null;
        }

        $reads = array_values(array_unique(array_filter($to->params ?? [])));
        $slots = array_intersect_key($slots, array_flip($reads));
        $reply = $this->replay($user, new SavedMatch($to, null, $slots, 1.0, $language));

        if ($reply === null) {
            return null;
        }

        $link->forceFill(['uses_count' => $link->uses_count + 1])->saveQuietly();

        return ['reply' => $reply, 'query' => $to, 'slots' => $slots];
    }

    /**
     * A follow-up Claude answered with a new query: kept until the asker's
     * vote, so a 👍 can link the last query + this follow-up's pattern to
     * the new query (§9.4). Not when there is no saved query to start from,
     * or Claude came back to the same one.
     *
     * @param  array<string, mixed>  $last
     */
    public function noteFollowUp(int $logId, array $last, string $text, string $language, ChatbotSavedQuery $to): void
    {
        $fromId = isset($last['id']) ? (int) $last['id'] : null;
        $normalized = $this->pattern->question($text)['pattern'];

        if ($fromId === null || $fromId === $to->id || $normalized === '' || $to->role_key === '') {
            return;
        }

        Cache::put(self::FOLLOWUP_CACHE.$logId, [
            'from' => $fromId,
            'to' => $to->id,
            'pattern' => $this->pattern->shown($text),
            'normalized' => mb_substr($normalized, 0, 400),
            'language' => $this->code($language),
        ], now()->addDays(self::FOLLOWUP_DAYS));
    }

    /**
     * Keep a follow-up link: one per (last query, language, pattern). The
     * same step learnt towards another query is a clash - neither is kept
     * (the row goes off). A link an admin switched off stays off.
     *
     * @param  array{from: int, to: int, pattern: string, normalized: string, language: string}  $step
     */
    private function learnFollowup(array $step): void
    {
        $from = ChatbotSavedQuery::query()->find((int) $step['from']);
        $to = ChatbotSavedQuery::query()->find((int) $step['to']);

        if ($from === null || $to === null || $from->role_key !== $to->role_key || $to->status !== ChatbotSavedQuery::APPROVED) {
            return;
        }

        $attempt = function () use ($from, $to, $step) {
            DB::transaction(function () use ($from, $to, $step) {
                $row = ChatbotQueryFollowup::query()
                    ->where('from_saved_query_id', $from->id)
                    ->where('language', $step['language'])
                    ->where('normalized', $step['normalized'])
                    ->lockForUpdate()
                    ->first();

                if ($row === null) {
                    ChatbotQueryFollowup::create([
                        'from_saved_query_id' => $from->id,
                        'to_saved_query_id' => $to->id,
                        'pattern' => mb_substr($step['pattern'], 0, 400),
                        'normalized' => $step['normalized'],
                        'language' => $step['language'],
                        'status' => ChatbotQueryFollowup::ON,
                    ]);

                    return;
                }

                if ((int) $row->to_saved_query_id !== $to->id && $row->status === ChatbotQueryFollowup::ON) {
                    $row->forceFill(['status' => ChatbotQueryFollowup::OFF])->save();
                }
            });
        };

        try {
            $attempt();
        } catch (QueryException) {
            // Two 👍 for the same step at once: the other one made the row.
            $attempt();
        }
    }

    // ------------------------------------------------------------ follow-ups (Bot training)

    /**
     * The learnt follow-ups that start from this saved query, on ones first,
     * for its drawer on Bot training (plan §9.4).
     *
     * @return Collection<int, ChatbotQueryFollowup>
     */
    public function followupsOf(ChatbotSavedQuery $query): Collection
    {
        return ChatbotQueryFollowup::query()
            ->with('toQuery')
            ->where('from_saved_query_id', $query->id)
            ->orderByRaw("CASE WHEN status = 'on' THEN 0 ELSE 1 END")
            ->orderBy('language')
            ->orderByDesc('uses_count')
            ->orderBy('id')
            ->get();
    }

    /** Switches one learnt follow-up off (the row stays, so it is not learnt again). False when there is none. */
    public function removeFollowup(int $id): bool
    {
        $row = ChatbotQueryFollowup::query()->find($id);

        if ($row === null) {
            return false;
        }

        $row->forceFill(['status' => ChatbotQueryFollowup::OFF])->save();

        return true;
    }

    // ------------------------------------------------------------ helpers

    /**
     * The question read for matching, or null when it cannot be matched:
     * switched off, a parent, no role, nothing left, or one student named.
     *
     * @return array{pattern: string, slots: array<string, int|string|null>, placeholders: list<string>, nameWords: list<string>}|null
     */
    private function readable(User $user, string $text): ?array
    {
        if ($this->roleKey($user) === null || $this->isParent($user) || ! $this->enabled()) {
            return null;
        }

        $read = $this->pattern->question($text);

        if ($read['pattern'] === '' || $this->namesAStudent($user, $read['nameWords'])) {
            return null;
        }

        return $read;
    }

    /** @return Collection<int, ChatbotQueryPhrasing> */
    private function candidates(User $user, string $language): Collection
    {
        return ChatbotQueryPhrasing::query()
            ->with('savedQuery')
            ->join('chatbot_saved_queries as q', 'q.id', '=', 'chatbot_query_phrasings.saved_query_id')
            ->where('q.role_key', $this->roleKey($user))
            ->where('q.status', ChatbotSavedQuery::APPROVED)
            ->where('chatbot_query_phrasings.status', ChatbotQueryPhrasing::ON)
            ->where('chatbot_query_phrasings.language', $language)
            ->orderByDesc('chatbot_query_phrasings.uses_count')
            ->orderBy('chatbot_query_phrasings.id')
            ->limit(self::SCAN)
            ->get(['chatbot_query_phrasings.*']);
    }

    /**
     * Each phrasing's score against the pattern, the KnowledgeIndex way:
     * 70% how much of the question the phrasing covers, each word weighted by
     * its rarity among these phrasings, and 30% how much of the phrasing the
     * question covers. 0..1.
     *
     * @param  Collection<int, ChatbotQueryPhrasing>  $candidates
     * @return list<array{0: ChatbotQueryPhrasing, 1: float}>
     */
    private function scored(string $pattern, Collection $candidates): array
    {
        $roots = fn (string $text) => array_values(array_unique(array_map(
            fn (string $w) => KnowledgeIndex::root($w),
            array_filter(explode(' ', $text), fn (string $w) => $w !== ''),
        )));

        $query = $roots($pattern);

        if ($query === [] || $candidates->isEmpty()) {
            return [];
        }

        $sets = [];
        $df = [];

        foreach ($candidates as $i => $p) {
            $sets[$i] = array_flip($roots((string) $p->normalized));

            foreach (array_keys($sets[$i]) as $w) {
                $df[$w] = ($df[$w] ?? 0) + 1;
            }
        }

        $n = count($sets);
        $idf = [];
        $total = 0.0;

        foreach ($query as $w) {
            $idf[$w] = log(1 + $n / (1 + ($df[$w] ?? 0)));
            $total += $idf[$w];
        }

        $out = [];

        foreach ($candidates as $i => $p) {
            $covered = 0.0;
            $hits = 0;

            foreach ($query as $w) {
                if (isset($sets[$i][$w])) {
                    $covered += $idf[$w];
                    $hits++;
                }
            }

            if ($hits === 0 || $sets[$i] === []) {
                continue;
            }

            $score = 0.7 * ($total > 0 ? $covered / $total : 0.0) + 0.3 * ($hits / count($sets[$i]));
            $out[] = [$p, min(1.0, $score)];
        }

        return $out;
    }

    /**
     * Whether the words that may be a name find a student this person can
     * see - unknown words alone (a Hindi word the vocabulary lacks) are not
     * a name.
     *
     * @param  list<string>  $nameWords
     */
    private function namesAStudent(User $user, array $nameWords): bool
    {
        if ($nameWords === []) {
            return false;
        }

        return $this->finder->find($user, $nameWords)['students']->isNotEmpty();
    }

    /**
     * The English question read by the parser must carry the same class,
     * section, gender and number as Claude's slots - else the pattern was
     * read wrong and would replay something else.
     *
     * @param  array<string, int|string|null>  $parsed
     * @param  array<string, mixed>  $claude
     * @param  array<string, ?string>  $params
     */
    private function sameSlots(array $parsed, array $claude, array $params): bool
    {
        foreach (array_unique(array_filter($params)) as $slot) {
            if (! in_array($slot, ['class_id', 'section_id', 'gender', 'number'], true) || ! isset($claude[$slot])) {
                continue;
            }

            if ((string) ($parsed[$slot] ?? '') !== (string) (is_string($claude[$slot]) ? strtoupper($claude[$slot]) : $claude[$slot])
                && ! ($slot === 'number' && is_numeric($claude[$slot]) && (float) $claude[$slot] === (float) ($parsed[$slot] ?? -1))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, int|string>
     */
    private function cleanSlots(array $params): array
    {
        $out = [];

        foreach (['class_id', 'section_id'] as $id) {
            if (isset($params[$id]) && is_string($params[$id]) && ctype_digit($params[$id])) {
                $out[$id] = (int) $params[$id];
            }
        }

        $date = $params['date'] ?? null;

        if (is_string($date) && (in_array($date, ['today', 'yesterday'], true) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1)) {
            $out['date'] = $date;
        }

        $month = $params['month'] ?? null;

        if (is_string($month) && (in_array($month, ['this_month', 'last_month'], true) || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1)) {
            $out['month'] = $month;
        }

        if (in_array($params['gender'] ?? null, ['M', 'F'], true)) {
            $out['gender'] = (string) $params['gender'];
        }

        if (isset($params['number']) && is_string($params['number']) && ctype_digit($params['number']) && strlen($params['number']) <= 4) {
            $out['number'] = (int) $params['number'];
        }

        return $out;
    }

    /** @param  array<string, int|string|null>  $slots */
    private function key(int $id, array $slots): string
    {
        $slots = array_filter($slots, fn ($v) => $v !== null);

        return self::KEY_PREFIX.$id.($slots !== [] ? '?'.http_build_query($slots) : '');
    }

    /**
     * A phrasing with this question's values in place of its placeholders,
     * first letter capital: "Who was absent in Class VI A yesterday".
     *
     * @param  array<string, int|string|null>  $slots
     */
    public function label(string $phrasing, array $slots, string $language): string
    {
        $today = CarbonImmutable::today();
        $date = $slots['date'] ?? null;

        $values = [
            '{class}' => isset($slots['class_id']) ? (string) SchoolClass::query()->whereKey($slots['class_id'])->value('name') : '',
            '{section}' => isset($slots['section_id']) ? (string) Section::query()->whereKey($slots['section_id'])->value('name') : '',
            '{date}' => match (true) {
                $date === 'today' && $language === Phrases::ENGLISH => 'today',
                $date === 'yesterday' && $language === Phrases::ENGLISH => 'yesterday',
                $date === 'today' => $today->format('d/m/Y'),
                $date === 'yesterday' => $today->subDay()->format('d/m/Y'),
                is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 => CarbonImmutable::parse($date)->format('d/m/Y'),
                default => '',
            },
            '{month}' => $this->monthLabel($slots['month'] ?? null),
            '{gender}' => match ($slots['gender'] ?? null) {
                'M' => 'boys',
                'F' => 'girls',
                default => '',
            },
            '{number}' => isset($slots['number']) ? (string) $slots['number'] : '',
        ];

        $text = strtr($phrasing, $values);
        $text = (string) preg_replace('/\{[a-z_]+\}/u', '', $text);
        $text = trim((string) preg_replace('/\s{2,}/u', ' ', $text));

        return mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1);
    }

    /**
     * What a picked saved query is about, in words: its first phrasing in the
     * match's language (else English) filled with the match's slots.
     */
    public function labelFor(SavedMatch $match): string
    {
        if ($match->phrasing !== null && str_contains((string) $match->phrasing->phrasing, '{')) {
            return $this->label((string) $match->phrasing->phrasing, $match->slots, $match->language);
        }

        foreach (array_unique([$match->language, Phrases::ENGLISH]) as $language) {
            $text = ChatbotQueryPhrasing::query()
                ->where('saved_query_id', $match->query->id)
                ->where('status', ChatbotQueryPhrasing::ON)
                ->where('language', $language)
                ->where('phrasing', 'like', '%{%')
                ->orderBy('id')
                ->value('phrasing');

            if (is_string($text)) {
                return $this->label($text, $match->slots, $language);
            }
        }

        return $this->label((string) $match->query->english_question, $match->slots, Phrases::ENGLISH);
    }

    private function monthLabel(mixed $month): string
    {
        $start = CarbonImmutable::today()->startOfMonth();

        $value = match (true) {
            $month === 'this_month' => $start,
            $month === 'last_month' => $start->subMonthNoOverflow(),
            is_string($month) && preg_match('/^(\d{4})-(\d{2})$/', $month, $m) === 1 => CarbonImmutable::create((int) $m[1], (int) $m[2], 1),
            default => null,
        };

        return $value !== null ? Phrases::month($value->year, $value->month) : '';
    }

    /** A language code as stored: at most 12 characters, `hi-Latn` kept as written. */
    private function code(string $language): string
    {
        $language = trim($language);

        return $language !== '' ? mb_substr($language, 0, 12) : Phrases::ENGLISH;
    }

    private function isParent(User $user): bool
    {
        return $user->role?->scope === 'parent' || $this->parents->isParent($user);
    }
}
