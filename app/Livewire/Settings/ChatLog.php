<?php

namespace App\Livewire\Settings;

use App\Livewire\Attributes\Can;
use App\Services\Chat\ChatLog as ChatLogService;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Settings -> Chat log (docs/design/staff-chat-plan.md 10.3, 14 Q3): pick a
 * staff member (all their chats) or a group, and dates; open a chat to read
 * it as it happened - deleted and changed messages, files, group changes.
 *
 * Read-only: there is no method here that sends, changes or deletes
 * anything. Opening a chat is written to the activity log (ChatLog::open).
 * Thin (ADR-002): the reading is ChatLog's. The route's `can:chat.view_logs`
 * guards the page, mount() asks again, and opening asks on every press.
 */
class ChatLog extends Component
{
    use WithPagination;

    #[Url]
    public ?int $staff = null;

    #[Url]
    public ?int $group = null;

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** The chat open in the drawer. */
    public ?int $openId = null;

    /** messages | changes | people */
    public string $tab = 'messages';

    public function mount(): void
    {
        $this->authorize('chat.view_logs');
    }

    /** Staff or group - picking one clears the other. */
    public function updated(string $property): void
    {
        if ($property === 'staff' && $this->staff !== null) {
            $this->group = null;
        }

        if ($property === 'group' && $this->group !== null) {
            $this->staff = null;
        }

        if (in_array($property, ['staff', 'group', 'from', 'to'], true)) {
            $this->resetPage('chats');
            $this->resetPage('messagesPage');
            $this->resetPage('eventsPage');
        }
    }

    public function clearFilters(): void
    {
        $this->reset(['staff', 'group', 'from', 'to']);
        $this->resetPage('chats');
    }

    #[Can('chat.view_logs')]
    public function open(int $id, ChatLogService $log): void
    {
        $user = auth()->user();
        abort_if($user === null, 403);

        $log->open($user, $id);

        $this->openId = $id;
        $this->tab = 'messages';
        $this->resetPage('messagesPage');
        $this->resetPage('eventsPage');
    }

    public function close(): void
    {
        $this->openId = null;
    }

    public function showTab(string $tab): void
    {
        $this->tab = in_array($tab, ['messages', 'changes', 'people'], true) ? $tab : 'messages';
    }

    #[Layout('components.layouts.app')]
    public function render(ChatLogService $log)
    {
        [$from, $to] = ChatLogService::range($this->from, $this->to);
        $backwards = $from !== null && $to !== null && $from->greaterThan($to);

        $open = null;
        $messages = null;
        $events = null;

        if ($this->openId !== null) {
            $open = $log->describe($this->openId);
            $messages = $this->tab === 'messages' ? $log->messages($this->openId, $from, $to) : null;
            $events = $this->tab === 'changes' ? $log->events($this->openId, $from, $to) : null;
        }

        return view('livewire.settings.chat-log', [
            'staffOptions' => $log->staffOptions(),
            'groupOptions' => $log->groupOptions(),
            'backwards' => $backwards,
            'rangeFrom' => $from,
            'rangeTo' => $to,
            'chats' => $backwards ? null : $log->conversations($this->staff, $this->group, $from, $to),
            'open' => $open,
            'messages' => $messages,
            'events' => $events,
        ])->title(__('Chat log'));
    }
}
