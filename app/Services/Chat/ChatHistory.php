<?php

namespace App\Services\Chat;

use App\Models\Chat\HiddenMessage;
use App\Models\Chat\Message;
use App\Models\User;
use App\Support\Chat\ChatScope;

/**
 * Catching up on one chat (docs/design/staff-chat-plan.md 12): the messages
 * after one the app already has - `GET /api/v1/chat/conversations/{id}/
 * messages?after=` when the app comes back from the background. The page
 * before (`?before=`) and the newest page are ChatFeed::messages.
 *
 * What the person may see is ChatService::canSee and their own "Delete for
 * me" list, the same answer the poll and the newest page give; the shape is
 * ChatFeed::present. Handing them out is receiving them, so they are marked
 * delivered like the poll does (plan 6.1).
 */
class ChatHistory
{
    public function __construct(
        private readonly ChatScope $scope,
        private readonly ChatService $chat,
        private readonly ChatFeed $feed,
    ) {}

    /**
     * Up to $limit messages after message $after, oldest first.
     *
     * @return array{messages: list<array<string, mixed>>, has_more: bool}
     */
    public function after(User $me, int $conversationId, int $after, int $limit = ChatFeed::PAGE): array
    {
        $member = $this->scope->authorize($me, $conversationId);

        $hidden = HiddenMessage::query()
            ->where('conversation_id', $conversationId)
            ->where('user_id', $me->id)
            ->where('message_id', '>', $after)
            ->pluck('message_id')
            ->all();

        $rows = Message::query()
            ->where('conversation_id', $conversationId)
            ->where('id', '>', max($after, $member->cleared_up_to_message_id))
            ->when($hidden !== [], fn ($q) => $q->whereNotIn('id', $hidden))
            // From joining to leaving in the query itself, so has_more never
            // promises messages canSee would then hold back.
            ->where('created_at', '>=', $member->joined_at->copy()->startOfSecond())
            ->when($member->left_at !== null, fn ($q) => $q->where('created_at', '<=', $member->left_at))
            ->orderBy('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit)->filter(fn (Message $m) => $this->chat->canSee($member, $m))->values();

        $this->delivered($me, $conversationId, $rows->where('sender_id', '!=', $me->id)->max('id'));

        return [
            'messages' => $this->feed->present($me, $rows, collect([$conversationId => $member])),
            'has_more' => $hasMore,
        ];
    }

    /**
     * The newest page or the page before $before (ChatFeed), marked delivered.
     *
     * @return array{messages: list<array<string, mixed>>, has_more: bool}
     */
    public function page(User $me, int $conversationId, ?int $before = null): array
    {
        $page = $this->feed->messages($me, $conversationId, $before);

        $newest = collect($page['messages'])->where('mine', false)->max('id');
        $this->delivered($me, $conversationId, $newest);

        return $page;
    }

    private function delivered(User $me, int $conversationId, mixed $upTo): void
    {
        if (is_numeric($upTo) && (int) $upTo > 0) {
            $this->chat->markDelivered($me, [$conversationId => (int) $upTo]);
        }
    }
}
