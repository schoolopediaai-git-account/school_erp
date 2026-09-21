<?php

namespace App\Livewire;

use Illuminate\Notifications\DatabaseNotification;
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
 * a day, and a minute's delay on "somebody asked for leave" is nothing next to
 * a websocket to run on shared hosting (ADR-003).
 */
class NotificationBell extends Component
{
    /** How many lines the panel shows before "see all". */
    private const SHOWN = 8;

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

    /** Only ever this user's own row - an id from the page is not a key. */
    private function notice(string $id): ?DatabaseNotification
    {
        return auth()->user()?->notifications()->whereKey($id)->first();
    }

    public function render()
    {
        $user = auth()->user();

        return view('livewire.notification-bell', [
            'notices' => $user ? $user->unreadNotifications()->latest()->limit(self::SHOWN)->get() : collect(),
            'unread' => $user ? $user->unreadNotifications()->count() : 0,
        ]);
    }
}
