<?php

namespace App\Notifications;

use App\Models\ChildLeaveRequest;
use App\Notifications\Concerns\PushesToPhones;
use Illuminate\Notifications\Notification;

/**
 * A parent has sent a leave note for their child, and this person - the
 * child's class teacher - can decide it.
 */
class ChildLeaveAsked extends Notification
{
    use PushesToPhones;

    public function __construct(private readonly ChildLeaveRequest $note) {}

    /**
     * Everything the bell draws, kept here rather than looked up later, so
     * the notice still reads as a sentence after the note is decided.
     *
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'kind' => 'child-leave.asked',
            'icon' => 'leave',
            'accent' => 'amber',
            'title' => __('Leave request for :name', ['name' => $this->note->student?->fullName() ?? __('a student')]),
            'body' => __(':class · :dates · :days — :reason', [
                'class' => $this->note->classLabel(),
                'dates' => $this->note->dateLabel(),
                'days' => trans_choice('{1}1 school day|[2,*]:count school days', (int) $this->note->days, ['count' => (int) $this->note->days]),
                'reason' => mb_strimwidth((string) $this->note->reason, 0, 120, '…'),
            ]),
            'url' => route('attendance.child-leave', ['note' => $this->note->id], false),
            'child_leave_request_id' => $this->note->id,
            'student_id' => $this->note->student_id,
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
        $name = $this->note->student?->first_name;

        return [
            'title' => __('New student leave request'),
            'body' => $name
                ? __(':name’s parent sent a leave request. Open it to approve or refuse.', ['name' => $name])
                : __('A parent sent a leave request. Open it to approve or refuse.'),
            'route' => '/more/leave-notes',
            'type' => 'child-leave.asked',
            'id' => (string) $this->note->id,
        ];
    }
}
