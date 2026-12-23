<?php

namespace App\Console\Commands;

use App\Services\Accounts\RecurringExpenseService;
use Illuminate\Console\Command;

/**
 * The morning reminder for monthly expenses (M10-28): rings the bell for
 * every template due today that is not posted yet. Safe to run more than
 * once a day - each template rings once a day.
 */
class RecurringExpensesDue extends Command
{
    protected $signature = 'accounts:recurring-due';

    protected $description = 'Notify the accounts staff of monthly expenses that fall due today';

    public function handle(RecurringExpenseService $service): int
    {
        $count = $service->notifyDue();
        $this->info($count === 0 ? 'No monthly expense is due today.' : "Reminded about {$count} monthly expense(s) due today.");

        return self::SUCCESS;
    }
}
