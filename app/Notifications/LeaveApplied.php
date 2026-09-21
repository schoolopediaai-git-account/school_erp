<?php

namespace App\Notifications;

use App\Models\LeaveRequest;
use Illuminate\Notifications\Notification;

/**
 * Somebody has asked for leave, and this person can decide it.
 *
 * Goes only to the people who may approve - the principal, the vice
 * principal, the admin - because a notice nobody can act on is noise.
 */
class LeaveApplied extends Notification
{
    public function __construct(private readonly LeaveRequest $request) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * Everything the bell draws, kept here rather than looked up later: the
     * application may be cancelled and removed, and the notice should still
     * read as a sentence.
     *
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        $days = rtrim(rtrim(number_format((float) $this->request->days, 1), '0'), '.');

        return [
            'kind' => 'leave.applied',
            'icon' => 'leave',
            'accent' => 'amber',
            'title' => __(':name asked for leave', ['name' => $this->request->staff?->fullName() ?? __('Somebody')]),
            'body' => __(':type · :dates · :days', [
                'type' => $this->request->leaveType?->name ?? __('Leave'),
                'dates' => $this->request->dateLabel(),
                'days' => trans_choice('{1}:days day|[2,*]:days days', (float) $this->request->days >= 2 ? 2 : 1, ['days' => $days]),
            ]),
            'url' => route('staff.leave', ['show' => LeaveRequest::PENDING], false),
            'leave_request_id' => $this->request->id,
        ];
    }
}
