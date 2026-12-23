<?php

namespace App\Notifications;

use App\Models\Appointment;
use App\Notifications\Concerns\PushesToPhones;
use Illuminate\Notifications\Notification;

/**
 * A parent asked for an appointment from the app, and this person holds
 * frontdesk.appointments - whoever the school gave the Appointments page to,
 * not a role by name (AppointmentService::deskUsers).
 */
class AppointmentRequested extends Notification
{
    use PushesToPhones;

    public function __construct(private readonly Appointment $appointment) {}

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
            'kind' => 'appointment.requested',
            'icon' => 'timetable',
            'accent' => 'amber',
            'title' => __('Appointment asked for :name', ['name' => $a->student?->fullName() ?? __('a student')]),
            'body' => __(':with · :date · :time — :reason', [
                'with' => $a->meetWith?->name ?? '',
                'date' => $a->asked_on->format('d/m/Y'),
                'time' => $a->slot?->name ?? '',
                'reason' => mb_strimwidth((string) $a->reason, 0, 120, '…'),
            ]),
            'url' => AppointmentLinks::web($a),
            'appointment_id' => $a->id,
            'student_id' => $a->student_id,
        ];
    }

    /**
     * The phone push: lock-screen words - the child's first name at most,
     * never the reason.
     *
     * @return array{title: string, body: string, route: string, type: string, id: string}
     */
    public function toFcm(object $notifiable): array
    {
        $a = $this->appointment;
        $name = $a->student?->first_name;
        $words = ['with' => $a->meetWith?->name ?? __('the school'), 'date' => $a->asked_on->format('d/m/Y')];

        return [
            'title' => __('New appointment request'),
            'body' => $name
                ? __(':name’s parent asked to meet :with on :date.', ['name' => $name] + $words)
                : __('A parent asked to meet :with on :date.', $words),
            'route' => AppointmentLinks::STAFF_ROUTE,
            'type' => 'appointment.requested',
            'id' => (string) $a->id,
        ];
    }
}
