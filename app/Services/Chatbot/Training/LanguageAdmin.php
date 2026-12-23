<?php

namespace App\Services\Chatbot\Training;

use App\Models\ChatbotPhraseI18n;
use App\Models\ChatbotSetting;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Chatbot\Ai\PhraseMaker;
use App\Services\Chatbot\Phrases;
use App\Services\Chatbot\Saved\PhraseCopies;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Settings -> Bot training -> Languages (chatbot-rag-plan.md §8.1, §8.6):
 * which languages get stored phrasings, and the bot's fixed sentences in
 * each of them.
 *
 * English is the pivot language: always on, and the bot's own English
 * sentences (Phrases) are the source every other language is written from.
 * "Make phrases" asks Claude once for a language (PhraseMaker) and keeps
 * what comes back in chatbot_phrases_i18n, where an admin can correct any
 * line by hand.
 */
final class LanguageAdmin
{
    /**
     * The languages a school can keep phrasings in (owner, 2026-11-28:
     * English, Hinglish, Hindi). Questions in any other language still go
     * to Claude, only without stored phrasings.
     */
    public const LANGUAGES = [
        'en' => 'English',
        'hi-Latn' => 'Hinglish (Hindi in English letters)',
        'hi' => 'Hindi (हिन्दी)',
    ];

    /**
     * The fixed sentences that get a copy per language: what the bot says
     * when it cannot answer, may not answer, or needs one more detail. Data
     * answers are not here - their summary comes with the saved query.
     */
    public const PHRASE_KEYS = [
        'english_only',
        'denied',
        'not_staff',
        'parent_only',
        'unanswered',
        'unanswered_learning',
        'suggested',
        'unknown_class',
        'section_pick',
        'not_in_classes',
        'no_classes',
        'which_student',
        'which_student_none',
        'student_not_found',
        'bulk_refused',
        'query_needs_detail',
        // Small talk (plan §17.4): the bot ships its own Hinglish and Hindi
        // copy (Phrases::builtInCopy), which a school's copy replaces.
        'smalltalk_greeting',
        'smalltalk_how_are_you',
        'smalltalk_thanks',
        'smalltalk_help',
        'smalltalk_help_parent',
    ];

    public function __construct(
        private readonly ActivityLogger $activity,
        private readonly SchoolContext $context,
    ) {}

    /**
     * The school's chosen languages, English always first and always in.
     *
     * @return list<string>
     */
    public function chosen(): array
    {
        // Null reads as the default languages (ChatbotSetting).
        $saved = ChatbotSetting::current()->phrasingLanguages();

        return array_values(array_filter(
            array_keys(self::LANGUAGES),
            fn (string $code) => $code === Phrases::ENGLISH || in_array($code, $saved, true),
        ));
    }

    /**
     * Save the languages. Unknown codes are refused; English is added back
     * whatever was sent.
     *
     * @param  list<string>  $codes
     * @return list<string> what was saved
     */
    public function saveLanguages(array $codes): array
    {
        foreach ($codes as $code) {
            if (! isset(self::LANGUAGES[$code])) {
                throw new InvalidArgumentException(__('Choose languages from the list.'));
            }
        }

        $keep = array_values(array_filter(
            array_keys(self::LANGUAGES),
            fn (string $code) => $code === Phrases::ENGLISH || in_array($code, $codes, true),
        ));

        ChatbotSetting::current()->forceFill(['phrasing_languages' => $keep])->save();

        $this->activity->log('chatbot.languages_saved', 'Chatbot phrasing languages: '.implode(', ', $keep));

        return $keep;
    }

    /**
     * The bot's fixed sentences for a language: each key with its English
     * source and the stored copy (null when none is kept yet) - or, for a
     * sentence the bot has its own copy of, that copy until the school keeps
     * one.
     *
     * @return list<array{key: string, english: string, text: ?string}>
     */
    public function phrases(string $language): array
    {
        $stored = $language === Phrases::ENGLISH ? [] : ChatbotPhraseI18n::query()
            ->where('language', $language)
            ->whereIn('phrase_key', self::PHRASE_KEYS)
            ->pluck('text', 'phrase_key')
            ->all();

        return array_map(fn (string $key) => [
            'key' => $key,
            'english' => Phrases::get($key),
            'text' => isset($stored[$key]) ? (string) $stored[$key] : Phrases::builtInCopy($key, $language),
        ], self::PHRASE_KEYS);
    }

    /** How many of the fixed sentences a language has a copy of. */
    public function phraseCount(string $language): int
    {
        return ChatbotPhraseI18n::query()->where('language', $language)->whereIn('phrase_key', self::PHRASE_KEYS)->count();
    }

    /**
     * Keep one sentence by hand. An empty text takes the stored copy out,
     * so the bot falls back to English for it.
     */
    public function savePhrase(string $language, string $key, string $text, User $by): void
    {
        $this->guard($language, $key);
        $text = trim($text);

        if (mb_strlen($text) > 1000) {
            throw new InvalidArgumentException(__('A bot phrase can be at most 1000 letters.'));
        }

        DB::transaction(function () use ($language, $key, $text, $by) {
            $row = ChatbotPhraseI18n::query()->where('language', $language)->where('phrase_key', $key)->lockForUpdate()->first();

            if ($text === '') {
                $row?->delete();
            } elseif ($row !== null) {
                $row->forceFill(['text' => $text])->save();
            } else {
                $this->insert($language, $key, $text);
            }

            app(PhraseCopies::class)->forget();
            $this->activity->log('chatbot.phrase_saved', sprintf('Chatbot phrase "%s" (%s) changed by %s', $key, $language, $by->name));
        });
    }

    /**
     * Ask Claude for every fixed sentence in a language and keep them. A
     * sentence already corrected by hand is replaced too - the button says
     * so. Returns how many were kept.
     *
     * @param  PhraseMaker  $maker  untyped on purpose: PhraseMaker is final, and the screen's tests hand the container a stand-in
     */
    public function makePhrases(string $language, User $by, $maker): int
    {
        $this->guard($language, null);

        $english = [];

        foreach (self::PHRASE_KEYS as $key) {
            $english[$key] = Phrases::get($key);
        }

        $made = $maker->make($language, $english);

        return DB::transaction(function () use ($made, $language, $by) {
            $kept = 0;

            foreach ($made as $key => $text) {
                $text = trim((string) $text);

                if (! in_array($key, self::PHRASE_KEYS, true) || $text === '' || mb_strlen($text) > 1000) {
                    continue;
                }

                $row = ChatbotPhraseI18n::query()->where('language', $language)->where('phrase_key', $key)->lockForUpdate()->first();

                $row !== null ? $row->forceFill(['text' => $text])->save() : $this->insert($language, (string) $key, $text);
                $kept++;
            }

            app(PhraseCopies::class)->forget();
            $this->activity->log('chatbot.phrases_made', sprintf('Made %d chatbot phrases in %s (by %s)', $kept, $language, $by->name));

            return $kept;
        });
    }

    private function insert(string $language, string $key, string $text): void
    {
        $row = new ChatbotPhraseI18n;
        $row->forceFill([
            'school_id' => $this->context->schoolId(),
            'phrase_key' => $key,
            'language' => $language,
            'text' => $text,
        ])->save();
    }

    private function guard(string $language, ?string $key): void
    {
        if ($language === Phrases::ENGLISH || ! isset(self::LANGUAGES[$language])) {
            throw new InvalidArgumentException(__('Choose Hinglish or Hindi - English phrases are the bot’s own.'));
        }

        if ($key !== null && ! in_array($key, self::PHRASE_KEYS, true)) {
            throw new InvalidArgumentException(__('That is not one of the bot’s phrases.'));
        }
    }
}
