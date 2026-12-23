<?php

namespace App\Services\Chat;

use App\Models\Chat\Conversation;
use App\Models\Chat\Event;
use App\Models\Chat\File;
use App\Models\Chat\HiddenMessage;
use App\Models\Chat\Member;
use App\Models\Chat\Message;
use App\Models\User;
use App\Support\Chat\ChatScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What a person's chat screen shows, and what is new for them since they
 * last asked (docs/design/staff-chat-plan.md 6, 8).
 *
 * The one place chat is read for a screen: the chat list, a page of
 * messages, unread counts, ticks, and the poll. The live server has no
 * WebSocket (plan 8), so the page asks poll() every few seconds; if a
 * WebSocket server ever becomes possible (plan 8.3), this is the class that
 * changes - screens, tables and ChatService do not.
 *
 * Everything returned is plain arrays the page's script and, in Phase 5,
 * the app's API both read - nothing here is shaped for one screen. Deleted
 * messages never carry their text: it stays in the database for the log.
 */
class ChatFeed
{
    /** A page of messages (plan 10.1: load older, 50 at a time). */
    public const PAGE = 50;

    /** The most new messages one poll hands out; the rest come with the next. */
    private const POLL_LIMIT = 200;

    public function __construct(
        private readonly ChatScope $scope,
        private readonly ChatPeople $people,
        private readonly ChatService $chat,
        private readonly ChatTyping $typing,
        private readonly ChatSystemText $systemText,
    ) {}

    /**
     * Where a fresh page starts polling from: the newest message and log row
     * in this person's chats, and now.
     *
     * @return array{after: int, ev: int, since: string}
     */
    public function cursor(User $me): array
    {
        $ids = $this->scope->conversationIds((int) $me->id);

        return [
            'after' => $ids === [] ? 0 : (int) Conversation::query()->whereIn('id', $ids)->max('last_message_id'),
            'ev' => $ids === [] ? 0 : (int) Event::query()->whereIn('conversation_id', $ids)->max('id'),
            'since' => now()->toIso8601String(),
        ];
    }

    /**
     * The chat list: every chat this person is in or was in, newest first,
     * each with its last message, unread count, ticks and their settings.
     * $onlyIds: just these (the poll's changed chats).
     *
     * @param  list<int>|null  $onlyIds
     * @return list<array<string, mixed>>
     */
    public function conversations(User $me, ?array $onlyIds = null): array
    {
        $mine = Member::query()
            ->where('user_id', $me->id)
            ->when($onlyIds !== null, fn ($q) => $q->whereIn('conversation_id', $onlyIds === [] ? [0] : $onlyIds))
            ->get()
            ->keyBy('conversation_id');

        if ($mine->isEmpty()) {
            return [];
        }

        $ids = $mine->keys()->map(fn ($id) => (int) $id)->all();
        $conversations = Conversation::query()->whereIn('id', $ids)->get()->keyBy('id');
        $others = Member::query()->whereIn('conversation_id', $ids)->where('user_id', '!=', $me->id)->get()->groupBy('conversation_id');

        // The last message each person may see: the chat's last one, or -
        // for somebody who has left - the last one before they left.
        $lastIds = [];
        foreach ($mine as $member) {
            $conversation = $conversations->get($member->conversation_id);
            $lastId = $member->left_at === null
                ? (int) ($conversation->last_message_id ?? 0)
                : (int) Message::query()->where('conversation_id', $member->conversation_id)->where('created_at', '<=', $member->left_at)->max('id');

            if ($lastId > $member->cleared_up_to_message_id) {
                $lastIds[$member->conversation_id] = $lastId;
            }
        }

        $lasts = $lastIds === [] ? collect() : Message::query()->whereIn('id', array_values($lastIds))->get()->keyBy('id');
        $hidden = $lastIds === [] ? [] : HiddenMessage::query()->where('user_id', $me->id)->whereIn('message_id', array_values($lastIds))->pluck('message_id')->all();
        $unread = $this->unreadCounts((int) $me->id, $ids);
        [$lineEvents, $files] = $this->extrasFor($lasts->values());

        $this->people->load([
            ...$others->flatten()->pluck('user_id')->all(),
            ...$lasts->pluck('sender_id')->all(),
        ]);

        $list = [];

        foreach ($mine as $conversationId => $member) {
            $conversation = $conversations->get($conversationId);

            if ($conversation === null) {
                continue;
            }

            $last = isset($lastIds[$conversationId]) ? $lasts->get($lastIds[$conversationId]) : null;

            if ($last !== null && in_array($last->id, $hidden, true)) {
                $last = null;
            }

            $preview = $last === null ? null : $this->previewText($me, $last, $lineEvents, $files);
            $list[] = $this->summary($me, $conversation, $member, $others->get($conversationId, collect()), $last, $unread[$conversationId] ?? 0, $preview);
        }

        return $list;
    }

    /**
     * One page of a chat's messages, oldest first: the newest PAGE, or the
     * PAGE before message $before (load older). Only what this person may
     * see - from joining to leaving, after "Clear chat", less what they hid.
     *
     * @return array{messages: list<array<string, mixed>>, has_more: bool}
     */
    public function messages(User $me, int $conversationId, ?int $before = null, int $limit = self::PAGE): array
    {
        $member = $this->scope->authorize($me, $conversationId);

        $rows = $this->visible($member)
            ->when($before !== null, fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit)->reverse()->values();

        return [
            'messages' => $this->present($me, $rows, collect([$conversationId => $member])),
            'has_more' => $hasMore,
        ];
    }

    /**
     * The ticks on this person's own messages in each chat: everything up to
     * `delivered` has reached, and up to `read` has been read by, every
     * other person in it now (plan 6.2). In a direct chat that is the one
     * other person.
     *
     * @param  list<int>  $conversationIds
     * @return array<int, array{delivered: int, read: int}>
     */
    public function ticks(User $me, array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }

        return $this->ticksFrom(
            Member::query()->whereIn('conversation_id', $conversationIds)->where('user_id', '!=', $me->id)->whereNull('left_at')->get(),
            $conversationIds,
        );
    }

    /**
     * Unread messages per chat (plan 6.3): after the person's read pointer,
     * not their own, not deleted, not a system line. One grouped query on
     * (conversation_id, id).
     *
     * @param  list<int>|null  $conversationIds
     * @return array<int, int>
     */
    public function unreadCounts(int $userId, ?array $conversationIds = null): array
    {
        if ($conversationIds === []) {
            return [];
        }

        return DB::connection('chat')->table('chat_messages as m')
            ->join('chat_members as cm', function ($join) use ($userId) {
                $join->on('cm.conversation_id', '=', 'm.conversation_id')
                    ->where('cm.user_id', '=', $userId)
                    ->whereNull('cm.left_at');
            })
            ->when($conversationIds !== null, fn ($q) => $q->whereIn('m.conversation_id', $conversationIds))
            ->whereColumn('m.id', '>', 'cm.last_read_message_id')
            ->whereColumn('m.id', '>', 'cm.cleared_up_to_message_id')
            ->whereNull('m.deleted_at')
            ->where('m.type', '!=', Message::SYSTEM)
            ->where(fn ($q) => $q->whereNull('m.sender_id')->orWhere('m.sender_id', '!=', $userId))
            ->groupBy('m.conversation_id')
            ->selectRaw('m.conversation_id, COUNT(*) AS n')
            ->pluck('n', 'conversation_id')
            ->mapWithKeys(fn ($n, $id) => [(int) $id => (int) $n])
            ->all();
    }

    /**
     * The top bar's chat count: unread messages across every chat, muted
     * chats left out (plan 6.3); a chat marked as unread counts as one.
     */
    public function badgeCount(int $userId): int
    {
        $members = Member::query()->where('user_id', $userId)->whereNull('left_at')->get();

        return $this->badgeFrom($members, $this->unreadCounts($userId, $members->pluck('conversation_id')->map(fn ($id) => (int) $id)->all()));
    }

    /**
     * What is new for this person (plan 8.1). One call answers it all:
     *
     *   - messages newer than $after in the chat open on screen ($open);
     *   - messages changed (edited, deleted for everyone) since log row $ev;
     *   - tick changes since $since - other people's pointers that moved;
     *   - unread per chat and the top bar's count;
     *   - the list entries of chats that changed, so the list can redraw;
     *   - who is typing in the open chat.
     *
     * Asking is also receiving: every new message handed out here is now
     * "delivered" to this person (plan 6.1). $typing says this person is
     * typing in that chat.
     *
     * @return array<string, mixed>
     */
    public function poll(User $me, int $after, ?string $since, int $ev, ?int $open = null, ?int $typing = null): array
    {
        abort_unless($this->scope->canUseChat($me), 403);

        $now = now();
        $members = Member::query()->where('user_id', $me->id)->get()->keyBy('conversation_id');
        $ids = $members->keys()->map(fn ($id) => (int) $id)->all();

        $answer = [
            'now' => $now->toIso8601String(),
            'after' => $after,
            'ev' => $ev,
            'more' => false,
            'messages' => [],
            'updated' => [],
            'ticks' => [],
            'unread' => [],
            'badge' => 0,
            'conversations' => [],
            'typing' => [],
        ];

        if ($ids === []) {
            return $answer;
        }

        // 1. New messages in any of their chats.
        $fresh = Message::query()->whereIn('conversation_id', $ids)->where('id', '>', $after)->orderBy('id')->limit(self::POLL_LIMIT)->get();
        $answer['more'] = $fresh->count() >= self::POLL_LIMIT;
        $answer['after'] = max($after, (int) $fresh->max('id'));

        $hidden = $fresh->isEmpty() ? [] : HiddenMessage::query()->where('user_id', $me->id)->whereIn('message_id', $fresh->pluck('id'))->pluck('message_id')->all();
        $fresh = $fresh->filter(fn (Message $m) => ! in_array($m->id, $hidden, true) && $this->chat->canSee($members->get($m->conversation_id), $m))->values();

        // Handed out = delivered: the newest of each chat that is not theirs.
        $delivered = [];
        foreach ($fresh as $message) {
            if ($message->sender_id !== (int) $me->id && $members->get($message->conversation_id)?->left_at === null) {
                $delivered[$message->conversation_id] = max($delivered[$message->conversation_id] ?? 0, $message->id);
            }
        }
        $this->chat->markDelivered($me, $delivered);

        if ($open !== null && $members->has($open)) {
            $answer['messages'] = $this->present($me, $fresh->where('conversation_id', $open)->values(), $members);
        }

        // 2. Messages edited or deleted for everyone since the last look.
        $events = Event::query()->whereIn('conversation_id', $ids)->where('id', '>', $ev)->orderBy('id')->limit(self::POLL_LIMIT)->get();
        $answer['ev'] = max($ev, (int) $events->max('id'));
        $changedIds = $events->whereIn('event', [Event::MESSAGE_EDITED, Event::MESSAGE_DELETED])
            ->pluck('message_id')->filter()->unique()->diff($fresh->pluck('id'))->values();

        $changed = $changedIds->isEmpty() ? collect() : Message::query()->whereIn('id', $changedIds)->get()
            ->filter(fn (Message $m) => $this->chat->canSee($members->get($m->conversation_id), $m))->values();

        if ($open !== null && $members->has($open)) {
            $answer['updated'] = $this->present($me, $changed->where('conversation_id', $open)->values(), $members);
        }

        // 3. Ticks: chats where somebody else's pointer moved since $since
        // (a second's overlap: updated_at keeps whole seconds).
        $from = $this->parseSince($since, $now);
        $moved = Member::query()->whereIn('conversation_id', $ids)->where('user_id', '!=', $me->id)
            ->where('updated_at', '>=', $from->copy()->subSecond())
            ->pluck('conversation_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        $tickIds = array_values(array_unique([...$moved, ...($open !== null && $members->has($open) ? [$open] : [])]));
        $answer['ticks'] = (object) $this->ticks($me, $tickIds);

        // 4. Unread, per chat and in the top bar.
        $current = $members->filter(fn (Member $m) => $m->left_at === null);
        $unread = $this->unreadCounts((int) $me->id, $current->keys()->map(fn ($id) => (int) $id)->all());
        $answer['unread'] = (object) $unread;
        $answer['badge'] = $this->badgeFrom($current, $unread);

        // 5. The list entries of the chats that changed.
        $touched = array_values(array_unique([
            ...$fresh->pluck('conversation_id')->all(),
            ...$changed->pluck('conversation_id')->all(),
            ...$moved,
        ]));
        $answer['conversations'] = $touched === [] ? [] : $this->conversations($me, array_map('intval', $touched));

        // 6. Typing.
        if ($typing !== null && $this->scope->isMember($me, $typing)) {
            $this->typing->typing($typing, (int) $me->id);
        }

        if ($open !== null && $members->has($open)) {
            $answer['typing'] = $this->typingNames($me, $open);
        }

        return $answer;
    }

    /**
     * New messages for the bell's check on any other page (plan 2 item 10):
     * the newest few after $after in chats that are not muted, from somebody
     * else - and, like the poll, now delivered.
     *
     * @return array{after: int, messages: list<array{id: int, conversation_id: int, title: string, body: string}>}
     */
    public function arrivals(User $me, int $after, int $limit = 3): array
    {
        $members = Member::query()->where('user_id', $me->id)->whereNull('left_at')->get()->keyBy('conversation_id');

        if ($members->isEmpty()) {
            return ['after' => $after, 'messages' => []];
        }

        $fresh = Message::query()
            ->whereIn('conversation_id', $members->keys())
            ->where('id', '>', $after)
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $newest = max($after, (int) $fresh->max('id'));
        $delivered = [];
        $popups = [];

        foreach ($fresh as $message) {
            $member = $members->get($message->conversation_id);

            if ($message->sender_id === (int) $me->id || $message->type === Message::SYSTEM || $message->isDeleted() || ! $this->chat->canSee($member, $message)) {
                continue;
            }

            $delivered[$message->conversation_id] = max($delivered[$message->conversation_id] ?? 0, $message->id);

            if (count($popups) < $limit && ! $this->isMuted($member)) {
                $popups[] = $message;
            }
        }

        $this->chat->markDelivered($me, $delivered);

        $conversations = Conversation::query()->whereIn('id', array_unique(array_map(fn (Message $m) => $m->conversation_id, $popups)))->get()->keyBy('id');
        $this->people->load(array_map(fn (Message $m) => $m->sender_id, $popups));

        return [
            'after' => $newest,
            'messages' => array_map(fn (Message $m) => [
                'id' => $m->id,
                'conversation_id' => $m->conversation_id,
                'title' => $conversations->get($m->conversation_id)?->isGroup()
                    ? __(':name in :group', ['name' => $this->people->get((int) $m->sender_id)['name'], 'group' => (string) $conversations->get($m->conversation_id)?->title])
                    : $this->people->get((int) $m->sender_id)['name'],
                'body' => Str::limit($m->type === Message::TEXT ? (string) $m->body : __('Sent a file'), 140),
            ], $popups),
        ];
    }

    /** The newest message id in this person's chats - where the bell starts counting. */
    public function newestMessageId(int $userId): int
    {
        $ids = Member::query()->where('user_id', $userId)->pluck('conversation_id');

        return $ids->isEmpty() ? 0 : (int) Conversation::query()->whereIn('id', $ids)->max('last_message_id');
    }

    /**
     * Messages as the page and the app show them. Deleted ones carry no
     * text. A reply carries a short quote of what it answers.
     *
     * @param  Collection<int, Message>  $messages
     * @param  Collection<int|string, Member>  $members  this person's row in each chat
     * @return list<array<string, mixed>>
     */
    public function present(User $me, Collection $messages, Collection $members): array
    {
        if ($messages->isEmpty()) {
            return [];
        }

        $replyIds = $messages->pluck('reply_to_id')->filter()->unique()->values();
        $replies = $replyIds->isEmpty() ? collect() : Message::query()->whereIn('id', $replyIds)->get()->keyBy('id');
        [$lineEvents, $files] = $this->extrasFor($messages->concat($replies->values()));

        $this->people->load([...$messages->pluck('sender_id')->all(), ...$replies->pluck('sender_id')->all()]);

        return $messages->map(function (Message $m) use ($me, $replies, $lineEvents, $files) {
            $mine = $m->sender_id === (int) $me->id;
            $reply = $m->reply_to_id !== null ? $replies->get($m->reply_to_id) : null;
            $at = $m->created_at ?? now();
            $file = $m->file_id !== null && ! $m->isDeleted() ? $files->get($m->file_id) : null;
            $line = $m->type === Message::SYSTEM ? $lineEvents->get($m->id) : null;

            return [
                'id' => $m->id,
                'conversation_id' => $m->conversation_id,
                'sender_id' => $m->sender_id,
                'sender_name' => $m->sender_id !== null ? $this->people->label($m->sender_id) : '',
                'mine' => $mine,
                // "Message privately" (a group message's menu) only for a sender who can still use chat.
                'sender_can_chat' => ! $mine && $m->sender_id !== null && $m->type !== Message::SYSTEM
                    && $this->people->get($m->sender_id)['has_chat'] && ! $this->people->get($m->sender_id)['left'],
                'type' => $m->type,
                'body' => match (true) {
                    $m->isDeleted() => null,
                    $line !== null => $this->systemText->text((int) $me->id, $line),
                    default => $m->body,
                },
                'deleted' => $m->isDeleted(),
                'edited' => $m->edited_at !== null && ! $m->isDeleted(),
                'file' => $file === null ? null : self::fileData($file),
                'reply' => $reply === null ? null : [
                    'id' => $reply->id,
                    'sender_name' => $reply->sender_id === (int) $me->id ? __('You') : ($reply->sender_id !== null ? $this->people->label($reply->sender_id) : ''),
                    'body' => $reply->isDeleted() ? null : Str::limit($this->previewText($me, $reply, $lineEvents, $files), 120),
                    'deleted' => $reply->isDeleted(),
                ],
                'client_uuid' => $mine ? $m->client_uuid : null,
                'at' => $at->toIso8601String(),
                'time' => $at->format('g:i A'),
                'day' => $at->format('Y-m-d'),
                'day_label' => self::dayLabel($at),
                'edit_until' => $mine ? $this->chat->editableUntil($m)?->toIso8601String() : null,
                'delete_until' => $mine ? $this->chat->deletableUntil($m)?->toIso8601String() : null,
            ];
        })->values()->all();
    }

    /** "Today", "Yesterday", "Monday", "3 Nov 2026" - the line between days. */
    public static function dayLabel(Carbon $at): string
    {
        $day = $at->copy()->startOfDay();
        $today = now()->startOfDay();

        return match (true) {
            $day->equalTo($today) => __('Today'),
            $day->equalTo($today->copy()->subDay()) => __('Yesterday'),
            $day->greaterThan($today->copy()->subDays(7)) => __($at->format('l')),
            default => $at->format('j M Y'),
        };
    }

    /** The list's time: "10:42 AM" today, "Yesterday", "Mon" this week, "03/11/2026" before. */
    public static function listTime(Carbon $at): string
    {
        $day = $at->copy()->startOfDay();
        $today = now()->startOfDay();

        return match (true) {
            $day->equalTo($today) => $at->format('g:i A'),
            $day->equalTo($today->copy()->subDay()) => __('Yesterday'),
            $day->greaterThan($today->copy()->subDays(7)) => __($at->format('D')),
            default => $at->format('d/m/Y'),
        };
    }

    /**
     * @param  Collection<int, Member>  $others  everybody else who is or was in it
     * @return array<string, mixed>
     */
    private function summary(User $me, Conversation $conversation, Member $member, Collection $others, ?Message $last, int $unread, ?string $preview = null): array
    {
        $other = $conversation->isGroup() ? null : $others->first();
        $person = $other !== null ? $this->people->get($other->user_id) : null;
        $current = $member->left_at === null;

        [$canSend, $whyNot] = match (true) {
            ! $current => [false, __('You are no longer in this chat.')],
            $person !== null && ($person['left'] || ! $person['has_chat']) => [false, __(':name can no longer use chat. You can still read your old messages.', ['name' => $person['name']])],
            $conversation->isGroup() && $conversation->only_admins_send && ! $member->isAdmin() => [false, __('Only the group admins can send messages here.')],
            default => [true, null],
        };

        $title = $person !== null ? $this->people->label($person['id']) : (string) $conversation->title;
        $sortAt = $last?->created_at ?? $conversation->last_message_at ?? $conversation->created_at ?? now();

        return [
            'id' => $conversation->id,
            'type' => $conversation->type,
            'title' => $title,
            'name' => $person['name'] ?? (string) $conversation->title,
            'initials' => self::initials($person['name'] ?? (string) $conversation->title),
            'photo_url' => $conversation->isGroup() ? self::groupPhotoUrl($conversation) : ($person['photo_url'] ?? null),
            'other_user_id' => $person['id'] ?? null,
            'members' => $conversation->isGroup() ? $others->whereNull('left_at')->count() + ($current ? 1 : 0) : 2,
            'admin' => $conversation->isGroup() && $current && $member->isAdmin(),
            'only_admins_send' => $conversation->isGroup() && $conversation->only_admins_send,
            'current' => $current,
            'can_send' => $canSend,
            'why_not' => $whyNot,
            'last' => $last === null ? null : [
                'id' => $last->id,
                'mine' => $last->sender_id === (int) $me->id,
                'sender_name' => $last->sender_id !== null ? $this->people->get($last->sender_id)['name'] : '',
                'type' => $last->type,
                'text' => $last->isDeleted() ? null : Str::limit($preview ?? (string) ($last->type === Message::TEXT || $last->type === Message::SYSTEM ? $last->body : __('Sent a file')), 80),
                'deleted' => $last->isDeleted(),
            ],
            'sort_at' => $sortAt->toIso8601String(),
            'time' => $last !== null ? self::listTime($sortAt) : '',
            'unread' => $current ? $unread : 0,
            'marked' => $member->marked_unread,
            'muted' => $this->isMuted($member),
            'pinned' => $member->pinned_at !== null,
            'pinned_at' => $member->pinned_at?->toIso8601String(),
            'ticks' => $this->ticksFrom($others->whereNull('left_at')->values(), [$conversation->id])[$conversation->id],
        ];
    }

    /**
     * What a file message carries: its name, size, type, and where the page
     * downloads it and its preview (GET /chat/files/{id}, members only).
     *
     * @return array{id: int, name: string, size: int, size_label: string, mime: string, extension: string, is_image: bool, width: ?int, height: ?int, url: string, thumb_url: ?string}
     */
    public static function fileData(File $file): array
    {
        return [
            'id' => $file->id,
            'name' => $file->original_name,
            'size' => $file->size_bytes,
            'size_label' => ChatFiles::sizeLabel($file->size_bytes),
            'mime' => $file->mime,
            'extension' => ChatFiles::extension($file->original_name),
            'is_image' => $file->thumb_path !== null,
            'width' => $file->width,
            'height' => $file->height,
            'url' => route('chat.file', ['file' => $file->id]),
            'thumb_url' => $file->thumb_path !== null ? route('chat.file', ['file' => $file->id, 'thumb' => 1]) : null,
        ];
    }

    /** The group photo's address (members only), changing with the photo so a browser never shows the old one. */
    public static function groupPhotoUrl(Conversation $conversation): ?string
    {
        return $conversation->photo_path === null ? null : route('chat.group-photo', [
            'conversation' => $conversation->id,
            'v' => substr(md5($conversation->photo_path), 0, 10),
        ]);
    }

    /**
     * The log rows behind grey lines and the files of file messages, for a
     * set of messages - two queries, not one per message.
     *
     * @param  Collection<int, Message>  $messages
     * @return array{0: Collection<int, Event>, 1: Collection<int, File>}
     */
    private function extrasFor(Collection $messages): array
    {
        $lineIds = $messages->where('type', Message::SYSTEM)->pluck('id')->unique()->values();
        $fileIds = $messages->pluck('file_id')->filter()->unique()->values();

        $events = $lineIds->isEmpty() ? collect() : Event::query()
            ->whereIn('message_id', $lineIds)
            ->whereIn('event', Event::GROUP_EVENTS)
            ->get()
            ->keyBy('message_id');

        $files = $fileIds->isEmpty() ? collect() : File::query()->whereIn('id', $fileIds)->get()->keyBy('id');

        /** @var array{0: Collection<int, Event>, 1: Collection<int, File>} */
        return [$events, $files];
    }

    /**
     * One line for a message in the chat list or a reply's quote: its text,
     * a grey line's words, "Photo" or the file's name.
     *
     * @param  Collection<int, Event>  $lineEvents
     * @param  Collection<int, File>  $files
     */
    private function previewText(User $me, Message $message, Collection $lineEvents, Collection $files): string
    {
        if ($message->type === Message::SYSTEM) {
            $event = $lineEvents->get($message->id);

            return $event !== null ? $this->systemText->text((int) $me->id, $event) : (string) $message->body;
        }

        if ($message->file_id !== null) {
            $file = $files->get($message->file_id);

            return match (true) {
                $file === null => __('Sent a file'),
                $message->type === Message::IMAGE => __('Photo'),
                default => $file->original_name,
            };
        }

        return (string) $message->body;
    }

    /**
     * Rows of messages this member may see in their chat.
     *
     * @return Builder<Message>
     */
    private function visible(Member $member): Builder
    {
        return Message::query()
            ->where('conversation_id', $member->conversation_id)
            ->where('id', '>', $member->cleared_up_to_message_id)
            ->where('created_at', '>=', $member->joined_at->copy()->startOfSecond())
            ->when($member->left_at !== null, fn ($q) => $q->where('created_at', '<=', $member->left_at))
            ->whereNotIn('id', HiddenMessage::query()
                ->select('message_id')
                ->where('conversation_id', $member->conversation_id)
                ->where('user_id', $member->user_id));
    }

    /**
     * @param  Collection<int, Member>  $others  current members other than the viewer
     * @param  list<int>  $conversationIds
     * @return array<int, array{delivered: int, read: int}>
     */
    private function ticksFrom(Collection $others, array $conversationIds): array
    {
        $ticks = [];

        foreach ($conversationIds as $id) {
            $rows = $others->where('conversation_id', $id);
            $ticks[$id] = [
                'delivered' => (int) ($rows->min('last_delivered_message_id') ?? 0),
                'read' => (int) ($rows->min('last_read_message_id') ?? 0),
            ];
        }

        return $ticks;
    }

    /**
     * @param  Collection<int|string, Member>  $current  the person's rows in chats they are in now
     * @param  array<int, int>  $unread
     */
    private function badgeFrom(Collection $current, array $unread): int
    {
        $total = 0;

        foreach ($current as $member) {
            if ($this->isMuted($member)) {
                continue;
            }

            $count = $unread[$member->conversation_id] ?? 0;
            $total += $count > 0 ? $count : ($member->marked_unread ? 1 : 0);
        }

        return $total;
    }

    private function isMuted(?Member $member): bool
    {
        return $member?->muted_until !== null && $member->muted_until->isFuture();
    }

    /** @return list<string> */
    private function typingNames(User $me, int $conversationId): array
    {
        $ids = $this->typing->who($conversationId, (int) $me->id);
        $this->people->load($ids);

        return array_map(fn (int $id) => $this->people->get($id)['name'], $ids);
    }

    private function parseSince(?string $since, Carbon $now): Carbon
    {
        if ($since === null || $since === '') {
            return $now->copy()->subMinute();
        }

        try {
            $at = Carbon::parse($since)->setTimezone(config('app.timezone'));
        } catch (\Throwable) {
            return $now->copy()->subMinute();
        }

        // Never older than a day: a page left open overnight asks once for
        // what moved, not for every pointer since yesterday.
        return $at->lessThan($now->copy()->subDay()) ? $now->copy()->subDay() : $at;
    }

    /** "Meena Sharma" -> "MS"; "Class 6 (A)" -> "CA" - letters only, so a bracket or a dash is never one. */
    public static function initials(string $name): string
    {
        preg_match_all('/\p{L}+/u', $name, $m);
        $words = $m[0];
        $first = mb_substr($words[0] ?? '', 0, 1);
        $last = count($words) > 1 ? mb_substr((string) end($words), 0, 1) : '';

        return mb_strtoupper($first.$last) ?: '?';
    }
}
