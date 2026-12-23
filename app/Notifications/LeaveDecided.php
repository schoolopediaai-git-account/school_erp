<?php

namespace App\Notifications;

use App\Models\LeaveRequest;
use App\Notifications\Concerns\PushesToPhones;
use Illuminate\Notifications\Notification;

/**
 * A leave application has been decided, and this is the person who asked.
 *
 * Approved, refused or taken back - all three are news to the applicant, and
 * the note the office wrote travels with it, because "why" is the first thing
 * anybody asks.
 */
class LeaveDecided extends Notification
{
    use PushesToPhones;

    public function __construct(private readonly LeaveRequest $request) {}

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $accent = match ($this->request->status) {
            LeaveRequest::APPROVED => 'success',
            LeaveRequest::REJECTED => 'error',
            default => 'stone',
        };

        $title = match ($this->request->status) {
            LeaveRequest::APPROVED => __('Your leave is approved'),
            LeaveRequest::REJECTED => __('Your leave was not approved'),
            default => __('Your leave was taken back'),
        };

        return [
            'kind' => 'leave.decided',
            'icon' => 'leave',
            'accent' => $accent,
            'title' => $title,
            'body' => trim(__(':type · :dates', [
                'type' => $this->request->leaveType?->name ?? __('Leave'),
                'dates' => $this->request->dateLabel(),
            ]).($this->request->decision_note ? ' — '.$this->request->decision_note : '')),
            'url' => route('staff.leave', ['show' => 'ALL', 'staff' => $this->request->staff_id], false),
            'leave_request_id' => $this->request->id,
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
            'title' => match ($this->request->status) {
                LeaveRequest::APPROVED => __('Leave approved'),
                LeaveRequest::REJECTED => __('Leave not approved'),
                default => __('Leave taken back'),
            },
            'body' => match ($this->request->status) {
                LeaveRequest::APPROVED => __('Your leave was approved.'),
                LeaveRequest::REJECTED => __('Your leave was not approved. Open the app to see why.'),
                default => __('Your leave was taken back.'),
            },
            'route' => '/more/leave',
            'type' => 'leave.decided',
            'id' => (string) $this->request->id,
        ];
    }
}
