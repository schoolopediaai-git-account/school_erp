<?php

namespace App\Livewire;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\User;
use App\Services\NoticeService;
use App\Support\Access\Abilities;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Every notification this person has had, read or not - and, on its Notices
 * tab, the notice board as this person may read it (Communication\Notices,
 * embedded). The sidebar's "Notifications" entry opens this page.
 *
 * The bell shows only what is unread; once something is read it leaves the
 * bell and is found here. Like the bell, this reads notifications and never
 * writes them, so a new module needs nothing here to appear.
 *
 * Every lookup goes through the signed-in user's own notifications, so an id
 * from the page is never a key into anybody else's.
 */
class NotificationCenter extends Component
{
    use InteractsWithToasts, WithPagination;

    /** all | unread | notices - the last for anyone who may read notices. */
    #[Url]
    public string $show = 'all';

    public bool $confirmingClear = false;

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        $this->show = $this->allowed($this->show);
    }

    public function filter(string $show): void
    {
        $this->show = $this->allowed($show);
        $this->resetPage();
    }

    private function canReadNotices(): bool
    {
        return Abilities::allows(auth()->user(), 'notices.view');
    }

    private function allowed(string $show): string
    {
        return match (true) {
            $show === 'unread' => 'unread',
            $show === 'notices' && $this->canReadNotices() => 'notices',
            default => 'all',
        };
    }

    /** Reading one and going where it points, in a single click. */
    public function open(string $id): void
    {
        $notice = $this->find($id);

        if (! $notice) {
            return;
        }

        $notice->markAsRead();

        if ($url = $notice->data['url'] ?? null) {
            $this->redirect($url, navigate: true);
        }
    }

    public function markRead(string $id): void
    {
        $this->find($id)?->markAsRead();
    }

    /** Back in the bell, for something to come back to later. */
    public function markUnread(string $id): void
    {
        $this->find($id)?->markAsUnread();
    }

    public function markAllRead(): void
    {
        $count = $this->notifications()->whereNull('read_at')->update(['read_at' => now()]);

        $count
            ? $this->toast(trans_choice('{1}Marked 1 notification read.|[2,*]Marked :count notifications read.', $count, ['count' => $count]))
            : $this->toastInfo(__('Everything was already read.'));
    }

    public function delete(string $id): void
    {
        $this->find($id)?->delete();
        $this->toast(__('Notification removed.'));
    }

    /** Remove everything already read. Unread ones stay, so nothing is missed. */
    public function clearRead(): void
    {
        $count = $this->notifications()->whereNotNull('read_at')->delete();

        $this->confirmingClear = false;
        $this->resetPage();
        $this->toast(trans_choice('{0}There was nothing read to clear.|{1}Cleared 1 read notification.|[2,*]Cleared :count read notifications.', $count, ['count' => $count]));
    }

    /** @return MorphMany<DatabaseNotification, User> */
    private function notifications(): MorphMany
    {
        return auth()->user()->notifications();
    }

    private function find(string $id): ?DatabaseNotification
    {
        return $this->notifications()->whereKey($id)->first();
    }

    /** "Today", "Yesterday", or the date - the heading a day's notices sit under. */
    public static function dayLabel(Carbon $day): string
    {
        return match (true) {
            $day->isToday() => __('Today'),
            $day->isYesterday() => __('Yesterday'),
            $day->isCurrentYear() => $day->translatedFormat('l, j F'),
            default => $day->translatedFormat('j F Y'),
        };
    }

    #[Layout('components.layouts.app')]
    public function render(NoticeService $notices)
    {
        $canReadNotices = $this->canReadNotices();

        // On the Notices tab the list below is not drawn; an empty page keeps
        // the view's variables in one shape.
        $page = $this->notifications()
            ->when($this->show === 'unread', fn ($q) => $q->whereNull('read_at'))
            ->when($this->show === 'notices', fn ($q) => $q->whereRaw('1 = 0'))
            ->latest()
            ->paginate(20);

        return view('livewire.notification-center', [
            'page' => $page,
            'days' => collect($page->items())->groupBy(fn (DatabaseNotification $n) => $n->created_at->toDateString()),
            'total' => $this->notifications()->count(),
            'unread' => $this->notifications()->whereNull('read_at')->count(),
            'canReadNotices' => $canReadNotices,
            'onBoard' => $canReadNotices ? $notices->forUser(auth()->user(), null)->count() : 0,
        ])->title(__('Notifications'));
    }
}
