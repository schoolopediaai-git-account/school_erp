<?php

namespace Insidedigit\ErpLicence\Console;

use Illuminate\Console\Command;
use Insidedigit\ErpLicence\License;

/**
 * Ask the licence server now, whatever the schedule says, then print the
 * state - the same call "Check now" makes on Settings -> Licence. Every
 * installed licence is checked online.
 */
class LicenseCheck extends Command
{
    protected $signature = 'license:check';

    protected $description = 'Ask the licence server now and print the licence state';

    public function handle(License $license): int
    {
        $license->useConsole();

        if (! $license->isConfigured()) {
            $this->error('Not configured: License::PUBLIC_KEY is not a valid Ed25519 public key.');
        } elseif (! $license->onlineCheckEnabled()) {
            $this->warn('No licence file verifies for this web address: nothing is asked.');
        } elseif ($license->checkNow()) {
            $this->info('The licence server answered with a signed licence.');
        } else {
            $this->error('No new answer: '.($license->lastError() ?? 'another check is already running.'));
        }

        $license->forget();
        $state = $license->current();
        LicenseStatus::print($this, $license, $state);

        return $state->isAllowed() ? self::SUCCESS : self::FAILURE;
    }
}
