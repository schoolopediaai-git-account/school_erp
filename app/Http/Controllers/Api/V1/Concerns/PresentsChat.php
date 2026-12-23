<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\Chat\Message;
use App\Models\User;
use App\Services\Chat\ChatFeed;
use App\Support\Chat\ChatScope;

/**
 * One chat's list entry and one message, in the shapes ChatFeed gives the
 * Chat page - the app reads the same fields (ADR-002: one shape, two
 * surfaces).
 */
trait PresentsChat
{
    /** @return array<string, mixed>|null */
    protected function conversationEntry(User $me, int $conversationId): ?array
    {
        return app(ChatFeed::class)->conversations($me, [$conversationId])[0] ?? null;
    }

    /** @return array<string, mixed> */
    protected function messageEntry(User $me, Message $message): array
    {
        $member = app(ChatScope::class)->authorize($me, $message->conversation_id);

        return app(ChatFeed::class)->present($me, collect([$message]), collect([$message->conversation_id => $member]))[0];
    }
}
