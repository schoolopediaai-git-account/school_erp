<?php

namespace App\Notifications;

use App\Models\Notice;
use App\Notifications\Concerns\PushesToPhones;
use App\Support\Push\Audience;
use Illuminate\Notifications\Notification;

/**
 * A notice has gone up on the board, and this person is who it is for.
 *
 * The same bell the leave module rings - a notice board nobody is told about
 * is a sheet of paper in a corridor.
 */
class NoticePublished extends Notification
{
    use PushesToPhones;

    /**
     * @param  string|null  $for  parent or staff (Support\Push\Audience); null: by person
     * @param  array<int, string>  $childNames  parent user id => their child's first name(s) the notice names
     */
    public function __construct(
        private readonly Notice $notice,
        private readonly ?string $for = null,
        private readonly array $childNames = [],
    ) {}

    public function audience(object $notifiable): ?string
    {
        return $this->for;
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

    /**
     * The phone push (FcmChannel): plain words for a lock screen - a first
     * name at most, never marks, money or anything else about the child.
     *
     * @return array{title: string, body: string, route: string, type: string, id: string}
     */
    public function toFcm(object $notifiable): array
    {
        // The title only: the body may carry anything the school wrote. A
        // parent sees which child it is about, when it names their child.
        $title = $this->notice->isEvent() ? __('Coming up') : __('New notice');
        $child = $this->for === Audience::PARENT ? ($this->childNames[(int) ($notifiable->id ?? 0)] ?? '') : '';

        return [
            'title' => $child !== '' ? $child.': '.$title : $title,
            'body' => mb_strimwidth((string) $this->notice->title, 0, 100, '…'),
            'route' => '/notices',
            'type' => 'notice.published',
            'id' => (string) $this->notice->id,
        ];
    }
}
