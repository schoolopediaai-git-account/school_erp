<?php

namespace App\Notifications;

use App\Models\ChildLeaveRequest;
use App\Notifications\Concerns\PushesToPhones;
use Illuminate\Notifications\Notification;

/**
 * The school has decided a parent's leave note, and this is the parent who
 * sent it. The teacher's reason travels with a refusal, because "why" is the
 * first thing a parent asks.
 */
class ChildLeaveDecided extends Notification
{
    use PushesToPhones;

    public function __construct(private readonly ChildLeaveRequest $note) {}

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $approved = $this->note->status === ChildLeaveRequest::APPROVED;
        $name = $this->note->student?->fullName() ?? __('your child');

        return [
            'kind' => 'child-leave.decided',
            'icon' => 'leave',
            'accent' => $approved ? 'success' : 'error',
            'title' => $approved
                ? __('Leave approved for :name', ['name' => $name])
                : __('Leave not approved for :name', ['name' => $name]),
            'body' => trim($this->note->dateLabel().($this->note->decision_note ? ' — '.$this->note->decision_note : '')),
            // A parent has no web page for this; the app opens the note by its id.
            'url' => null,
            'child_leave_request_id' => $this->note->id,
            'student_id' => $this->note->student_id,
            'status' => $this->note->status,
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
        $approved = $this->note->status === ChildLeaveRequest::APPROVED;
        $name = $this->note->student?->first_name ?: __('Your child');

        return [
            'title' => $approved ? __('Leave request approved') : __('Leave request not approved'),
            'body' => $approved
                ? __(':name’s leave request was approved.', ['name' => $name])
                : __(':name’s leave request was not approved. Open the app to see why.', ['name' => $name]),
            'route' => '/more/child-leave',
            'type' => 'child-leave.decided',
            'id' => (string) $this->note->id,
        ];
    }
}
