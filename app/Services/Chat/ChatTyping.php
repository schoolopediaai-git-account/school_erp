<?php

namespace App\Services\Chat;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * "Meena is typing…" (owner, Q7). Who is typing in which chat, kept for a
 * few seconds in the file cache - never in a table: it is gone in seconds,
 * and writing it to a database (the main one is the default cache store)
 * on every keystroke would be the heaviest thing chat does.
 *
 * The page says "typing" at most every few seconds while the person types
 * (resources/js/chat-page.js); after SECONDS without a word it is gone.
 */
class ChatTyping
{
    /** How long one "I am typing" lasts. */
    public const SECONDS = 6;

    public function typing(int $conversationId, int $userId): void
    {
        $key = $this->key($conversationId);
        $now = time();

        $who = array_filter($this->store()->get($key, []), fn (int $until) => $until > $now);
        $who[$userId] = $now + self::SECONDS;

        $this->store()->put($key, $who, self::SECONDS * 2);
    }

    /** @return list<int> who is typing in this chat now, besides $exceptUserId */
    public function who(int $conversationId, int $exceptUserId): array
    {
        $now = time();
        $who = $this->store()->get($this->key($conversationId), []);

        return array_values(array_map('intval', array_keys(array_filter(
            is_array($who) ? $who : [],
            fn ($until, $userId) => (int) $userId !== $exceptUserId && (int) $until > $now,
            ARRAY_FILTER_USE_BOTH,
        ))));
    }

    public function stop(int $conversationId, int $userId): void
    {
        $key = $this->key($conversationId);
        $who = $this->store()->get($key, []);

        if (is_array($who) && isset($who[$userId])) {
            unset($who[$userId]);
            $this->store()->put($key, $who, self::SECONDS * 2);
        }
    }

    private function key(int $conversationId): string
    {
        return 'chat:typing:'.$conversationId;
    }

    private function store(): Repository
    {
        return Cache::store('file');
    }
}
