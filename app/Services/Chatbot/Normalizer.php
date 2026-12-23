<?php

namespace App\Services\Chatbot;

use App\Models\KbSynonym;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Turns a question - English, Roman Hinglish or Devanagari Hindi - into the
 * canonical words the matcher works with.
 *
 * The steps, in order, and why the order matters:
 *
 *   1. lowercase, Devanagari to Roman (Transliterator), a typed date to one
 *      token, punctuation to spaces;
 *   2. multi-word phrases joined ("roll number" -> rollno) - before splitting,
 *      or "number" would be thrown away as a stop word;
 *   3. each word through the synonym map (config + the school's kb_synonyms)
 *      to one canonical word: hajiri, upasthiti, attendence -> attendance;
 *   4. a word still unknown and long enough is fuzzy-corrected against the
 *      vocabulary (Levenshtein), so "attandence" still works;
 *   5. stop words dropped.
 *
 * Every token keeps its raw spelling too: a student's name is matched on
 * what was typed, not on what the fuzzy step thought it resembled.
 */
#[Scoped]
final class Normalizer
{
    /**
     * Words that only Roman Hindi uses - grammar, not school words ("fees",
     * "attendance" are said in both). Told apart from English by isEnglish().
     */
    private const HINGLISH_MARKERS = [
        'hai', 'hain', 'ho', 'tha', 'thi', 'kya', 'kyu', 'kyun', 'kyon', 'kaise', 'kaisa', 'kaisi',
        'kitna', 'kitne', 'kitni', 'kaun', 'kon', 'kaunsa', 'konsa', 'kab', 'kahan', 'kaha', 'kis', 'kisne', 'kiska', 'kiski', 'kiske',
        'ka', 'ki', 'ke', 'ko', 'se', 'mein', 'mai', 'par', 'liye', 'aur', 'ya', 'bhi', 'nahi', 'nahin', 'nhi',
        'karein', 'karen', 'kare', 'karo', 'karna', 'karte', 'karta', 'kar', 'hua', 'hui', 'hue', 'raha', 'rahi', 'rahe',
        'gaya', 'gayi', 'gaye', 'abhi', 'aaj', 'kal', 'batao', 'bataiye', 'bataye', 'bataen', 'dikhao', 'dikhaiye', 'chahiye',
        'mera', 'meri', 'mere', 'hamara', 'hamare', 'apna', 'apne', 'apni', 'wala', 'wali', 'wale', 'sabhi', 'kitno',
        'bacche', 'bachche', 'baccha', 'bachcha', 'jama', 'lagayein', 'lagaye', 'bharein', 'bhare', 'dekhein', 'dekhe',
    ];

    /** English grammar words a Hinglish question would not carry. */
    private const ENGLISH_MARKERS = [
        'what', 'how', 'who', 'whom', 'whose', 'when', 'where', 'which', 'why', 'is', 'are', 'was', 'were',
        'do', 'does', 'did', 'can', 'could', 'will', 'should', 'the', 'of', 'in', 'on', 'for', 'to', 'my', 'me',
        'show', 'list', 'give', 'tell', 'find', 'many', 'much', 'today', 'yesterday', 'please', 'with', 'from', 'this', 'that',
    ];

    /**
     * "nai" is "nahi" (not) before one of these ("nai aaya", "nai hai") and
     * "nayi" (new) anywhere else ("nai admission"). config chatbot.spellings
     * folds every other loose spelling.
     */
    private const NAI_VERBS = [
        'aaya', 'aaye', 'aayi', 'aai', 'aya', 'ayi', 'aye', 'hai', 'hain', 'tha', 'thi', 'the', 'hua', 'hui', 'hue',
        'aate', 'aata', 'aati', 'kiya', 'kiye', 'ki', 'mila', 'mile', 'mili', 'diya', 'diye', 'di', 'hoga', 'hogi',
    ];

    /** Unicode script => the language code a question in it is given (language()). */
    private const SCRIPTS = [
        'Devanagari' => 'hi',
        'Bengali' => 'bn',
        'Gurmukhi' => 'pa',
        'Gujarati' => 'gu',
        'Tamil' => 'ta',
        'Telugu' => 'te',
        'Kannada' => 'kn',
        'Malayalam' => 'ml',
        'Oriya' => 'or',
        'Arabic' => 'ur',
    ];

    /** @var array<string, string>|null word => canonical, config merged with the school's own */
    private ?array $synonyms = null;

    /** @var array<string, true> */
    private array $stopWords;

    /** @var array<string, string> phrase => replacement, longest first */
    private array $phrases;

    private Transliterator $transliterator;

    /** @var array<int, list<string>> extra vocabulary by word length, for fuzzy matching */
    private array $vocabulary = [];

    public function __construct()
    {
        $this->stopWords = array_fill_keys((array) config('chatbot.stop_words', []), true);

        $phrases = (array) config('chatbot.phrases', []);
        uksort($phrases, fn ($a, $b) => mb_strlen((string) $b) <=> mb_strlen((string) $a));
        $this->phrases = $phrases;

        $this->transliterator = new Transliterator((array) config('chatbot.hindi_words', []));
    }

    /** After a synonym is added or removed, and between tests. */
    public function forget(): void
    {
        $this->synonyms = null;
    }

    /**
     * A word the vocabulary already has an opinion on: a synonym, a
     * canonical word, a stop word or a month. Learning never redefines one.
     */
    public function isKnownWord(string $word): bool
    {
        $word = mb_strtolower($word);

        return isset($this->synonyms()[$word])
            || $this->isCanonical($word)
            || isset($this->stopWords[$word])
            || isset(config('chatbot.months', [])[$word]);
    }

    /** A word some synonym maps to - the only thing a learned synonym may point at. */
    public function isCanonical(string $word): bool
    {
        return in_array(mb_strtolower($word), $this->synonyms(), true);
    }

    /** @return list<string> every canonical word, sorted - stable, for a cached prompt */
    public function canonicalWords(): array
    {
        $words = array_values(array_unique(array_map('strval', $this->synonyms())));
        sort($words, SORT_STRING);

        return $words;
    }

    /**
     * Whether a question is in English - the only language the bot takes
     * (owner, 2026-10-22). Not English:
     *
     *   - any letter outside the Latin script (Devanagari, Bengali, Urdu...);
     *   - Roman Hindi ("aaj kitne bacche absent hai"): more Hinglish grammar
     *     words than English ones. Counted, not "any one": a name such as
     *     Abhi is also a Hinglish word, and "phone of Abhi" is English.
     *
     * Words that say nothing either way ("fees", "VI A") count as English.
     */
    public static function isEnglish(string $text): bool
    {
        if (preg_match('/(?=\p{L})\P{Latin}/u', $text)) {
            return false;
        }

        preg_match_all('/\p{L}+/u', mb_strtolower($text), $matches);
        $words = array_count_values(self::folded($matches[0]));

        $hinglish = array_sum(array_intersect_key($words, array_flip(self::HINGLISH_MARKERS)));
        $english = array_sum(array_intersect_key($words, array_flip(self::ENGLISH_MARKERS)));

        return $hinglish <= $english;
    }

    /**
     * The language a question is in (owner, 2026-11-28: with Claude a
     * question may come in any language):
     *
     *   - letters of another script name it at once - Devanagari is `hi`
     *     (Marathi reads as Hindi: one script, one set of phrasings), Bengali
     *     `bn`, Gurmukhi `pa`, Gujarati `gu`, Tamil `ta`, Telugu `te`, Kannada
     *     `kn`, Malayalam `ml`, Odia `or`, Arabic script `ur`; any other
     *     non-Latin script `other`;
     *   - Latin letters are Hinglish (`hi-Latn`) when they carry more Roman
     *     Hindi grammar words than English ones, else English (`en`) - the
     *     same count isEnglish() makes.
     */
    public static function language(string $text): string
    {
        foreach (self::SCRIPTS as $script => $code) {
            if (preg_match('/\p{'.$script.'}/u', $text) === 1) {
                return $code;
            }
        }

        if (preg_match('/(?=\p{L})\P{Latin}/u', $text) === 1) {
            return 'other';
        }

        return self::isEnglish($text) ? 'en' : 'hi-Latn';
    }

    /**
     * Loose Hinglish spellings to the one spelling the lists use (config
     * chatbot.spellings, language hi-Latn): "keyse" -> "kaise", "nhi" ->
     * "nahi", "larkiyan" -> "ladkiyan". English words are never in the list.
     *
     * @param  list<string>  $words  lowercased
     * @return list<string>
     */
    public static function folded(array $words): array
    {
        $spellings = (array) config('chatbot.spellings', []);
        $words = array_values($words);
        $out = [];

        foreach ($words as $i => $word) {
            if ($word === 'nai') {
                $out[] = in_array($words[$i + 1] ?? '', self::NAI_VERBS, true) ? 'nahi' : 'nai';

                continue;
            }

            $out[] = (string) ($spellings[$word] ?? $word);
        }

        return $out;
    }

    /**
     * Words the fuzzy step may correct towards, on top of the synonym map -
     * the help articles' own words, the menu labels.
     *
     * @param  iterable<string>  $words
     */
    public function useVocabulary(iterable $words): void
    {
        $byLength = [];

        foreach ($this->synonyms() as $word => $canonical) {
            $byLength[mb_strlen($word)][$word] = true;
        }

        foreach ($words as $word) {
            $byLength[mb_strlen($word)][$word] = true;
        }

        foreach ((array) config('chatbot.months', []) as $word => $n) {
            $byLength[mb_strlen((string) $word)][(string) $word] = true;
        }

        $this->vocabulary = array_map(fn (array $set) => array_keys($set), $byLength);
    }

    /** Lowercased, transliterated, punctuation gone, phrases joined. */
    public function roman(string $text): string
    {
        $text = mb_strtolower($this->transliterator->toRoman($text));

        // A typed date becomes one token ("12/09/2026" -> dt20260912) before
        // the slashes go.
        $text = (string) preg_replace_callback(
            '/\b(\d{1,2})[\/.\-](\d{1,2})(?:[\/.\-](\d{2,4}))?\b/',
            function (array $m) {
                $year = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : CarbonImmutable::today()->year;
                $year = $year < 100 ? 2000 + $year : $year;

                return checkdate((int) $m[2], (int) $m[1], $year)
                    ? sprintf(' dt%04d%02d%02d ', $year, (int) $m[2], (int) $m[1])
                    : ' ';
            },
            $text,
        );

        $text = (string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        $text = ' '.implode(' ', self::folded($text === '' ? [] : explode(' ', $text))).' ';

        foreach ($this->phrases as $phrase => $replacement) {
            $text = str_replace(' '.$phrase.' ', ' '.$replacement.' ', $text);
        }

        return trim($text);
    }

    /**
     * Every word of the question, raw and canonical.
     *
     * `word` is the canonical word, or null for a stop word; `known` says
     * whether it came from the vocabulary (synonym, stop word, number) rather
     * than being a word nobody has heard of - those are the candidates for a
     * student's name.
     *
     * @return list<array{raw: string, word: ?string, known: bool, fuzzy: bool}>
     */
    public function tokens(string $text): array
    {
        $roman = $this->roman($text);
        $tokens = [];

        foreach ($roman === '' ? [] : explode(' ', $roman) as $raw) {
            $tokens[] = $this->token($raw);
        }

        return $tokens;
    }

    /**
     * The canonical content words of a text, in order, without fuzzy
     * correction - what a help article is indexed by.
     *
     * @return list<string>
     */
    public function words(string $text): array
    {
        $words = [];

        foreach (explode(' ', $this->roman($text)) as $raw) {
            if ($raw === '' || isset($this->stopWords[$raw])) {
                continue;
            }

            $words[] = $this->canonical($raw) ?? $this->stem($raw);
        }

        return array_values(array_filter($words, fn (string $w) => ! isset($this->stopWords[$w])));
    }

    /** @return array{raw: string, word: ?string, known: bool, fuzzy: bool, vocab?: bool, corrected?: string} */
    private function token(string $raw): array
    {
        if (ctype_digit($raw) || str_starts_with($raw, 'dt') && ctype_digit(substr($raw, 2))) {
            return ['raw' => $raw, 'word' => $raw, 'known' => true, 'fuzzy' => false];
        }

        $canonical = $this->canonical($raw);

        if ($canonical !== null) {
            return ['raw' => $raw, 'word' => $canonical, 'known' => true, 'fuzzy' => false];
        }

        if (isset($this->stopWords[$raw])) {
            return ['raw' => $raw, 'word' => null, 'known' => true, 'fuzzy' => false];
        }

        if (isset(config('chatbot.months', [])[$raw])) {
            return ['raw' => $raw, 'word' => $this->stem($raw), 'known' => true, 'fuzzy' => false];
        }

        // Known only because a help doc uses it - which may be a name in an
        // example ("Sharma"), so it is flagged for the name search (`vocab`).
        if ($this->inVocabulary($raw)) {
            return ['raw' => $raw, 'word' => $this->stem($raw), 'known' => true, 'fuzzy' => false, 'vocab' => true];
        }

        $stem = $this->stem($raw);

        if ($stem !== $raw && $this->inVocabulary($stem)) {
            return ['raw' => $raw, 'word' => $stem, 'known' => true, 'fuzzy' => false, 'vocab' => true];
        }

        $corrected = $this->fuzzy($raw);

        if ($corrected !== null) {
            return ['raw' => $raw, 'word' => $this->canonical($corrected) ?? $corrected, 'known' => false, 'fuzzy' => true, 'corrected' => $corrected];
        }

        return ['raw' => $raw, 'word' => $stem, 'known' => false, 'fuzzy' => false];
    }

    private function canonical(string $word): ?string
    {
        $synonyms = $this->synonyms();

        return $synonyms[$word] ?? null;
    }

    /** "photographs" -> "photograph"; leaves "class", "address" and short words alone. */
    private function stem(string $word): string
    {
        return mb_strlen($word) >= 4 && str_ends_with($word, 's') && ! str_ends_with($word, 'ss')
            ? mb_substr($word, 0, -1)
            : $word;
    }

    private function inVocabulary(string $word): bool
    {
        return in_array($word, $this->vocabulary[mb_strlen($word)] ?? [], true);
    }

    /** The nearest vocabulary word within the allowed edits, or null. */
    private function fuzzy(string $word): ?string
    {
        $length = mb_strlen($word);
        $max = (int) config('chatbot.fuzzy.max_distance', 2);

        if ($length < (int) config('chatbot.fuzzy.min_length', 5) || ! ctype_alpha($word)) {
            return null;
        }

        $best = null;
        $bestDistance = $max + 1;

        for ($l = $length - $max; $l <= $length + $max; $l++) {
            foreach ($this->vocabulary[$l] ?? [] as $candidate) {
                // Short vocabulary words are too easy to reach. And a slip keeps
                // its first letter ("atendence", "agust") - without that rule a
                // name was taken for a word: "Aadrika" became "tarika" (how).
                // (string): a numeric word used as an array key comes back an int.
                $candidate = (string) $candidate;

                if (mb_strlen($candidate) < 4 || ! str_starts_with($candidate, $word[0])) {
                    continue;
                }

                $distance = levenshtein($word, $candidate);

                if ($distance < $bestDistance) {
                    $best = $candidate;
                    $bestDistance = $distance;
                }
            }
        }

        return $best;
    }

    /** @return array<string, string> */
    private function synonyms(): array
    {
        if ($this->synonyms !== null) {
            return $this->synonyms;
        }

        $synonyms = (array) config('chatbot.synonyms', []);

        try {
            if (Schema::hasTable('kb_synonyms')) {
                foreach (KbSynonym::query()->get(['word', 'canonical']) as $row) {
                    $synonyms[mb_strtolower((string) $row->word)] = mb_strtolower((string) $row->canonical);
                }
            }
        } catch (Throwable) {
            // No database (a console command before migrate): the built-in list alone.
        }

        return $this->synonyms = $synonyms;
    }
}
