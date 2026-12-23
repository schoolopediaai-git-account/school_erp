<?php

namespace App\Livewire;

use App\Services\Chat\ChatFeed;
use App\Support\Chat\ChatScope;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Blade;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The bell in the top bar: what has happened that this person should know
 * about, and what they have not read yet.
 *
 * Deliberately not a module of its own. Anything can write a notification
 * (`$user->notify(...)`); this only reads them, so the leave module, and fees
 * and exams after it, need nothing here to appear in the bell.
 *
 * The panel lists only what is unread: once something is read it leaves the
 * bell and lives on the Notifications page (NotificationCenter), which keeps
 * the full history.
 *
 * It polls rather than pushes: a school of this size has a handful of notices
 * a day, and half a minute's delay on "somebody asked for leave" is nothing
 * next to a websocket to run on shared hosting (ADR-003). The page asks every
 * 30 seconds while the tab is in view (resources/js/notification-popups.js).
 *
 * Every notification that arrives while a page is open also pops up once
 * (owner, 2026-11-10 - docs/design/appointments-plan.md section 6.1, Q4-Q6):
 * the page's own card bottom right, or the browser's notification when the
 * tab is in the background. What was already there when the page opened never
 * pops: the cursor below starts at the moment of mount.
 *
 * The same check also carries staff chat (docs/design/staff-chat-plan.md 2,
 * 8.1): the top bar's chat count (a `chat-unread` event the chat icon
 * listens for) and a popup for each new chat message - for somebody with
 * chat.use, on any page but Chat itself, which shows them as they come.
 */
class NotificationBell extends Component
{
    /** How many lines the panel shows before "see all". */
    private const SHOWN = 8;

    /** At most this many pop up from one check - the newest ones. */
    private const POPUPS = 3;

    /**
     * How far back a new page may ask to catch up (catchUp): the gap between
     * the last check on the previous page and this one, never yesterday.
     */
    private const CATCH_UP_SECONDS = 120;

    private const STAMP = 'Y-m-d H:i:s';

    /** Newer than this pops up. Starts at mount, so old unread never pops. */
    #[Locked]
    public string $seenAt = '';

    /**
     * Rows created in the same second as $seenAt that are already accounted
     * for - created_at keeps whole seconds, so ">=" needs these.
     *
     * @var list<string>
     */
    #[Locked]
    public array $seenIds = [];

    /** Chat messages up to this id are accounted for; newer ones pop up. */
    #[Locked]
    public int $chatAfter = 0;

    /** The unread count the page last drew, so a quiet check skips the render. */
    #[Locked]
    public int $drawnUnread = 0;

    public function mount(): void
    {
        $this->seenAt = now()->format(self::STAMP);
        $this->seenIds = auth()->user()?->unreadNotifications()
            ->where('created_at', '>=', $this->seenAt)
            ->pluck('id')->map(fn ($id) => (string) $id)->values()->all() ?? [];

        try {
            if ($this->canChat()) {
                $this->chatAfter = app(ChatFeed::class)->newestMessageId((int) auth()->id());
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function markRead(string $id): void
    {
        $this->notice($id)?->markAsRead();
    }

    public function markAllRead(): void
    {
        auth()->user()?->unreadNotifications()->update(['read_at' => now()]);
    }

    /** Reading one and going where it points, in a single click. */
    public function open(string $id): void
    {
        $notice = $this->notice($id);

        if (! $notice) {
            return;
        }

        $notice->markAsRead();
        $url = $notice->data['url'] ?? null;

        if ($url) {
            $this->redirect($url, navigate: true);
        }
    }

    /**
     * The poll. Pops up what is new since the cursor, and redraws the badge
     * and panel only when something changed - a quiet check (most of them)
     * sends no HTML back.
     */
    public function check(): void
    {
        $user = auth()->user();

        if (! $user) {
            $this->skipRender();

            return;
        }

        try {
            $this->checkChat();
        } catch (\Throwable $e) {
            // The chat database out of reach must not stop the bell.
            report($e);
        }

        $fresh = $user->unreadNotifications()
            ->where('created_at', '>=', $this->seenAt)
            ->when($this->seenIds !== [], fn ($q) => $q->whereNotIn('id', $this->seenIds))
            ->reorder()
            ->latest()
            ->limit(self::POPUPS)
            ->get();

        if ($fresh->isNotEmpty()) {
            $this->advancePast($fresh);
            $this->dispatch('bell-popups', items: $fresh->map(fn (DatabaseNotification $n) => $this->popup($n))->values()->all());

            return;
        }

        if ($user->unreadNotifications()->count() === $this->drawnUnread) {
            $this->skipRender();
        }
    }

    /**
     * Staff chat's part of the check: the top bar's chat count, and a popup
     * for each new message (newest three) in a chat that is not muted.
     */
    private function checkChat(): void
    {
        $user = auth()->user();

        if ($user === null || ! $this->canChat()) {
            return;
        }

        $feed = app(ChatFeed::class);
        $arrived = $feed->arrivals($user, $this->chatAfter);
        $this->chatAfter = $arrived['after'];

        $this->dispatch('chat-unread', count: $feed->badgeCount((int) $user->id));

        if ($arrived['messages'] === []) {
            return;
        }

        $icon = Blade::render('<x-nav-icon name="chat" class="h-5 w-5" />');

        $this->dispatch('bell-popups', items: array_map(fn (array $m) => [
            'id' => 'chat-'.$m['id'],
            'kind' => 'chat',
            'overline' => __('New message'),
            'title' => $m['title'],
            'body' => $m['body'],
            'accent' => 'amber',
            'icon' => $icon,
            'url' => true,
            'href' => route('chat.index', ['c' => $m['conversation_id']]),
            'at' => now()->toIso8601String(),
        ], $arrived['messages']));
    }

    private function canChat(): bool
    {
        return app(ChatScope::class)->canUseChat(auth()->user());
    }

    /**
     * A page opened by wire:navigate a moment after the previous page last
     * checked: look back to that check, so a notice that landed in between
     * still pops. Never further back than CATCH_UP_SECONDS - a page opened
     * this morning must not pop last night's notices.
     */
    public function catchUp(string $since): void
    {
        try {
            $from = Carbon::parse($since)->setTimezone(config('app.timezone'));
        } catch (\Throwable) {
            $this->skipRender();

            return;
        }

        $floor = now()->subSeconds(self::CATCH_UP_SECONDS);
        $from = $from->lessThan($floor) ? $floor : $from;

        if ($from->format(self::STAMP) < $this->seenAt) {
            $this->seenAt = $from->format(self::STAMP);
            $this->seenIds = [];
        }

        $this->check();
    }

    /**
     * Moves the cursor to the newest popped row, keeping which rows of that
     * very second are already accounted for.
     *
     * @param  Collection<int, DatabaseNotification>  $popped
     */
    private function advancePast(Collection $popped): void
    {
        $newest = $popped->max(fn (DatabaseNotification $n) => $n->created_at?->format(self::STAMP)) ?? $this->seenAt;
        $earlier = $newest === $this->seenAt ? $this->seenIds : [];

        $this->seenAt = $newest;
        $this->seenIds = array_values(array_unique([
            ...$earlier,
            ...$popped->filter(fn (DatabaseNotification $n) => $n->created_at?->format(self::STAMP) === $newest)
                ->map(fn (DatabaseNotification $n) => (string) $n->id)->all(),
        ]));
    }

    /**
     * What a popup shows - the same fields the panel reads.
     *
     * @return array{id: string, title: string, body: string, accent: string, icon: string, url: bool, at: string}
     */
    private function popup(DatabaseNotification $notice): array
    {
        $data = $notice->data;
        $accent = (string) ($data['accent'] ?? 'amber');

        return [
            'id' => (string) $notice->id,
            'title' => (string) ($data['title'] ?? __('Something happened')),
            'body' => (string) ($data['body'] ?? ''),
            'accent' => in_array($accent, ['amber', 'success', 'error', 'stone'], true) ? $accent : 'amber',
            // The app's own icon, drawn here: the popup is built in the browser
            // and has no Blade of its own. nav-icon falls back for an unknown name.
            'icon' => Blade::render('<x-nav-icon :name="$name" class="h-5 w-5" />', ['name' => (string) ($data['icon'] ?? 'bell')]),
            'url' => ! empty($data['url']),
            'at' => $notice->created_at?->toIso8601String() ?? '',
        ];
    }

    /** Only ever this user's own row - an id from the page is not a key. */
    private function notice(string $id): ?DatabaseNotification
    {
        return auth()->user()?->notifications()->whereKey($id)->first();
    }

    public function render()
    {
        $user = auth()->user();
        $this->drawnUnread = $user ? $user->unreadNotifications()->count() : 0;

        return view('livewire.notification-bell', [
            'notices' => $user ? $user->unreadNotifications()->latest()->limit(self::SHOWN)->get() : collect(),
            'unread' => $this->drawnUnread,
        ]);
    }
}
