<?php

namespace App\Services\Chatbot;

use Illuminate\Container\Attributes\Scoped;

/**
 * Scores a question against every written answer: help articles, "where is"
 * menu entries, and the data intents' example phrasings (those only ever
 * reach "Did you mean" - a data answer needs its own pattern to fire).
 *
 * Search-engine style (owner, 2026-10-22): the score is keyword overlap
 * weighted by rarity (a word every article has, like "student", says
 * little): 70% how much of the question the item covers - a title word
 * counts fully, a help-doc keyword 0.8, a word from the steps 0.35 - and 30%
 * how much of the item's title the question covers. Two question words that
 * stand side by side in a title, in the same order, add a little more.
 * 0..1, compared with config chatbot.thresholds.
 *
 * Words are compared by their root (root()), so "adding", "added" and "add"
 * are one word, as are "issue", "issued" and "issuing".
 */
#[Scoped]
final class KnowledgeIndex
{
    /** Question words that steer the intents but say nothing about which article. */
    public const SIGNALS = ['how', 'who', 'where', 'all', 'today', 'yesterday'];

    /** Added when two question words sit next to each other, in order, in a title. */
    private const PHRASE_BONUS = 0.05;

    /**
     * @var list<array{key: string, type: string, title: array<string, true>, keywords: array<string, true>, body: array<string, true>, title_roots: array<string, true>, keyword_roots: array<string, true>, body_roots: array<string, true>, title_seq: list<string>}>|null
     */
    private ?array $items = null;

    /** @var array<string, int> how many items each root appears in */
    private array $df = [];

    public function __construct(
        private readonly Normalizer $normalizer,
        private readonly HelpLibrary $library,
        private readonly HelpAnswers $help,
        private readonly IntentCatalogue $intents,
    ) {}

    /** @return list<string> every word in the index - the fuzzy step's vocabulary */
    public function vocabulary(): array
    {
        $words = [];

        foreach ($this->items() as $item) {
            $words += $item['title'] + $item['keywords'] + $item['body'];
        }

        return array_map('strval', array_keys($words));
    }

    /**
     * Every item's score for these canonical words, best first. Items the
     * person may not read are scored too - the caller filters, so it can
     * tell "nothing matched" from "matched, but not yours".
     *
     * @param  list<string>  $words
     * @return list<array{key: string, type: string, score: float}>
     */
    public function rank(array $words, ?string $routeName, float $high): array
    {
        $isWhere = in_array('where', $words, true);
        $query = array_values(array_unique(array_map(
            fn (string $w) => self::root($w),
            array_values(array_diff($words, self::SIGNALS)),
        )));

        if ($query === []) {
            return [];
        }

        $items = $this->items();
        $n = count($items);
        $idf = [];
        $total = 0.0;

        foreach ($query as $w) {
            $idf[$w] = log(1 + $n / (1 + ($this->df[$w] ?? 0)));
            $total += $idf[$w];
        }

        $results = [];

        foreach ($items as $item) {
            $covered = 0.0;

            foreach ($query as $w) {
                $covered += $idf[$w] * match (true) {
                    isset($item['title_roots'][$w]) => 1.0,
                    isset($item['keyword_roots'][$w]) => 0.8,
                    isset($item['body_roots'][$w]) => 0.35,
                    default => 0.0,
                };
            }

            $recall = $total > 0 ? $covered / $total : 0.0;
            $titleCover = $this->cover($item['title_roots'], $query);
            $score = 0.7 * $recall + 0.3 * $titleCover;

            if ($score > 0 && $item['type'] !== 'intent' && $this->hasPhrase($item['title_seq'], $query)) {
                $score += self::PHRASE_BONUS;
            }

            if ($item['type'] === 'menu') {
                $score *= $isWhere ? 1.1 : 0.8;
            } elseif ($item['type'] === 'help' && $isWhere) {
                $score *= 0.9;
            } elseif ($item['type'] === 'intent') {
                // A suggestion at most: a data answer needs its own pattern.
                $score = min($score * 0.9, $high - 0.01);
            }

            if ($routeName !== null && $item['type'] === 'help' && in_array($routeName, $this->library->find($item['key'])['screens'] ?? [], true)) {
                $score += 0.05;
            }

            if ($score > 0) {
                $results[] = ['key' => $item['key'], 'type' => $item['type'], 'score' => round(min(1.0, $score), 3)];
            }
        }

        usort($results, fn ($a, $b) => $b['score'] <=> $a['score']);

        return $results;
    }

    /**
     * Search as you type: the finished words, plus the half-typed last one
     * read as the commonest title or keyword word it starts ("atten" ->
     * "attendance"). Ranked like a question.
     *
     * @param  list<string>  $words  canonical words of the finished part
     * @return list<array{key: string, type: string, score: float}>
     */
    public function complete(array $words, string $prefix, float $high): array
    {
        $prefix = mb_strtolower(trim($prefix));

        if (mb_strlen($prefix) >= 2) {
            $best = null;
            $bestDf = 0;

            foreach ($this->items() as $item) {
                foreach (array_keys($item['title'] + $item['keywords']) as $word) {
                    $word = (string) $word;

                    if ($word !== $prefix && str_starts_with($word, $prefix) && ($this->df[self::root($word)] ?? 0) > $bestDf) {
                        $best = $word;
                        $bestDf = $this->df[self::root($word)];
                    }
                }
            }

            $words[] = $best ?? $prefix;
        }

        return $this->rank($words, null, $high);
    }

    /**
     * A word's root for matching: common English endings off ("-ing",
     * "-ed", "-es", "-s", "-ies" to "-y"), a doubled letter left by the
     * ending single, a final "e" off - so "making" and "make" are both
     * "mak". Only ever compared with other roots, never shown. Words under
     * four letters and tokens with digits are left as they are.
     */
    public static function root(string $word): string
    {
        if (mb_strlen($word) < 4 || ! preg_match('/^[a-z]+$/', $word)) {
            return $word;
        }

        foreach ([['ies', 'y'], ['ied', 'y'], ['ing', ''], ['ed', ''], ['es', ''], ['s', '']] as [$ending, $to]) {
            if (! str_ends_with($word, $ending)) {
                continue;
            }

            // "status", "class" and "analysis" end in s without being plurals.
            if ($ending === 's' && preg_match('/(ss|us|is)$/', $word)) {
                break;
            }

            $base = substr($word, 0, -strlen($ending));

            // "using" and "used" are "use", not "us".
            if (strlen($base) < 3 && in_array($ending, ['ing', 'ed'], true)) {
                $base .= 'e';
            }

            if (strlen($base) >= 3) {
                // "stopped" -> "stop", "running" -> "run"; but "adding" stays
                // "add" (a short word is never cut) and "filled", "classes"
                // keep their ll and ss.
                if (strlen($base) > 3 && preg_match('/([b-df-hj-kmnp-rtv-y])\1$/', $base)) {
                    $base = substr($base, 0, -1);
                }

                $word = $base.$to;

                break;
            }
        }

        // "cancelled" and "cancel", "filled" and "fill": one l either way.
        if (strlen($word) >= 4 && str_ends_with($word, 'll')) {
            $word = substr($word, 0, -1);
        }

        if (strlen($word) >= 4 && str_ends_with($word, 'e')) {
            $word = substr($word, 0, -1);
        }

        return $word;
    }

    /**
     * How much of a title the question covers, 0..1.
     *
     * @param  array<string, true>  $title
     * @param  list<string>  $query
     */
    private function cover(array $title, array $query): float
    {
        return $title === [] ? 0.0 : count(array_intersect_key($title, array_flip($query))) / count($title);
    }

    /**
     * Whether two words that follow each other in the question also follow
     * each other in the title.
     *
     * @param  list<string>  $title
     * @param  list<string>  $query
     */
    private function hasPhrase(array $title, array $query): bool
    {
        $pairs = [];

        for ($i = 0; $i < count($title) - 1; $i++) {
            $pairs[$title[$i].' '.$title[$i + 1]] = true;
        }

        for ($i = 0; $i < count($query) - 1; $i++) {
            if (isset($pairs[$query[$i].' '.$query[$i + 1]])) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{key: string, type: string, title: array<string, true>, keywords: array<string, true>, body: array<string, true>, title_roots: array<string, true>, keyword_roots: array<string, true>, body_roots: array<string, true>, title_seq: list<string>}> */
    private function items(): array
    {
        if ($this->items !== null) {
            return $this->items;
        }

        $set = fn (string $text) => array_fill_keys(array_diff($this->normalizer->words($text), self::SIGNALS), true);
        $items = [];

        foreach ($this->library->articles() as $article) {
            $items[] = [
                'key' => $article['key'],
                'type' => 'help',
                'title' => $set($article['title']),
                'keywords' => $set(implode(' ', $article['keywords'])),
                'body' => $set(implode(' ', array_column($article['steps'], 'text')).' '.mb_substr($article['body'], 0, 2000)),
                'seq' => $article['title'],
            ];
        }

        foreach ($this->help->menuEntries() as $entry) {
            $items[] = [
                'key' => $entry['key'],
                'type' => 'menu',
                'title' => $set($entry['label']),
                'keywords' => $set($entry['path'].' screen page menu'),
                'body' => [],
                'seq' => $entry['label'],
            ];
        }

        foreach ($this->intents->keys() as $key) {
            $items[] = [
                'key' => $key,
                'type' => 'intent',
                'title' => $set($this->intents->label($key)),
                'keywords' => $set(implode(' ', $this->intents->examples($key))),
                'body' => [],
                'seq' => '',
            ];
        }

        $roots = fn (array $set) => array_fill_keys(array_map(fn ($w) => self::root((string) $w), array_keys($set)), true);
        $df = [];

        foreach ($items as $i => $item) {
            $items[$i]['title_roots'] = $roots($item['title']);
            $items[$i]['keyword_roots'] = $roots($item['keywords']);
            $items[$i]['body_roots'] = $roots($item['body']);
            $items[$i]['title_seq'] = array_values(array_map(
                fn (string $w) => self::root($w),
                array_diff($this->normalizer->words($item['seq']), self::SIGNALS),
            ));
            unset($items[$i]['seq']);

            foreach (array_keys($items[$i]['title_roots'] + $items[$i]['keyword_roots'] + $items[$i]['body_roots']) as $w) {
                $df[$w] = ($df[$w] ?? 0) + 1;
            }
        }

        $this->df = $df;

        return $this->items = $items;
    }
}
