<?php

namespace App\Notifications;

use App\Models\Appointment;
use App\Notifications\Concerns\PushesToPhones;
use Illuminate\Notifications\Notification;

/**
 * The morning of a confirmed appointment: a reminder to the parent
 * (appointments:remind, AppointmentService::remindToday). Sent once - the
 * appointment's reminded_at says it went.
 */
class AppointmentReminder extends Notification
{
    use PushesToPhones;

    public function __construct(private readonly Appointment $appointment) {}

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $a = $this->appointment;

        return [
            'kind' => 'appointment.reminder',
            'icon' => 'timetable',
            'accent' => 'amber',
            'title' => __('Appointment today for :name', ['name' => $a->student?->fullName() ?? __('your child')]),
            'body' => trim(($a->meetWith?->name ?? '').' · '.$a->timeLabel(), ' ·'),
            'url' => null,
            'appointment_id' => $a->id,
            'student_id' => $a->student_id,
            'status' => $a->status,
        ];
    }

    /** @return array{title: string, body: string, route: string, type: string, id: string} */
    public function toFcm(object $notifiable): array
    {
        $a = $this->appointment;

        return [
            'title' => __('Appointment today'),
            'body' => __('Your appointment at school for :name is today at :time.', [
                'name' => $a->student?->first_name ?: __('your child'),
                'time' => $a->timeLabel(),
            ]),
            'route' => AppointmentLinks::PARENT_ROUTE,
            'type' => 'appointment.reminder',
            'id' => (string) $a->id,
        ];
    }
}
