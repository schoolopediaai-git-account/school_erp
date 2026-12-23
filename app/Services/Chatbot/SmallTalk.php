<?php

namespace App\Services\Chatbot;

/**
 * Greetings and thanks (chatbot-rag-plan.md §17.4): "hello", "kaise ho",
 * "keyse ho", "kya haal hai", "thank you", "dhanyavad", "नमस्ते", "कैसे हो",
 * "धन्यवाद". ChatbotService answers them before anything else - no saved
 * query, no Claude, nothing kept - with a short friendly line in the language
 * asked and one line on what the bot can do.
 *
 * Only a message that is small talk and nothing else: "hello, how many
 * students?" carries a real question, so it is not small talk and the
 * question is answered as usual.
 *
 * The message is read as Roman words (Normalizer::roman: Devanagari
 * transliterated, loose Hinglish spellings folded), so one list serves the
 * three languages.
 */
final class SmallTalk
{
    public const GREETING = 'greeting';

    public const HOW_ARE_YOU = 'how_are_you';

    public const THANKS = 'thanks';

    /**
     * Roman phrase => [kind, language it belongs to]. A Latin-letter message
     * is Hinglish when any phrase in it is.
     */
    private const PHRASES = [
        // greetings
        'hello' => [self::GREETING, 'en'], 'helo' => [self::GREETING, 'en'], 'hallo' => [self::GREETING, 'en'],
        'hi' => [self::GREETING, 'en'], 'hii' => [self::GREETING, 'en'], 'hiii' => [self::GREETING, 'en'],
        'hey' => [self::GREETING, 'en'], 'heya' => [self::GREETING, 'en'],
        'good morning' => [self::GREETING, 'en'], 'good afternoon' => [self::GREETING, 'en'],
        'good evening' => [self::GREETING, 'en'], 'good day' => [self::GREETING, 'en'], 'gm' => [self::GREETING, 'en'],
        'namaste' => [self::GREETING, 'hi-Latn'], 'namaskar' => [self::GREETING, 'hi-Latn'],
        'namaskaar' => [self::GREETING, 'hi-Latn'],
        'pranam' => [self::GREETING, 'hi-Latn'], 'pranaam' => [self::GREETING, 'hi-Latn'],
        'ram ram' => [self::GREETING, 'hi-Latn'], 'suprabhat' => [self::GREETING, 'hi-Latn'],
        // how are you
        'how are you' => [self::HOW_ARE_YOU, 'en'], 'how are u' => [self::HOW_ARE_YOU, 'en'],
        'how r u' => [self::HOW_ARE_YOU, 'en'], 'how r you' => [self::HOW_ARE_YOU, 'en'],
        'how do you do' => [self::HOW_ARE_YOU, 'en'], 'how is it going' => [self::HOW_ARE_YOU, 'en'],
        'how s it going' => [self::HOW_ARE_YOU, 'en'], 'hows it going' => [self::HOW_ARE_YOU, 'en'],
        'what s up' => [self::HOW_ARE_YOU, 'en'], 'whats up' => [self::HOW_ARE_YOU, 'en'],
        'kaise ho' => [self::HOW_ARE_YOU, 'hi-Latn'], 'kaise hain' => [self::HOW_ARE_YOU, 'hi-Latn'],
        'kaise hai' => [self::HOW_ARE_YOU, 'hi-Latn'], 'kaisa hai' => [self::HOW_ARE_YOU, 'hi-Latn'],
        'kaisi ho' => [self::HOW_ARE_YOU, 'hi-Latn'], 'kaisa hai sab' => [self::HOW_ARE_YOU, 'hi-Latn'],
        'kya haal hai' => [self::HOW_ARE_YOU, 'hi-Latn'], 'kya hal hai' => [self::HOW_ARE_YOU, 'hi-Latn'],
        'kya haal' => [self::HOW_ARE_YOU, 'hi-Latn'], 'kya hal' => [self::HOW_ARE_YOU, 'hi-Latn'],
        'haal chaal' => [self::HOW_ARE_YOU, 'hi-Latn'], 'hal chal' => [self::HOW_ARE_YOU, 'hi-Latn'],
        'kya chal raha hai' => [self::HOW_ARE_YOU, 'hi-Latn'],
        // thanks
        'thank you' => [self::THANKS, 'en'], 'thank u' => [self::THANKS, 'en'], 'thankyou' => [self::THANKS, 'en'],
        'thanks' => [self::THANKS, 'en'], 'thanku' => [self::THANKS, 'en'], 'thanx' => [self::THANKS, 'en'],
        'thnx' => [self::THANKS, 'en'], 'thx' => [self::THANKS, 'en'], 'ty' => [self::THANKS, 'en'],
        'many thanks' => [self::THANKS, 'en'],
        'dhanyavad' => [self::THANKS, 'hi-Latn'], 'dhanyawad' => [self::THANKS, 'hi-Latn'],
        'dhanyavaad' => [self::THANKS, 'hi-Latn'], 'dhanyawaad' => [self::THANKS, 'hi-Latn'],
        'shukriya' => [self::THANKS, 'hi-Latn'], 'shukria' => [self::THANKS, 'hi-Latn'],
    ];

    /** Words that may stand beside small talk without making it a question. */
    private const FILLERS = [
        'sir', 'madam', 'maam', 'mam', 'ji', 'aap', 'ap', 'tum', 'bot', 'assistant', 'dear', 'there', 'friend',
        'buddy', 'bhai', 'everyone', 'all', 'very', 'much', 'so', 'a', 'lot', 'again', 'and', 'aur', 'ok', 'okay',
        'bahut', 'bahot', 'boht', 'aapka', 'tumhara', 'you', 'u', 'hai', 'hain', 'ho', 'sab', 'to', 'for',
        'the', 'oh', 'great', 'nice', 'sabko', 'sabhi',
    ];

    /** @var array<string, array{0: string, 1: string}> longest first */
    private array $phrases;

    public function __construct(private readonly Normalizer $normalizer)
    {
        $phrases = self::PHRASES;
        uksort($phrases, fn ($a, $b) => mb_strlen((string) $b) <=> mb_strlen((string) $a));
        $this->phrases = $phrases;
    }

    /**
     * What kind of small talk the message is, and its language - or null
     * when it is not small talk alone.
     *
     * @return array{kind: string, language: string}|null
     */
    public function read(string $text): ?array
    {
        $roman = ' '.$this->normalizer->roman($text).' ';

        if (trim($roman) === '' || mb_strlen($roman) > 80) {
            return null;
        }

        $kinds = [];
        $hinglish = false;

        foreach ($this->phrases as $phrase => [$kind, $language]) {
            $needle = ' '.$phrase.' ';

            while (str_contains($roman, $needle)) {
                $roman = (string) preg_replace('/'.preg_quote($needle, '/').'/u', ' ', $roman, 1);
                $kinds[$kind] = true;
                $hinglish = $hinglish || $language === 'hi-Latn';
                // Neighbouring phrases share a space; put it back.
                $roman = ' '.trim($roman).' ';
            }
        }

        if ($kinds === []) {
            return null;
        }

        foreach (explode(' ', trim($roman)) as $word) {
            if ($word !== '' && ! in_array($word, self::FILLERS, true)) {
                return null;
            }
        }

        $kind = match (true) {
            isset($kinds[self::THANKS]) => self::THANKS,
            isset($kinds[self::HOW_ARE_YOU]) => self::HOW_ARE_YOU,
            default => self::GREETING,
        };

        $language = match (true) {
            Transliterator::hasDevanagari($text) => 'hi',
            $hinglish || Normalizer::language($text) === 'hi-Latn' => 'hi-Latn',
            default => Phrases::ENGLISH,
        };

        return ['kind' => $kind, 'language' => $language];
    }

    /** The reply: the friendly line, then what the bot can help with. */
    public function reply(string $kind, string $language, bool $isParent): string
    {
        return Phrases::get('smalltalk_'.$kind, $language)."\n"
            .Phrases::get($isParent ? 'smalltalk_help_parent' : 'smalltalk_help', $language);
    }
}
