<?php

namespace App\Services\Chat;

use App\Exceptions\DomainRefusal;
use App\Models\Chat\Conversation;
use App\Models\Chat\DeliveryMark;
use App\Models\Chat\Event;
use App\Models\Chat\File;
use App\Models\Chat\HiddenMessage;
use App\Models\Chat\Member;
use App\Models\Chat\Message;
use App\Models\Chat\ReadMark;
use App\Models\User;
use App\Support\Chat\ChatScope;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Everything a person does in a chat (docs/design/staff-chat-plan.md 5, 6,
 * 12): open a direct chat, send, read, receive, edit, delete, and their own
 * settings on a chat - mute, clear, pin, mark as unread.
 *
 * The one place these happen: the Chat page calls it now, the /api/v1/chat
 * endpoints will call it in Phase 5 (ADR-002). Nothing here knows about a
 * screen - it takes the person and plain values and returns models.
 *
 * Every write goes to the chat database only (plan 4.2): no transaction can
 * span the two databases, so nothing here writes to the main one. The main
 * database is only read - for names (ChatPeople) and the edit / delete time
 * limits (ChatSettingsService).
 *
 * Who may touch which chat is ChatScope's answer: in it now to send, edit or
 * delete for everyone; in it now or before to read, hide a message, or
 * change their own settings on it. Anything else is a 403.
 */
class ChatService
{
    public function __construct(
        private readonly ChatScope $scope,
        private readonly ChatPeople $people,
        private readonly ChatSettingsService $settings,
    ) {}

    /**
     * The direct chat between two people - the one there is, or a new one.
     * direct_key keeps it to one per pair whoever opens it first, even when
     * both open it in the same moment.
     */
    public function openDirect(User $me, int $otherUserId): Conversation
    {
        abort_unless($this->scope->canUseChat($me), 403);

        if ($otherUserId === (int) $me->id) {
            throw new DomainRefusal(__('You cannot start a chat with yourself.'));
        }

        $key = Conversation::directKey((int) $me->id, $otherUserId);
        $existing = Conversation::query()->where('direct_key', $key)->first();

        if ($existing !== null) {
            return $existing;
        }

        $other = $this->people->get($otherUserId);

        if ($other['left'] || ! $other['has_chat']) {
            throw new DomainRefusal(__(':name cannot use chat.', ['name' => $other['name']]));
        }

        try {
            return DB::connection('chat')->transaction(function () use ($me, $otherUserId, $key) {
                $now = now();
                $conversation = Conversation::create([
                    'type' => Conversation::DIRECT,
                    'direct_key' => $key,
                    'created_by' => $me->id,
                ]);

                foreach ([(int) $me->id, $otherUserId] as $userId) {
                    Member::create([
                        'conversation_id' => $conversation->id,
                        'user_id' => $userId,
                        'role' => Member::MEMBER,
                        'joined_at' => $now,
                    ]);
                }

                return $conversation;
            });
        } catch (UniqueConstraintViolationException) {
            // The other person opened it in the same moment: theirs stands.
            return Conversation::query()->where('direct_key', $key)->firstOrFail();
        }
    }

    /**
     * Send a text message. $clientUuid is made by the page or the app for
     * this one send: the same uuid again (the network repeated the request,
     * or the person pressed retry) returns the message already saved instead
     * of saving it twice.
     */
    public function send(User $me, int $conversationId, string $body, string $clientUuid, ?int $replyToId = null): Message
    {
        $member = $this->scope->authorize($me, $conversationId, current: true);

        if (! Str::isUuid($clientUuid)) {
            throw DomainRefusal::forField('client_uuid', __('The message could not be sent. Please reload the page.'));
        }

        $saved = $this->bySenderUuid((int) $me->id, $clientUuid);

        if ($saved !== null) {
            abort_unless($saved->conversation_id === $conversationId, 403);

            return $saved;
        }

        $body = $this->cleanBody($body);
        $conversation = Conversation::query()->findOrFail($conversationId);
        $this->assertMaySend($me, $conversation, $member);

        if ($replyToId !== null) {
            $this->assertReplyable($member, $replyToId);
        }

        try {
            $sent = DB::connection('chat')->transaction(function () use ($me, $conversation, $member, $body, $clientUuid, $replyToId) {
                $now = now();

                $message = Message::create([
                    'conversation_id' => $conversation->id,
                    'sender_id' => $me->id,
                    'type' => Message::TEXT,
                    'body' => $body,
                    'reply_to_id' => $replyToId,
                    'client_uuid' => $clientUuid,
                    'created_at' => $now,
                ]);

                Conversation::query()->whereKey($conversation->id)->update([
                    'last_message_id' => $message->id,
                    'last_message_at' => $now,
                    'updated_at' => $now,
                ]);

                // Writing in a chat means having read it: the sender's own
                // pointers move to their message, and "Mark as unread" goes.
                $this->advanceRead($member, $message->id, $now);

                return $message;
            });

            // Phones of everybody else in the chat (plan 8.2), once it is saved.
            app(ChatPush::class)->newMessage($sent);

            return $sent;
        } catch (UniqueConstraintViolationException) {
            // The same send twice in the same moment: the first one stands.
            return $this->bySenderUuid((int) $me->id, $clientUuid) ?? throw new DomainRefusal(__('The message could not be sent. Please try again.'));
        }
    }

    /**
     * Whether this person may send in this chat now - in it, and not stopped
     * by "only admins can send" or a direct chat's other person having gone.
     * Says why not. ChatFiles asks it before keeping a file.
     */
    public function assertCanSend(User $me, int $conversationId): Member
    {
        $member = $this->scope->authorize($me, $conversationId, current: true);
        $this->assertMaySend($me, Conversation::query()->findOrFail($conversationId), $member);

        return $member;
    }

    /**
     * Send a file already kept by ChatFiles as one message: `image` when it
     * has a preview, `file` otherwise. The same uuid twice saves it once.
     * Call it through ChatFiles, which checks the file and chat.send_files.
     */
    public function sendFile(User $me, int $conversationId, File $file, string $clientUuid, ?int $replyToId = null): Message
    {
        $member = $this->assertCanSend($me, $conversationId);

        $saved = $this->bySenderUuid((int) $me->id, $clientUuid);

        if ($saved !== null) {
            abort_unless($saved->conversation_id === $conversationId, 403);

            return $saved;
        }

        if ($replyToId !== null) {
            $this->assertReplyable($member, $replyToId);
        }

        try {
            $sent = DB::connection('chat')->transaction(function () use ($me, $conversationId, $member, $file, $clientUuid, $replyToId) {
                $now = now();

                $message = Message::create([
                    'conversation_id' => $conversationId,
                    'sender_id' => $me->id,
                    'type' => $file->thumb_path !== null ? Message::IMAGE : Message::FILE,
                    'file_id' => $file->id,
                    'reply_to_id' => $replyToId,
                    'client_uuid' => $clientUuid,
                    'created_at' => $now,
                ]);

                Conversation::query()->whereKey($conversationId)->update([
                    'last_message_id' => $message->id,
                    'last_message_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->advanceRead($member, $message->id, $now);

                return $message;
            });

            app(ChatPush::class)->newMessage($sent);

            return $sent;
        } catch (UniqueConstraintViolationException) {
            return $this->bySenderUuid((int) $me->id, $clientUuid) ?? throw new DomainRefusal(__('The file could not be sent. Please try again.'));
        }
    }

    /**
     * "I have read up to message X" - the chat is open on their screen.
     * Moves their read pointer (never back), notes the time for Message
     * info, and clears "Mark as unread".
     */
    public function markRead(User $me, int $conversationId, int $upToMessageId): Member
    {
        $member = $this->scope->authorize($me, $conversationId);
        $last = (int) Conversation::query()->whereKey($conversationId)->value('last_message_id');
        $upTo = min($upToMessageId, $last);

        DB::connection('chat')->transaction(fn () => $this->advanceRead($member, $upTo, now()));

        return $member->refresh();
    }

    /**
     * "My page or app has received these messages": conversation id => the
     * newest message id received. Each pointer only moves forward; chats the
     * person is not in now are skipped, not refused - the poll calls this
     * with whatever it just handed out.
     *
     * @param  array<int, int>  $upTo
     */
    public function markDelivered(User $me, array $upTo): void
    {
        if ($upTo === [] || ! $this->scope->canUseChat($me)) {
            return;
        }

        $now = now();

        DB::connection('chat')->transaction(function () use ($me, $upTo, $now) {
            foreach ($upTo as $conversationId => $messageId) {
                $moved = Member::query()
                    ->where('conversation_id', $conversationId)
                    ->where('user_id', $me->id)
                    ->whereNull('left_at')
                    ->where('last_delivered_message_id', '<', $messageId)
                    ->update(['last_delivered_message_id' => $messageId, 'updated_at' => $now]);

                if ($moved > 0) {
                    DeliveryMark::create([
                        'conversation_id' => $conversationId,
                        'user_id' => $me->id,
                        'up_to_message_id' => $messageId,
                        'delivered_at' => $now,
                    ]);
                }
            }
        });
    }

    /** "Delete for me": off this person's screen only. Everybody else still has it. */
    public function deleteForMe(User $me, int $messageId): void
    {
        $message = Message::query()->findOrFail($messageId);
        $member = $this->scope->authorize($me, $message->conversation_id);
        abort_unless($this->canSee($member, $message), 403);

        HiddenMessage::query()->insertOrIgnore([
            'conversation_id' => $message->conversation_id,
            'user_id' => $me->id,
            'message_id' => $message->id,
            'created_at' => now(),
        ]);
    }

    /**
     * "Delete for everyone": the sender's own message, within the school's
     * time limit. Everybody sees "This message was deleted"; the row and its
     * text stay for the chat log (plan 5.3).
     */
    public function deleteForEveryone(User $me, int $messageId): Message
    {
        $message = Message::query()->findOrFail($messageId);
        $this->scope->authorize($me, $message->conversation_id, current: true);

        if ($message->sender_id !== (int) $me->id || $message->type === Message::SYSTEM) {
            throw new DomainRefusal(__('Only your own messages can be deleted for everyone.'));
        }

        if ($message->isDeleted()) {
            return $message;
        }

        $minutes = $this->settings->current()->delete_minutes;

        if (! $this->withinWindow($message, $minutes)) {
            throw new DomainRefusal($minutes === 0
                ? __('Delete for everyone is turned off on Chat settings.')
                : __('A message can be deleted for everyone only within :time of sending it.', ['time' => self::minutesLabel($minutes)]));
        }

        DB::connection('chat')->transaction(function () use ($me, $message) {
            $now = now();
            $message->forceFill(['deleted_at' => $now, 'deleted_by' => $me->id])->save();

            Event::create([
                'conversation_id' => $message->conversation_id,
                'actor_id' => $me->id,
                'event' => Event::MESSAGE_DELETED,
                'message_id' => $message->id,
                'created_at' => $now,
            ]);
        });

        return $message;
    }

    /**
     * Change the text of the sender's own message, within the school's time
     * limit. The text it had before goes into the chat log (plan 5.6).
     */
    public function edit(User $me, int $messageId, string $body): Message
    {
        $message = Message::query()->findOrFail($messageId);
        $this->scope->authorize($me, $message->conversation_id, current: true);

        if ($message->sender_id !== (int) $me->id || $message->type !== Message::TEXT || $message->isDeleted()) {
            throw new DomainRefusal(__('Only your own text messages can be changed.'));
        }

        $minutes = $this->settings->current()->edit_minutes;

        if (! $this->withinWindow($message, $minutes)) {
            throw new DomainRefusal($minutes === 0
                ? __('Changing a sent message is turned off on Chat settings.')
                : __('A message can be changed only within :time of sending it.', ['time' => self::minutesLabel($minutes)]));
        }

        $body = $this->cleanBody($body);

        if ($body === $message->body) {
            return $message;
        }

        DB::connection('chat')->transaction(function () use ($me, $message, $body) {
            $now = now();

            Event::create([
                'conversation_id' => $message->conversation_id,
                'actor_id' => $me->id,
                'event' => Event::MESSAGE_EDITED,
                'message_id' => $message->id,
                'details' => ['old' => $message->body],
                'created_at' => $now,
            ]);

            $message->forceFill(['body' => $body, 'edited_at' => $now])->save();
        });

        return $message;
    }

    /** Mute: still bold in the list, but not in the top bar's count, and no push. */
    public function mute(User $me, int $conversationId, bool $on): Member
    {
        return $this->setOwn($me, $conversationId, ['muted_until' => $on ? now()->addYears(100) : null]);
    }

    /** Pinned chats sit at the top of the list. */
    public function pin(User $me, int $conversationId, bool $on): Member
    {
        return $this->setOwn($me, $conversationId, ['pinned_at' => $on ? now() : null]);
    }

    /** "Mark as unread": the chat stays bold until it is opened again. */
    public function markUnread(User $me, int $conversationId, bool $on = true): Member
    {
        return $this->setOwn($me, $conversationId, ['marked_unread' => $on]);
    }

    /**
     * "Clear chat": every message so far goes from this person's screen.
     * Nothing is deleted - the other person keeps them, and so does the log.
     */
    public function clear(User $me, int $conversationId): Member
    {
        $member = $this->scope->authorize($me, $conversationId);
        $last = (int) Conversation::query()->whereKey($conversationId)->value('last_message_id');

        DB::connection('chat')->transaction(function () use ($member, $last) {
            $now = now();
            $this->advanceRead($member, $last, $now);
            Member::query()->whereKey($member->id)->update(['cleared_up_to_message_id' => $last, 'updated_at' => $now]);
        });

        return $member->refresh();
    }

    /**
     * Message info for the sender's own message: who has read it and when,
     * who has received it (readers included) and when, and who has not yet. Everybody who was in
     * the chat when it was sent (plan 6.2).
     *
     * @return array{read: list<array{user_id: int, at: ?Carbon}>, delivered: list<array{user_id: int, at: ?Carbon}>, waiting: list<array{user_id: int, at: null}>}
     */
    public function info(User $me, int $messageId): array
    {
        $message = Message::query()->findOrFail($messageId);
        $this->scope->authorize($me, $message->conversation_id);

        if ($message->sender_id !== (int) $me->id) {
            throw new DomainRefusal(__('Message info is shown for your own messages only.'));
        }

        $others = Member::query()
            ->where('conversation_id', $message->conversation_id)
            ->where('user_id', '!=', $me->id)
            ->where('joined_at', '<=', $message->created_at)
            ->where(fn ($q) => $q->whereNull('left_at')->orWhere('left_at', '>=', $message->created_at))
            ->orderBy('id')
            ->get();

        $ids = $others->pluck('user_id')->all();
        $readAt = $this->firstTimes(ReadMark::class, 'read_at', $message, $ids);
        $deliveredAt = $this->firstTimes(DeliveryMark::class, 'delivered_at', $message, $ids);

        $info = ['read' => [], 'delivered' => [], 'waiting' => []];

        foreach ($others as $member) {
            $id = $member->user_id;

            $read = $member->last_read_message_id >= $message->id;

            if ($read) {
                $info['read'][] = ['user_id' => $id, 'at' => $readAt[$id] ?? null];
            }

            // Reading is receiving: a reader is on "Delivered to" too, with
            // the time it reached them (their read time if no earlier one).
            if ($read || $member->last_delivered_message_id >= $message->id) {
                $info['delivered'][] = ['user_id' => $id, 'at' => $deliveredAt[$id] ?? $readAt[$id] ?? null];
            } else {
                $info['waiting'][] = ['user_id' => $id, 'at' => null];
            }
        }

        return $info;
    }

    /** Whether this member may see this message: in their part of the chat, not cleared. */
    public function canSee(Member $member, Message $message): bool
    {
        if ($message->conversation_id !== $member->conversation_id || $message->id <= $member->cleared_up_to_message_id) {
            return false;
        }

        $at = $message->created_at;

        if ($at !== null && $at->lessThan($member->joined_at->copy()->startOfSecond())) {
            return false;
        }

        return $member->left_at === null || $at === null || $at->lessThanOrEqualTo($member->left_at);
    }

    /** Until when the sender may still edit / delete for everyone; null when they may not. */
    public function editableUntil(Message $message): ?Carbon
    {
        return $this->windowEnd($message, $this->settings->current()->edit_minutes, Message::TEXT);
    }

    public function deletableUntil(Message $message): ?Carbon
    {
        return $this->windowEnd($message, $this->settings->current()->delete_minutes);
    }

    /** "15 minutes", "1 hour", "1 hour 30 minutes". */
    public static function minutesLabel(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;
        $parts = [];

        if ($hours > 0) {
            $parts[] = trans_choice('{1}1 hour|[2,*]:count hours', $hours, ['count' => $hours]);
        }

        if ($rest > 0 || $hours === 0) {
            $parts[] = trans_choice('{1}1 minute|[0,*]:count minutes', $rest, ['count' => $rest]);
        }

        return implode(' ', $parts);
    }

    private function windowEnd(Message $message, int $minutes, ?string $onlyType = null): ?Carbon
    {
        if ($message->isDeleted() || $message->type === Message::SYSTEM || ($onlyType !== null && $message->type !== $onlyType)) {
            return null;
        }

        return $this->withinWindow($message, $minutes) ? $message->created_at?->copy()->addMinutes($minutes) : null;
    }

    private function withinWindow(Message $message, int $minutes): bool
    {
        return $minutes > 0
            && $message->created_at !== null
            && $message->created_at->copy()->addMinutes($minutes)->greaterThan(now());
    }

    /**
     * The read pointer (and the delivered one, which reading implies) moves
     * to $upTo if that is further on; the time goes into chat_read_marks.
     * The UPDATE is conditional, so two tabs reading at once write one mark.
     */
    private function advanceRead(Member $member, int $upTo, Carbon $now): void
    {
        $moved = $upTo > 0 ? Member::query()
            ->whereKey($member->id)
            ->where('last_read_message_id', '<', $upTo)
            ->update(['last_read_message_id' => $upTo, 'marked_unread' => false, 'updated_at' => $now]) : 0;

        if ($moved > 0) {
            ReadMark::create([
                'conversation_id' => $member->conversation_id,
                'user_id' => $member->user_id,
                'up_to_message_id' => $upTo,
                'read_at' => $now,
            ]);
        } elseif ($member->marked_unread) {
            Member::query()->whereKey($member->id)->update(['marked_unread' => false, 'updated_at' => $now]);
        }

        $delivered = $upTo > 0 ? Member::query()
            ->whereKey($member->id)
            ->where('last_delivered_message_id', '<', $upTo)
            ->update(['last_delivered_message_id' => $upTo]) : 0;

        if ($delivered > 0) {
            DeliveryMark::create([
                'conversation_id' => $member->conversation_id,
                'user_id' => $member->user_id,
                'up_to_message_id' => $upTo,
                'delivered_at' => $now,
            ]);
        }
    }

    /**
     * The person's own settings on a chat (mute, pin, mark as unread). Their
     * own row only, so somebody who has left may still tidy their list.
     *
     * @param  array<string, mixed>  $values
     */
    private function setOwn(User $me, int $conversationId, array $values): Member
    {
        $member = $this->scope->authorize($me, $conversationId);
        $member->forceFill($values)->save();

        return $member;
    }

    private function bySenderUuid(int $senderId, string $clientUuid): ?Message
    {
        return Message::query()->where('sender_id', $senderId)->where('client_uuid', $clientUuid)->first();
    }

    /** Trimmed, not empty, at most 4,000 characters (plan 5.3). */
    private function cleanBody(string $body): string
    {
        $body = trim(str_replace("\r\n", "\n", $body));

        if ($body === '') {
            throw DomainRefusal::forField('body', __('Type a message first.'));
        }

        if (mb_strlen($body) > Message::MAX_LENGTH) {
            throw DomainRefusal::forField('body', __('A message can be at most :max characters long.', ['max' => number_format(Message::MAX_LENGTH)]));
        }

        return $body;
    }

    private function assertMaySend(User $me, Conversation $conversation, Member $member): void
    {
        if ($conversation->isGroup()) {
            if ($conversation->only_admins_send && ! $member->isAdmin()) {
                throw new DomainRefusal(__('Only the group admins can send messages here.'));
            }

            return;
        }

        $otherId = Member::query()
            ->where('conversation_id', $conversation->id)
            ->where('user_id', '!=', $me->id)
            ->value('user_id');

        if ($otherId !== null) {
            $other = $this->people->get((int) $otherId);

            if ($other['left'] || ! $other['has_chat']) {
                throw new DomainRefusal(__(':name can no longer use chat. You can still read your old messages.', ['name' => $other['name']]));
            }
        }
    }

    private function assertReplyable(Member $member, int $replyToId): void
    {
        $original = Message::query()->find($replyToId);

        if ($original === null || $original->type === Message::SYSTEM || ! $this->canSee($member, $original)) {
            throw DomainRefusal::forField('reply_to_id', __('The message you are replying to is not in this chat.'));
        }
    }

    /**
     * When each person first read (or received) up to this message.
     *
     * @param  class-string<ReadMark>|class-string<DeliveryMark>  $model
     * @param  list<int>  $userIds
     * @return array<int, Carbon>
     */
    private function firstTimes(string $model, string $column, Message $message, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return $model::query()
            ->where('conversation_id', $message->conversation_id)
            ->whereIn('user_id', $userIds)
            ->where('up_to_message_id', '>=', $message->id)
            ->groupBy('user_id')
            ->selectRaw("user_id, MIN({$column}) AS first_at")
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->getAttribute('user_id') => Carbon::parse((string) $row->getAttribute('first_at'))])
            ->all();
    }
}
