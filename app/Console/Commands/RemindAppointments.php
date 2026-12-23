<?php

namespace App\Console\Commands;

use App\Services\AppointmentService;
use Illuminate\Console\Command;

/**
 * The morning of an appointment: a push to the parent of every appointment
 * confirmed for today that has not been reminded yet
 * (appointments-plan.md §6.3). Each is marked reminded as it goes, so running
 * this again - or twice at once - reminds nobody twice. An appointment
 * confirmed on its own day was marked reminded then: its confirmation push
 * is reminder enough.
 *
 * Meant for 07:00 by the web scheduler (docs/design/web-scheduler-plan.md).
 */
class RemindAppointments extends Command
{
    protected $signature = 'appointments:remind';

    protected $description = 'Remind parents of the appointments confirmed for today';

    public function handle(AppointmentService $appointments): int
    {
        $sent = $appointments->remindToday();

        $this->info($sent === 1 ? '1 appointment reminder sent.' : $sent.' appointment reminders sent.');

        return self::SUCCESS;
    }
}
