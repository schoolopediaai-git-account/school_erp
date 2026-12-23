<?php

namespace App\Livewire\Chat;

use App\Exceptions\DomainRefusal;
use App\Http\Requests\Chat\SendChatMessageRequest;
use App\Livewire\Chat\Concerns\ManagesGroups;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Chat\Member;
use App\Models\Chat\Message;
use App\Models\User;
use App\Services\Chat\ChatDirectory;
use App\Services\Chat\ChatFeed;
use App\Services\Chat\ChatFiles;
use App\Services\Chat\ChatPeople;
use App\Services\Chat\ChatService;
use App\Services\Chat\ChatSettingsService;
use App\Support\Chat\ChatScope;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Chat (docs/design/staff-chat-plan.md 10.1): the chat list on the left,
 * the open chat on the right; below md only the list, and a chat opens
 * over it with a back arrow.
 *
 * The list and the messages are drawn in the browser
 * (resources/js/chat-page.js) from what this component and the poll
 * (ChatController, ChatFeed) hand it - they change every few seconds, and
 * redrawing them through Livewire would send the whole component each
 * time. So the methods the page calls return plain arrays and skip the
 * render. What Livewire does draw is the drawers: + New (a person, or a
 * new group), Message info and Group info (ManagesGroups). Files go up
 * through ChatController (a plain POST, so each upload shows its progress).
 *
 * No business rule lives here: every action is one call to ChatService or
 * ChatFeed, which the app's API will call too (ADR-002).
 */
class ChatPage extends Component
{
    use InteractsWithToasts, ManagesGroups, WithFileUploads;

    /** The chat to open when the page loads - a popup's or a link's "?c=12". */
    #[Url(as: 'c')]
    public ?int $open = null;

    /**
     * The first render handed the script its start; later renders (the
     * drawers) leave the script's part alone (wire:ignore), so they skip it.
     */
    #[Locked]
    public bool $booted = false;

    /** + New: the staff picker is open. */
    public bool $picking = false;

    public string $pickSearch = '';

    /** A role code from the roles table, '' for every role. */
    public string $pickRole = '';

    /** Message info: the message whose ticks are shown. */
    public ?int $infoId = null;

    public function mount(): void
    {
        $this->authorize('chat.use');
    }

    /**
     * Open a chat: its newest page of messages, its list entry and ticks.
     * $read: the page is in front, so what is on screen is now read.
     *
     * @return array<string, mixed>
     */
    public function openChat(int $id, bool $read = true): array
    {
        $this->skipRender();
        $me = $this->me();

        $page = app(ChatFeed::class)->messages($me, $id);
        $last = end($page['messages']);

        if ($read && $last !== false) {
            app(ChatService::class)->markRead($me, $id, (int) $last['id']);
        } elseif ($read) {
            app(ChatService::class)->markUnread($me, $id, false);
        }

        $this->open = $id;

        return [
            ...$page,
            'conversation' => app(ChatFeed::class)->conversations($me, [$id])[0] ?? null,
            'ticks' => app(ChatFeed::class)->ticks($me, [$id])[$id] ?? ['delivered' => 0, 'read' => 0],
            'badge' => app(ChatFeed::class)->badgeCount((int) $me->id),
        ];
    }

    /** The chat list closed the open chat (the back arrow). */
    public function closeChat(): void
    {
        $this->skipRender();
        $this->open = null;
    }

    /**
     * The 50 messages before $before (scrolling up).
     *
     * @return array{messages: list<array<string, mixed>>, has_more: bool}
     */
    public function older(int $id, int $before): array
    {
        $this->skipRender();

        return app(ChatFeed::class)->messages($this->me(), $id, $before);
    }

    /**
     * Send a text message. The page shows it at once with a clock and swaps
     * in what this returns; the same uuid twice saves it once.
     *
     * @return array<string, mixed>
     */
    public function send(int $id, string $body, string $uuid, ?int $replyTo = null): array
    {
        $this->skipRender();

        return $this->attempt(function () use ($id, $body, $uuid, $replyTo) {
            $this->check(['body' => $body, 'client_uuid' => $uuid, 'reply_to_id' => $replyTo]);
            $me = $this->me();
            $message = app(ChatService::class)->send($me, $id, $body, $uuid, $replyTo);

            return ['message' => $this->presentOne($me, $message)];
        });
    }

    /**
     * Read up to $upTo - new messages arrived in the chat on screen.
     *
     * @return array{badge: int}
     */
    public function markRead(int $id, int $upTo): array
    {
        $this->skipRender();
        $me = $this->me();
        app(ChatService::class)->markRead($me, $id, $upTo);

        return ['badge' => app(ChatFeed::class)->badgeCount((int) $me->id)];
    }

    /** @return array<string, mixed> */
    public function edit(int $messageId, string $body): array
    {
        $this->skipRender();

        return $this->attempt(function () use ($messageId, $body) {
            $this->check(['body' => $body], editing: true);
            $me = $this->me();

            return ['message' => $this->presentOne($me, app(ChatService::class)->edit($me, $messageId, $body))];
        });
    }

    /** @return array<string, mixed> */
    public function deleteForMe(int $messageId): array
    {
        $this->skipRender();

        return $this->attempt(function () use ($messageId) {
            app(ChatService::class)->deleteForMe($this->me(), $messageId);

            return ['ok' => true];
        });
    }

    /** @return array<string, mixed> */
    public function deleteForEveryone(int $messageId): array
    {
        $this->skipRender();

        return $this->attempt(function () use ($messageId) {
            $me = $this->me();

            return ['message' => $this->presentOne($me, app(ChatService::class)->deleteForEveryone($me, $messageId))];
        });
    }

    /** @return array<string, mixed> */
    public function mute(int $id, bool $on): array
    {
        return $this->own(fn (User $me) => app(ChatService::class)->mute($me, $id, $on), $id, $on ? __('Chat muted.') : __('Chat unmuted.'));
    }

    /** @return array<string, mixed> */
    public function pin(int $id, bool $on): array
    {
        return $this->own(fn (User $me) => app(ChatService::class)->pin($me, $id, $on), $id, $on ? __('Chat pinned to the top.') : __('Chat unpinned.'));
    }

    /** @return array<string, mixed> */
    public function markUnread(int $id): array
    {
        return $this->own(fn (User $me) => app(ChatService::class)->markUnread($me, $id), $id, __('Marked as unread.'));
    }

    /** @return array<string, mixed> */
    public function clear(int $id): array
    {
        return $this->own(fn (User $me) => app(ChatService::class)->clear($me, $id), $id, __('Chat cleared.'));
    }

    // ------------------------------------------------------------- + New

    public function startNew(): void
    {
        $this->pickSearch = '';
        $this->pickRole = '';
        $this->pickMode = 'chat';
        $this->picking = true;
    }

    public function closePicker(): void
    {
        $this->picking = false;
    }

    /**
     * Picked somebody: their chat - the one there is, or a new one - opens.
     * Also "Message privately" on somebody's message in a group. False when
     * chat said no (shown as a toast).
     */
    public function startChat(int $userId): bool
    {
        try {
            $conversation = app(ChatService::class)->openDirect($this->me(), $userId);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return false;
        }

        $this->picking = false;
        $this->open = $conversation->id;
        $this->dispatch('chat-start', id: $conversation->id);

        return true;
    }

    // ------------------------------------------------------- Message info

    public function showInfo(int $messageId): void
    {
        try {
            app(ChatService::class)->info($this->me(), $messageId);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->infoId = $messageId;
    }

    public function closeInfo(): void
    {
        $this->infoId = null;
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $me = $this->me();
        $feed = app(ChatFeed::class);

        $boot = $this->booted ? null : $this->bootData($me, $feed);
        $this->booted = true;

        return view('livewire.chat.chat-page', [
            ...$this->groupViewData($me),
            'canCreateGroup' => Gate::allows('chat.create_group'),
            'boot' => $boot,
            'picker' => $this->picking ? app(ChatDirectory::class)->search($me, $this->pickSearch, $this->pickRole) : null,
            'roles' => $this->picking ? app(ChatDirectory::class)->roleOptions() : [],
            'info' => $this->infoId !== null ? $this->infoFor($me) : null,
        ])->title(__('Chat'));
    }

    /**
     * What the page's script starts from: the chat list, where to poll from,
     * and the school's edit / delete limits for the menu's words.
     *
     * @return array<string, mixed>
     */
    private function bootData(User $me, ChatFeed $feed): array
    {
        $settings = app(ChatSettingsService::class)->current();

        return [
            'me' => (int) $me->id,
            'conversations' => $feed->conversations($me),
            'cursor' => $feed->cursor($me),
            'badge' => $feed->badgeCount((int) $me->id),
            'open' => $this->open,
            'pollUrl' => route('chat.poll'),
            'maxLength' => Message::MAX_LENGTH,
            'editMinutes' => $settings->edit_minutes,
            'deleteMinutes' => $settings->delete_minutes,
            'files' => [
                'can' => app(ChatFiles::class)->canSendFiles($me),
                ...app(ChatFiles::class)->limits(),
                // The page puts the open chat's id in place of 0.
                'url' => route('chat.send-files', ['conversation' => 0]),
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    private function infoFor(User $me): ?array
    {
        try {
            $info = app(ChatService::class)->info($me, (int) $this->infoId);
        } catch (DomainRefusal) {
            return null;
        }

        $message = Message::query()->find($this->infoId);

        if ($message === null) {
            return null;
        }

        $people = app(ChatPeople::class);
        $people->load(array_map(fn ($row) => $row['user_id'], [...$info['read'], ...$info['delivered'], ...$info['waiting']]));

        $rows = fn (array $list) => array_map(fn ($row) => [
            'name' => $people->label($row['user_id']),
            'photo_url' => $people->get($row['user_id'])['photo_url'],
            'at' => $row['at']?->format('d/m/Y, g:i A'),
        ], $list);

        return [
            'body' => $message->isDeleted() ? null : $message->body,
            'sent' => $message->created_at?->format('d/m/Y, g:i A'),
            'read' => $rows($info['read']),
            'delivered' => $rows($info['delivered']),
            'waiting' => $rows($info['waiting']),
        ];
    }

    /**
     * A change to the person's own settings on a chat: says so, and hands
     * back the chat's list entry and the top bar's count.
     *
     * @param  callable(User): Member  $change
     * @return array<string, mixed>
     */
    private function own(callable $change, int $id, string $said): array
    {
        $this->skipRender();
        $me = $this->me();
        $change($me);
        $this->toast($said);

        return [
            'conversation' => app(ChatFeed::class)->conversations($me, [$id])[0] ?? null,
            'badge' => app(ChatFeed::class)->badgeCount((int) $me->id),
        ];
    }

    /** @return array<string, mixed> */
    private function presentOne(User $me, Message $message): array
    {
        $member = app(ChatScope::class)->authorize($me, $message->conversation_id);

        return app(ChatFeed::class)->present($me, collect([$message]), collect([$message->conversation_id => $member]))[0];
    }

    /**
     * The same rules as the API's SendChatMessageRequest.
     *
     * @param  array<string, mixed>  $data
     */
    private function check(array $data, bool $editing = false): void
    {
        Validator::make($data, SendChatMessageRequest::rulesFor($editing), SendChatMessageRequest::messagesFor())->validate();
    }

    /**
     * Run an action; a rule saying no comes back as `error` (and a toast)
     * rather than an exception, so the page can show it beside the message.
     *
     * @param  callable(): array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function attempt(callable $action): array
    {
        try {
            return $action();
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return ['error' => $refusal->getMessage()];
        } catch (ValidationException $invalid) {
            $message = collect($invalid->errors())->flatten()->first() ?? __('The message could not be sent. Please try again.');
            $this->toastError((string) $message);

            return ['error' => (string) $message];
        }
    }

    private function me(): User
    {
        /** @var User */
        return auth()->user();
    }
}
