<?php

namespace App\Services\Chat;

use App\Models\Chat\Conversation;
use App\Models\Chat\Member;
use App\Models\Chat\Message;
use App\Support\Push\Audience;
use App\Support\Push\Push;
use App\Support\Push\PushMessage;
use Illuminate\Support\Str;
use Throwable;

/**
 * The phone push for a new chat message (docs/design/staff-chat-plan.md
 * 8.2): when the app is in the background or closed, the lock screen says
 * who wrote and what, and a tap opens that chat.
 *
 * To every other person in the chat now who still holds chat.use (and has
 * not left the school), unless they muted it. Sent through the existing
 * Push - after the response, never through a queue: the live host has no
 * queue worker. A push is a nudge; it never fails the send.
 *
 * Called by ChatService::send for every new message, so the Chat page and
 * POST /api/v1/chat/conversations/{id}/messages push the same way. A file
 * message is pushed by whoever saves it calling newMessage() too.
 */
class ChatPush
{
    /** What the app routes on when the push is tapped. `id` is the conversation. */
    public const ROUTE = '/chat';

    public const TYPE = 'chat.message';

    public function __construct(
        private readonly Push $push,
        private readonly ChatPeople $people,
    ) {}

    /**
     * @return int how many people a push was handed out for
     */
    public function newMessage(Message $message): int
    {
        if ($message->type === Message::SYSTEM || $message->sender_id === null || ! $this->push->enabled()) {
            return 0;
        }

        try {
            return $this->send($message);
        } catch (Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * The user ids a push goes to for this message: current members other
     * than the sender, not muted, still allowed to chat.
     *
     * @return list<int>
     */
    public function recipients(Message $message): array
    {
        $members = Member::query()
            ->where('conversation_id', $message->conversation_id)
            ->where('user_id', '!=', $message->sender_id)
            ->whereNull('left_at')
            ->get();

        $this->people->load($members->pluck('user_id'));

        return $members
            ->filter(fn (Member $m) => $m->muted_until === null || ! $m->muted_until->isFuture())
            ->filter(fn (Member $m) => $this->people->get($m->user_id)['has_chat'])
            ->map(fn (Member $m) => (int) $m->user_id)
            ->values()
            ->all();
    }

    private function send(Message $message): int
    {
        $to = $this->recipients($message);

        if ($to === []) {
            return 0;
        }

        $conversation = Conversation::query()->find($message->conversation_id);
        $sender = $this->people->get((int) $message->sender_id)['name'];

        $title = $conversation?->isGroup()
            ? __(':name in :group', ['name' => $sender, 'group' => (string) $conversation->title])
            : $sender;

        $body = $message->type === Message::TEXT
            ? Str::limit((string) $message->body, 140)
            : __('Sent a file');

        $this->push->queue(array_map(fn (int $userId) => new PushMessage(
            $userId,
            $title,
            $body,
            self::ROUTE,
            self::TYPE,
            (string) $message->conversation_id,
            ['message_id' => (string) $message->id],
            Audience::STAFF,
        ), $to));

        return count($to);
    }
}
