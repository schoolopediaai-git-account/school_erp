<?php

namespace App\Services\Chatbot\Training;

use App\Models\ChatbotQueryFollowup;
use App\Models\ChatbotQueryPhrasing;
use App\Models\ChatbotSavedQuery;
use App\Models\Role;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Chatbot\Phrases;
use App\Services\Chatbot\Query\QueryResult;
use App\Services\Chatbot\Query\QueryRunner;
use App\Services\Chatbot\Saved\SavedQueries;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Settings -> Bot training -> Saved queries (chatbot-rag-plan.md §10): the
 * queries Claude wrote that the bot now runs again without Claude, their
 * phrasings, the phrasings that clash between two queries, and the
 * follow-ups learnt from them.
 *
 * Every read and write of that tab is here, so the screen stays thin
 * (ADR-002). The rows themselves are P3's (Saved\SavedQueries keeps and
 * matches them); this only lists them, switches one on or off, takes a
 * phrasing out, and runs one for the signed-in person ("Run as me") through
 * the same QueryRunner - the same walls - as the chat.
 *
 * Removing a phrasing switches it off, it is never deleted: the row is kept,
 * so a removed phrasing is not learned again from the same question.
 */
final class SavedQueryAdmin
{
    public const PER_PAGE = 25;

    /**
     * Which "Run as me" box fills each named param. Dates and months are
     * typed on the form; :today is always set by QueryParams.
     */
    public const PARAM_SLOTS = [
        'class_id' => 'class_id',
        'section_id' => 'section_id',
        'date' => 'date',
        'from' => 'from',
        'to' => 'to',
        'month_start' => 'month',
        'month_end' => 'month',
        'gender' => 'gender',
        'number' => 'number',
    ];

    public function __construct(private readonly ActivityLogger $activity) {}

    /**
     * One page of saved queries, newest use first. $search looks in the
     * pattern, the English question and the phrasings.
     *
     * @return LengthAwarePaginator<int, ChatbotSavedQuery>
     */
    public function list(string $search = '', ?string $status = null, int $page = 1): LengthAwarePaginator
    {
        $search = trim($search);
        $like = '%'.addcslashes($search, '%_\\').'%';

        return ChatbotSavedQuery::query()
            ->when($status !== null && in_array($status, [ChatbotSavedQuery::PENDING, ChatbotSavedQuery::APPROVED, ChatbotSavedQuery::OFF], true), fn (Builder $q) => $q->where('status', $status))
            ->when($search !== '', fn (Builder $q) => $q->where(function (Builder $q) use ($like) {
                $q->where('pattern', 'like', $like)
                    ->orWhere('english_question', 'like', $like)
                    ->orWhereIn('id', ChatbotQueryPhrasing::query()->where('phrasing', 'like', $like)->select('saved_query_id'));
            }))
            ->select('chatbot_saved_queries.*')
            ->selectSub(
                ChatbotQueryPhrasing::query()
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('chatbot_query_phrasings.saved_query_id', 'chatbot_saved_queries.id')
                    ->where('chatbot_query_phrasings.status', ChatbotQueryPhrasing::ON),
                'phrasings_on',
            )
            ->orderByRaw('last_used_at IS NULL')
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', max(1, $page));
    }

    /** How many saved queries there are, for the tab's label. */
    public function count(): int
    {
        return ChatbotSavedQuery::query()->count();
    }

    public function find(int $id): ?ChatbotSavedQuery
    {
        return ChatbotSavedQuery::query()->find($id);
    }

    /**
     * The phrasings that are still on, grouped by language: English first,
     * then the school's languages in their order, then any other.
     *
     * @return array<string, list<array{id: int, text: string, source: string, uses: int}>>
     */
    public function phrasings(int $savedQueryId): array
    {
        $groups = [];

        ChatbotQueryPhrasing::query()
            ->where('saved_query_id', $savedQueryId)
            ->where('status', ChatbotQueryPhrasing::ON)
            ->orderBy('id')
            ->get(['id', 'phrasing', 'language', 'source', 'uses_count'])
            ->each(function (ChatbotQueryPhrasing $p) use (&$groups) {
                $groups[(string) $p->language][] = [
                    'id' => (int) $p->id,
                    'text' => (string) $p->phrasing,
                    'source' => (string) $p->source,
                    'uses' => (int) $p->uses_count,
                ];
            });

        $order = array_flip(array_keys(LanguageAdmin::LANGUAGES));
        uksort($groups, fn ($a, $b) => [$order[$a] ?? 99, $a] <=> [$order[$b] ?? 99, $b]);

        return $groups;
    }

    /**
     * Phrasings of this query that another saved query has too, in the same
     * language (plan §7.2): the bot cannot tell which one is meant.
     *
     * A clash found while the query was kept is stored with both phrasings
     * switched off (P3, PhrasingChecker): neither is used and the bot asks
     * Claude. `on` says whether this query's copy is still used, so it can
     * be removed here.
     *
     * @return list<array{id: int, on: bool, language: string, text: string, other_id: int, other_pattern: string}>
     */
    public function clashes(int $savedQueryId): array
    {
        $mine = ChatbotQueryPhrasing::query()
            ->where('saved_query_id', $savedQueryId)
            ->get(['id', 'status', 'language', 'normalized', 'phrasing']);

        if ($mine->isEmpty()) {
            return [];
        }

        $others = ChatbotQueryPhrasing::query()
            ->join('chatbot_saved_queries as q', 'q.id', '=', 'chatbot_query_phrasings.saved_query_id')
            ->where('chatbot_query_phrasings.saved_query_id', '<>', $savedQueryId)
            ->whereIn('chatbot_query_phrasings.normalized', $mine->pluck('normalized')->unique()->values()->all())
            ->get(['chatbot_query_phrasings.language', 'chatbot_query_phrasings.normalized', 'q.id as other_id', 'q.pattern as other_pattern']);

        $out = [];

        foreach ($others as $other) {
            $hit = $mine->first(fn ($m) => $m->normalized === $other->normalized && $m->language === $other->language);

            if ($hit === null) {
                continue;
            }

            $key = $other->language.'|'.$other->normalized.'|'.$other->getAttribute('other_id');
            $out[$key] = [
                'id' => (int) $hit->id,
                'on' => (string) $hit->status === ChatbotQueryPhrasing::ON,
                'language' => (string) $other->language,
                'text' => (string) $hit->phrasing,
                'other_id' => (int) $other->getAttribute('other_id'),
                'other_pattern' => (string) $other->getAttribute('other_pattern'),
            ];
        }

        return array_values($out);
    }

    /**
     * The saved queries on the page that have at least one clash, as ids,
     * so the list can mark them without a query per row.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public function clashing(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $mine = ChatbotQueryPhrasing::query()->whereIn('saved_query_id', $ids)->select(['saved_query_id', 'language', 'normalized']);

        return DB::query()
            ->fromSub($mine, 'm')
            ->join('chatbot_query_phrasings as o', function ($join) {
                $join->on('o.normalized', '=', 'm.normalized')
                    ->on('o.language', '=', 'm.language')
                    ->on('o.saved_query_id', '<>', 'm.saved_query_id');
            })
            ->distinct()
            ->pluck('m.saved_query_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /** Switch a saved query on (an admin's approval) or off. */
    public function switch(int $id, bool $on, User $by): ChatbotSavedQuery
    {
        return DB::transaction(function () use ($id, $on, $by) {
            $query = ChatbotSavedQuery::query()->lockForUpdate()->find($id);

            if ($query === null) {
                throw new InvalidArgumentException(__('That saved query is no longer there.'));
            }

            $query->forceFill(['status' => $on ? ChatbotSavedQuery::APPROVED : ChatbotSavedQuery::OFF])->save();

            $this->activity->log(
                $on ? 'chatbot.saved_query_on' : 'chatbot.saved_query_off',
                sprintf('%s chatbot saved query #%d (by %s)', $on ? 'Switched on' : 'Switched off', $query->id, $by->name),
                subjectLabel: 'Chatbot saved query #'.$query->id,
            );

            return $query;
        });
    }

    /** Take one phrasing off its saved query. The row stays, switched off. */
    public function removePhrasing(int $phrasingId, User $by): void
    {
        DB::transaction(function () use ($phrasingId, $by) {
            $phrasing = ChatbotQueryPhrasing::query()->lockForUpdate()->find($phrasingId);

            if ($phrasing === null) {
                throw new InvalidArgumentException(__('That phrasing is no longer there.'));
            }

            $phrasing->forceFill(['status' => ChatbotQueryPhrasing::OFF])->save();

            $this->activity->log(
                'chatbot.phrasing_removed',
                sprintf('Removed phrasing #%d from chatbot saved query #%d (by %s)', $phrasing->id, $phrasing->saved_query_id, $by->name),
                subjectLabel: 'Chatbot saved query #'.$phrasing->saved_query_id,
            );
        });
    }

    /**
     * The learnt follow-ups that start from this query (plan §9.4): asked
     * right after it, the wording leads to another saved query without
     * Claude. On ones first, then the removed ones - SavedQueries' order.
     *
     * @return list<array{id: int, text: string, language: string, to_id: int, to_pattern: string, uses: int, on: bool}>
     */
    public function followups(ChatbotSavedQuery $query): array
    {
        return $this->savedQueries()->followupsOf($query)
            ->map(fn (ChatbotQueryFollowup $f) => [
                'id' => (int) $f->id,
                'text' => (string) $f->pattern,
                'language' => (string) $f->language,
                'to_id' => (int) $f->to_saved_query_id,
                'to_pattern' => (string) ($f->toQuery?->pattern ?? '—'),
                'uses' => (int) $f->uses_count,
                'on' => (string) $f->status === ChatbotQueryFollowup::ON,
            ])
            ->values()
            ->all();
    }

    /**
     * Take one learnt follow-up off. The row stays, switched off, so the same
     * two steps are not learnt again; the next time, Claude answers step 2.
     */
    public function removeFollowup(int $followupId, User $by): void
    {
        DB::transaction(function () use ($followupId, $by) {
            $followup = ChatbotQueryFollowup::query()->lockForUpdate()->find($followupId);

            if ($followup === null || ! $this->savedQueries()->removeFollowup($followupId)) {
                throw new InvalidArgumentException(__('That follow-up is no longer there.'));
            }

            $this->activity->log(
                'chatbot.followup_removed',
                sprintf('Removed follow-up #%d from chatbot saved query #%d (by %s)', $followup->id, $followup->from_saved_query_id, $by->name),
                subjectLabel: 'Chatbot saved query #'.$followup->from_saved_query_id,
            );
        });
    }

    /**
     * The named params the query needs, in a stable order. The column holds
     * either a list of names or a map of name => slot.
     *
     * @return list<string>
     */
    public function params(ChatbotSavedQuery $query): array
    {
        $params = $query->params;

        if (! is_array($params)) {
            return [];
        }

        $names = array_is_list($params) ? $params : array_keys($params);

        return array_values(array_unique(array_filter(array_map('strval', $names), fn (string $n) => isset(self::PARAM_SLOTS[$n]))));
    }

    /**
     * Which boxes "Run as me" shows: the slots behind the query's params.
     *
     * @return list<string> slot names (class_id, section_id, date, from, to, month, gender, number)
     */
    public function slotsNeeded(ChatbotSavedQuery $query): array
    {
        return array_values(array_unique(array_map(fn (string $p) => self::PARAM_SLOTS[$p], $this->params($query))));
    }

    /**
     * Run the saved query for this person, under their own scope, exactly as
     * the chat would. Never throws for a bad query: the result says why.
     *
     * @param  array{class_id?: ?int, section_id?: ?int, date?: ?string, month?: ?string, from?: ?string, to?: ?string, gender?: ?string, number?: int|float|null}  $slots
     */
    public function runAsMe(User $user, bool $isParent, ChatbotSavedQuery $query, array $slots): QueryResult
    {
        /** @var QueryRunner $runner resolved here, so the list works without it (and tests stand in for it) */
        $runner = app(QueryRunner::class);

        return $runner->run($user, $isParent, (string) $query->sql, $slots);
    }

    /**
     * What the role key means, in words, for the list: a role's name when the
     * key names roles, else the key itself.
     *
     * @param  list<string>  $keys
     * @return array<string, string> key => label
     */
    public function roleLabels(array $keys): array
    {
        $names = Role::query()->pluck('name', 'id')->all();
        $codes = Role::query()->pluck('name', 'code')->all();
        $out = [];

        foreach (array_unique($keys) as $key) {
            $parts = preg_split('/[\s,|+]+/', (string) preg_replace('/^roles?:/', '', $key)) ?: [];
            $labels = [];

            foreach ($parts as $part) {
                if ($part === '') {
                    continue;
                }

                $labels[] = ctype_digit($part) ? ($names[(int) $part] ?? $part) : ($codes[$part] ?? $part);
            }

            $out[$key] = $labels !== [] ? implode(', ', $labels) : $key;
        }

        return $out;
    }

    /** The English template a saved query shows, for the drawer. */
    public function summary(ChatbotSavedQuery $query): string
    {
        $templates = is_array($query->summary_templates) ? $query->summary_templates : [];

        return (string) ($templates[Phrases::ENGLISH] ?? (reset($templates) ?: ''));
    }

    /** Resolved when needed, so the list works without it. */
    private function savedQueries(): SavedQueries
    {
        return app(SavedQueries::class);
    }
}
