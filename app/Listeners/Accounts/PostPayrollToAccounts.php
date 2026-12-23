<?php

namespace App\Listeners\Accounts;

use App\Events\PayrollPaid;
use App\Events\PayrollReversed;
use App\Models\Payroll\PayrollRun;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Posts salary payments to accounts as they happen (payroll design §7,
 * M16-07).
 *
 * Runs synchronously after the paying transaction commits (the events are
 * ShouldDispatchAfterCommit). A posting that fails - a locked month, a
 * closed year, a ledger switched off - must never undo the payment: the
 * staff have been paid. So it is reported and logged, the sheet shows "Not
 * in accounts", and `php artisan payroll:post-accounts` posts it later.
 *
 * Found by Laravel's event discovery (the handle* methods); not registered
 * by hand as well, or every event would be heard twice.
 */
class PostPayrollToAccounts
{
    public function __construct(private readonly PayrollPoster $poster) {}

    public function handlePayrollPaid(PayrollPaid $event): void
    {
        try {
            $voucher = $this->poster->paid($event);
            self::remember($event->runId, (int) $voucher->id);
        } catch (Throwable $e) {
            report($e);
            Log::warning("Accounts: could not post the salary of {$event->label}: {$e->getMessage()} Run payroll:post-accounts once the cause is fixed.", ['payroll_run_id' => $event->runId]);
        }
    }

    public function handlePayrollReversed(PayrollReversed $event): void
    {
        try {
            $this->poster->reversal($event);
        } catch (Throwable $e) {
            report($e);
            Log::warning("Accounts: could not reverse the salary voucher of {$event->label}: {$e->getMessage()} Run payroll:post-accounts once the cause is fixed.", ['payroll_run_id' => $event->runId]);
        }
    }

    /**
     * Note the voucher on the sheet. voucher_id is one of the step columns
     * PayrollRun allows on a locked sheet; the sheet links to it and shows
     * "Not in accounts" while it is empty.
     */
    public static function remember(int $runId, int $voucherId): void
    {
        $run = PayrollRun::query()->find($runId);

        if ($run !== null && $run->voucher_id === null) {
            $run->voucher_id = $voucherId;
            $run->save();
        }
    }
}
