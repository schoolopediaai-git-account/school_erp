<?php

namespace App\Notifications;

use App\Models\Appointment;
use App\Models\User;
use App\Notifications\Concerns\PushesToPhones;
use App\Support\Notifications\AssignedKinds;
use Illuminate\Notifications\Notification;

/**
 * The front desk named this person under "Who will meet" on an appointment,
 * or moved the day or time of one they meet (owner, 2026-12-12). The bell,
 * and a push to their phone when push is on and they have the app; the
 * dashboard lists their meetings still to come.
 */
class AppointmentMeetingAssigned extends Notification
{
    use PushesToPhones;

    public function __construct(
        private readonly Appointment $appointment,
        private readonly bool $moved = false,
    ) {}

    /**
     * What the bell draws, kept here so it still reads after the appointment
     * moves on.
     *
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        $a = $this->appointment;

        return [
            'kind' => AssignedKinds::APPOINTMENT,
            'icon' => 'timetable',
            'accent' => 'amber',
            'title' => $this->moved
                ? __('Your meeting with :name’s parent was moved', ['name' => $a->student?->fullName() ?? __('a student')])
                : __('You meet :name’s parent', ['name' => $a->student?->fullName() ?? __('a student')]),
            'body' => __(':when — :reason', [
                'when' => $this->when(),
                'reason' => mb_strimwidth((string) $a->reason, 0, 120, '…'),
            ]),
            // The desk opens the appointment; anybody else their dashboard,
            // where the meeting is listed.
            'url' => $notifiable instanceof User && $notifiable->can('frontdesk.appointments') ? AppointmentLinks::web($a) : '/dashboard',
            'appointment_id' => $a->id,
            'student_id' => $a->student_id,
        ];
    }

    /**
     * The phone push: lock-screen words - the child's first name and the
     * time, never the reason.
     *
     * It goes only to the member of staff named under "Who will meet"
     * (AppointmentService::tellMeetingStaff), so a tap always opens the
     * app's Assigned screen on its Appointments tab.
     *
     * @return array{title: string, body: string, route: string, type: string, id: string, extra: array<string, string>}
     */
    public function toFcm(object $notifiable): array
    {
        $a = $this->appointment;
        $words = ['name' => $a->student?->first_name ?? __('a student'), 'when' => $this->when()];

        return [
            'title' => $this->moved ? __('Meeting moved') : __('A parent meeting for you'),
            'body' => $this->moved
                ? __('Your meeting with :name’s parent is now on :when.', $words)
                : __('You meet :name’s parent on :when.', $words),
            'route' => AssignedKinds::ROUTE,
            'type' => AssignedKinds::APPOINTMENT,
            'id' => (string) $a->id,
            'extra' => ['tab' => (string) AssignedKinds::tab(AssignedKinds::APPOINTMENT)],
        ];
    }

    /** "12/11/2026, 10:30 AM" */
    private function when(): string
    {
        return trim($this->appointment->day()->format('d/m/Y').', '.$this->appointment->timeLabel(), ', ');
    }
}
