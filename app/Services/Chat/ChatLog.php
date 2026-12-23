<?php

namespace App\Services\Chat;

use App\Models\Chat\Conversation;
use App\Models\Chat\Event;
use App\Models\Chat\File;
use App\Models\Chat\Member;
use App\Models\Chat\Message;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Settings -> Chat log (docs/design/staff-chat-plan.md 10.3, 14 Q3): the
 * school reading any staff chat, read-only. Everything is shown as it
 * happened - a message deleted for everyone with its text and who deleted
 * it, an edited message with every text it had before (chat_events), files,
 * the grey group lines and the list of changes.
 *
 * Opening a chat here, and opening one of its files, is written to the main
 * activity log (ActivityLogger), so reading staff chats is itself on record.
 *
 * Nothing here writes to the chat database. Names come from ChatPeople, read
 * for everybody on the screen together.
 */
class ChatLog
{
    /** Messages on one page of an open chat. */
    public const PAGE = 50;

    /** Chats on one page of the list. */
    public const LIST_PAGE = 20;

    /** Changes on one page of an open chat's change list. */
    public const EVENTS_PAGE = 50;

    public const ACTION_OPENED = 'chat.log_opened';

    public const ACTION_FILE = 'chat.log_file';

    public function __construct(
        private readonly ChatPeople $people,
        private readonly ChatSystemText $systemText,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * The "From" and "To" boxes as the start and end of those days; a box
     * left empty or holding something that is not a date means no limit.
     *
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    public static function range(?string $from, ?string $to): array
    {
        $day = function (?string $value): ?Carbon {
            if ($value === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
                return null;
            }

            try {
                return Carbon::createFromFormat('Y-m-d', $value)?->startOfDay();
            } catch (Throwable) {
                return null;
            }
        };

        $start = $day($from);
        $end = $day($to)?->endOfDay();

        return [$start, $end];
    }

    /**
     * Everybody who is or was in a chat, by name: the "Staff" choices.
     *
     * @return array<int, string>
     */
    public function staffOptions(): array
    {
        $ids = Member::query()->distinct()->orderBy('user_id')->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $this->people->load($ids);

        $options = [];
        foreach ($ids as $id) {
            $options[$id] = $this->people->label($id);
        }

        asort($options, SORT_NATURAL | SORT_FLAG_CASE);

        return $options;
    }

    /**
     * Every group, by name: the "Group" choices.
     *
     * @return array<int, string>
     */
    public function groupOptions(): array
    {
        return Conversation::query()
            ->where('type', Conversation::GROUP)
            ->orderBy('title')
            ->orderBy('id')
            ->get(['id', 'title'])
            ->mapWithKeys(fn (Conversation $c) => [(int) $c->id => (string) ($c->title ?: __('Group #:id', ['id' => $c->id]))])
            ->all();
    }

    /**
     * The chats a staff member is or was in, or one group, newest first. With
     * dates, only chats with a message in them, counting those messages.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function conversations(?int $userId, ?int $groupId, ?Carbon $from, ?Carbon $to, string $pageName = 'chats'): LengthAwarePaginator
    {
        $inRange = fn (Builder|Relation $q) => $this->within($q, $from, $to);

        $page = Conversation::query()
            ->when($userId !== null, fn (Builder $q) => $q->whereIn('id', Member::query()->select('conversation_id')->where('user_id', $userId)))
            ->when($groupId !== null, fn (Builder $q) => $q->whereKey($groupId)->where('type', Conversation::GROUP))
            ->when($from !== null || $to !== null, fn (Builder $q) => $q->whereHas('messages', $inRange))
            ->withCount(['messages as message_count' => $inRange])
            ->orderByRaw('last_message_at IS NULL')
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->paginate(self::LIST_PAGE, ['*'], $pageName);

        /** @var Collection<int, Conversation> $chats */
        $chats = collect($page->items());
        $members = Member::query()
            ->whereIn('conversation_id', $chats->pluck('id'))
            ->orderBy('id')
            ->get(['conversation_id', 'user_id', 'left_at'])
            ->groupBy('conversation_id');

        $this->people->load($members->flatten()->pluck('user_id'));

        $rows = $chats->map(function (Conversation $c) use ($members) {
            /** @var Collection<int, Member> $in */
            $in = $members->get($c->id, collect());

            return [
                'id' => (int) $c->id,
                'is_group' => $c->isGroup(),
                'title' => $this->title($c, $in),
                'people' => $in->map(fn (Member $m) => $this->people->label($m->user_id))->all(),
                'current_count' => $in->whereNull('left_at')->count(),
                'message_count' => (int) $c->getAttribute('message_count'),
                'last_message_at' => $c->last_message_at,
            ];
        });

        $page->setCollection($rows->values());

        /** @var LengthAwarePaginator<int, array<string, mixed>> $page */
        return $page;
    }

    /**
     * Open a chat on the log page: written to the activity log, once per
     * opening (not per page turned).
     *
     * @return array<string, mixed>
     */
    public function open(User $viewer, int $conversationId): array
    {
        $chat = $this->describe($conversationId);

        $this->activity->log(
            self::ACTION_OPENED,
            $chat['is_group']
                ? "Read the group chat \"{$chat['title']}\" on Chat log"
                : "Read the chat between {$chat['title']} on Chat log",
            Conversation::query()->find($conversationId),
            subjectLabel: mb_substr((string) $chat['title'], 0, 160),
        );

        return $chat;
    }

    /**
     * One chat's heading and everybody who is or was in it.
     *
     * @return array{id: int, is_group: bool, title: string, created_at: ?Carbon, created_by: string, members: list<array{name: string, admin: bool, joined_at: ?Carbon, left_at: ?Carbon}>}
     */
    public function describe(int $conversationId): array
    {
        $chat = Conversation::query()->findOrFail($conversationId);
        $members = Member::query()->where('conversation_id', $chat->id)->orderBy('joined_at')->orderBy('id')->get();

        $this->people->load([...$members->pluck('user_id')->all(), $chat->created_by]);

        return [
            'id' => (int) $chat->id,
            'is_group' => $chat->isGroup(),
            'title' => $this->title($chat, $members),
            'created_at' => $chat->created_at,
            'created_by' => $this->people->label($chat->created_by),
            'members' => $members->map(fn (Member $m) => [
                'name' => $this->people->label($m->user_id),
                'admin' => $chat->isGroup() && $m->isAdmin(),
                'joined_at' => $m->joined_at,
                'left_at' => $m->left_at,
            ])->values()->all(),
        ];
    }

    /**
     * Every message of a chat in the dates, oldest first - deleted ones with
     * their text, edited ones with what they said before.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function messages(int $conversationId, ?Carbon $from, ?Carbon $to, string $pageName = 'messagesPage'): LengthAwarePaginator
    {
        $page = $this->within(Message::query()->where('conversation_id', $conversationId), $from, $to)
            ->orderBy('id')
            ->paginate(self::PAGE, ['*'], $pageName);

        /** @var Collection<int, Message> $messages */
        $messages = collect($page->items());
        $ids = $messages->pluck('id');

        $files = File::query()->whereIn('id', $messages->pluck('file_id')->filter())->get()->keyBy('id');
        $replies = Message::query()->whereIn('id', $messages->pluck('reply_to_id')->filter())->get()->keyBy('id');
        $events = Event::query()->whereIn('message_id', $ids)->orderBy('id')->get();
        $edits = $events->where('event', Event::MESSAGE_EDITED)->groupBy('message_id');
        $lines = $events->whereIn('event', Event::GROUP_EVENTS)->keyBy('message_id');

        $this->people->load([
            ...$messages->pluck('sender_id')->all(),
            ...$messages->pluck('deleted_by')->all(),
            ...$replies->pluck('sender_id')->all(),
            ...$events->pluck('actor_id')->all(),
            ...$events->pluck('target_user_id')->all(),
        ]);

        $rows = $messages->map(function (Message $m) use ($files, $replies, $edits, $lines) {
            if ($m->type === Message::SYSTEM) {
                $line = $lines->get($m->id);

                return [
                    'id' => (int) $m->id,
                    'system' => true,
                    'text' => $line !== null ? ($this->systemText->text(0, $line) ?: (string) $m->body) : (string) $m->body,
                    'at' => $m->created_at,
                ];
            }

            $file = $m->file_id !== null ? $files->get($m->file_id) : null;
            $reply = $m->reply_to_id !== null ? $replies->get($m->reply_to_id) : null;

            return [
                'id' => (int) $m->id,
                'system' => false,
                'sender' => $m->sender_id !== null ? $this->people->label($m->sender_id) : __('Unknown'),
                'at' => $m->created_at,
                'body' => (string) $m->body,
                'file' => $file !== null ? $this->fileData($file) : null,
                'reply' => $reply === null ? null : [
                    'sender' => $reply->sender_id !== null ? $this->people->label($reply->sender_id) : '',
                    'text' => $reply->type === Message::FILE || $reply->type === Message::IMAGE
                        ? __('File')
                        : mb_strimwidth((string) $reply->body, 0, 120, '…'),
                ],
                'deleted_at' => $m->deleted_at,
                'deleted_by' => $m->deleted_by !== null ? $this->people->label($m->deleted_by) : null,
                'edited_at' => $m->edited_at,
                'edits' => $edits->get($m->id, collect())->map(fn (Event $e) => [
                    'old' => (string) (($e->details ?? [])['old'] ?? ''),
                    'at' => $e->created_at,
                ])->values()->all(),
            ];
        });

        $page->setCollection($rows->values());

        /** @var LengthAwarePaginator<int, array<string, mixed>> $page */
        return $page;
    }

    /**
     * The list of changes of a chat in the dates, oldest first: group changes,
     * messages edited and deleted.
     *
     * @return LengthAwarePaginator<int, array{id: int, at: ?Carbon, who: string, what: string, old: ?string}>
     */
    public function events(int $conversationId, ?Carbon $from, ?Carbon $to, string $pageName = 'eventsPage'): LengthAwarePaginator
    {
        $page = $this->within(Event::query()->where('conversation_id', $conversationId), $from, $to)
            ->orderBy('id')
            ->paginate(self::EVENTS_PAGE, ['*'], $pageName);

        /** @var Collection<int, Event> $events */
        $events = collect($page->items());
        $this->people->load([...$events->pluck('actor_id')->all(), ...$events->pluck('target_user_id')->all()]);

        $rows = $events->map(function (Event $e) {
            $who = $e->actor_id !== null ? $this->people->label($e->actor_id) : __('The system');

            return [
                'id' => (int) $e->id,
                'at' => $e->created_at,
                'who' => $who,
                'what' => match ($e->event) {
                    Event::MESSAGE_EDITED => __(':actor changed a message', ['actor' => $who]),
                    Event::MESSAGE_DELETED => __(':actor deleted a message for everyone', ['actor' => $who]),
                    default => $this->systemText->text(0, $e) ?: str_replace('_', ' ', $e->event),
                },
                'old' => $e->event === Event::MESSAGE_EDITED ? (string) (($e->details ?? [])['old'] ?? '') : null,
            ];
        });

        $page->setCollection($rows->values());

        /** @var LengthAwarePaginator<int, array{id: int, at: ?Carbon, who: string, what: string, old: ?string}> $page */
        return $page;
    }

    /**
     * A chat file for the log page - any file sent in any chat, a deleted
     * message's too. Opening the file itself is written to the activity log;
     * a small preview is not (the page shows many at once).
     */
    public function file(int $fileId, bool $preview): File
    {
        $file = File::query()->findOrFail($fileId);
        $message = Message::query()->where('file_id', $file->id)->orderBy('id')->first();

        abort_if($message === null, 404);

        if (! $preview) {
            $chat = $this->describe($message->conversation_id);

            $this->activity->log(
                self::ACTION_FILE,
                "Opened the file \"{$file->original_name}\" from the chat \"{$chat['title']}\" on Chat log",
                $file,
                subjectLabel: mb_substr($file->original_name, 0, 160),
            );
        }

        return $file;
    }

    /**
     * The file as the log page shows it, with addresses on the log's own door.
     *
     * @return array{id: int, name: string, size_label: string, is_image: bool, url: string, download_url: string, thumb_url: ?string}
     */
    private function fileData(File $file): array
    {
        return [
            'id' => (int) $file->id,
            'name' => $file->original_name,
            'size_label' => ChatFiles::sizeLabel($file->size_bytes),
            'is_image' => $file->thumb_path !== null,
            'url' => route('settings.chat-log.file', ['file' => $file->id]),
            'download_url' => route('settings.chat-log.file', ['file' => $file->id, 'download' => 1]),
            'thumb_url' => $file->thumb_path !== null ? route('settings.chat-log.file', ['file' => $file->id, 'thumb' => 1]) : null,
        ];
    }

    /**
     * A group's name, or the two people of a direct chat.
     *
     * @param  Collection<int, Member>  $members
     */
    private function title(Conversation $chat, Collection $members): string
    {
        if ($chat->isGroup()) {
            return (string) ($chat->title ?: __('Group #:id', ['id' => $chat->id]));
        }

        $names = $members->map(fn (Member $m) => $this->people->get($m->user_id)['name'])->values();

        return match ($names->count()) {
            0 => __('Chat #:id', ['id' => $chat->id]),
            1 => (string) $names->first(),
            default => __(':a and :b', ['a' => $names[0], 'b' => $names[1]]),
        };
    }

    /**
     * @template TQuery of Builder|Relation
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    private function within(Builder|Relation $query, ?Carbon $from, ?Carbon $to): Builder|Relation
    {
        if ($from !== null) {
            $query->where('created_at', '>=', $from);
        }

        if ($to !== null) {
            $query->where('created_at', '<=', $to);
        }

        return $query;
    }
}
