<?php

namespace App\Notifications;

use App\Models\Appointment;

/**
 * Where an appointment notification takes a person - one place, so the
 * bell's link and the app's routes are written once.
 */
final class AppointmentLinks
{
    /** The staff app's Appointments screen. */
    public const STAFF_ROUTE = '/more/appointments';

    /** The parent app's appointments list. */
    public const PARENT_ROUTE = '/appointments';

    /**
     * The website's Appointments page with this one open in its drawer.
     * A plain path rather than route(): the bell stores it as written.
     */
    public static function web(Appointment $appointment): string
    {
        return '/front-desk/appointments?appointment='.$appointment->id;
    }
}
