<?php

namespace App\Notifications;

use App\Models\Notice;
use Illuminate\Notifications\Notification;

/**
 * A notice has gone up on the board, and this person is who it is for.
 *
 * The same bell the leave module rings - a notice board nobody is told about
 * is a sheet of paper in a corridor.
 */
class NoticePublished extends Notification
{
    public function __construct(private readonly Notice $notice) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'kind' => 'notice.published',
            'icon' => 'notice',
            'accent' => $this->notice->is_pinned ? 'error' : 'amber',
            'title' => $this->notice->isEvent()
                ? __('Coming up: :title', ['title' => $this->notice->title])
                : $this->notice->title,
            'body' => trim(collect([
                $this->notice->whenLabel(),
                $this->notice->body ? str($this->notice->body)->squish()->limit(100)->toString() : null,
            ])->filter()->implode(' — ')),
            // The reading page, not the writing one: this goes to everybody
            // the notice is for, and only the admin and principal can write.
            'url' => route('notifications.index', ['show' => 'notices', 'notice' => $this->notice->id], false),
            'notice_id' => $this->notice->id,
        ];
    }
}
