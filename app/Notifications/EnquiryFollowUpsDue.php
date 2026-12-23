<?php

namespace App\Notifications;

use App\Notifications\Channels\FcmChannel;
use App\Support\Notifications\AssignedKinds;
use App\Support\Push\Push;
use Illuminate\Notifications\Notification;

/**
 * The morning reminder (front-desk-module.md §4.6, M23-26): how many families
 * a member of staff is to call today, and how many are left from before. One
 * per person per day - EnquiryService::remindAssigned() checks the `on` date
 * below before sending, so a second run that morning sends nothing.
 *
 * The bell, and a push to the phone when the person has the app. A tap on
 * the push opens the app's Assigned screen on its Enquiries tab
 * (AssignedKinds).
 */
class EnquiryFollowUpsDue extends Notification
{
    public function __construct(
        private readonly int $today,
        private readonly int $late,
        private readonly int $staffId,
        private readonly string $on,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return app(Push::class)->reaches($notifiable)
            ? ['database', FcmChannel::class]
            : ['database'];
    }

    private function title(): string
    {
        return trans_choice('{0}No follow ups today|{1}1 follow up today|[2,*]:count follow ups today', $this->today, ['count' => $this->today]);
    }

    private function body(): string
    {
        return $this->late > 0
            ? trans_choice('{1}1 more is left from before. Open the list to call the families.|[2,*]:count more are left from before. Open the list to call the families.', $this->late, ['count' => $this->late])
            : __('Open the list to call the families.');
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'kind' => AssignedKinds::ENQUIRIES_DUE,
            'icon' => 'students',
            'accent' => $this->late > 0 ? 'error' : 'amber',
            'title' => $this->title(),
            'body' => $this->body(),
            'url' => route('admissions.enquiries', ['due' => $this->today > 0 ? 'today' : 'late', 'assigned' => $this->staffId], false),
            'staff_id' => $this->staffId,
            'today' => $this->today,
            'late' => $this->late,
            'on' => $this->on,
        ];
    }

    /** @return array{title: string, body: string, route: string, type: string, id: ?string, extra: array<string, string>} */
    public function toFcm(object $notifiable): array
    {
        return [
            'title' => $this->title(),
            'body' => mb_strimwidth($this->body(), 0, 140, '…'),
            'route' => AssignedKinds::ROUTE,
            'type' => AssignedKinds::ENQUIRIES_DUE,
            'id' => null,
            'extra' => [
                'tab' => (string) AssignedKinds::tab(AssignedKinds::ENQUIRIES_DUE),
                'staff_id' => (string) $this->staffId,
                'today' => (string) $this->today,
                'late' => (string) $this->late,
            ],
        ];
    }
}
