<?php

namespace App\Notifications;

use App\Models\Library\Library;
use App\Notifications\Concerns\PushesToPhones;
use Illuminate\Notifications\Notification;

/**
 * The librarian's morning summary (LIBRARY_PLAN.md §8, L-15): how many
 * books of their library are more than the alert days late. One per
 * library, per librarian, per day - never one per book.
 *
 * Sent by LibraryOverdueService::notifyLibrarians(), which also keeps it
 * from going out twice on the same day (the `on` date below).
 */
class LibraryOverdue extends Notification
{
    use PushesToPhones;

    public function __construct(
        private readonly Library $library,
        private readonly int $late,
        private readonly int $pastDue,
        private readonly string $on,
    ) {}

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $days = $this->library->due_alert_days;

        return [
            'kind' => 'library.overdue',
            'icon' => 'library',
            'accent' => 'error',
            'title' => trans_choice(
                '{1}1 library book is very late (more than :days days)|[2,*]:count library books are very late (more than :days days)',
                $this->late,
                ['count' => $this->late, 'days' => $days],
            ),
            'body' => $this->pastDue > $this->late
                ? __(':library · :count books are late in all. Open the list to remind the parents.', ['library' => $this->library->name, 'count' => $this->pastDue])
                : __(':library · Open the list to remind the parents.', ['library' => $this->library->name]),
            'url' => route('library.overdue', ['band' => 'alert', 'library' => $this->library->id], false),
            'library_id' => $this->library->id,
            'late' => $this->late,
            'past_due' => $this->pastDue,
            'on' => $this->on,
        ];
    }

    /**
     * The phone push (FcmChannel): plain words for a lock screen - a first
     * name at most, never marks, money or anything else about the child.
     *
     * @return array{title: string, body: string, route: string, type: string, id: string}
     */
    public function toFcm(object $notifiable): array
    {
        return [
            'title' => __('Late library books'),
            'body' => trans_choice(
                '{1}1 book of :library is very late. Open the list to remind the parents.|[2,*]:count books of :library are very late. Open the list to remind the parents.',
                $this->late,
                ['count' => $this->late, 'library' => $this->library->name],
            ),
            'route' => '/more/library',
            'type' => 'library.overdue',
            'id' => (string) $this->library->id,
        ];
    }
}
