<?php

namespace App\Services\Chatbot\Saved;

use App\Models\ChatbotQueryPhrasing;
use App\Models\ChatbotSavedQuery;
use App\Services\Chatbot\Normalizer;

/**
 * Checks the phrasings Claude wrote for a saved query before any is kept
 * (docs/design/chatbot-rag-plan.md §7.2, §8.5). A phrasing is dropped when:
 *
 *   - its placeholders differ from the query's ({class} cannot link to a
 *     query without it, and a query that needs {date} cannot be reached
 *     without one);
 *   - it holds a word that flips the meaning against the English question -
 *     present / absent, paid / due, boys / girls, above / below, in every
 *     language that has stored phrasings (उपस्थित / अनुपस्थित, hazir / gayab,
 *     जमा / बकाया ...);
 *   - another saved query of the same role already has it in the same
 *     language: then neither is kept - this one is stored switched off and
 *     the other one is switched off too, so the clash shows on Bot training
 *     and the bot never guesses between the two;
 *   - this query already has it (on, or removed by an admin).
 */
final class PhrasingChecker
{
    /**
     * Words that carry one side of a meaning, per concept: +1 and -1 are
     * opposites. Roman words as typed or as the Transliterator spells the
     * Devanagari ones (अनुपस्थित -> anupasthit, बकाया -> bakaya), plus the
     * canonical words the Normalizer maps synonyms to.
     */
    private const OPPOSITES = [
        'attendance' => [
            1 => ['present', 'presents', 'hazir', 'hajir', 'haajir', 'haazir', 'upasthit', 'upastit'],
            -1 => ['absent', 'absents', 'absentee', 'absentees', 'absence', 'missing', 'gayab', 'gaayab', 'gairhazir', 'gairhajir',
                'gairhaajir', 'anupasthit', 'anupastit'],
        ],
        'fees' => [
            1 => ['paid', 'payment', 'collected', 'collection', 'received', 'deposited', 'jama', 'jamaa', 'bhari', 'bhara', 'chukaya', 'chukai'],
            -1 => ['due', 'dues', 'unpaid', 'pending', 'balance', 'outstanding', 'arrear', 'arrears', 'remaining', 'owing', 'baki', 'baaki',
                'bakaya', 'bakaaya', 'bakiya'],
        ],
        'gender' => [
            1 => ['boy', 'boys', 'male', 'males', 'ladka', 'ladke', 'ladkon', 'ladaka', 'ladake', 'ladakon', 'beta', 'bete'],
            -1 => ['girl', 'girls', 'female', 'females', 'ladki', 'ladkiyan', 'ladkiya', 'ladkiyon', 'ladaki', 'ladakiyan', 'ladakiya',
                'ladakiyon', 'beti', 'betiyan', 'chhatraen', 'chhatrayen'],
        ],
        'compare' => [
            1 => ['above', 'more', 'over', 'greater', 'higher', 'highest', 'most', 'zyada', 'jyada', 'jada', 'adhik', 'upar', 'oopar', 'jyaada', 'zyaada'],
            -1 => ['below', 'less', 'under', 'lower', 'lowest', 'least', 'fewer', 'kam', 'neeche', 'niche', 'low'],
        ],
    ];

    public function __construct(
        private readonly Pattern $pattern,
        private readonly Normalizer $normalizer,
    ) {}

    /**
     * The phrasings that may be kept for this saved query, normalized. Each
     * input may say its `source` (claude | asked | admin); an asked one is a
     * real question, so it is not checked for opposite words - its words are
     * the meaning.
     *
     * @param  list<array{language: string, text: string, source?: string, chat_log_id?: ?int}>  $phrasings
     * @param  list<string>  $slotKeys  the query's placeholders ({class}, {date} ...)
     * @return list<array{language: string, text: string, normalized: string, source: string, chat_log_id: ?int}>
     */
    public function filter(array $phrasings, array $slotKeys, string $english, int $savedQueryId): array
    {
        $saved = ChatbotSavedQuery::query()->find($savedQueryId);

        if ($saved === null) {
            return [];
        }

        sort($slotKeys);
        $slotKeys = array_values(array_unique($slotKeys));
        $meaning = $this->polarity($english);

        $existing = ChatbotQueryPhrasing::query()
            ->where('saved_query_id', $savedQueryId)
            ->get(['language', 'normalized'])
            ->map(fn (ChatbotQueryPhrasing $p) => $p->language.'|'.$p->normalized)
            ->flip()
            ->all();

        $kept = [];

        foreach ($phrasings as $item) {
            $text = trim(mb_substr((string) ($item['text'] ?? ''), 0, 400));
            $language = mb_substr((string) ($item['language'] ?? ''), 0, 12);
            $source = in_array($item['source'] ?? null, [ChatbotQueryPhrasing::SOURCE_ASKED, ChatbotQueryPhrasing::SOURCE_ADMIN], true)
                ? (string) $item['source']
                : ChatbotQueryPhrasing::SOURCE_CLAUDE;

            if ($text === '' || $language === '') {
                continue;
            }

            $read = $this->pattern->phrasing($text);
            $normalized = $read['normalized'];
            $key = $language.'|'.$normalized;

            if ($normalized === '' || isset($existing[$key]) || $read['placeholders'] !== $slotKeys) {
                continue;
            }

            if ($source === ChatbotQueryPhrasing::SOURCE_CLAUDE && ! $this->sameMeaning($meaning, $this->polarity($text))) {
                continue;
            }

            $existing[$key] = true;
            $row = ['language' => $language, 'text' => $text, 'normalized' => $normalized, 'source' => $source, 'chat_log_id' => $item['chat_log_id'] ?? null];

            if ($this->clash($saved, $row)) {
                continue;
            }

            $kept[] = $row;
        }

        return $kept;
    }

    /**
     * Each concept's sides a text names - roman words as typed and the
     * Normalizer's canonical words, so "nahi aaye" (absent) counts too.
     *
     * @return array<string, list<int>>
     */
    public function polarity(string $text): array
    {
        $text = (string) preg_replace('/\{[a-z_]+\}/u', ' ', $text);
        $roman = preg_split('/\s+/u', $this->normalizer->roman($text)) ?: [];
        $words = array_flip(array_filter([...$roman, ...$this->normalizer->words($text)], fn ($w) => $w !== ''));
        $out = [];

        foreach (self::OPPOSITES as $concept => $sides) {
            foreach ($sides as $side => $list) {
                foreach ($list as $word) {
                    if (isset($words[$word])) {
                        $out[$concept][] = $side;

                        break;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Whether a phrasing says no side the question does not: every side it
     * names, the question names too. "present" for an "absent" question, or
     * "girls" for a question about all students, changes what is answered.
     *
     * @param  array<string, list<int>>  $question
     * @param  array<string, list<int>>  $phrasing
     */
    public function sameMeaning(array $question, array $phrasing): bool
    {
        foreach ($phrasing as $concept => $sides) {
            if (array_diff($sides, $question[$concept] ?? []) !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * Another saved query of this role has the phrasing in this language:
     * neither is kept. This one is stored off and the other's switched off,
     * so Bot training shows the pair.
     *
     * @param  array{language: string, text: string, normalized: string, source: string, chat_log_id: ?int}  $row
     */
    private function clash(ChatbotSavedQuery $saved, array $row): bool
    {
        $others = ChatbotQueryPhrasing::query()
            ->join('chatbot_saved_queries as q', 'q.id', '=', 'chatbot_query_phrasings.saved_query_id')
            ->where('q.role_key', $saved->role_key)
            ->where('q.id', '<>', $saved->id)
            ->where('chatbot_query_phrasings.language', $row['language'])
            ->where('chatbot_query_phrasings.normalized', $row['normalized'])
            ->pluck('chatbot_query_phrasings.id');

        if ($others->isEmpty()) {
            return false;
        }

        ChatbotQueryPhrasing::query()->whereIn('id', $others->all())->update(['status' => ChatbotQueryPhrasing::OFF]);

        ChatbotQueryPhrasing::create([
            'saved_query_id' => $saved->id,
            'phrasing' => $row['text'],
            'normalized' => $row['normalized'],
            'language' => $row['language'],
            'source' => $row['source'],
            'status' => ChatbotQueryPhrasing::OFF,
            'chat_log_id' => $row['chat_log_id'],
        ]);

        return true;
    }
}
