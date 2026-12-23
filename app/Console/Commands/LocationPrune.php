<?php

namespace App\Console\Commands;

use App\Services\StaffLocation\StaffLocationEventService;
use Illuminate\Console\Command;

/**
 * Staff attendance by location: latitude, longitude, accuracy and distance
 * in the in / out log are cleared once older than the school's "keep
 * location for N days" (default 90). The times, phone and IP stay
 * (staff-location-attendance-plan.md §7.4 point 3).
 */
class LocationPrune extends Command
{
    protected $signature = 'attendance:location-prune';

    protected $description = 'Clear old locations from the staff in / out log';

    public function handle(StaffLocationEventService $service): int
    {
        $cleared = $service->prune();

        $this->info($cleared === 0 ? 'No old locations to clear.' : "Cleared the location of {$cleared} old in / out row(s).");

        return self::SUCCESS;
    }
}
