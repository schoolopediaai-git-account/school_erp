<?php

namespace App\Notifications;

use App\Models\Appointment;
use App\Notifications\Concerns\PushesToPhones;
use Illuminate\Notifications\Notification;

/**
 * A parent cancelled an appointment they had asked for (waiting or already
 * confirmed), told to everybody who holds frontdesk.appointments.
 */
class AppointmentCancelled extends Notification
{
    use PushesToPhones;

    public function __construct(private readonly Appointment $appointment) {}

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $a = $this->appointment;

        return [
            'kind' => 'appointment.cancelled',
            'icon' => 'timetable',
            'accent' => 'error',
            'title' => __('Appointment cancelled for :name', ['name' => $a->student?->fullName() ?? __('a student')]),
            'body' => trim(($a->meetWith?->name ?? '').' · '.$a->day()->format('d/m/Y').' · '.$a->timeLabel(), ' ·'),
            'url' => AppointmentLinks::web($a),
            'appointment_id' => $a->id,
            'student_id' => $a->student_id,
        ];
    }

    /**
     * Lock-screen words: the child's first name at most.
     *
     * @return array{title: string, body: string, route: string, type: string, id: string}
     */
    public function toFcm(object $notifiable): array
    {
        $a = $this->appointment;
        $name = $a->student?->first_name;
        $date = $a->day()->format('d/m/Y');

        return [
            'title' => __('Appointment cancelled'),
            'body' => $name
                ? __(':name’s parent cancelled the appointment on :date.', ['name' => $name, 'date' => $date])
                : __('A parent cancelled the appointment on :date.', ['date' => $date]),
            'route' => AppointmentLinks::STAFF_ROUTE,
            'type' => 'appointment.cancelled',
            'id' => (string) $a->id,
        ];
    }
}
