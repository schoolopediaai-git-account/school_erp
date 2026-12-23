<?php

namespace App\Console\Commands;

use App\Services\StaffLocation\StaffLocationEventService;
use Illuminate\Console\Command;

/**
 * Staff attendance by location: every location day still "in" gets the
 * school's end time as its check-out, marked "auto"
 * (staff-location-attendance-plan.md §7.4 point 1). Today's days only once
 * School end + 30 minutes has passed; a later real out replaces the time.
 * Running it again closes nothing twice.
 *
 * Meant for School end + 30 minutes by the web scheduler (DailyTasks).
 */
class LocationAutoCheckOut extends Command
{
    protected $signature = 'attendance:location-auto-checkout';

    protected $description = 'Close staff location days still "in" at the school end time';

    public function handle(StaffLocationEventService $service): int
    {
        $closed = $service->autoCheckOut();

        $this->info($closed === 1 ? '1 staff day checked out automatically.' : $closed.' staff days checked out automatically.');

        return self::SUCCESS;
    }
}
