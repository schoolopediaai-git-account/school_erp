<?php

namespace App\Services\Chatbot;

/**
 * Devanagari to Roman, spelt the way Hinglish is typed ("हाजिरी" -> "hajiri").
 *
 * Not a scholarly scheme (no diacritics, long and short vowels fold
 * together): the point is that a question typed in Hindi lands on the same
 * words as the same question typed in Roman Hinglish, so both languages run
 * on one vocabulary. A short dictionary of common words (config
 * chatbot.hindi_words) is checked first, because letter-by-letter rules
 * cannot know that आज is said "aaj".
 */
final class Transliterator
{
    private const VOWELS = [
        'अ' => 'a', 'आ' => 'a', 'इ' => 'i', 'ई' => 'i', 'उ' => 'u', 'ऊ' => 'u', 'ऋ' => 'ri',
        'ए' => 'e', 'ऐ' => 'ai', 'ओ' => 'o', 'औ' => 'au', 'ऑ' => 'o', 'ऍ' => 'e',
    ];

    private const MATRAS = [
        'ा' => 'a', 'ि' => 'i', 'ी' => 'i', 'ु' => 'u', 'ू' => 'u', 'ृ' => 'ri',
        'े' => 'e', 'ै' => 'ai', 'ो' => 'o', 'ौ' => 'au', 'ॉ' => 'o', 'ॅ' => 'e',
    ];

    private const CONSONANTS = [
        'क' => 'k', 'ख' => 'kh', 'ग' => 'g', 'घ' => 'gh', 'ङ' => 'n',
        'च' => 'ch', 'छ' => 'chh', 'ज' => 'j', 'झ' => 'jh', 'ञ' => 'n',
        'ट' => 't', 'ठ' => 'th', 'ड' => 'd', 'ढ' => 'dh', 'ण' => 'n',
        'त' => 't', 'थ' => 'th', 'द' => 'd', 'ध' => 'dh', 'न' => 'n',
        'प' => 'p', 'फ' => 'ph', 'ब' => 'b', 'भ' => 'bh', 'म' => 'm',
        'य' => 'y', 'र' => 'r', 'ल' => 'l', 'व' => 'v', 'श' => 'sh',
        'ष' => 'sh', 'स' => 's', 'ह' => 'h',
        // Precomposed nukta letters.
        'क़' => 'q', 'ख़' => 'kh', 'ग़' => 'g', 'ज़' => 'z', 'ड़' => 'd', 'ढ़' => 'dh', 'फ़' => 'f', 'य़' => 'y',
    ];

    /** A consonant followed by the nukta sign reads as another sound. */
    private const NUKTA = ['क' => 'q', 'ख' => 'kh', 'ग' => 'g', 'ज' => 'z', 'ड' => 'd', 'ढ' => 'dh', 'फ' => 'f', 'य' => 'y'];

    private const VIRAMA = '्';

    private const NUKTA_SIGN = '़';

    private const DIGITS = ['०' => '0', '१' => '1', '२' => '2', '३' => '3', '४' => '4', '५' => '5', '६' => '6', '७' => '7', '८' => '8', '९' => '9'];

    /**
     * An English letter written out in Devanagari, as a section is said:
     * "कक्षा 6 ए" is 6 A, "बी सेक्शन" is section B. Only a whole word.
     */
    private const LETTER_NAMES = [
        'ए' => 'a', 'बी' => 'b', 'सी' => 'c', 'डी' => 'd', 'ई' => 'e', 'एफ' => 'f', 'एफ़' => 'f',
    ];

    /**
     * Hindi-medium schools name sections अ, ब, स, द for A, B, C, D (owner,
     * 2026-11-28). Read so only as a lone letter right after a class number
     * (toRoman); anywhere else स is a word, not section C.
     */
    private const SECTION_LETTERS = ['अ' => 'a', 'ब' => 'b', 'स' => 'c', 'द' => 'd'];

    /** @param  array<string, string>  $dictionary  Devanagari word => Roman */
    public function __construct(private readonly array $dictionary = []) {}

    public static function hasDevanagari(string $text): bool
    {
        return preg_match('/[\x{0900}-\x{097F}]/u', $text) === 1;
    }

    public function toRoman(string $text): string
    {
        if (! self::hasDevanagari($text)) {
            return $text;
        }

        $text = strtr($text, self::DIGITS);

        // A section letter after a class: "कक्षा 6 ब", "6 ब", "६ ब", "VI ब",
        // "6ब". The class is a one- or two-digit number or a Roman numeral
        // standing alone; the letter has no vowel sign and no letter after it.
        $text = (string) preg_replace_callback(
            '/(?<![\p{L}\p{M}\p{N}])(\d{1,2}|[ivxIVX]{1,4})(\s*)([अबसद])(?![\p{L}\p{M}\p{N}])/u',
            fn (array $m) => $m[1].($m[2] === '' && ! ctype_digit($m[1]) ? ' ' : $m[2]).self::SECTION_LETTERS[$m[3]],
            $text,
        );

        return (string) preg_replace_callback('/[\x{0900}-\x{097F}]+/u', fn (array $m) => $this->word($m[0]), $text);
    }

    private function word(string $word): string
    {
        $plain = str_replace(['।', '॥'], '', $word);

        if (isset($this->dictionary[$plain])) {
            return $this->dictionary[$plain];
        }

        if (isset(self::LETTER_NAMES[$plain])) {
            return self::LETTER_NAMES[$plain];
        }

        $chars = mb_str_split($plain);
        $count = count($chars);
        $out = '';

        for ($i = 0; $i < $count; $i++) {
            $c = $chars[$i];

            if (isset(self::VOWELS[$c])) {
                $out .= self::VOWELS[$c];

                continue;
            }

            if (isset(self::MATRAS[$c])) {
                // A stray sign with no consonant in front of it.
                $out .= self::MATRAS[$c];

                continue;
            }

            if ($c === 'ं' || $c === 'ँ') {
                $out .= 'n';

                continue;
            }

            if ($c === 'ः') {
                $out .= 'h';

                continue;
            }

            if (! isset(self::CONSONANTS[$c])) {
                continue;
            }

            $sound = self::CONSONANTS[$c];
            $next = $chars[$i + 1] ?? null;

            if ($next === self::NUKTA_SIGN) {
                $sound = self::NUKTA[$c] ?? $sound;
                $i++;
                $next = $chars[$i + 1] ?? null;
            }

            $out .= $sound;

            if ($next !== null && isset(self::MATRAS[$next])) {
                $out .= self::MATRAS[$next];
                $i++;

                continue;
            }

            if ($next === self::VIRAMA) {
                $i++;

                continue;
            }

            // The inherent "a". Spoken Hindi drops it at the end of a word
            // ("रोहन" is "rohan", not "rohana") - except after a cluster
            // ending in r or y ("छात्र" is "chhatra", "सत्य" is "satya").
            $atEnd = $next === null;
            $afterCluster = $i >= 1 && ($chars[$i - 1] ?? '') === self::VIRAMA;

            if (! $atEnd || ($afterCluster && in_array($c, ['र', 'य'], true))) {
                $out .= 'a';
            }
        }

        return $out;
    }
}
