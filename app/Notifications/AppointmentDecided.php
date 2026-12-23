<?php

namespace App\Notifications;

use App\Models\Appointment;
use App\Notifications\Concerns\PushesToPhones;
use Illuminate\Notifications\Notification;

/**
 * The school answered a parent's appointment: confirmed a time, moved it
 * (rescheduled), or declined it. To the parent who asked (for one written at
 * the desk, the family's parent logins).
 *
 * The bell row carries the details for the app's notification list; the
 * push says only what a lock screen may.
 */
class AppointmentDecided extends Notification
{
    use PushesToPhones;

    public const CONFIRMED = 'confirmed';

    public const RESCHEDULED = 'rescheduled';

    public const DECLINED = 'declined';

    /** @param  string  $outcome  self::CONFIRMED | RESCHEDULED | DECLINED */
    public function __construct(private readonly Appointment $appointment, private readonly string $outcome) {}

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $a = $this->appointment;
        $name = $a->student?->fullName() ?? __('your child');
        $when = $a->day()->format('d/m/Y').($a->timeLabel() !== '' ? ', '.$a->timeLabel() : '');

        return [
            'kind' => 'appointment.'.$this->outcome,
            'icon' => 'timetable',
            'accent' => $this->outcome === self::DECLINED ? 'error' : 'success',
            'title' => match ($this->outcome) {
                self::DECLINED => __('Appointment declined for :name', ['name' => $name]),
                self::RESCHEDULED => __('Appointment time changed for :name', ['name' => $name]),
                default => __('Appointment confirmed for :name', ['name' => $name]),
            },
            'body' => $this->outcome === self::DECLINED
                ? trim(($a->declineReason?->name ?? '').($a->decline_note ? ' — '.$a->decline_note : ''))
                : trim(($a->meetWith?->name ?? '').' · '.$when.($a->note_to_parent ? ' — '.$a->note_to_parent : ''), ' ·'),
            // A parent has no web page for this; the app opens it by its id.
            'url' => null,
            'appointment_id' => $a->id,
            'student_id' => $a->student_id,
            'status' => $a->status,
        ];
    }

    /**
     * Lock-screen words: the child's first name and the day and time at
     * most - never the reason or the school's note.
     *
     * @return array{title: string, body: string, route: string, type: string, id: string}
     */
    public function toFcm(object $notifiable): array
    {
        $a = $this->appointment;
        $name = $a->student?->first_name ?: __('your child');
        $words = ['name' => $name, 'date' => $a->day()->format('d/m/Y'), 'time' => $a->timeLabel()];

        return [
            'title' => match ($this->outcome) {
                self::DECLINED => __('Appointment declined'),
                self::RESCHEDULED => __('Appointment time changed'),
                default => __('Appointment confirmed'),
            },
            'body' => match ($this->outcome) {
                self::DECLINED => __('The school could not give the appointment for :name. Open the app to see why.', $words),
                self::RESCHEDULED => __('The appointment for :name is now on :date at :time.', $words),
                default => __('The appointment for :name is on :date at :time.', $words),
            },
            'route' => AppointmentLinks::PARENT_ROUTE,
            'type' => 'appointment.'.$this->outcome,
            'id' => (string) $a->id,
        ];
    }
}
