<?php

namespace App\Console\Commands;

use App\Events\PayrollPaid;
use App\Events\PayrollReversed;
use App\Listeners\Accounts\PayrollPoster;
use App\Listeners\Accounts\PostPayrollToAccounts as PostPayrollListener;
use App\Models\Accounts\Voucher;
use App\Models\Payroll\PayrollRun;
use Illuminate\Console\Command;
use Throwable;

/**
 * Brings salary payments into accounts after the fact (payroll design §7,
 * M16-07) - any the listener could not post (a locked month, a closed year).
 *
 * Walks every sheet that was paid, oldest first: posts its payment voucher
 * when there is none, notes the voucher on the sheet, and cancels it when
 * the sheet has since been reversed. Through the same PayrollPoster and the
 * same source key as the live path, so running it twice posts nothing the
 * second time.
 */
class PostPayrollToAccounts extends Command
{
    protected $signature = 'payroll:post-accounts
        {--dry-run : Count what would be posted, write nothing}';

    protected $description = 'Post salary payments and reversals that are missing from accounts';

    public function handle(PayrollPoster $poster): int
    {
        $dry = (bool) $this->option('dry-run');
        $counts = ['paid' => [0, 0, 0], 'reversed' => [0, 0, 0]]; // [posted, already, failed]

        $runs = PayrollRun::query()
            ->whereNotNull('paid_on')
            ->whereIn('status', [PayrollRun::STATUS_PAID, PayrollRun::STATUS_REVERSED])
            ->orderBy('paid_on')->orderBy('id')
            ->get();

        foreach ($runs as $run) {
            try {
                $event = PayrollPaid::fromRun($run);
            } catch (Throwable $e) {
                $counts['paid'][2]++;
                $this->error(sprintf('Salary %s (run #%d): %s', $run->label(), $run->id, $e->getMessage()));

                continue;
            }

            // Every company's voucher of a split sheet must be there (multi-company plan, staff salary).
            $voucher = $poster->alreadyPosted($event);

            try {
                if ($voucher === null) {
                    if (! $dry) {
                        $voucher = $poster->paid($event);
                    }
                    $counts['paid'][0]++;
                } else {
                    $counts['paid'][1]++;
                }

                if ($voucher !== null && ! $dry) {
                    PostPayrollListener::remember($run->id, (int) $voucher->id);
                }
            } catch (Throwable $e) {
                $counts['paid'][2]++;
                $this->error(sprintf('Salary %s (run #%d): %s', $run->label(), $run->id, $e->getMessage()));

                continue;
            }

            if ($run->status !== PayrollRun::STATUS_REVERSED) {
                continue;
            }

            try {
                if ($voucher !== null && $voucher->fresh()?->status === Voucher::CANCELLED) {
                    $counts['reversed'][1]++;

                    continue;
                }

                if (! $dry) {
                    $poster->reversal(PayrollReversed::fromRun($run));
                }
                $counts['reversed'][0]++;
            } catch (Throwable $e) {
                $counts['reversed'][2]++;
                $this->error(sprintf('Reversal of salary %s (run #%d): %s', $run->label(), $run->id, $e->getMessage()));
            }
        }

        $this->table(['', $dry ? 'To post' : 'Posted', 'Already in accounts', 'Failed'], [
            ['Salary payments', ...$counts['paid']],
            ['Reversals', ...$counts['reversed']],
        ]);

        return $counts['paid'][2] + $counts['reversed'][2] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
