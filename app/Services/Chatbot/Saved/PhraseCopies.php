<?php

namespace App\Services\Chatbot\Saved;

use App\Models\ChatbotPhraseI18n;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The school's copies of the bot's fixed sentences in other languages
 * (chatbot_phrases_i18n), read once per request and language for
 * Phrases::get(). Scoped, so a copy edited on Bot training is read fresh on
 * the next request.
 */
#[Scoped]
final class PhraseCopies
{
    /** @var array<string, array<string, string>> language => phrase key => text */
    private array $copies = [];

    private ?bool $hasTable = null;

    public function get(string $key, string $language): ?string
    {
        if (! isset($this->copies[$language])) {
            $this->copies[$language] = $this->load($language);
        }

        $text = $this->copies[$language][$key] ?? null;

        return $text !== null && trim($text) !== '' ? $text : null;
    }

    /** After a copy is saved or removed. */
    public function forget(): void
    {
        $this->copies = [];
    }

    /** @return array<string, string> */
    private function load(string $language): array
    {
        try {
            $this->hasTable ??= Schema::hasTable('chatbot_phrases_i18n');

            if (! $this->hasTable) {
                return [];
            }

            return ChatbotPhraseI18n::query()
                ->where('language', $language)
                ->pluck('text', 'phrase_key')
                ->map(fn ($t) => (string) $t)
                ->all();
        } catch (Throwable) {
            // No database (a console command before migrate): English alone.
            return [];
        }
    }
}
