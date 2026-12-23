<?php

namespace Insidedigit\ErpLicence\Console;

use Illuminate\Console\Command;
use Insidedigit\ErpLicence\License;

/**
 * The installation key (`IK1-…`) for APP_URL's web address - the same key
 * /licence shows a signed-in licence administrator on that address. Printed
 * alone on its line, so a script can take it as it is. Different every run
 * (it is sealed afresh); every one opens to the same install id and host.
 */
class LicenseCode extends Command
{
    protected $signature = 'license:code';

    protected $description = 'Print the installation key for APP_URL’s web address, for requesting a licence file';

    public function handle(License $license): int
    {
        $license->useConsole();

        if ($license->host() === '') {
            $this->error('APP_URL has no host: set APP_URL to the address the school uses, then run this again.');

            return self::FAILURE;
        }

        $key = $license->installationKey();

        if ($key === null) {
            $this->error('No licence public key: the key cannot be made. License::PUBLIC_KEY is not a valid Ed25519 public key.');

            return self::FAILURE;
        }

        $this->line($key);

        return self::SUCCESS;
    }
}
